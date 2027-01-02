<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\web\Controller;
use DateTime;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\RateLimitRecord;
use livehand\abtestcraft\services\PageVisitService;
use livehand\abtestcraft\ABTestCraft;
use yii\web\Response;
use yii\db\IntegrityException;

/**
 * Track controller - handles conversion tracking from frontend
 */
class TrackController extends Controller
{
    /**
     * Page views a visitor's beacon may report per minute, roughly (see PAGE_VISITS_PER_COUNT). Every page view calls
     * in (not only conversions), so the conversion limit would stop page-visit goals, and goals on other pages, for
     * anyone viewing more than about ten pages a minute (skimming, or opening several links in tabs)
     */
    public const PAGE_VISIT_RATE_LIMIT = 240;

    /**
     * One page view in this many is written down, for that many. The limit only has to stop a script that calls in
     * without a pause, and writing was the slowest part of the answer to every page view of everyone in a test. By
     * chance, so someone may be stopped a little before the limit or after it, but not at half of it.
     */
    private const PAGE_VISITS_PER_COUNT = 10;

    /**
     * Allow anonymous access to tracking endpoints
     */
    protected array|int|bool $allowAnonymous = ['convert', 'page', 'script'];

    /**
     * For Snaptcha: it refuses everything visitors send without the field that it puts into the site's forms, and what
     * the page script reports comes from no form
     */
    public bool $enableSnaptchaValidation = false;

