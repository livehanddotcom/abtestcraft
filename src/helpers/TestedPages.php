<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\StringHelper;
use craft\web\Request as WebRequest;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\readypages\OtherCaches;
use yii\db\Expression;

/**
 * Which pages of a site are in tests, kept in Craft's cache. Most of a site is in none, and with this the plugin asks
 * the database nothing about those pages. Two maps per site, each made when it's needed:
 * - the addresses of the pages that page caches must leave alone, for what has to know before Craft looks up the page;
 * - how pages take part in live tests (LiveRoles), for when they render.
 *
 * Both only save work. A page missing from the first is kept out of page caches while it renders, as it was before
 * there was a map, and what the second can't say is asked from the database.
 *
 * @phpstan-import-type Roles from LiveRoles
 * @phpstan-import-type SiteRoles from LiveRoles
 */
final class TestedPages
{
    private const ADDRESSES = 'abtestcraft.testedPageIds.';
    private const ROLES = 'abtestcraft.liveRoles.';

    /** The value that says which maps are current: a new one makes every site's out of date */
    public const GENERATION_KEY = 'abtestcraft.testedPagesGeneration';

    /**
     * How long a map is used at most. Changes to tests and to the pages below them make a new one at once; this is for
     * what nothing reports: a tested page given a new address, or a map kept in another server's cache.
     */
    private const DURATION = 300;

    /**
     * Most addresses in a map, and most pages below tested ones: it's read on every page view, so a test above 50,000
     * pages (R10) mustn't make it megabytes. Tested pages and variants' pages come first, then the pages below tested
     * pages, nearest first.
     */
    private static int $limit = 2000;

    /**
     * What this request has read, by site ID: it's asked before Craft looks up the page (Blitz, ready pages), and when
     * the page renders
     *
     * @var array{\WeakReference<object>, array<int, array{generation: string|null, maps: array<string, mixed[]>}>}|null
     */
    private static ?array $read = null;

    /**
     * Whether a site's path (as Craft's router sees it: no page number, '' for the homepage) is a page the plugin
     * always keeps out of Blitz while it renders:
     * - a running test's page, the pages below it, and each variant's own page;
     * - the same for a test whose winner is shown only to its group;
     * - the winner's own page while a winner is shown to everyone.
     * RoutingService::handleBeforeRender() and SeoService::injectSeoProtection() keep those out on every request.
     */
    public static function has(int $siteId, string $path): bool
    {
        // Craft matches an element's address as it is or in lower case
        return isset(self::addresses($siteId)[mb_strtolower($path === '' ? Element::HOMEPAGE_URI : $path)]);
    }

    /**
     * The running test a page is in, by the page's address: its own (or in lower case), as links to it have it
     *
     * @return array{int, string}|null The test's ID, negative for a page below the tested one; and the generation()
     */
    public static function testAt(int $siteId, string $path): ?array
    {
        $testId = self::addresses($siteId)[$path === '' ? Element::HOMEPAGE_URI : $path] ?? 0;

        return $testId === 0 ? null : [$testId, (string) self::generation($siteId)];
    }

    /**
     * Every page in a running test that has its address in the map
     *
     * @return array<array-key, int> As testAt() has it, by the address as it is
     */
    public static function inRunningTests(int $siteId): array
    {
        $tests = array_filter(self::addresses($siteId));
        // (One with capitals is in it in lower case too)
        foreach (array_map('strval', array_keys($tests)) as $address) {
            if (mb_strtolower($address) !== $address) {
                unset($tests[mb_strtolower($address)]);
            }
        }

        return $tests;
    }

    /** What's another after every change to a test, or to the pages below one. Null when the cache was just emptied. */
    public static function generation(int $siteId): ?string
    {
        return self::stored($siteId)['generation'];
    }

    /**
     * How a page takes part in live tests, as TestsService::getLiveRolesForEntry() has it
     *
     * @return Roles|null Null when only the database can say
     */
    public static function rolesOf(int $entryId, int $siteId): ?array
    {
        /** @var SiteRoles|null $roles */
        $roles = self::map($siteId, self::ROLES, static fn() => LiveRoles::ofSite($siteId, self::$limit));

        return $roles === null ? null : LiveRoles::known($roles, $entryId, $siteId);
    }

