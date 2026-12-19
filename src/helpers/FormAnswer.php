<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\db\Query;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use yii\base\Event;
use yii\web\Response;

/**
 * The page that answers a form with a redirect: its next step, its thank-you message or page, the product page after
 * "Add to cart".
 *
 * Nobody joins a test on the answer to a form they sent from one of its pages (R24-JZ-1). For a page rendered in answer
 * to the POST itself the request says so. After a redirect it's a page view like any other: someone who had just
 * accepted cookies there joined on it, saw the page change in the middle of their form, or was counted as converted on
 * a thank-you page for a version they never saw (R25-LB-1, LB-2). So the POST leaves a cookie that lasts a minute, with
 * the tests that page is in and they aren't. Only with their consent: without it, they don't join anyway.
 */
final class FormAnswer
{
    public const COOKIE = '_abtestcraft_form';
    private const SECONDS = 60;

    /** A form plugin accepted a submission in this request (a form sent by script redirects in the browser) */
    private static bool $isFormSent = false;

    public static function registerEvents(): void
    {
        Event::on(Response::class, Response::EVENT_BEFORE_SEND, static function (Event $event) {
            $request = Craft::$app->getRequest();
            /** @var Response $response */
            $response = $event->sender;
            $isRedirect = $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
            // (Craft sends its redirects for script requests as a 200 with a header)
            $isRedirect = $isRedirect || $response->getHeaders()->has('X-Redirect');
            if ($request instanceof Request && $request->getIsPost() && ($isRedirect || self::$isFormSent)) {
                FailOpen::run('Remembering the page a form was sent from', static fn() => self::remember($request));
            }
        });
    }

    public static function formSent(): void
    {
        self::$isFormSent = true;
    }

    /**
     * Whether this page answers a form the visitor sent from one of the test's pages. Asked once: their next view of
     * them is an ordinary one.
     */
    public static function isFor(Test $test): bool
    {
        if (!self::has($test)) {
            return false;
        }
        self::setCookie('', time() - 3600);

        return true;
    }

    /**
     * The same as isFor(), without using the answer up (VersionDecider decides with it, then has isFor() use it up)
     */
    public static function has(Test $test): bool
    {
        $testIds = explode('.', is_string($_COOKIE[self::COOKIE] ?? null) ? $_COOKIE[self::COOKIE] : '');

        return in_array((string) $test->id, $testIds, true);
    }

    private static function remember(Request $request): void
    {
        $formPage = (string) $request->getReferrer();
        $plugin = ABTestCraft::getInstance();
        if (headers_sent() || !VisitorRequest::isOwn()) {
            return;
        }
        $running = (new Query())
            ->select(['id'])
            ->from('{{%abtestcraft_tests}}')
            ->where(['status' => Test::STATUS_RUNNING, 'dateDeleted' => null])
            ->column();
        if ($running === [] || $plugin->visitorFilter->shouldExcludeRequest()) {
            return;
        }
        // With no referrer path, a form posted to its own page still tells us where it was.
        // Keep checking the referrer too, as the home page can itself be in a test.
        $postedTo = trim((string) parse_url($formPage, PHP_URL_PATH), '/') === '' ? $request->getAbsoluteUrl() : null;
        $testIds = array_filter($running, static function (int|string $id) use ($plugin, $formPage, $postedTo): bool {
            $test = $plugin->tests->getTestById((int) $id);

            return $test !== null
                && (($formPage !== '' && $plugin->formSubmissions->isTestedPageUrl($test, $formPage))
                    || ($postedTo !== null && $plugin->formSubmissions->isTestedPageUrl($test, $postedTo)))
                // A cookie for this handle can still belong to an earlier, deleted test.
                && $plugin->assignment->getVisitorRecord($test) === null;
        });
        if ($testIds !== []) {
            self::setCookie(implode('.', $testIds), time() + self::SECONDS);
        }
    }

    private static function setCookie(string $value, int $expires): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE, $value, [
                'expires' => $expires,
                'path' => '/',
                'secure' => Craft::$app->getRequest()->getIsSecureConnection(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        if ($value === '') {
            unset($_COOKIE[self::COOKIE]);
        }
    }
}