    /**
     * Skip CSRF validation for the anonymous conversion beacon.
     *
     * A CSRF token embedded in the page goes stale when the page is served
     * from any page cache (Blitz, CDN), silently dropping every conversion.
     * CSRF adds no protection here: a conversion is only recorded for the
     * visitor ID in the requester's own first-party cookie (SameSite=Lax, so
     * not sent on cross-site POSTs), and the endpoint is rate limited.
     */
    public function beforeAction($action): bool
    {
        if (in_array($action->id, ['convert', 'page'], true)) {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    /**
     * A tracking request the plugin can't record (its database work failed: a lock wait timeout or deadlock on its
     * tables, a table lost in a partial restore) answers with a small JSON failure, not the site's error page: the
     * browser sent it in the background, so rendering the site's error template would only add work. Bad requests
     * (wrong method, missing values) still answer as before.
     */
    public function runAction($id, $params = [])
    {
        try {
            // On Postgres a lock on the plugin's tables ends in an error, not an endless wait (R14-J4)
            return \livehand\abtestcraft\helpers\LockWait::bounded(fn() => parent::runAction($id, $params));
        } catch (\yii\base\UserException $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                Craft::error(sprintf(
                    'ABTestCraft could not record a tracking request: %s (%s:%d)',
                    $e->getMessage(),
                    basename($e->getFile()),
                    $e->getLine(),
                ), 'abtestcraft');
            } catch (\Throwable) {
            }
            $response = $this->asJson(['success' => false]);
            $response->setStatusCode(503);

            return $response;
        }
    }

    /**
     * Record a conversion
     */
    public function actionConvert(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $testHandle = $request->getBodyParam('testHandle');
        $conversionType = $request->getBodyParam('conversionType');
        $goalId = $request->getBodyParam('goalId');

        if (!$testHandle || !$conversionType) {
            return $this->asJson(['success' => false, 'error' => 'Missing parameters']);
        }

        // Validate testHandle format (same rule as test handles themselves)
        if (!is_string($testHandle) || !preg_match(Test::HANDLE_PATTERN, $testHandle)) {
            return $this->asJson(['success' => false, 'error' => 'Invalid test handle format']);
        }

        // Whitelist allowed conversion types
        $allowedTypes = ['form', 'phone', 'email', 'download', 'page', 'custom'];
        if (!is_string($conversionType) || !in_array($conversionType, $allowedTypes, true)) {
            return $this->asJson(['success' => false, 'error' => 'Invalid conversion type']);
        }

        // Validate goalId is a positive integer if provided
        if ($goalId !== null && $goalId !== '' && (!is_numeric($goalId) || (int)$goalId < 1)) {
            return $this->asJson(['success' => false, 'error' => 'Invalid goal ID']);
        }

        Craft::debug("Conversion request: test={$testHandle}, type={$conversionType}", 'abtestcraft');

        // Bots, control panel users and visitors without consent aren't counted
        if (ABTestCraft::getInstance()->visitorFilter->shouldExcludeRequest()) {
            ABTestCraft::getInstance()->consent->removeCookiesWithoutConsent();
            return $this->asJson(['success' => false]);
        }

        // Only assigned visitors can convert. Reading the ID without creating
        // one means a request from anyone else doesn't hand them a cookie.
        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        if ($visitorId === null) {
            return $this->asJson(['success' => false]);
        }

        // Rate limiting, per visitor and test, in the database (works across servers). Not by IP: Craft
        // trusts proxy headers from any host unless trustedHosts is set, so a visitor could send a new
        // X-Forwarded-For with each request.
        if (!$this->checkRateLimit($visitorId, $testHandle)) {
            // Info, not a warning: anyone can cause it, and warnings go into the plugin's recent
            // problems (Diagnostics), where they'd push out real ones. No IP: it's personal data.
            Craft::info("Rate limit exceeded for test {$testHandle}", 'abtestcraft');
            return $this->asJson(['success' => false, 'error' => 'Rate limited']);
        }

        // Record the conversion
        $success = ABTestCraft::getInstance()->tracking->recordConversionByHandle(
            $testHandle,
            $conversionType,
            $goalId ? (int) $goalId : null
        );

        return $this->asJson(['success' => $success]);
    }

    /**
     * Record a page visit from the beacon on every front-end page (see
     * PageVisitService). Counts page-visit goals for the visitor's running
     * tests, and returns dataLayer events for them when the dataLayer is on.
     */
    public function actionPage(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $url = $request->getBodyParam('url');
        if (is_string($url) && strlen($url) > 2048) {
            // Only the path is compared: a long query string (an ad platform's or a mailing's tracking
            // parameters) mustn't lose the visit, or this page's goals for tests counted on any page
            $pathParam = (string) (Craft::$app->getConfig()->getGeneral()->pathParam ?: 'p');
            $url = PageVisitService::withoutQueryString($url, $pathParam);
        }
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            return $this->asJson(['success' => false]);
        }

        // What the page said about copies at Cloudflare, if anything (cloudflare\Mark)
        $mark = $request->getBodyParam('mark');
        $mark = is_string($mark) && strlen($mark) <= 4096 ? $mark : '';
        $copies = ABTestCraft::getInstance()->cloudflareCopies;

        // Never create a visitor ID here: only assigned visitors can convert
        $visitorId = ABTestCraft::getInstance()->assignment->getVisitorId();
        if ($visitorId === null || ABTestCraft::getInstance()->visitorFilter->shouldExcludeRequest()) {
            // A visitor who withdrew consent loses their cookies here: the
            // page script still calls in while the marker cookie exists
            ABTestCraft::getInstance()->consent->removeCookiesWithoutConsent();
            if ($mark !== '') {
                $copies->reportedByOther($mark);
            }
            return $this->asJson(['success' => false]);
        }

        $isAllowed = $this->checkRateLimit(
            $visitorId,
            '__page__',
            self::PAGE_VISIT_RATE_LIMIT,
            self::PAGE_VISITS_PER_COUNT
        );
        if (!$isAllowed) {
            return $this->asJson(['success' => false, 'error' => 'Rate limited']);
        }

        if ($mark !== '') {
            $isView = $request->getBodyParam('view') === '1';
            FailOpen::run('Recording a view of a page with a copy', fn() => $copies->reported($mark, $isView, $url));
        }
        $counted = ['page' => ABTestCraft::getInstance()->pageVisits->recordPageVisit($url)];
        // Forms sent on the previous page, counted if this is their thank-you page
        $remembered = $request->getBodyParam('formRedirect');
        if (is_string($remembered) && $remembered !== '' && strlen($remembered) <= 4096) {
            $counted['form'] = ABTestCraft::getInstance()->pageVisits->recordFormRedirects($url, $remembered);
        }

        $events = [];
        if (ABTestCraft::getInstance()->getSettings()->enableDataLayer) {
            foreach ($counted as $type => $conversions) {
                foreach ($conversions as $conversion) {
                    $test = ABTestCraft::getInstance()->tests->getTestByHandle((string) $conversion['testHandle']);
                    $events[] = array_filter([
                        'event' => 'abtestcraft_conversion',
                        'abtestcraft_name' => $conversion['testHandle'],
                        'abtestcraft_variant' => $conversion['variant'],
                        'abtestcraft_variant_label' => $test?->getVersionLabel((string) $conversion['variant']),
                        'abtestcraft_test_name' => $test?->name,
                        'conversion_type' => $type,
                    ], fn($value) => $value !== null);
                }
            }
        }

        // Tests whose goals count on any page: their tracking, for this page
        $tests = ABTestCraft::getInstance()->pageVisits->getAnyPageTrackingConfigs($url);

        $response = ['success' => true, 'events' => $events];
        if ($tests) {
            $response['tests'] = $tests;
            $response['script'] = ABTestCraft::getInstance()->pageVisits->getTrackingScriptUrl();
        }

        return $this->asJson($response);
    }

