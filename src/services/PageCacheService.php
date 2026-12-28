<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\CancelableEvent;
use craft\events\InvalidateElementCachesEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\Elements;
use craft\web\Request as WebRequest;
use craft\web\Response;
use DateTime;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;
use yii\caching\TagDependency;
use yii\db\Expression;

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
     * The addresses of the pages kept out of Blitz, per site (see testedPages()), and the value that says which
     * of them is current: a new one makes every site's map out of date
     */
    public const TESTED_PAGES_CACHE_KEY = 'abtestcraft.testedPageIds.';
    public const TESTED_PAGES_GENERATION_KEY = 'abtestcraft.testedPagesGeneration';

    /**
     * How long a site's map is used at most. Changes to tests and to the pages below them make a new one at once;
     * this is for what nothing reports: a tested page given a new address, or a map kept in another server's cache.
     * Either way, a page missing from the map behaves as before (kept out of Blitz while it renders), and a page
     * left in it only goes uncached that long.
     */
    private const TESTED_PAGES_DURATION = 300;

    /**
     * Most addresses in a site's map: it's read on every request Blitz could serve, so a test above 50,000 pages
     * (R10) mustn't make it megabytes. Tested pages and variants' pages come first, then the pages below tested
     * pages, nearest first; pages past this behave as before.
     */
    private static int $testedPagesLimit = 2000;

    /**
     * Stop Blitz serving a cached page to a preview link, whatever its query
     * string setting (with "cache URLs with query strings as the same page" it
     * would ignore the link's token). Blitz decides as the app starts, so this
     * is registered from the plugin's init(). Does nothing without Blitz.
     *
     * Tested pages are kept out of Blitz here too, before Blitz looks for a copy and records the elements the page
     * uses, all of which it threw away when the plugin said no during the render (about 18% of a tested page view).
     */
    public static function registerBlitzRequestHandler(): void
    {
        Event::on(self::BLITZ_CACHE_REQUEST_CLASS, 'isCacheableRequest', function (CancelableEvent $event) {
            // Also an editor's ?abtestcraft=control|variant: with Blitz it got the cached winner (R13-B5)
            $request = Craft::$app->getRequest();
            $editorPreview = $request instanceof WebRequest
                && $request->getQueryParam(VisitorFilterService::PREVIEW_PARAM) !== null;
            if (self::isPreviewLinkRequest() || $editorPreview || self::isTestedPageRequest()) {
                $event->isValid = false;
            }
        });
    }

    /**
     * Whether the current request is for a page the plugin keeps out of Blitz, worked out before routing from the
     * request's path the way Craft's router matches it. Only a speed-up: a page this misses is still kept out during
     * its render, as before. Any failure answers no.
     */
    public static function isTestedPageRequest(): bool
    {
        try {
            $request = Craft::$app->getRequest();
            if (
                !$request instanceof WebRequest
                || !$request->getIsSiteRequest()
                || !$request->getIsGet()
                || $request->getIsActionRequest()
            ) {
                return false;
            }

            return self::isTestedPageUri((int) Craft::$app->getSites()->getCurrentSite()->id, $request->getPathInfo());
        } catch (\Throwable $e) {
            FailOpen::log('Checking whether Blitz may cache the page', $e);

            return false;
        }
    }

    /**
     * Whether a site's path (as Craft's router sees it: no page number, '' for the homepage) is a page the plugin
     * always keeps out of Blitz while it renders:
     * - a running test's page, the pages below it, and each variant's own page;
     * - the same for a test whose winner is shown only to its group;
     * - the winner's own page while a winner is shown to everyone.
     * RoutingService::handleBeforeRender() and SeoService::injectSeoProtection() keep those out on every request.
     */
    public static function isTestedPageUri(int $siteId, string $path): bool
    {
        // Craft matches an element's address as it is or in lower case
        $uri = mb_strtolower($path === '' ? Element::HOMEPAGE_URI : $path);

        return isset(self::testedPages($siteId)['uris'][$uri]);
    }

    /**
     * The running test a page is in, by the page's address: its own (or in lower case), as links to it have it
     *
     * @return array{int, string}|null The test's ID, negative for a page below the tested one; and what's another
     *         after every change to a test or to the pages below one
     */
    public static function testedPage(int $siteId, string $uri): ?array
    {
        ['uris' => $uris, 'generation' => $generation] = self::testedPages($siteId);
        $testId = $uris[$uri] ?? 0;

        return $testId === 0 ? null : [$testId, $generation];
    }

    /**
     * Make every site's map of tested pages out of date: tests or the pages below them changed. Done again once the
     * caller's transaction commits, so a map made meanwhile from what was there before isn't kept.
     */
    public static function forgetTestedPages(): void
    {
        $forget = fn() => Craft::$app->getCache()->set(
            self::TESTED_PAGES_GENERATION_KEY,
            StringHelper::randomString(12),
            0
        );
        try {
            $forget();
        } catch (\Throwable $e) {
            FailOpen::log('Forgetting which pages are tested', $e);
        }
        if (Craft::$app->getDb()->getTransaction() !== null) {
            FailOpen::afterCommit('Forgetting which pages are tested', $forget);
        }
    }

    /**
     * A site's map of tested pages, from Craft's cache, made again when it's out of date
     *
     * @return array{generation: string, uris: array<array-key, int>} By address in lower case (and as it is), the ID
     *         of the running test the page is in: negative for a page below the tested one, 0 for a page that's only
     *         kept out of Blitz
     */
    private static function testedPages(int $siteId): array
    {
        $cache = Craft::$app->getCache();
        $key = self::TESTED_PAGES_CACHE_KEY . $siteId;
        $stored = $cache->multiGet([self::TESTED_PAGES_GENERATION_KEY, $key]);
        $generation = $stored[self::TESTED_PAGES_GENERATION_KEY];
        if (!is_string($generation)) {
            $generation = StringHelper::randomString(12);
            $cache->set(self::TESTED_PAGES_GENERATION_KEY, $generation, 0);
        }
        $map = $stored[$key];
        if (is_array($map) && ($map['generation'] ?? null) === $generation && is_array($map['uris'] ?? null)) {
            return $map;
        }

        $map = ['generation' => $generation, 'uris' => self::findTestedPages($siteId)];
        $cache->set($key, $map, self::TESTED_PAGES_DURATION);

        return $map;
    }

    /**
     * @return array<array-key, int>
     */
    private static function findTestedPages(int $siteId): array
    {
        $tests = ABTestCraft::getInstance()->tests;
        $entryIds = [];
        $winners = [];
        // Tests whose original page and the pages below it are kept out
        $withPages = [];
        $running = [];
        foreach ([...$tests->getActiveTests($siteId), ...$tests->getServingTests()] as $test) {
            if ((int) $test->siteId !== $siteId) {
                continue;
            }
            if ($test->isRunning()) {
                $withPages[] = $running[] = (int) $test->id;
                $entryIds[(int) $test->controlEntryId] = (int) $test->id;
                // Each variant's own page carries the test's noindex and canonical (SeoService::injectSeoProtection())
                foreach ($test->getVariants() as $variant) {
                    if ($variant->entryId) {
                        $entryIds[(int) $variant->entryId] ??= 0;
                    }
                }
            } elseif ($test->isServingWinner()) {
                $winner = $test->getVariant((string) $test->winnerVariant)?->entryId;
                if ($winner) {
                    $winners[(int) $test->controlEntryId][] = (int) $winner;
                }
                if ($test->isServingWinnerToGroup()) {
                    $withPages[] = (int) $test->id;
                    $entryIds[(int) $test->controlEntryId] ??= 0;
                }
            }
        }
        // SeoService only adds noindex to a shown winner's own page while the original is live.
        if ($winners !== []) {
            $live = Entry::find()->siteId($siteId)->id(array_keys($winners))->status(Entry::STATUS_LIVE)->ids();
            foreach ($live as $id) {
                foreach ($winners[$id] as $winner) {
                    $entryIds[$winner] ??= 0;
                }
            }
        }
        unset($entryIds[0]);
        if ($withPages === []) {
            return self::urisOf(array_slice($entryIds, 0, self::$testedPagesLimit, true), $siteId);
        }

        // The pages below them, nearest first (a page below two tests by its nearer one)
        $room = self::$testedPagesLimit - count($entryIds);
        $below = $room <= 0 ? [] : (new Query())
            ->select(['descendantEntryId'])
            ->from('{{%abtestcraft_test_descendants}}')
            ->where([
                'testId' => $withPages,
                'siteId' => $siteId,
            ])
            ->groupBy(['descendantEntryId'])
            ->orderBy(new Expression('MIN([[depth]]), [[descendantEntryId]]'))
            ->limit($room)
            ->column();
        // ... each in its nearest running test, as CascadeService::getCascadeInfo() has it. (A test's own page is in
        // that one, and a variant's page is below its own test too.)
        $nearest = $below === [] || $running === [] ? [] : (new Query())
            ->select(['descendantEntryId', 'testId'])
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['testId' => $running, 'siteId' => $siteId, 'descendantEntryId' => $below])
            ->orderBy(['depth' => SORT_DESC])
            ->all();
        $testIds = array_column($nearest, 'testId', 'descendantEntryId');
        foreach ($below as $id) {
            $isOwnPage = ($entryIds[(int) $id] ?? 0) > 0;
            $entryIds[(int) $id] = $isOwnPage ? $entryIds[(int) $id] : -(int) ($testIds[$id] ?? 0);
        }

        return self::urisOf(array_slice($entryIds, 0, self::$testedPagesLimit, true), $siteId);
    }

    /**
     * Entries' addresses on a site, in lower case and as they are
     *
     * @param array<int, int> $entryIds The test each is in, by entry ID
     * @return array<array-key, int> The same by address
     */
    private static function urisOf(array $entryIds, int $siteId): array
    {
        $uris = [];
        foreach (array_chunk(array_keys($entryIds), 500) as $ids) {
            $found = (new Query())
                ->select(['elementId', 'uri'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $ids, 'siteId' => $siteId])
                ->andWhere(['not', ['uri' => null]])
                ->all();
            foreach ($found as ['elementId' => $id, 'uri' => $uri]) {
                $uris[mb_strtolower((string) $uri)] = $uris[(string) $uri] = $entryIds[(int) $id];
            }
        }

        return $uris;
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
            $makePrivate = function (Event $event) {
                if ($event->sender instanceof Response) {
                    self::makeResponsePrivate($event->sender);
                }
            };
            // On Yii's class, whose handlers run after the ones on Craft's: after a site's own on either (R19-C5)
            Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $makePrivate);
            // And before them all: a page cache written in PHP reads the headers in its own (R20-C3)
            Event::on(Response::class, Response::EVENT_AFTER_PREPARE, $makePrivate, null, false);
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
     *
     * Headers meant only for a CDN win over Cache-Control there, so they're private too: Craft Cloud copies a
     * template's `{% expires %}` into CDN-Cache-Control before this runs, and its edge then kept one visitor's
     * version for everyone (R18-B1).
     */
    public static function makeResponsePrivate(Response $response): void
    {
        $headers = $response->getHeaders();
        // Headers a template or module sent with PHP's own header() too
        $sentByPhp = array_map(fn(string $line) => trim(explode(':', $line, 2)[0]), headers_list());
        foreach ([...array_keys($headers->toArray()), ...$sentByPhp] as $name) {
            // CDN-Cache-Control, and one CDN's own form of it (Cloudflare-CDN-Cache-Control)
            if (str_ends_with(strtolower((string) $name), 'cdn-cache-control')) {
                $headers->set((string) $name, 'private, no-cache');
            }
        }
        // Akamai, nginx, LiteSpeed: without them, they go by Cache-Control
        foreach (['Edge-Control', 'X-Accel-Expires', 'X-LiteSpeed-Cache-Control'] as $name) {
            self::removeHeader($response, $name);
        }

        // Fastly and Varnish: without its caching directives, they go by Cache-Control. What it says about the
        // page's content stays: `content="ESI/1.0"` has the CDN fill in the page's dynamic parts (Blitz's and Craft
        // Cloud's ESI), and without it visitors got the bare <esi:include> tags (R19-C1). With `no-store`: to a cache
        // that goes by this header when it's there (Varnish's own rules, Cloudflare), one without it said nothing
        // about caching, and it kept one visitor's page for everyone (R20-C1).
        $surrogate = implode(', ', (array) $headers->get('Surrogate-Control', [], false));
        self::removeHeader($response, 'Surrogate-Control');
        if (preg_match('/\bcontent\s*=\s*("[^"]*"|[^\s,;]+)/i', $surrogate, $content)) {
            $headers->set('Surrogate-Control', 'no-store, ' . $content[0]);
        }

        // Some caches go by it, if told to ignore Cache-Control
        $expires = strtotime((string) $headers->get('Expires', ''));
        if ($expires !== false && $expires > time()) {
            $headers->remove('Expires');
        }

        // `private="Set-Cookie"` is about that header only: the page itself can still be shared
        $current = strtolower(implode(', ', (array) $headers->get('Cache-Control', [], false)));
        $isPrivate = preg_match('/(^|[\s,])private\s*(,|$)/', $current) === 1
            && preg_match('/(^|[\s,])(public|s-maxage)\b/', $current) !== 1;
        if ($isPrivate || str_contains($current, 'no-store')) {
            return;
        }

        $headers->set('Cache-Control', 'private, no-cache');
    }

    private static function removeHeader(Response $response, string $name): void
    {
        $response->getHeaders()->remove($name);
        if (!headers_sent()) {
            header_remove($name);
        }
    }

    /** What Blitz makes every page say that it didn't store, so it's no word of the page's own. Null without Blitz. */
    public function getBlitzCacheControl(): ?string
    {
        return $this->getBlitz()?->settings->defaultCacheControlHeader ?? null;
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
     * What a page shows has changed without it being saved: its blocks were repaired. Blitz refreshes the other pages
     * that show it too, as after a save (it learns of a change only when an element is saved or deleted).
     */
    public function refreshPagesShowing(int $entryId): void
    {
        $blitz = $this->getBlitz();
        if ($blitz === null) {
            return;
        }

        try {
            $blitz->refreshCache->addElementIds(Entry::class, [$entryId]);
            $blitz->refreshCache->refresh();
        } catch (\Throwable $e) {
            Craft::warning(
                "ABTestCraft: Could not refresh Blitz's pages with entry {$entryId}: " . $e->getMessage(),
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

    /** At most this many test pages are looked up in each once-a-minute check: the next ones in the next check */
    private const SWITCHED_OFF_CHECKS = 100;

    /** ...and at most this many other cached copies of them are read (one per query string, say), newest first */
    private const SWITCHED_OFF_COPIES = 200;

    /** State key: where the next check goes on, with more test pages than one check looks up */
    private const SWITCHED_OFF_POSITION_KEY = 'switchedOffCheckPosition';

    /**
     * State key: when a test page in Blitz last said ABTestCraft had been off. Within an hour of that, another one
     * clears only itself: if this check is ever wrong about a page, it mustn't empty all of Blitz every minute, as
     * it did in R17, R18 and R19.
     */
    private const FOUND_CACHED_KEY = 'switchedOffFoundAt';

    /** In every page ABTestCraft renders (PageVisitService::getQueueScript()) */
    private const PAGE_SCRIPT_MARKER = 'window.ABTestCraft=window.ABTestCraft';

    /**
     * Pages cached while ABTestCraft wasn't running, switched off by something that fires no event, such as Craft's
     * `disabledPlugins` or a deploy with the package missing for a while (R16-D1): recorded as switched off, so the
     * switched-back-on clear follows.
     *
     * - A running test's pages (the tested page, its variants' pages, and for **Use a different entry** the pages
     *   below it) are never kept in Blitz (they're sent private), so any copy there was cached while it was off. Not
     *   a page below that isn't mapped yet (a queued rebuild): it isn't handled as the test's until then (R18-B2).
     *   With the page script in it, it was cached while ABTestCraft was on (as the test started, say): then only
     *   that copy is cleared.
     * - A winner shown to everyone is kept in Blitz, so its pages count only when the copy lacks the page script, and
     *   would have it: JSON and pages without a <head> never do. Taking those as "was off" emptied all of Blitz
     *   once a minute (R18-B2).
     *
     * Every copy Blitz has of those pages is looked at (query strings, page 2, uppercase addresses), and with many
     * pages each check goes on where the last one stopped (R18-B3).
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
        $state = ABTestCraft::getInstance()->state;
        if ($state->get(self::SWITCHED_OFF_KEY) === '1') {
            return false;
        }
        $siteUriClass = self::BLITZ_SITE_URI_CLASS;
        $sites = $this->nextPagesToCheck();
        $stale = [];
        $foundAt = null;
        foreach ($sites as $siteId => $pages) {
            $copies = $this->cachedCopies($siteId, $pages, intdiv(self::SWITCHED_OFF_COPIES, count($sites)));
            foreach ($copies as [$uri, $private]) {
                $siteUri = new $siteUriClass(['siteId' => $siteId, 'uri' => $uri]);
                try {
                    $cached = $storage->get($siteUri);
                } catch (\Throwable) {
                    continue;
                }
                if (!is_string($cached) || $cached === '') {
                    continue;
                }
                $cachedWhileOn = str_contains($cached, self::PAGE_SCRIPT_MARKER);
                if ($private ? $cachedWhileOn : !self::lacksPageScript($cached)) {
                    if ($private) {
                        $stale[] = $siteUri;
                    }
                    continue;
                }
                $foundAt ??= (int) $state->get(self::FOUND_CACHED_KEY);
                if ($foundAt > time() - 3600) {
                    $stale[] = $siteUri;
                    continue;
                }
                Craft::info('ABTestCraft: a test page in Blitz was cached while it was off', __METHOD__);
                $state->set(self::FOUND_CACHED_KEY, (string) time());
                $state->set(self::SWITCHED_OFF_KEY, '1');

                return true;
            }
        }
        if ($stale !== []) {
            try {
                $blitz->clearCache->clearUris($stale);
                $blitz->cachePurger->purgeUris($stale);
            } catch (\Throwable $e) {
                Craft::warning('ABTestCraft: Could not clear test pages in Blitz: ' . $e->getMessage(), __METHOD__);
            }
        }

        return false;
    }

    /** State key: '0' while Blitz is off */
    private const BLITZ_ON_KEY = 'blitzOn';

    /**
     * Blitz switched back on since the last check, by whatever means (a deploy fires no plugin event): it still has
     * the test pages it had when it was switched off (R18-B7, R19-R5)
     *
     * @return bool Whether it cleared them
     */
    public function clearIfBlitzIsBackOn(): bool
    {
        $state = ABTestCraft::getInstance()->state;
        $now = $this->getBlitz() === null ? '0' : '1';
        $before = $state->get(self::BLITZ_ON_KEY);
        if ($before === $now) {
            return false;
        }
        $state->set(self::BLITZ_ON_KEY, $now);
        // (it changed, so from off it can only be to on; null is the first time this was looked at)
        if ($before !== '0') {
            return false;
        }
        $this->clearLiveTestPages();

        return true;
    }

    /**
     * Whether a page ABTestCraft adds its script to (one with a <head>, see ABTestCraft::injectTrackingScript()) is
     * without it
     */
    private static function lacksPageScript(string $html): bool
    {
        return preg_match('/<head(?:\s[^>]*)?>/i', $html) === 1 && !str_contains($html, self::PAGE_SCRIPT_MARKER);
    }

    /**
     * The test pages this check looks up: all of them, or the next ones after the last check's
     *
     * @return array<int, array<string, bool>> By site, URI (as Blitz stores it) => whether it's never kept in Blitz
     */
    private function nextPagesToCheck(): array
    {
        $tests = ABTestCraft::getInstance()->tests;
        $live = [...$tests->getActiveTests(), ...$tests->getServingTests()];
        // A test whose original page is in the trash does nothing with its other pages
        $originals = array_map('intval', (new Query())->select(['id'])->from('{{%elements}}')
            ->where(['id' => array_map(fn(Test $test) => (int) $test->controlEntryId, $live), 'dateDeleted' => null])
            ->column());
        $entryIds = [];
        $belowTestIds = [];
        $privateTests = [];
        foreach ($live as $test) {
            if (!in_array((int) $test->controlEntryId, $originals, true)) {
                continue;
            }
            $private = $test->isRunning() || $test->isServingWinnerToGroup();
            $privateTests[(int) $test->id] = $private;
            $ids = [(int) $test->controlEntryId];
            foreach ($test->getVariants() as $variant) {
                if ($variant->entryId) {
                    $ids[] = (int) $variant->entryId;
                }
            }
            foreach ($ids as $id) {
                $entryIds[(int) $test->siteId][$id] = ($entryIds[(int) $test->siteId][$id] ?? false) || $private;
            }
            if (!$test->isDraftVariant()) {
                $belowTestIds[] = (int) $test->id;
            }
        }

        $pages = [];
        $add = function (int $siteId, string $uri, bool $private) use (&$pages): void {
            $uri = $uri === Entry::HOMEPAGE_URI ? '' : $uri;
            $pages["$siteId:$uri"] = [$siteId, $uri, $private || ($pages["$siteId:$uri"][2] ?? false)];
        };
        foreach ($entryIds as $siteId => $ids) {
            $rows = self::onlyPublic((new Query())->select(['es.elementId', 'es.uri']))
                ->from(['es' => '{{%elements_sites}}'])
                ->andWhere(['es.siteId' => $siteId, 'es.elementId' => array_keys($ids)])
                ->orderBy(['es.elementId' => SORT_ASC])->all();
            foreach ($rows as $row) {
                $add($siteId, (string) $row['uri'], $ids[(int) $row['elementId']]);
            }
        }
        $below = $belowTestIds === [] ? [] : self::onlyPublic((new Query())
            ->select(['td.testId', 'td.siteId', 'es.uri'])
            ->from(['td' => '{{%abtestcraft_test_descendants}}'])
            ->innerJoin(
                ['es' => '{{%elements_sites}}'],
                '[[es.elementId]] = [[td.descendantEntryId]] and [[es.siteId]] = [[td.siteId]]'
            ))
            ->andWhere(['td.testId' => $belowTestIds])
            ->orderBy(['td.testId' => SORT_ASC, 'td.descendantEntryId' => SORT_ASC])
            ->all();
        foreach ($below as $row) {
            $add((int) $row['siteId'], (string) $row['uri'], $privateTests[(int) $row['testId']]);
        }

        $pages = array_values($pages);
        $total = count($pages);
        if ($total > self::SWITCHED_OFF_CHECKS) {
            $state = ABTestCraft::getInstance()->state;
            $from = (int) $state->get(self::SWITCHED_OFF_POSITION_KEY) % $total;
            $pages = array_slice([...$pages, ...$pages], $from, self::SWITCHED_OFF_CHECKS);
            $state->set(self::SWITCHED_OFF_POSITION_KEY, (string) (($from + self::SWITCHED_OFF_CHECKS) % $total));
        }

        $bySite = [];
        foreach ($pages as [$siteId, $uri, $private]) {
            $bySite[$siteId][$uri] = $private;
        }

        return $bySite;
    }

    /**
     * Only entries visitors get at their address (`es`: elements_sites). At the address of one that's in the trash,
     * switched off, scheduled or expired, Blitz can have another page: one made there since, or a template. Taking
     * that for the test's emptied all of Blitz every minute (R19-R1).
     */
    private static function onlyPublic(Query $query): Query
    {
        $now = Db::prepareDateForDb(new DateTime());

        return $query
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[es.elementId]]')
            ->innerJoin(['en' => '{{%entries}}'], '[[en.id]] = [[es.elementId]]')
            ->where(['e.dateDeleted' => null, 'e.enabled' => true, 'es.enabled' => true])
            ->andWhere(['not', ['es.uri' => null]])
            ->andWhere(['<=', 'en.postDate', $now])
            ->andWhere(['or', ['en.expiryDate' => null], ['>', 'en.expiryDate', $now]]);
    }

    /**
     * These pages, and the other copies Blitz has recorded of them, newest first: with a query string, their later
     * pages (`/p2`) and in another letter case. A recorded copy may have been cleared since.
     *
     * One pass over the site's recorded pages comparing whole addresses, so it stays quick with many of both (a
     * `like` for each page doesn't).
     *
     * @param array<string, bool> $pages URI => whether it's never kept in Blitz
     * @return array<int, array{string, bool}>
     */
    private function cachedCopies(int $siteId, array $pages, int $limit): array
    {
        $copies = [];
        foreach ($pages as $uri => $private) {
            $copies[$uri] = [(string) $uri, $private];
        }
        $trigger = self::pathPageTrigger();
        $lookup = [];
        foreach ($pages as $uri => $private) {
            $uri = mb_strtolower((string) $uri);
            $lookup[$uri] = $private;
            for ($page = 2; $trigger !== null && $page <= 10; $page++) {
                $lookup[($uri === '' ? '' : $uri . '/') . mb_strtolower($trigger) . $page] ??= $private;
            }
        }
        try {
            $db = Craft::$app->getDb();
            $path = $db->getIsPgsql()
                ? "lower(split_part([[uri]], '?', 1))"
                : "lower(substring_index([[uri]], '?', 1))";
            $newest = $db->columnExists(self::BLITZ_CACHES_TABLE, 'dateCached') ? 'dateCached' : 'id';
            $cached = (new Query())
                ->select(['uri'])
                ->from(self::BLITZ_CACHES_TABLE)
                ->where(['siteId' => $siteId])
                ->andWhere(['in', $path, array_map('strval', array_keys($lookup))])
                ->orderBy([$newest => SORT_DESC])
                ->andWhere(['not', ['in', 'uri', array_map('strval', array_keys($pages))]])
                ->limit($limit)
                ->column();
        } catch (\Throwable) {
            // Table missing or schema changed: the pages themselves
            return array_values($copies);
        }
        foreach ($cached as $uri) {
            // MySQL also finds an address that differs by an accent: another page
            $private = $lookup[mb_strtolower(explode('?', (string) $uri, 2)[0])] ?? null;
            if ($private !== null) {
                $copies[$uri] ??= [(string) $uri, $private];
            }
        }

        return array_values($copies);
    }

    /** The page trigger when it's part of the path (`p` in `news/p2`), null when it's a query string */
    private static function pathPageTrigger(): ?string
    {
        $trigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();

        return str_starts_with($trigger, '?') || $trigger === '' ? null : $trigger;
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
     * Whether the plugin has been switched off, and clearIfSwitchedBackOn() hasn't dealt with it yet
     */
    public function wasSwitchedOff(): bool
    {
        return ABTestCraft::getInstance()->state->get(self::SWITCHED_OFF_KEY) === '1';
    }

    /**
     * Switched back on since it was switched off: pages cached while it was
     * off were cached without the test, and are served without Craft running
     *
     * @return bool Whether it cleared them
     */
    public function clearIfSwitchedBackOn(): bool
    {
        if (!$this->wasSwitchedOff()) {
            return false;
        }
        $state = ABTestCraft::getInstance()->state;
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
     * ABTestCraft ever running. A variant draft too: the `{% cache %}` blocks
     * of a page showing it as the winner are tagged with the draft, not the
     * page, and kept showing it after the winner was no longer shown (R19-C2).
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
                $variantEntry = $test->getVariantEntry($variant->key);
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
        $endpoint = '/' . $trigger . '/abtestcraft/track/page';
        $beacon = $plugin->pageVisits->getBeaconScript($endpoint);
        $fingerprint = md5($plugin->consent->getConsentScript($endpoint) . $beacon);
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
     * a separate entry (query strings, page 2, and the same address in another
     * letter case, which Craft answers too: R18-B4).
     *
     * One pass over the site's cached addresses, comparing each one without
     * its query string and page number: a `like` for each page took seconds
     * with many of both (R19-R6).
     *
     * @param string[] $uris
     * @return string[]
     */
    private function withCachedVariants(int $siteId, array $uris): array
    {
        $result = array_fill_keys($uris, true);
        $uris = array_values(array_unique(array_map(fn($uri) => mb_strtolower((string) $uri), $uris)));
        $uriSet = array_fill_keys($uris, true);

        // Query-string pagination (pageTrigger like "?page=") is already
        // covered by the query-string match
        $pageTrigger = self::pathPageTrigger();
        $pageTrigger = $pageTrigger === null ? null : mb_strtolower($pageTrigger);

        $path = Craft::$app->getDb()->getIsPgsql()
            ? "lower(split_part([[uri]], '?', 1))"
            : "lower(substring_index([[uri]], '?', 1))";
        // (what cachedUriBases() takes off)
        $withoutPage = $pageTrigger === null
            ? null
            : "regexp_replace($path, '(^|/)" . preg_replace('/[^\w-]/u', '.', $pageTrigger) . "[0-9]+$', '')";

        try {
            foreach (array_chunk($uris, 1000) as $chunk) {
                $chunk = array_map('strval', $chunk);
                $condition = ['in', $path, $chunk];
                if ($withoutPage !== null) {
                    $isPage = ['like', 'lower([[uri]])', $pageTrigger];
                    $condition = ['or', $condition, ['and', $isPage, ['in', $withoutPage, $chunk]]];
                }

                $cached = (new Query())
                    ->select(['uri'])
                    ->from(self::BLITZ_CACHES_TABLE)
                    ->where(['siteId' => $siteId])
                    ->andWhere($condition)
                    ->column();

                // MySQL also finds an address that differs by an accent:
                // another page, so keep only forms of our own URIs
                foreach ($cached as $cachedUri) {
                    $lower = mb_strtolower((string) $cachedUri);
                    foreach ([$lower, ...self::cachedUriBases($lower, $pageTrigger)] as $base) {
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

        $pagePattern = '/^(?:(.*)\/)?' . preg_quote((string) $pageTrigger, '/') . '\d+$/su';
        if ($pageTrigger !== null && $pageTrigger !== '' && preg_match($pagePattern, $path, $m)) {
            $bases[] = $m[1] ?? '';
        }

        return $bases;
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