    /**
     * Make every site's maps out of date: tests or the pages below them changed. Done again once the caller's
     * transaction commits, so a map made meanwhile from what was there before isn't kept.
     */
    public static function forget(): void
    {
        $forget = static function (): void {
            self::$read = null;
            Craft::$app->getCache()->set(self::GENERATION_KEY, StringHelper::randomString(12), 0);
        };
        try {
            $forget();
        } catch (\Throwable $e) {
            FailOpen::log('Forgetting which pages are tested', $e);
        }
        if (Craft::$app->getDb()->getTransaction() === null) {
            OtherCaches::tell();
        } else {
            FailOpen::afterCommit('Forgetting which pages are tested', static function () use ($forget): void {
                $forget();
                OtherCaches::tell();
            });
        }
    }

    /** @return array<array-key, int> */
    private static function addresses(int $siteId): array
    {
        return self::map($siteId, self::ADDRESSES, static fn() => self::findAddresses($siteId)) ?? [];
    }

    /**
     * One of a site's maps, made again when it's out of date.
     *
     * Null when Craft's cache doesn't even have the value that says which is current. Then it was just emptied, or it
     * keeps nothing (misconfigured, or full: R10): a map made on every page view would cost more than it saves.
     *
     * @param \Closure(): mixed[] $find
     * @return mixed[]|null
     */
    private static function map(int $siteId, string $which, \Closure $find): ?array
    {
        ['generation' => $generation, 'maps' => $maps] = self::stored($siteId);
        if ($generation === null || isset($maps[$which])) {
            return $maps[$which] ?? null;
        }
        // (From the primary database: a copy that's a moment behind would leave out the change this is made after)
        $map = LockWait::bounded(static fn() => Craft::$app->getDb()->usePrimary($find));
        self::$read[1][$siteId]['maps'][$which] = $map;
        try {
            Craft::$app->getCache()->set($which . $siteId, [$generation, $map], self::DURATION);
        } catch (\Throwable $e) {
            FailOpen::log('Keeping which pages are tested', $e);
        }

        return $map;
    }

    /** @return array{generation: string|null, maps: array<string, mixed[]>} What Craft's cache has about a site */
    private static function stored(int $siteId): array
    {
        $request = Craft::$app->getRequest();
        // (Read each time in a queue worker: its one request goes on for days)
        if (self::$read === null || !$request instanceof WebRequest || self::$read[0]->get() !== $request) {
            self::$read = [\WeakReference::create($request), []];
        }
        if (isset(self::$read[1][$siteId])) {
            return self::$read[1][$siteId];
        }

        $cache = Craft::$app->getCache();
        $found = $cache->multiGet([self::GENERATION_KEY, self::ADDRESSES . $siteId, self::ROLES . $siteId]);
        $generation = $found[self::GENERATION_KEY] ?? null;
        $generation = is_string($generation) ? $generation : null;
        if ($generation === null) {
            $cache->set(self::GENERATION_KEY, StringHelper::randomString(12), 0);
        }
        $maps = [];
        foreach ([self::ADDRESSES, self::ROLES] as $which) {
            [$madeFor, $map] = ((array) ($found[$which . $siteId] ?? null)) + [null, null];
            if ($madeFor === $generation && is_array($map)) {
                $maps[$which] = $map;
            }
        }

        return self::$read[1][$siteId] = ['generation' => $generation, 'maps' => $maps];
    }

    /**
     * @return array<array-key, int> By address in lower case (and as it is), the ID of the running test the page is in:
     *         negative for a page below the tested one, 0 for a page that's only kept out of Blitz
     */
    private static function findAddresses(int $siteId): array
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
            return self::addressesOf(array_slice($entryIds, 0, self::$limit, true), $siteId);
        }

        // The pages below them, nearest first (a page below two tests by its nearer one)
        $room = self::$limit - count($entryIds);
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

        return self::addressesOf(array_slice($entryIds, 0, self::$limit, true), $siteId);
    }

    /**
     * Entries' addresses on a site, in lower case and as they are
     *
     * @param array<int, int> $entryIds The test each is in, by entry ID
     * @return array<array-key, int> The same by address
     */
    private static function addressesOf(array $entryIds, int $siteId): array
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
}
