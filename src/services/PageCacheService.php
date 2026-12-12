<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\Entry;
use craft\events\CancelableEvent;
use craft\events\InvalidateElementCachesEvent;
use craft\services\Elements;
use craft\web\Request as WebRequest;
use craft\web\Response;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;
use yii\caching\TagDependency;

/**
 * Page cache service - keeps full-page caches from breaking split tests
 *
 * Variant assignment happens server-side during render, so a page served from
 * a full-page cache would show every visitor whichever variant was cached
 * first and would never record assignments or impressions. This service:
 *
 * - Marks responses for pages with a running test as private, so CDNs and
 *   reverse proxies don't share one visitor's variant with everyone.
 * - When a test starts or its pages change, invalidates Craft's caches for the
 *   entries it shows, as saving them would. That clears `{% cache %}` blocks
 *   and any host page cache that listens to Craft's cache invalidation, such
 *   as Craft Cloud's static cache, which would otherwise keep serving a copy
 *   cached before the test started, without the test running.
 * - When Blitz is installed, tells Blitz not to cache those pages and clears
 *   any existing Blitz cache for them when a test is saved while running.
 *
 * Blitz is an optional dependency, so all Blitz access is guarded and
 * referenced by class-string to avoid a hard requirement.
 */
class PageCacheService extends Component
{
    private const BLITZ_CLASS = 'putyourlightson\\blitz\\Blitz';
    private const BLITZ_SITE_URI_CLASS = 'putyourlightson\\blitz\\models\\SiteUriModel';
    private const BLITZ_CACHES_TABLE = '{{%blitz_caches}}';
    private const BLITZ_CACHE_REQUEST_CLASS = 'putyourlightson\\blitz\\services\\CacheRequestService';

    /**
     * Stop Blitz serving a cached page to a preview link, whatever its query
     * string setting (with "cache URLs with query strings as the same page" it
     * would ignore the link's token). Blitz decides as the app starts, so this
     * is registered from the plugin's init(). Does nothing without Blitz.
     */
    public static function registerBlitzRequestHandler(): void
    {
        Event::on(self::BLITZ_CACHE_REQUEST_CLASS, 'isCacheableRequest', function (CancelableEvent $event) {
            // Also an editor's ?abtestcraft=control|variant: with Blitz it got the cached winner (R13-B5)
            $request = Craft::$app->getRequest();
            $editorPreview = $request instanceof WebRequest
                && $request->getQueryParam(VisitorFilterService::PREVIEW_PARAM) !== null;
            if (self::isPreviewLinkRequest() || $editorPreview) {
                $event->isValid = false;
            }
        });
    }

    /**
     * Whether the current request was made with a preview link
     */
    public static function isPreviewLinkRequest(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof WebRequest && $request->getQueryParam(ShareLinksService::PREVIEW_PARAM) !== null;
    }

    private bool $enforcingPrivateResponse = false;

    /** This request is a tested page: Blitz mustn't save it, whatever a template sets later (R14-P1) */
    private bool $keptOutOfBlitz = false;

    private bool $vetoingBlitzSaves = false;

    private bool $varyingByDevice = false;

