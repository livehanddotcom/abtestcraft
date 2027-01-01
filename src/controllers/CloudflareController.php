<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\CloudflareException;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Login;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\cloudflare\Status;
use yii\log\Target;
use yii\web\Response;

/**
 * The settings page's Cloudflare part: connect the site, by signing in at Cloudflare or with a token, check it, and
 * disconnect it. What's done is shown once the page has loaded again, and what went wrong at once.
 *
 * For administrators, also where admin changes aren't allowed: the rules are in Cloudflare, not in the project config.
 */
final class CloudflareController extends Controller
{
    private const BY_HAND = 'You can delete ABTestCraft’s rules at Cloudflare, unless another site needs them.';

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
        try {
            $passed = Setup::check(isAnew: true);
        } catch (CloudflareException $e) {
            return $this->answer($e->getMessage(), false);
        }
        $isWorking = $passed !== [] && !in_array(false, $passed, true);
        if (in_array(true, $passed, true)) {
            Setup::keepPagesReady();
        }

        return $this->answer(
            $isWorking ? 'Checked: Cloudflare works.' : 'Checked: something isn’t right yet. See “Cloudflare” below.',
            $isWorking,
        );
    }

    /** With a token: the one that was typed in, or the one in the site's environment */
    public function actionConnect(): Response
    {
        // (Craft keeps a parameter with this name out of its logs)
        $typed = trim((string) Craft::$app->getRequest()->getBodyParam('token'));
        if (($typed !== '' || Setup::token() === '') && preg_match('/^[\w.-]{20,}$/D', $typed) !== 1) {
            return $this->refuse('That isn’t a token. Copy it from the page Cloudflare shows once it’s made.');
        }
        [$message, $isWorking, $isDone] = $this->connect($typed === '' ? Setup::token() : $typed);

        return $isDone ? $this->answer($message, $isWorking) : $this->refuse($message);
    }

    public function actionDisconnect(): Response
    {
        if (Setup::token() !== '' && Craft::$app->getRequest()->getBodyParam('remove')) {
            return $this->answer(...$this->remove(Setup::token()));
        }
        $this->disconnect();

        return $this->answer(Status::DISCONNECTED . ' ' . self::BY_HAND);
    }

    /** Where to sign in at Cloudflare and approve this. The administrator comes back to actionConnected(). */
    public function actionSignIn(): Response
    {
        try {
            $url = Login::start((bool) Craft::$app->getRequest()->getBodyParam('remove'));
        } catch (CloudflareException $e) {
            return $this->refuse($e->getMessage());
        }

        return $this->asJson(['url' => $url]);
    }

    /**
     * Back from Cloudflare, through the page on our own site. A GET that changes something: the state, which only the
     * administrator's session knows, takes the place of the CSRF token and works once.
     */
    public function actionConnected(string $code = '', string $state = ''): Response
    {
        $login = Craft::createObject(Login::class);
        try {
            [$token, $isRemoval] = $login->finish($code, $state);
            try {
                [$message, $isDone] = $isRemoval ? $this->remove($token) : $this->connect($token);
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

    /** @return array{0: string, 1: bool, 2: bool} What to say, whether all of it works, whether anything was done */
    private function connect(#[\SensitiveParameter] string $token): array
    {
        $marks = Connection::marks(array_keys(Setup::hosts()));
        [$zones, $problems] = Setup::inEachZone(
            $token,
            static fn(Setup $setup, string $host) => $setup->connect($host, $marks),
        );
        if ($zones === []) {
            $why = implode(' ', array_unique($problems));

            return [$why === '' ? 'None of the sites has an address of its own.' : $why, false, false];
        }
        try {
            $passed = Setup::check($token, changed: array_keys($zones), marks: $marks);
        } catch (CloudflareException $e) {
            return [$e->getMessage(), false, true];
        }
        $isWorking = !in_array(false, array_intersect_key($passed, $zones), true);
        $isKept = Setup::keepPagesReady();
        $sentences = [
            'Connected: ABTestCraft’s rules are in Cloudflare for ' . implode(', ', array_unique($zones)) . '.',
            $isWorking ? '' : 'But the check found something that isn’t right yet. See “Cloudflare” below.',
            $isKept ? '' : 'Now switch on “Keep tested pages ready” where settings can be changed, and deploy that.',
            ...array_unique($problems),
        ];

        return [implode(' ', array_filter($sentences)), $isWorking && $isKept && $problems === [], true];
    }

    /** @return array{0: string, 1: bool} What to say, and whether it worked for every host */
    private function remove(#[\SensitiveParameter] string $token): array
    {
        // (Whatever Cloudflare says)
        $this->disconnect();
        [$zones, $problems] = Setup::inEachZone(
            $token,
            static fn(Setup $setup, string $host) => $setup->removeRules($host),
        );
        if (in_array(Status::RECONNECTED, $problems, true)) {
            return [Status::RECONNECTED, false];
        }
        $sentences = [
            Status::DISCONNECTED,
            $zones === [] ? '' : 'ABTestCraft’s rules are gone from ' . implode(', ', array_unique($zones)) . '.',
            ...array_unique($problems),
            // (Here there's no button for it any more)
            $problems === [] ? '' : self::BY_HAND,
        ];

        return [implode(' ', array_filter($sentences)), $problems === []];
    }

    private function disconnect(): void
    {
        array_map(static fn(string $host) => Connection::end($host), array_keys(Setup::hosts()));
        ABTestCraft::getInstance()->cloudflareCheck->forget();
    }

    /** Something was done: the page loads again, and says so */
    private function answer(string $message, bool $isFine = true): Response
    {
        $isFine ? $this->setSuccessFlash($message) : $this->setFailFlash($message);

        return $this->asJson(['isDone' => true]);
    }

    /** Nothing was done: the page says why, with what was typed still there */
    private function refuse(string $message): Response
    {
        $this->response->setStatusCode(400);

        return $this->asJson(['message' => $message]);
    }
}
