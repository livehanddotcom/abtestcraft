<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\console\Controller as ConsoleController;
use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\View;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\console\controllers\CloudflareController as Commands;
use livehand\abtestcraft\controllers\CloudflareController;
use livehand\abtestcraft\edge\CloudflareApi;
use livehand\abtestcraft\edge\EdgeCheck;
use livehand\abtestcraft\edge\EdgeSetup;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use livehand\abtestcraft\versioncache\VersionDiagnostics;
use Psr\Http\Message\RequestInterface;
use yii\base\ExitException;
use yii\caching\ArrayCache;
use yii\caching\CacheInterface;
use yii\console\ExitCode;
use yii\log\Target;
use yii\web\HttpException;

/**
 * The settings page's Cloudflare buttons and the `abtestcraft/cloudflare` commands: who may use them, what they do in
 * Cloudflare and what they say
 */
class CloudflareControllersIntegrationTest extends Unit
{
    private const ACTIONS = ['check', 'connect', 'disconnect'];

    private FakeCloudflare $cloudflare;
    private User $admin;
    /** @var \Closure[] */
    private array $restore = [];

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser();
        $view = Craft::$app->getView();
        [$cache, $check, $identity, $controller] = [
            Craft::$app->getCache(), $plugin->edgeCheck, $user->getIdentity(), Craft::$app->controller,
        ];
        [$isCp, $mode, $method] = [$request->getIsCpRequest(), $view->getTemplateMode(), $_SERVER['REQUEST_METHOD'] ?? null];
        $this->restore = [static function () use ($plugin, $request, $user, $view, $cache, $check, $identity, $controller, $isCp, $mode, $method) {
            Craft::$app->set('cache', $cache);
            $plugin->set('edgeCheck', $check);
            Craft::$container->clear(CloudflareApi::class);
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
        }];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $base = $site->getBaseUrl(false);
            $this->restore[] = static fn() => $site->setBaseUrl($base);
            $site->setBaseUrl('https://www.example.com/');
        }

        Craft::$app->set('cache', new ArrayCache());
        $this->cloudflare = new FakeCloudflare();
        Craft::$container->set(
            CloudflareApi::class,
            fn($container, array $params) => new CloudflareApi($params[0], $this->cloudflare->client()),
        );
        // No page of the site is asked for in earnest
        $plugin->set('edgeCheck', new EdgeCheck(['wait' => 0]));
        $plugin->edgeCheck->setClient(new Client(['handler' => static function (RequestInterface $request) {
            throw new ConnectException('No such host', $request);
        }]));
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setAcceptableContentTypes(null);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $this->admin = User::find()->admin()->status(null)->one() ?? $this->markTestSkipped('Needs an admin user');
        $user->setIdentity($this->admin);
    }

    protected function _after(): void
    {
        array_map(static fn(\Closure $restore) => $restore(), $this->restore);
    }

    public function testOnlyForAdministrators(): void
    {
        $user = new User([
            'username' => 'cloudflare-' . strtolower(StringHelper::randomString(8)),
            'email' => 'cloudflare-' . strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        try {
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                'accesscp', 'accessplugin-abtestcraft', 'abtestcraft:viewresults', 'abtestcraft:managetests',
            ]);
            Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());
            foreach (self::ACTIONS as $action) {
                $this->assertRefused([403], $action, 'POST');
            }
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testNotByOpeningAnAddress(): void
    {
        foreach (self::ACTIONS as $action) {
            // (Craft's answer depends on its version)
            $this->assertRefused([400, 405], $action, 'GET');
        }
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testAlsoWhereAdminChangesArentAllowed(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $allowed = $general->allowAdminChanges;
        $general->allowAdminChanges = false;
        try {
            $answer = $this->press('check');
        } finally {
            $general->allowAdminChanges = $allowed;
        }
        self::assertSame('Checked. See above for what’s wrong.', $answer['message']);
        self::assertStringContainsString('www.example.com', $answer['status']);
        self::assertStringContainsString('couldn’t reach the page', $answer['status']);
    }

    public function testTheButtonsAddAndRemoveTheRules(): void
    {
        $answer = $this->press('connect', FakeCloudflare::TOKEN);

        self::assertSame('Both rules are in Cloudflare for example.com.', $answer['message']);
        self::assertTrue($answer['isDone']);
        self::assertCount(1, $this->cloudflare->ids(EdgeSetup::REWRITE));
        self::assertCount(1, $this->cloudflare->ids(EdgeSetup::CACHE));
        self::assertStringNotContainsString(FakeCloudflare::TOKEN, (string) json_encode($answer));

        $answer = $this->press('disconnect', FakeCloudflare::TOKEN);

        self::assertSame('The rules are gone from example.com.', $answer['message']);
        self::assertSame([], $this->cloudflare->ids(EdgeSetup::REWRITE));
        self::assertStringContainsString('Not checked yet', $answer['status']);
    }

    /** A check can pass while real browsers get nothing */
    public function testTheStatusSaysWhetherVisitorsGetPagesFromCloudflare(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $before = [$settings->versionCache, $settings->cloudflareCopies];
        try {
            [$settings->versionCache, $settings->cloudflareCopies] = [true, true];
            self::assertStringContainsString('Page views from Cloudflare today: none yet.', $this->press('check')['status']);

            $siteIds = Craft::$app->getSites()->getAllSiteIds(true);
            VersionDiagnostics::copyShown($siteIds[0]);
            VersionDiagnostics::copyShown(end($siteIds));
            self::assertStringContainsString('Page views from Cloudflare today: about 2.', $this->press('check')['status']);

            $settings->cloudflareCopies = false;
            self::assertStringNotContainsString('Page views from Cloudflare', $this->press('check')['status']);
        } finally {
            [$settings->versionCache, $settings->cloudflareCopies] = $before;
        }
    }

    public function testWhatIsntATokenIsntSentToCloudflare(): void
    {
        $this->cloudflare->before = static fn() => self::fail('Cloudflare was asked');
        foreach (['', 'short', 'two words that are long enough', "a-token-with-a-line-break-in-it\n\nX-More: 1"] as $token) {
            $answer = $this->press('connect', $token);
            self::assertSame('Paste the token from Cloudflare first.', $answer['message']);
            self::assertFalse($answer['isDone']);
        }
    }

    public function testTheCommandsAddAndRemoveTheRules(): void
    {
        $_ENV['ABTESTCRAFT_CLOUDFLARE_TOKEN'] = $_SERVER['ABTESTCRAFT_CLOUDFLARE_TOKEN'] = FakeCloudflare::TOKEN;
        try {
            [$code, $said] = $this->command('connect');
            // The rules are in, but the site can't be reached: a deploy has to notice
            self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
            self::assertStringContainsString('www.example.com: Both rules are in example.com.', $said);
            self::assertStringContainsString('couldn’t reach the page', $said);
            self::assertCount(1, $this->cloudflare->ids(EdgeSetup::CACHE));

            [$code, $said] = $this->command('disconnect');
            self::assertSame(ExitCode::OK, $code);
            self::assertSame("www.example.com: The rules are gone from example.com.\n", $said);
            self::assertSame([], $this->cloudflare->ids(EdgeSetup::CACHE));

            $_ENV['ABTESTCRAFT_CLOUDFLARE_TOKEN'] = $_SERVER['ABTESTCRAFT_CLOUDFLARE_TOKEN'] = 'another-token-entirely';
            [$code, $said] = $this->command('connect');
            self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
            self::assertStringContainsString('Cloudflare refused the token', $said);
            self::assertStringNotContainsString('another-token-entirely', $said);
        } finally {
            unset($_ENV['ABTESTCRAFT_CLOUDFLARE_TOKEN'], $_SERVER['ABTESTCRAFT_CLOUDFLARE_TOKEN']);
        }
        [$code, $said] = $this->command('connect');
        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
        self::assertStringContainsString('Set ABTESTCRAFT_CLOUDFLARE_TOKEN', $said);
    }

    public function testTheDebugToolbarDoesntWriteTheTokenToDisk(): void
    {
        $log = Craft::$app->getLog();
        $was = $log->targets;
        $this->restore[] = static fn() => $log->targets = $was;
        foreach ([$this->admin, null] as $user) {
            $log->targets['debug'] = $toolbar = new class extends Target {
                public function export(): void
                {
                }
            };
            Craft::$app->getUser()->setIdentity($user);

            try {
                $this->press('connect', FakeCloudflare::TOKEN);
            } catch (HttpException | ExitException) {
                // Refused, and not written either
            }

            self::assertFalse($toolbar->getEnabled());
        }
    }

    private function press(string $action, ?string $token = null): array
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams($token === null ? [] : ['token' => $token]);

        return $this->controller()->runAction($action)->data;
    }

    /** @param int[] $codes */
    private function assertRefused(array $codes, string $action, string $method): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        Craft::$app->getRequest()->setBodyParams(['token' => FakeCloudflare::TOKEN]);
        try {
            $this->controller()->runAction($action);
        } catch (HttpException $e) {
            self::assertContains($e->statusCode, $codes, $action);

            return;
        }
        self::fail("$action was allowed");
    }

    private function controller(): CloudflareController
    {
        $controller = new CloudflareController('cloudflare', ABTestCraft::getInstance());
        $controller->enableCsrfValidation = false;
        Craft::$app->controller = $controller;

        return $controller;
    }

    /** @return array{0: int, 1: string} The exit code, and what it said */
    private function command(string $action): array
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

        return [$command->{'action' . ucfirst($action)}(), $command->said];
    }
}