    /**
     * The tracking script, for pages other than a tested page (see
     * PageVisitService::getBeaconScript()). The URL carries a version, so it
     * can be cached for a long time by browsers and CDNs.
     */
    public function actionScript(): Response
    {
        $js = ABTestCraft::getInstance()->getTrackingJs();
        if ($js === null) {
            throw new \yii\web\NotFoundHttpException();
        }

        // Asked for another version: while an update reaches one server after another, one that hasn't got it yet gave
        // its old script to be kept for a year under the new one's address (R20-JK-2)
        $version = Craft::$app->getRequest()->getQueryParam('v');
        $isThisVersion = $version === null || $version === PageVisitService::scriptVersion();

        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()
            ->set('Content-Type', 'application/javascript; charset=utf-8')
            ->set('Cache-Control', $isThisVersion ? 'public, max-age=31536000, immutable' : 'no-store');
        $response->data = $js;

        return $response;
    }

    /**
     * Check and increment rate limit using database
     *
     * Uses database for multi-server compatibility. Falls back gracefully
     * if database is unavailable (allows request through).
     *
     * @param string $visitorId Visitor ID from cookie
     * @param string $testHandle Test handle
     * @param int|null $limit Requests per minute (default: the Conversion Rate Limit setting)
     * @param int $each Only one request in this many is written down, for that many (1: every request)
     * @return bool True if request is allowed, false if rate limited
     */
    private function checkRateLimit(
        string $visitorId,
        string $testHandle,
        ?int $limit = null,
        int $each = 1,
    ): bool {
        $settings = ABTestCraft::getInstance()->getSettings();
        $rateLimit = $limit ?? $settings->conversionRateLimit ?? 10;

        // Hashed, so it always fits the column (a long test handle made the key too long to save, and
        // every conversion then got through)
        $cacheKey = 'abtestcraft_rate_' . hash('sha256', "{$visitorId}|{$testHandle}");

        // Use 60 second sliding window
        $windowDuration = 60;
        $now = new DateTime();
        $windowStart = (new DateTime())->modify("-{$windowDuration} seconds");

        try {
            // First, clean up old records (older than 5 minutes) - do this occasionally
            if (random_int(1, 100) === 1) {
                $this->cleanupOldRateLimits();
            }

            // Check existing record
            $record = RateLimitRecord::find()
                ->where(['cacheKey' => $cacheKey])
                ->one();
            $isExpired = $record && new DateTime($record->windowStart) < $windowStart;

            // Check if over limit
            if ($record && !$isExpired && $record->requestCount >= $rateLimit) {
                return false;
            }
            if ($each > 1 && random_int(1, $each) !== 1) {
                return true;
            }

            // Increment counter (in the database, so requests at the same moment each count)
            if ($record && !$isExpired) {
                RateLimitRecord::updateAllCounters(['requestCount' => $each], ['id' => $record->id]);
                return true;
            }

            // If window has expired, reset the counter
            if ($record) {
                $record->requestCount = $each;
                $record->windowStart = $now->format('Y-m-d H:i:s');
                $record->save();
                return true;
            }

            // No existing record - create new one
            $record = new RateLimitRecord();
            $record->cacheKey = $cacheKey;
            $record->requestCount = $each;
            $record->windowStart = $now->format('Y-m-d H:i:s');
            try {
                $record->save();
            } catch (IntegrityException) {
                // Another request from this visitor created it at the same moment: count this one there
                RateLimitRecord::updateAllCounters(['requestCount' => $each], ['cacheKey' => $cacheKey]);
            }

            return true;
        } catch (\Throwable $e) {
            // If database fails, log and allow request (fail open)
            Craft::error("Rate limit check failed: " . $e->getMessage(), 'abtestcraft');
            return true;
        }
    }

    /**
     * Clean up old rate limit records
     *
     * Removes records with window_start older than 5 minutes
     */
    private function cleanupOldRateLimits(): void
    {
        try {
            $cutoff = (new DateTime())->modify('-5 minutes')->format('Y-m-d H:i:s');

            Craft::$app->getDb()->createCommand()
                ->delete('{{%abtestcraft_rate_limits}}', ['<', 'windowStart', $cutoff])
                ->execute();
        } catch (\Throwable $e) {
            Craft::error("Rate limit cleanup failed: " . $e->getMessage(), 'abtestcraft');
        }
    }
}