    /**
     * Say the response depends on the visitor's device (a winner shown only to phones or only to computers), so
     * caches and search engines know phones and computers can get different pages at this address
     */
    public function varyByDevice(): void
    {
        if ($this->varyingByDevice) {
            return;
        }
        $this->varyingByDevice = true;
        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, function (Event $event) {
            if ($event->sender instanceof Response) {
                self::addVary($event->sender, ['User-Agent', 'Sec-CH-UA-Mobile']);
            }
        });
    }

    /**
     * Add request headers to the response's Vary header, keeping the ones it already has
     *
     * @param string[] $names
     */
    public static function addVary(Response $response, array $names): void
    {
        $headers = $response->getHeaders();
        $current = array_values(array_filter(array_map(
            'trim',
            explode(',', implode(',', (array) $headers->get('Vary', [], false)))
        )));
        // Already varies on everything
        if (in_array('*', $current, true)) {
            return;
        }
        $lower = array_map('strtolower', $current);
        foreach ($names as $name) {
            if (!in_array(strtolower($name), $lower, true)) {
                $current[] = $name;
            }
        }
        $headers->set('Vary', implode(', ', $current));
    }

    /**
     * Prevent the current response from being stored by any shared cache.
     * Called during render when the requested page has a running test.
     */
    public function excludeCurrentRequest(): void
    {
        // `private` stops CDNs/proxies from storing the response; `no-cache`
        // makes the browser revalidate so a stopped test takes effect promptly
        Craft::$app->getResponse()->getHeaders()->set('Cache-Control', 'private, no-cache');

        // Craft's `{% cache %}` blocks are stored by URL, and every version of
        // a tested page has the same URL: one visitor's version would be
        // shown to everyone. Render them fresh on this page.
        Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = false;

        // Templates (`{% header %}`) or other plugins can still replace that
        // header later in the request, e.g. with `public, max-age=3600`, which
        // would let a CDN serve one visitor's variant to everyone. So enforce
        // it again once the response is final.
        if (!$this->enforcingPrivateResponse) {
            $this->enforcingPrivateResponse = true;
            Event::on(Response::class, Response::EVENT_AFTER_PREPARE, function (Event $event) {
                if ($event->sender instanceof Response) {
                    self::makeResponsePrivate($event->sender);
                }
            });
        }

        $blitz = $this->getBlitz();
        if ($blitz === null) {
            return;
        }

        // Blitz saves the page after render only if this is still true
        // (CacheOptionsModel, available on generateCache since Blitz 3)
        $blitz->generateCache->options->cachingEnabled = false;

        // A template can set it back (`craft.blitz.options({cachingEnabled: true})`, often worked out per page), and
        // Blitz would then save one visitor's version for everyone (R14-P1). Blitz asks before saving, so say no.
        $this->keptOutOfBlitz = true;
        if (!$this->vetoingBlitzSaves) {
            $this->vetoingBlitzSaves = true;
            $veto = function (Event $event) {
                if ($this->keptOutOfBlitz && property_exists($event, 'isValid')) {
                    $event->isValid = false;
                }
            };
            Event::on('putyourlightson\blitz\services\CacheRequestService', 'beforeSaveAndPrepareResponse', $veto);
            Event::on('putyourlightson\blitz\services\GenerateCacheService', 'beforeSaveCache', $veto);
        }
    }

    /**
     * Ensure a response can't be stored by shared caches. Keeps an already
     * unshareable Cache-Control (`no-store` or `private`, e.g. Craft's own
     * no-cache headers); replaces anything else with `private, no-cache`.
     */
    public static function makeResponsePrivate(Response $response): void
    {
        $headers = $response->getHeaders();
        $current = strtolower((string) $headers->get('Cache-Control', ''));

        if (str_contains($current, 'no-store') || str_contains($current, 'private')) {
            return;
        }

        $headers->set('Cache-Control', 'private, no-cache');
    }

    /**
     * Whether the current request is Blitz's own cache generator crawling the
     * site. These requests must not be assigned a variant or counted as an
     * impression, since they aren't real visitors.
     */
    public function isCacheGeneratorRequest(): bool
    {
        $blitz = $this->getBlitz();
        if ($blitz === null) {
            return false;
        }

        try {
            return $blitz->cacheRequest->getIsGeneratorRequest();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Clear cached copies of a test's pages (the control page, its descendants,
     * which are cascaded pages, and the variant entry), so visitors stop getting
     * a stale copy and the test can assign variants. Called when a test starts
     * or resumes, when its pages change while it runs, when showing its winner
     * to everyone starts or stops, and when it's deleted. (While a test runs its pages are sent
     * as private, so there's nothing stale to clear when it ends or pauses.)
     */
    public function clearTestPages(Test $test): void
    {
        if (!$test->controlEntryId) {
            return;
        }

        $this->invalidateTestPageCaches($test);

        $blitz = $this->getBlitz();
        if ($blitz === null) {
            return;
        }

        try {
            $siteUris = $this->getTestSiteUris($test);
            if (empty($siteUris)) {
                return;
            }

            // Remove cached files/records, then purge any reverse proxy (e.g. Cloudflare)
            $blitz->clearCache->clearUris($siteUris);
            $blitz->cachePurger->purgeUris($siteUris);

            Craft::info(
                "ABTestCraft: Cleared Blitz cache for " . count($siteUris) . " URI(s) of test '{$test->handle}'",
                __METHOD__
            );
        } catch (\Throwable $e) {
            Craft::warning(
                "ABTestCraft: Could not clear Blitz cache for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * Clear the cached copies of every running test's pages and every winner shown to everyone. Run when
     * ABTestCraft is switched on, and just before it's switched off: while it's off, its pages are cached as
     * the original (and a cached winner would keep showing), and a cached copy is served without running
     * Craft, so a test would assign and count nobody on that page until the cache was cleared.
     */
    public function clearLiveTestPages(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        foreach ([...$tests->getActiveTests(), ...$tests->getServingTests()] as $test) {
            $this->clearTestPages($test);
        }
    }

    /**
     * State key: set while the plugin is switched off, so the first check
     * after it's back clears the pages cached meanwhile (R13-B3)
     */
    public const SWITCHED_OFF_KEY = 'switchedOff';

    /**
     * The plugin is being switched off (in the control panel, or by a
     * project config deploy): clear now, and again once it's back
     */
    public function markSwitchedOff(): void
    {
        ABTestCraft::getInstance()->state->set(self::SWITCHED_OFF_KEY, '1');
        $this->clearLiveTestPages();
    }

    /** At most this many cached pages are read in each once-a-minute check */
    private const SWITCHED_OFF_CHECKS = 100;

    /** In every page ABTestCraft renders (PageVisitService::getQueueScript()) */
    private const PAGE_SCRIPT_MARKER = 'window.ABTestCraft=window.ABTestCraft';

    /**
     * Pages cached while ABTestCraft wasn't running, switched off by something that fires no event, such as Craft's
     * `disabledPlugins` or a deploy with the package missing for a while (R16-D1): recorded as switched off, so the
     * switched-back-on clear follows.
     *
     * - A running test's pages (the tested page, its variants' pages, and for **Use a different entry** the pages
     *   below it) are never kept in Blitz (they're sent private), so any copy there was cached while it was off.
     * - A winner shown to everyone is kept in Blitz, so its pages count only when the copy lacks the page script.
     *
     * Only the tested page was checked, so pages showing a winner, pages below a tested page and variants' pages
     * cached while it was off were served as they were, and once the tested page was visited again the check never
     * found anything (R17-S1).
     *
     * @return bool Whether it found one
     */
    public function markSwitchedOffIfTestPagesCached(): bool
    {
        $blitz = $this->getBlitz();
        $storage = $blitz->cacheStorage ?? null;
        if ($storage === null || !class_exists(self::BLITZ_SITE_URI_CLASS)) {
            return false;
        }
        $plugin = ABTestCraft::getInstance();
        if ($plugin->state->get(self::SWITCHED_OFF_KEY) === '1') {
            return false;
        }
        $siteUriClass = self::BLITZ_SITE_URI_CLASS;
        $checks = self::SWITCHED_OFF_CHECKS;
        $tests = [];
        foreach ($plugin->tests->getActiveTests() as $test) {
            $tests[] = [$test, true];
        }
        foreach ($plugin->tests->getServingTests() as $test) {
            $tests[] = [$test, false];
        }
        // The tested pages and their variants first, then the pages below them
        foreach ([false, true] as $below) {
            foreach ($tests as [$test, $running]) {
                foreach ($this->switchedOffUris($test, $below, $checks) as $uri) {
                    if ($checks-- <= 0) {
                        return false;
                    }
                    try {
                        $cached = $storage->get(new $siteUriClass(['siteId' => (int) $test->siteId, 'uri' => $uri]));
                    } catch (\Throwable) {
                        continue;
                    }
                    if (!is_string($cached) || $cached === '') {
                        continue;
                    }
                    $private = $running || $test->isServingWinnerToGroup();
                    if ($private || !str_contains($cached, self::PAGE_SCRIPT_MARKER)) {
                        Craft::info('ABTestCraft: a test page in Blitz was cached while it was off', __METHOD__);
                        $plugin->state->set(self::SWITCHED_OFF_KEY, '1');

                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * A test's pages (as Blitz stores them) for the switched-off check: the tested page and its variants' pages, or
     * ($below) the pages below the tested page, which follow a **Use a different entry** test
     *
     * @return string[]
     */
    private function switchedOffUris(Test $test, bool $below, int $limit): array
    {
        if (!$test->controlEntryId || $limit <= 0) {
            return [];
        }
        $siteId = (int) $test->siteId;
        $uris = [];
        if ($below) {
            if ($test->isDraftVariant()) {
                return [];
            }
            $control = Entry::find()->id($test->controlEntryId)->siteId($siteId)->status(null)->one();
            if ($control === null) {
                return [];
            }
            $uris = Entry::find()->descendantOf($control)->siteId($siteId)->status('live')
                ->select(['elements_sites.uri'])->limit($limit)->column();
        } else {
            $ids = [$test->controlEntryId];
            foreach ($test->getVariants() as $variant) {
                if ($variant->entryId) {
                    $ids[] = $variant->entryId;
                }
            }
            $uris = Entry::find()->id($ids)->siteId($siteId)->status(null)->select(['elements_sites.uri'])->column();
        }

        return array_values(array_map(
            fn($uri) => $uri === Entry::HOMEPAGE_URI ? '' : (string) $uri,
            array_filter($uris, fn($uri) => $uri !== null)
        ));
    }

    /**
     * Everything Blitz and Craft's caches hold: on install and uninstall, pages cached without ABTestCraft, or with
     * it, are out of date (R16-D2)
     */
    public function clearEverything(): void
    {
        try {
            $blitz = $this->getBlitz();
            if ($blitz !== null) {
                $blitz->clearCache->clearAll();
                $blitz->cachePurger->purgeAll();
            }
            Craft::$app->getElements()->invalidateAllCaches();
        } catch (\Throwable $e) {
            Craft::warning('ABTestCraft: Could not clear the page caches: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Switched back on since it was switched off: pages cached while it was
     * off were cached without the test, and are served without Craft running
     *
     * @return bool Whether it cleared them
     */
    public function clearIfSwitchedBackOn(): bool
    {
        $state = ABTestCraft::getInstance()->state;
        if ($state->get(self::SWITCHED_OFF_KEY) !== '1') {
            return false;
        }
        $state->set(self::SWITCHED_OFF_KEY, '');
        $this->clearLiveTestPages();
        // Every page cached while it was off was cached without the page script, so goals counted on any page (a
        // thank-you page) and the first-visit cookie went missing there for good (R14-P3): all of them, as when
        // the script changes, and Craft's own caches (Craft Cloud's static cache listens)
        $this->clearAllIfPageScriptChanged(true);
        try {
            Craft::$app->getElements()->invalidateAllCaches();
        } catch (\Throwable $e) {
            Craft::warning('ABTestCraft: Could not invalidate Craft\'s caches: ' . $e->getMessage(), __METHOD__);
        }
        // Pages moved under or out from under a tested page while it was off (R14-P6)
        ABTestCraft::getInstance()->cascade->rebuildAllLive();

        return true;
    }

    /**
     * Invalidate Craft's caches for the entries a test shows, the same way
     * saving them would: the control page and the variant entry in full, and,
     * for a variant entry (whose child pages follow it), the control's
     * descendants by their own tags. Craft Cloud's static cache
     * (and any other page cache that listens to Elements::EVENT_INVALIDATE_CACHES)
     * then drops its copies, which it otherwise keeps serving without
     * ABTestCraft ever running. A draft variant is skipped by Craft and Cloud
     * as drafts aren't cached; the control page covers it.
     *
     * Protected so unit tests can check it's called without touching Craft.
     */
    protected function invalidateTestPageCaches(Test $test): void
    {
        try {
            $siteId = (int) $test->siteId;
            $elements = Craft::$app->getElements();

            $control = Entry::find()->id($test->controlEntryId)->siteId($siteId)->status(null)->one();
            if (!$control) {
                return;
            }

            $elements->invalidateCachesForElement($control);

            foreach ($test->getVariants() as $variant) {
                $variantEntry = $variant->entryId
                    ? Entry::find()->id($variant->entryId)->siteId($siteId)->status(null)->one()
                    : null;
                if ($variantEntry) {
                    $elements->invalidateCachesForElement($variantEntry);
                }
            }

            // Child pages aren't part of a "Change this page" test
            if ($test->isDraftVariant()) {
                return;
            }

            // One invalidation for the whole tree rather than one per entry
            $descendantIds = Entry::find()->descendantOf($control)->siteId($siteId)->status(null)->ids();
            if ($descendantIds) {
                $tags = array_map(fn($id) => "element::{$id}", $descendantIds);
                TagDependency::invalidate(Craft::$app->getCache(), $tags);
                if ($elements->hasEventHandlers(Elements::EVENT_INVALIDATE_CACHES)) {
                    $elements->trigger(
                        Elements::EVENT_INVALIDATE_CACHES,
                        new InvalidateElementCachesEvent(['tags' => $tags])
                    );
                }
            }
        } catch (\Throwable $e) {
            Craft::warning(
                "ABTestCraft: Could not invalidate cached pages for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * Clear and purge Blitz's whole cache when the script ABTestCraft adds to
     * every page has changed since the last check (consent mode switched on
     * or off, or its signal changed), so cached pages get the new script.
     *
     * $force: clear it anyway (an update that changed the script itself, whose
     * old version can't be fingerprinted any more)
     *
     * Also run by the once-a-minute check during traffic, so a change made in
     * config/abtestcraft.php (which never saves the settings) is picked up.
     *
     * @return bool Whether Blitz's cache was cleared
     */
    public function clearAllIfPageScriptChanged(bool $force = false): bool
    {
        $plugin = ABTestCraft::getInstance();
        // With a fixed endpoint: the real one depends on the request (Craft
        // adds the CP trigger to action URLs in control panel requests, and a
        // preview token in previews), and the check runs in all of them
        // (with the action trigger, which changes the URL the cached script posts to: R13-B6)
        $trigger = trim((string) Craft::$app->getConfig()->getGeneral()->actionTrigger, '/');
        $beacon = $plugin->pageVisits->getBeaconScript('/' . $trigger . '/abtestcraft/track/page');
        $fingerprint = md5($plugin->consent->getConsentScript() . $beacon);
        // Not recorded yet: before 1.3.0 pages had no consent script
        $recorded = $plugin->state->get('pageScriptFingerprint');
        $previous = $recorded ?? md5($beacon);
        if ($previous === $fingerprint && !$force) {
            // Recorded now, so a later change is compared with this script,
            // not with the changed one (R13-B6)
            if ($recorded === null) {
                $plugin->state->set('pageScriptFingerprint', $fingerprint);
            }
            return false;
        }

        $blitz = $this->getBlitz();
        if ($blitz === null) {
            $plugin->state->set('pageScriptFingerprint', $fingerprint);
            return false;
        }

        try {
            $blitz->clearCache->clearAll();
            $blitz->cachePurger->purgeAll();
            Craft::info('ABTestCraft: page script changed, so the Blitz cache was cleared', __METHOD__);
        } catch (\Throwable $e) {
            // Recorded only once cleared, so the next check tries again (R13-B6)
            Craft::warning('ABTestCraft: Could not clear the Blitz cache: ' . $e->getMessage(), __METHOD__);
            return false;
        }
        $plugin->state->set('pageScriptFingerprint', $fingerprint);

        return true;
    }

    /**
     * Build Blitz SiteUriModels for every URL a test affects (control, its
     * descendants and the variant), plus the versions of them Blitz caches
     * separately: query strings and path-based pagination.
     *
     * @return object[] SiteUriModel instances
     */
    private function getTestSiteUris(Test $test): array
    {
        $siteId = (int) $test->siteId;

        $controlEntry = Entry::find()
            ->id($test->controlEntryId)
            ->siteId($siteId)
            ->status(null)
            ->one();

        if (!$controlEntry) {
            return [];
        }

        // Query descendants directly rather than the cascade table, which may
        // still be rebuilding in a queue job when this runs. Only the URI is
        // needed, so skip hydrating entries (trees can be large).
        // A "Change this page" test's child pages aren't in it: nothing to clear there (R14-P8)
        $descendantUris = $test->isDraftVariant() ? [] : Entry::find()
            ->descendantOf($controlEntry)
            ->siteId($siteId)
            ->status(null)
            ->select(['elements_sites.uri'])
            ->column();

        // The variant's own URL too: while the test runs it carries noindex
        // and a canonical to the control, so any copy cached before the test
        // started is wrong (see SeoService::injectSeoProtection)
        $variantUris = [];
        foreach ($test->getVariants() as $variant) {
            $variantUris[] = $variant->entryId
                ? Entry::find()->id($variant->entryId)->siteId($siteId)->status(null)->one()?->uri
                : null;
        }

        $uris = [];
        foreach (array_merge([$controlEntry->uri], $variantUris, $descendantUris) as $uri) {
            if ($uri !== null) {
                // Blitz stores the homepage as an empty URI
                $uri = $uri === Entry::HOMEPAGE_URI ? '' : (string) $uri;
                $uris[$uri] = true;
            }
        }

        $siteUriClass = self::BLITZ_SITE_URI_CLASS;

        return array_map(
            fn(string $uri) => new $siteUriClass(['siteId' => $siteId, 'uri' => $uri]),
            $this->withCachedVariants($siteId, array_keys($uris))
        );
    }

    /**
     * Return the given URIs plus every cached version of them Blitz stores as
     * a separate entry, looked up in batches rather than one query per URI.
     *
     * @param string[] $uris
     * @return string[]
     */
    private function withCachedVariants(int $siteId, array $uris): array
    {
        $uriSet = array_fill_keys($uris, true);
        $result = $uriSet;

        // Query-string pagination (pageTrigger like "?page=") is already
        // covered by the query-string match
        $pageTrigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();
        if (str_starts_with($pageTrigger, '?')) {
            $pageTrigger = null;
        }

        try {
            foreach (array_chunk($uris, 100) as $chunk) {
                $condition = ['or'];
                foreach ($chunk as $uri) {
                    $condition[] = ['like', 'uri', $this->escapeLike($uri) . '?%', false];
                    if ($pageTrigger !== null) {
                        $pagePrefix = ($uri === '' ? '' : $uri . '/') . $pageTrigger;
                        $condition[] = ['like', 'uri', $this->escapeLike($pagePrefix) . '%', false];
                    }
                }

                $cached = (new Query())
                    ->select(['uri'])
                    ->from(self::BLITZ_CACHES_TABLE)
                    ->where(['siteId' => $siteId])
                    ->andWhere($condition)
                    ->column();

                // The pagination LIKE is a prefix match that can also catch
                // unrelated pages (e.g. "news/press" for trigger "p"), so keep
                // only exact query-string and page-number forms of our URIs
                foreach ($cached as $cachedUri) {
                    foreach (self::cachedUriBases((string) $cachedUri, $pageTrigger) as $base) {
                        if (isset($uriSet[$base])) {
                            $result[(string) $cachedUri] = true;
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Table missing or schema changed; the base URIs are still cleared
        }

        return array_map('strval', array_keys($result));
    }

    /**
     * The URIs a cached Blitz URI could be a variant of:
     * `news?x` -> news; `news/p2` -> news; `news/p2?x` -> news/p2 and news;
     * `p3` (homepage page 3) -> ''. Returns [] for anything else.
     *
     * @param string|null $pageTrigger Path-based page trigger (e.g. "p"), or null
     * @return string[]
     */
    public static function cachedUriBases(string $cachedUri, ?string $pageTrigger): array
    {
        $bases = [];
        $queryPos = strpos($cachedUri, '?');
        $path = $queryPos === false ? $cachedUri : substr($cachedUri, 0, $queryPos);

        if ($queryPos !== false) {
            $bases[] = $path;
        }

        $pagePattern = '/^(?:(.*)\/)?' . preg_quote((string) $pageTrigger, '/') . '\d+$/s';
        if ($pageTrigger !== null && $pageTrigger !== '' && preg_match($pagePattern, $path, $m)) {
            $bases[] = $m[1] ?? '';
        }

        return $bases;
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /**
     * Get the Blitz plugin instance if it's installed and enabled.
     * Protected so tests can supply a fake or simulate Blitz being absent.
     *
     * @return object|null \putyourlightson\blitz\Blitz
     */
    protected function getBlitz(): ?object
    {
        $blitzClass = self::BLITZ_CLASS;

        if (!class_exists($blitzClass) || !Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            return null;
        }

        return $blitzClass::$plugin ?? null;
    }
}
