<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\CloudflareApi;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\CloudflareLogin;
use livehand\abtestcraft\edge\EdgeSetup;
use yii\log\Target;
use yii\web\Response;

/**
 * The settings page's Cloudflare part: check whether it works, and add or remove the two rules, with a token or by
 * signing in at Cloudflare
 *
 * For administrators, also where admin changes aren't allowed: the rules are in Cloudflare, not in the project config.
 */
final class CloudflareController extends Controller
{
    public function beforeAction($action): bool
    {
        // The debug toolbar, for an administrator who has it on, would write the request to disk with the token in it
        $debug = Craft::$app->getLog()->targets['debug'] ?? null;
        if ($debug instanceof Target) {
            $debug->setEnabled(false);
        }
        if (!parent::beforeAction($action)) {
            return false;
        }
        if ($action->id !== 'connected') {
            $this->requirePostRequest();
        }
        $this->requireCpRequest();
        $this->requireAdmin(false);
        App::maxPowerCaptain();

        return true;
    }

    public function actionCheck(): Response
    {
        $passed = ABTestCraft::getInstance()->edgeCheck->runAll(EdgeSetup::hosts());

        return $this->answer(in_array(false, $passed, true) ? 'Checked. See above for what’s wrong.' : 'Checked.');
    }

    public function actionConnect(): Response
    {
        return $this->answer(...$this->connect($this->pasted()));
    }

    public function actionDisconnect(): Response
    {
        return $this->answer(...$this->disconnect($this->pasted()));
    }

    /** Where to sign in at Cloudflare and approve this. The administrator comes back to actionConnected(). */
    public function actionSignIn(): Response
    {
        try {
            return $this->asJson([
                'url' => CloudflareLogin::start((bool) Craft::$app->getRequest()->getBodyParam('remove')),
            ]);
        } catch (CloudflareException $e) {
            return $this->answer($e->getMessage(), false);
        }
    }

    /**
     * Back from Cloudflare, through the page on our own site. A GET that changes something: the state, which only the
     * administrator's session knows, takes the place of the CSRF token and works once.
     */
    public function actionConnected(string $code = '', string $state = ''): Response
    {
        $login = Craft::createObject(CloudflareLogin::class);
        try {
            [$token, $isRemoval] = $login->finish($code, $state);
            try {
                [$message, $isDone] = $isRemoval ? $this->disconnect($token) : $this->connect($token);
            } finally {
                $login->giveBack($token);
            }
        } catch (CloudflareException $e) {
            [$message, $isDone] = [$e->getMessage(), false];
        }
        $isDone ? $this->setSuccessFlash($message) : $this->setFailFlash($message);
        $response = $this->redirect(UrlHelper::cpUrl('settings/plugins/abtestcraft'));
        // This address has the code in it
        $response->getHeaders()->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /** @return array{0: string, 1: bool} What to say, and whether it worked for every host */
    private function connect(#[\SensitiveParameter] string $token): array
    {
        $hosts = EdgeSetup::hosts();
        [$zones, $problems] = $this->withToken(
            $token,
            $hosts,
            static fn(EdgeSetup $setup, string $host) => $setup->connect($host),
        );
        ABTestCraft::getInstance()->edgeCheck->runAll(array_diff_key($hosts, $problems));

        return [self::sentence('Both rules are in Cloudflare for', $zones, $problems), $problems === []];
    }

    /** @return array{0: string, 1: bool} */
    private function disconnect(#[\SensitiveParameter] string $token): array
    {
        [$zones, $problems] = $this->withToken(
            $token,
            EdgeSetup::hosts(),
            static fn(EdgeSetup $setup, string $host) => $setup->disconnect($host),
        );
        ABTestCraft::getInstance()->edgeCheck->forget();

        return [self::sentence('The rules are gone from', $zones, $problems), $problems === []];
    }

    /** The token from the settings page, or '' for what can't be one: that isn't sent to Cloudflare */
    private function pasted(): string
    {
        // (Craft keeps a parameter with this name out of its logs)
        $token = trim((string) Craft::$app->getRequest()->getBodyParam('token'));

        return preg_match('/^[\w.-]{20,}$/D', $token) === 1 ? $token : '';
    }

    /**
     * @param array<string, string> $hosts
     * @param \Closure(EdgeSetup, string): string $work Returns the zone's name
     * @return array{0: string[], 1: array<string, string>} The zones it worked for, and what went wrong for a host
     */
    private function withToken(#[\SensitiveParameter] string $token, array $hosts, \Closure $work): array
    {
        $zones = $problems = [];
        foreach (array_keys($hosts) as $host) {
            try {
                if ($token === '') {
                    throw new CloudflareException('Paste the token from Cloudflare first.');
                }
                $zones[] = $work(new EdgeSetup(Craft::createObject(CloudflareApi::class, [$token])), $host);
            } catch (CloudflareException $e) {
                $problems[$host] = $e->getMessage();
            }
        }

        return [array_unique($zones), $problems];
    }

    /**
     * @param string[] $zones
     * @param array<string, string> $problems
     */
    private static function sentence(string $done, array $zones, array $problems): string
    {
        $sentences = $zones === [] ? [] : ["$done " . implode(', ', $zones) . '.'];

        return implode(' ', [...$sentences, ...array_unique($problems)]);
    }

    private function answer(string $message, bool $isDone = true): Response
    {
        return $this->asJson([
            'message' => $message,
            'isDone' => $isDone,
            'status' => $this->getView()->renderTemplate('abtestcraft/_cloudflare/status'),
        ]);
    }
}
