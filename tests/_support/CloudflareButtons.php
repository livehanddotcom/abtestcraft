<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\behaviors\SessionBehavior;
use craft\console\Controller as ConsoleController;
use craft\elements\User;
use craft\helpers\Db;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Api;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Login;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\console\controllers\CloudflareController as Commands;
use livehand\abtestcraft\controllers\CloudflareController;
use livehand\abtestcraft\records\TestRecord;
use yii\caching\ArrayCache;

require_once __DIR__ . '/CloudflareClock.php';

/**
 * The settings page's Cloudflare buttons and the `abtestcraft/cloudflare` commands, with a stand-in for Cloudflare. The
 * sites are all at https://www.example.com/, and an administrator is signed in.
 */
trait CloudflareButtons
{
    private const HOST = 'www.example.com';

    private const CONNECTED = 'Connected: ABTestCraft’s rules are in Cloudflare for example.com.';
    private const DISCONNECTED = 'Disconnected: within about ten minutes, every page comes from this server again.';

    private FakeCloudflare $cloudflare;
    private User $admin;
    /** @var \Closure[] */
    private array $restore = [];

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        $settings = $plugin->getSettings();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser();
        $view = Craft::$app->getView();
        $transaction = Craft::$app->getDb()->beginTransaction();
        [$cache, $check, $identity, $controller, $keepsReady] = [
            Craft::$app->getCache(), $plugin->cloudflareCheck, $user->getIdentity(), Craft::$app->controller,
            $settings->versionCache,
        ];
        [$isCp, $mode, $method] = [$request->getIsCpRequest(), $view->getTemplateMode(), $_SERVER['REQUEST_METHOD'] ?? null];
        $this->restore = [static function () use (
            $plugin, $settings, $request, $user, $view, $transaction, $cache, $check, $identity, $controller,
            $keepsReady, $isCp, $mode, $method,
        ) {
            $transaction->rollBack();
            Craft::$app->set('cache', $cache);
            $plugin->set('cloudflareCheck', $check);
            $settings->versionCache = $keepsReady;
            Craft::$container->clear(Api::class);
            Craft::$container->clear(Login::class);
            $user->setIdentity($identity);
            Craft::$app->controller = $controller;
            $request->setIsCpRequest($isCp);
            $request->setBodyParams([]);
            $request->setAcceptableContentTypes(null);
            $request->getHeaders()->remove('Accept');
            $view->setTemplateMode($mode);
            $_SERVER['REQUEST_METHOD'] = $method;
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            }
            CloudflareClock::$later = 0;
        }];
        $general = Craft::$app->getConfig()->getGeneral();
        $isOmitted = $general->omitScriptNameInUrls;
        $this->restore[] = static fn() => $general->omitScriptNameInUrls = $isOmitted;
        $general->omitScriptNameInUrls = true;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $base = $site->getBaseUrl(false);
            $this->restore[] = static fn() => $site->setBaseUrl($base);
            $site->setBaseUrl('https://' . self::HOST . '/');
        }

        // (Others may have left theirs, and Cloudflare's list has the pages of all)
        TestRecord::updateAll(['dateDeleted' => Db::prepareDateForDb(new \DateTime())]);
        Craft::$app->set('cache', new ArrayCache());
        $this->cloudflare = new FakeCloudflare();
        Craft::$container->set(
            Api::class,
            fn($container, array $params) => new Api($params[0], $this->cloudflare->client()),
        );
        Craft::$container->set(Login::class, fn() => new Login($this->cloudflare->client()));
        $settings->versionCache = true;
        $plugin->set('cloudflareCheck', new Check(['wait' => 0]));
        $this->zone();
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setAcceptableContentTypes(null);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        // As in Craft's own configuration
        Craft::$app->getSession()->attachBehavior('session', SessionBehavior::class);
        $this->admin = User::find()->admin()->status(null)->one() ?? $this->markTestSkipped('Needs an admin user');
        $user->setIdentity($this->admin);
    }

    protected function _after(): void
    {
        $this->haveInEnvironment(null);
        array_map(static fn(\Closure $restore) => $restore(), array_reverse($this->restore));
    }

    /** Press a button. Returns what the page then says: at once, or once it has loaded again. */
    private function press(string $action, ?string $token = null, bool $isRemoval = false): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams($token === null ? ['remove' => (int) $isRemoval] : ['token' => $token]);
        // (The answers share one response here)
        Craft::$app->getResponse()->setStatusCode(200);
        $session = Craft::$app->getSession();
        $session->removeAllFlashes();
        $response = $this->controller()->runAction($action);
        self::assertStringNotContainsString(FakeCloudflare::TOKEN, (string) json_encode($response->data));
        if (isset($response->data['message'])) {
            self::assertSame(400, $response->getStatusCode());

            return $response->data['message'];
        }
        self::assertSame([200, ['isDone' => true]], [$response->getStatusCode(), $response->data]);

        return $session->getSuccess() ?? $session->getError();
    }

    /** Put a token in the site's environment, or take it out */
    private function haveInEnvironment(?string $token): void
    {
        unset($_ENV[Setup::TOKEN], $_SERVER[Setup::TOKEN]);
        if ($token !== null) {
            $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = $token;
        }
    }

    /** Cloudflare in front of the site, for the check */
    private function zone(array $faults = []): FakeZone
    {
        $zone = new FakeZone($faults);
        ABTestCraft::getInstance()->cloudflareCheck->setClient($zone->client());

        return $zone;
    }

    private function controller(): CloudflareController
    {
        $controller = new CloudflareController('cloudflare', ABTestCraft::getInstance());
        $controller->enableCsrfValidation = false;
        Craft::$app->controller = $controller;

        return $controller;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string} The exit code, and what it said
     */
    private function command(string $action, array $options = []): array
    {
        $command = new class ('cloudflare', ABTestCraft::getInstance()) extends Commands {
            public string $said = '';

            public function stdout($string): int
            {
                $this->said .= $string;

                return strlen($string);
            }

            public function stderr($string): int
            {
                return $this->stdout($string);
            }
        };
        assert($command instanceof ConsoleController);
        $command->interactive = false;
        Craft::configure($command, $options);

        return [$command->{'action' . ucfirst($action)}(), $command->said];
    }
}
