<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\jobs\CheckCloudflareJob;
use livehand\abtestcraft\models\Test;

/**
 * The pages whose new visitors Cloudflare draws a number for (NewVisitorRules): those of every test that isn't over.
 * One that starts later is on the list by then, so nobody has to think of Cloudflare when it does.
 */
final class PageList
{
    /** More pages than a rule has room for */
    private const MOST = 300;

    /** Renewed when it's good for less than this many seconds: 30 days */
    public const RENEWED = 30 * 86400;

    /**
     * @return string[] Paths on this host as browsers have them, the most important first: running tests' own pages,
     *         other tests', then the pages below them. As many as a rule has room for.
     */
    public static function of(string $host): array
    {
        // (A test that was saved a moment ago has to be on it, and read replicas can still be without it)
        return Craft::$app->getDb()->usePrimary(static fn() => self::find($host));
    }

    /** @return string[] */
    private static function find(string $host): array
    {
        $tests = self::testsOn($host);
        $paths = self::ownPages($tests);
        foreach ($tests as $test) {
            // ("Change this page" is about one page)
            $page = count($paths) >= self::MOST || $test->isDraftVariant() ? null : $test->getControlEntry();
            $uris = $page === null ? [] : Entry::find()
                ->descendantOf($page)
                ->siteId($test->siteId)
                ->status(null)
                ->uri(':notempty:')
                ->orderBy(['structureelements.level' => SORT_ASC, 'structureelements.lft' => SORT_ASC])
                ->limit(self::MOST)
                ->select(['elements_sites.uri'])
                ->column();
            array_push($paths, ...self::paths((int) $test->siteId, $uris));
        }

        return self::thatFit($host, $paths);
    }

    /**
     * Tests' own pages that aren't on the list Cloudflare goes by: they were added since it got that, or it has ended.
     * None where it isn't known what it has.
     *
     * @return string[]
     */
    public static function missing(string $host): array
    {
        $listed = Connection::pages($host);
        if ($listed === null) {
            return [];
        }
        $own = self::thatFit($host, self::ownPages(self::testsOn($host)));

        return array_values(array_diff($own, self::hasEnded($host) ? [] : $listed['paths']));
    }

    /** Whether Cloudflare no longer goes by its list, as nobody renewed it in time (NewVisitorRules::until()) */
    public static function hasEnded(string $host): bool
    {
        $listed = Connection::pages($host);

        return $listed !== null && $listed['paths'] !== [] && $listed['until'] <= time();
    }

    /**
     * Whether there's nothing to renew: Cloudflare's list is as it would be now, and good for another while. One that
     * isn't known (the rules were added by hand) has yet to be put in, unless that went wrong: then somebody has to see
     * to it first.
     */
    public static function isCurrent(string $host): bool
    {
        $listed = Connection::pages($host);
        if ($listed === null) {
            return Connection::problem($host) !== null;
        }
        $now = self::of($host);

        return array_diff($now, $listed['paths']) === [] && array_diff($listed['paths'], $now) === []
            && ($now === [] || $listed['until'] > time() + self::RENEWED);
    }

    /** Why Cloudflare's list isn't as it should be, although that was tried. Null if it is, or nobody has tried. */
    public static function problem(string $host): ?string
    {
        $problem = Connection::since($host) === null ? null : Connection::problem($host);

        return $problem !== null && (Connection::pages($host) === null || !self::isCurrent($host)) ? $problem : null;
    }

    /** Whether nobody has to think of the list: a token in the environment has it renewed whenever it has to be */
    public static function needsNobody(string $host): bool
    {
        return Setup::token() !== '' && self::problem($host) === null;
    }

    /** Whether a test's own page isn't on it (missing()), and somebody has to connect again for that */
    public static function lacks(Test $test): bool
    {
        $host = Address::host((string) Address::ofPage((int) $test->siteId, ''));
        $missing = $test->isCompleted() || self::needsNobody($host) ? [] : self::missing($host);

        return $missing !== [] && array_intersect(self::ownPages([$test]), $missing) !== [];
    }

    /** A test was changed: have the list renewed, where that needs nobody */
    public static function testChanged(): void
    {
        foreach (Setup::token() === '' ? [] : Setup::hosts() as $host => $address) {
            if (Connection::since($host) !== null && !self::isCurrent($host)) {
                QueuedJobs::push(new CheckCloudflareJob(['address' => $address]));
            }
        }
    }

    /**
     * The tests whose new visitors can get copies, running ones first
     *
     * @return Test[]
     */
    private static function testsOn(string $host): array
    {
        $plugin = ABTestCraft::getInstance();
        $isOnHost = [];
        foreach (Craft::$app->getSites()->getAllSiteIds(false) as $siteId) {
            $isOnHost[$siteId] = Address::host((string) Address::ofPage($siteId, '')) === $host;
        }
        $tests = array_filter(
            $plugin->tests->getTestsByStatus(),
            static fn(Test $test) => $isOnHost[(int) $test->siteId] ?? false,
        );
        $plugin->variants->preload(array_map(static fn(Test $test) => (int) $test->id, $tests));
        $tests = array_filter($tests, static fn(Test $test) => FirstCopies::obstacle($test) === null);
        usort($tests, static fn(Test $a, Test $b) => $b->isRunning() <=> $a->isRunning());

        return $tests;
    }

    /**
     * @param Test[] $tests
     * @return string[] Paths
     */
    private static function ownPages(array $tests): array
    {
        $uris = [];
        foreach (array_unique(array_map(static fn(Test $test) => (int) $test->siteId, $tests)) as $siteId) {
            $uris[$siteId] = (new Query())
                ->select(['elementId', 'uri'])
                ->from(Table::ELEMENTS_SITES)
                ->where(['siteId' => $siteId])
                ->andWhere(['elementId' => array_map(static fn(Test $test) => (int) $test->controlEntryId, $tests)])
                ->pairs();
        }
        $paths = array_map(static fn(Test $test) => self::paths(
            (int) $test->siteId,
            [$uris[(int) $test->siteId][(int) $test->controlEntryId] ?? null],
        ), $tests);

        return array_merge(...$paths);
    }

    /**
     * @param array<string|null> $uris
     * @return string[]
     */
    private static function paths(int $siteId, array $uris): array
    {
        $addresses = array_map(static fn(?string $uri) => $uri === null
            ? null
            : Address::ofPage($siteId, $uri === Element::HOMEPAGE_URI ? '' : $uri), $uris);

        return array_map(static fn(string $of) => Address::path($of), array_values(array_filter($addresses)));
    }

    /**
     * @param string[] $paths
     * @return string[]
     */
    private static function thatFit(string $host, array $paths): array
    {
        return NewVisitorRules::pathsIn(NewVisitorRules::numberWhen($host, array_unique($paths)));
    }
}
