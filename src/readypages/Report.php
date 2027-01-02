<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\base\Element;
use craft\models\Site;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\FirstCopies;
use livehand\abtestcraft\cloudflare\Names;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\ReadyPagesService;

/**
 * Which tested pages are ready now, and why another one isn't, for people: "Get help" (DiagnosticsService) and the
 * settings page
 */
final class Report
{
    /** Pages looked at, and shown, at most. Tested pages come first, then the pages below them. */
    private const LOOKED_AT = 100;
    private const SHOWN = 20;

    private const OBSTACLES = [
        ReadyPagesService::DEV_MODE => 'dev mode is on',
        ReadyPagesService::NO_CACHE => 'Craft\'s cache keeps nothing on this site',
        ReadyPagesService::OWN_RULES => 'the site has its own version of the plugin\'s decider or routing service',
        ReadyPagesService::OWN_CODE => 'the site\'s own code runs before each page (EVENT_BEFORE_ACTION of Craft\'s '
            . 'TemplatesController)',
        ReadyPagesService::PRELOADED => 'PHP loads code before any request (opcache.preload), so it can\'t be told '
            . 'what a page uses',
    ];

    /** What a page can ask about its visitor (Questions), in words. By its name otherwise: `cookie popup`. */
    private const QUESTIONS = [
        'mobile' => 'whether it\'s a phone', 'ip' => 'the IP address', 'header *' => 'all headers',
        'cookie *' => 'all cookies', 'server *' => 'all of $_SERVER', 'parameter *' => 'all parameters',
        self::SESSION => 'something in their session', Questions::TOO_MANY => 'more than can be kept',
    ];

    /** What a visitor can have that versionCacheIgnore doesn't take (PageRequest) */
    private const SESSION = 'session';

    /** What Craft looks at for every page, and settings of the site's (`App::env('X')`), the same for everyone */
    private const USUAL_QUESTIONS = '/^unnoticed$|^ad |^header (?:x-craft-|x-registered-|x-debug|x-http-method'
        . '|x-forwarded-proto|front-end-https|content-type)|^server (?!\*|\w*(?:COUNTRY|REGION|CITY|GEO|USER))/';

    /** The one of the reasons below that a page can be kept with */
    private const HAS_ERRORS = 'error';

    /** What RenderWatch, PageLearner and SeenPages give as the reason */
    private const REASONS = [
        'cache' => 'Craft\'s cache didn\'t keep it',
        'call' => 'it asks another server for something',
        'chance' => 'it\'s made with chance',
        'code' => 'the site\'s files changed, and PHP may run the old ones until it\'s restarted',
        'command' => 'the site has a database command of its own (commandClass)',
        'content' => 'something replaces it once it\'s made, in a way the plugin can\'t follow',
        'cookie' => 'it sets the cookie %s',
        'database' => 'it reads another database than Craft\'s',
        'elements' => 'there\'s more on it than can be looked after (thousands of entries)',
        SeenPages::PAUSED_DIFFERS => 'it was another one each time',
        self::HAS_ERRORS => 'something failed while it was made (Craft\'s log says what), so it takes ten minutes '
            . 'instead of one, and it\'s made again every five',
        SeenPages::PAUSED_FOR_IMAGES => 'images on it are still to be made',
        'ip' => 'it\'s made from the visitor\'s IP address',
        'location' => 'it looks up where the visitor is',
        'noPage' => 'visitors were sent to another page',
        'pages' => 'a second page is rendered with it',
        'personal' => 'something only one visitor has is on it (their IP address or browser, an ID from a link)',
        'private' => 'it says it\'s for one visitor (Cache-Control)',
        'session' => 'something is in the visitor\'s session',
        'status' => 'its status isn\'t 200',
        'tags' => 'Craft can\'t say what it\'s made from (its cache tags)',
        'type' => 'it isn\'t HTML in UTF-8',
        SeenPages::PAUSED_VARIES => 'visitors who should have got the same one got another',
        'vary' => 'it says it depends on cookies or on who\'s signed in (Vary)',
        'watch' => 'the plugin failed to see how it\'s made (Craft\'s log says why)',
        'write' => 'it writes to the database (%s)',
    ];

    /** @return string[] For "Get help"; the pages of $of come first */
    public static function lines(?Test $of, bool $hideNames): array
    {
        $plugin = ABTestCraft::getInstance();
        if (!$plugin->getSettings()?->versionCache) {
            return ['- Off'];
        }
        $obstacle = $plugin->readyPages->obstacleOnSite();
        if ($obstacle !== null) {
            return ['- On, but every page is made for each visitor: ' . (self::OBSTACLES[$obstacle] ?? $obstacle)];
        }
        $lines = [
            '- On. A page is ready once two visitors of each version got the same one, a minute or more apart, until '
                . 'something on it changes or for half an hour.',
            ...self::otherCaches($hideNames),
            ...self::cloudflare($hideNames),
        ];
        $pages = self::pages($of);
        foreach (array_slice($pages, 0, self::SHOWN) as $page) {
            array_push($lines, ...self::linesOf($page, $hideNames));
        }
        $more = count($pages) - self::SHOWN;

        return match (true) {
            $pages === [] => [...$lines, '- No page is in a running test'],
            $more > 0 => [...$lines, "- And $more more"],
            default => $lines,
        };
    }

    /**
     * How many of the running tests' own pages are ready, and how many of those can have copies at Cloudflare: for
     * people who come back, and for new ones
     *
     * @return array{ready: int, copies: int, forNew: int, all: int}|null Null when it's off
     */
    public static function summary(): ?array
    {
        $plugin = ABTestCraft::getInstance();
        if (!$plugin->getSettings()?->versionCache || $plugin->readyPages->obstacleOnSite() !== null) {
            return null;
        }
        $tested = array_filter(self::pages(), static fn(array $page) => !$page['isBelow']);
        $ready = array_filter($tested, static fn(array $page) => self::versionsWaitedFor($page) === []);
        $copies = array_filter($ready, static fn(array $page) => self::obstaclesForOthers($page) === []
            && $plugin->cloudflareCheck->hasPassed((string) self::addressOf($page)));
        $forNew = array_filter($ready, static fn(array $page) => self::whyNotForNew($page) === null);

        return [
            'ready' => count($ready), 'copies' => count($copies), 'forNew' => count($forNew), 'all' => count($tested),
        ];
    }

    /**
     * Pages in running tests. Of those below a tested page only the ones visitors came to.
     *
     * @return list<array{site: Site, path: string, test: Test, isBelow: bool, versions: array<string, KnownVersion>}>
     */
    private static function pages(?Test $first = null): array
    {
        $pages = [];
        $running = array_column(ABTestCraft::getInstance()->tests->getActiveTests(), null, 'id');
        ABTestCraft::getInstance()->variants->preload(array_keys($running));
        foreach (array_unique(array_map(static fn(Test $test) => (int) $test->siteId, $running)) as $siteId) {
            $site = Craft::$app->getSites()->getSiteById($siteId, true);
            foreach ($site === null ? [] : TestedPages::inRunningTests($siteId) as $path => $testId) {
                $test = $running[abs($testId)] ?? null;
                if ($test !== null) {
                    $pages[] = ['site' => $site, 'path' => (string) $path, 'test' => $test, 'isBelow' => $testId < 0];
                }
            }
        }
        usort($pages, static fn(array $a, array $b) => [$a['test']->id !== $first?->id, $a['isBelow']]
            <=> [$b['test']->id !== $first?->id, $b['isBelow']]);
        $found = [];
        foreach (array_slice($pages, 0, self::LOOKED_AT) as $page) {
            $page['versions'] = self::versionsAt($page['site'], $page['path']);
            if (!$page['isBelow'] || $page['versions'] !== []) {
                $found[] = $page;
            }
        }

        return $found;
    }

    /**
     * The test's versions that aren't ready on a page: until they are, none is sent
     *
     * @param array{site: Site, path: string, test: Test, isBelow: bool, versions: array<string, KnownVersion>} $page
     * @return string[]
     */
    private static function versionsWaitedFor(array $page): array
    {
        $now = time();
        $cache = Craft::$app->getCache();
        $isReady = static fn(?KnownVersion $known): bool => $known !== null && $known->isCurrent($cache)
            && max([0, ...array_column(self::readyPagesOf($known), 'until')]) > $now;

        return array_values(array_filter(
            ReadyPagesService::versionsOf($page['test']),
            static fn(string $label) => !$isReady($page['versions'][$label] ?? null),
        ));
    }

    /** @return array<string, KnownVersion> */
    private static function versionsAt(Site $site, string $path): array
    {
        $best = [];
        $salt = PageRequest::salt();
        foreach (PageRequest::keysOf($site, $path) as $key) {
            $store = new PageStore(Craft::$app->getCache(), Craft::$app->getMutex(), $key, $salt, static fn() => false);
            $versions = $store->versions();
            $isReady = array_filter($versions, static fn(KnownVersion $known) => $known->seen->hasShared()) !== [];
            if ($isReady) {
                return $versions;
            }
            $best = $best ?: $versions;
        }

        return $best;
    }

    /**
     * Servers with a cache of their own, as far as it's known
     *
     * @return string[]
     */
    private static function otherCaches(bool $hideNames): array
    {
        OtherCaches::hasMissedOne(Craft::$app->getCache()->get(OtherCaches::LAST_CHANGE));
        $missed = OtherCaches::lastMissed();
        if ($missed === null) {
            return [];
        }
        // (not known once a backup from before the first change was put back)
        $by = $hideNames || $missed['by'] === '' ? '' : " (by {$missed['by']})";

        return [
            '- Something changed that this server\'s cache wasn\'t told of' . $by . ', last seen '
                . gmdate('Y-m-d H:i', $missed['at']) . ' UTC: another server or a command has a cache of its own, or '
                . 'a backup of the database was put back. Each cache has ready pages of its own; these are the ones '
                . 'here' . ($hideNames ? '' : ' (' . gethostname() . ')') . '.',
        ];
    }

    /**
     * The hosts whose visitors get copies from Cloudflare
     *
     * @return string[]
     */
    private static function cloudflare(bool $hideNames): array
    {
        $lines = [];
        foreach (Status::ofHosts(!$hideNames) as $host => $status) {
            if ($status['since'] !== null) {
                $lines[] = '- Cloudflare is connected' . ($hideNames ? '' : " for $host") . ' since '
                    . gmdate('Y-m-d H:i', $status['since']) . ' UTC. '
                    . ($status['time'] === null ? '' : 'Checked ' . gmdate('Y-m-d H:i', $status['time']) . ' UTC: ')
                    . $status['text'];
            }
        }

        return $lines;
    }

    /**
     * Whether Cloudflare can have copies of a page, or why not. Null where it isn't connected.
     *
     * @param array{site: Site, path: string, test: Test, isBelow: bool, versions: array<string, KnownVersion>} $page
     */
    private static function atCloudflare(array $page): ?string
    {
        if (Connection::since(Address::host((string) $page['site']->getBaseUrl())) === null) {
            return null;
        }
        $address = self::addressOf($page);
        if ($address === null) {
            return 'Cloudflare has no copies: the page\'s address has too many parts, '
                . 'or characters that can\'t be used';
        }
        $obstacles = self::obstaclesForOthers($page);
        $askedAgain = static fn(KnownVersion $known) => Names::askedAgain($known);
        $isForNewOnly = static fn(string $label) => isset($page['versions'][$label])
            && Names::isForNewOnly($page['versions'][$label]);
        $ofAll = array_filter($obstacles, static fn(string $label) => !$isForNewOnly($label), ARRAY_FILTER_USE_KEY);
        if ($ofAll !== []) {
            return 'Cloudflare has no copies' . self::becauseOf($page, $ofAll, $askedAgain);
        }
        $result = ABTestCraft::getInstance()->cloudflareCheck->status($address)[0];
        if ($result !== null && $result !== Probe::PASSED) {
            return 'Cloudflare has no copies, as the check failed: ' . Status::explain($result);
        }
        $why = self::whyNotForNew($page);
        if ($obstacles !== []) {
            return ($why === null
                ? 'New visitors can get it from Cloudflare' . self::exceptFromAds($page)
                : "Cloudflare has no copies for new visitors$why")
                . '. Those who come back get it from this server'
                . self::becauseOf($page, $obstacles, $askedAgain);
        }

        return match (true) {
            $result === null => 'Cloudflare can have copies, once the page\'s address has been checked',
            $why === null => 'Visitors can get it from Cloudflare, new ones too' . self::exceptFromAds($page),
            default => "Visitors who come back can get it from Cloudflare. New ones get it from this server$why",
        };
    }

    /**
     * Why people who come back can't get copies of a page
     *
     * @param array{test: Test, versions: array<string, KnownVersion>, ...} $page
     * @return array<string, string[]> By version (Names::obstacles()). None if they can.
     */
    private static function obstaclesForOthers(array $page): array
    {
        $obstacles = [];
        foreach (ReadyPagesService::versionsOf($page['test']) as $label) {
            $known = $page['versions'][$label] ?? null;
            $obstacles[$label] = $known === null ? [Names::NETWORKS] : Names::obstacles($known);
        }

        return array_filter($obstacles);
    }

    /**
     * Why people who are new to the site don't get a page from Cloudflare, in words. Null if they can.
     *
     * @param array{site: Site, path: string, test: Test, isBelow: bool, versions: array<string, KnownVersion>} $page
     */
    private static function whyNotForNew(array $page): ?string
    {
        $obstacle = FirstCopies::obstacle($page['test']);
        $ofVersions = $obstacle === null ? FirstCopies::obstaclesOn($page['versions'], $page['test'], time()) : [];
        if ($obstacle === null && $ofVersions === []) {
            [$check, $address] = [ABTestCraft::getInstance()->cloudflareCheck, (string) self::addressOf($page)];
            $labels = ReadyPagesService::versionsOf($page['test']);
            $obstacle = $check->obstacleForNew($address, $labels);
            $unreported = $obstacle === Check::UNREPORTED ? $check->unreported($address, $labels) : [];
            // (If it's only some of them, something's different about those)
            $ofVersions = $unreported === $labels ? [] : array_fill_keys($unreported, $obstacle);
        }
        if ($ofVersions !== []) {
            $ofVersions = array_map(static fn(string $of) => [$of], $ofVersions);

            return self::becauseOf($page, $ofVersions, static fn(KnownVersion $known) => Names::askedOfNew($known));
        }

        return $obstacle === null ? null : ': ' . Status::explainForNew($obstacle);
    }

    /**
     * What's in the way in the first of these versions, in words
     *
     * @param array{test: Test, versions: array<string, KnownVersion>, ...} $page
     * @param non-empty-array<string, string[]> $obstacles By version
     * @param \Closure(KnownVersion): string[] $asked What a page may not ask
     */
    private static function becauseOf(array $page, array $obstacles, \Closure $asked): string
    {
        $label = array_key_first($obstacles);
        $known = $page['versions'][$label] ?? null;
        $inWords = static fn(string $obstacle) => Status::why($obstacle)
            . ($known !== null && in_array($obstacle, [Names::ASKS, Names::DIFFERS], true)
                ? ' (' . self::inWords($asked($known)) . ')'
                : '');

        return ", because of {$page['test']->getVersionLabel($label)}: "
            . implode(', and ', array_map($inWords, $obstacles[$label]));
    }

    /**
     * Whether new visitors who followed an ad get a page from this server that others get from Cloudflare, and why
     *
     * @param array{test: Test, versions: array<string, KnownVersion>, ...} $page
     */
    private static function exceptFromAds(array $page): string
    {
        $versions = array_intersect_key($page['versions'], array_flip(ReadyPagesService::versionsOf($page['test'])));
        $asked = array_unique(array_merge(...array_values(array_map(Names::askedOfAds(...), $versions))));
        $placeIn = static fn(KnownVersion $known) => Names::placeForNew($known, hasParameters: true, now: time());
        $places = array_filter(array_map($placeIn, $versions), 'is_int');
        $why = match (true) {
            $asked !== [] => 'code on it looks at what ads add to its address ('
                . (in_array('*', $asked, true) ? 'at all of it' : implode(', ', $asked)) . ')',
            count($places) < count($versions), !FirstCopies::isSameForAds($versions, $places) =>
                'something on it changes with what ads add to its address, or nobody has come that way since it was '
                    . 'last changed and checked',
            default => null,
        };

        return $why === null ? '' : ". Those from ads and newsletters get it from this server: $why";
    }

    /** @param array{site: Site, path: string, ...} $page */
    private static function addressOf(array $page): ?string
    {
        $uri = $page['path'] === Element::HOMEPAGE_URI ? '' : $page['path'];

        return Address::ofPage((int) $page['site']->id, $uri);
    }

    /**
     * @param array{site: Site, path: string, test: Test, isBelow: bool, versions: array<string, KnownVersion>} $page
     * @return string[]
     */
    private static function linesOf(array $page, bool $hideNames): array
    {
        ['site' => $site, 'path' => $path, 'test' => $test, 'isBelow' => $isBelow, 'versions' => $versions] = $page;
        $address = $path === Element::HOMEPAGE_URI ? '/' : "/$path";
        $of = ($isBelow ? 'below the page of test #' : 'test #') . $test->id;
        $name = $hideNames ? ucfirst($of) : "$address on {$site->handle} ($of)";
        $refused = array_diff(
            $versions[ReadyPagesService::ANY_VERSION]->notes['refused'] ?? [],
            // (Until others came with the same, it looked like their own)
            array_map(static fn(string $name) => "header $name", CommonHeaders::names(Craft::$app->getCache())),
        );
        unset($versions[ReadyPagesService::ANY_VERSION]);
        if ($versions === [] && $refused === []) {
            // (PageStore::FIRST_LIFE. Whoever comes to another address than the site's own isn't looked at.)
            $base = $hideNames ? '' : rtrim((string) $site->getBaseUrl(), '/');
            $at = $base === '' ? 'the site\'s own address' : $base;

            return ["- $name: no visitors at $at in the last hour, or since the last change to it"];
        }
        $lines = ["- $name:"];
        // (The original first)
        $order = array_fill_keys($test->getVersionKeys(), null);
        foreach (array_replace(array_intersect_key($order, $versions), $versions) as $label => $known) {
            $version = $label === Decision::UNCOUNTED ? 'Not in the test' : $test->getVersionLabel($label);
            $lines[] = "  - $version: " . self::stateOf($known, $hideNames);
        }
        $waitedFor = self::versionsWaitedFor($page);
        if ($waitedFor !== [] && count($waitedFor) < count(ReadyPagesService::versionsOf($test))) {
            $lines[] = '  - None of the versions is sent before all are ready, so that none loads faster than another';
        }
        $asked = array_map(static fn(KnownVersion $known) => $known->seen->asked(), array_values($versions));
        $asked = preg_grep(self::USUAL_QUESTIONS, array_unique(array_merge(...$asked)), PREG_GREP_INVERT) ?: [];
        if ($asked !== []) {
            $lines[] = '  - The page can look at these, so visitors share one only if all of them are the same: '
                . self::inWords($asked);
        }
        $secrets = array_map(static fn(KnownVersion $known) => $known->notes['secret'] ?? [], array_values($versions));
        $secrets = array_unique(array_merge(...$secrets));
        if ($refused !== [] || $secrets !== []) {
            $has = [...$refused, ...$secrets];
            $lines[] = '  - Made for each visitor who has: ' . self::inWords($has)
                . ($has === [self::SESSION] ? '' : ' (versionCacheIgnore can list what no page depends on)');
        }
        $atCloudflare = self::atCloudflare($page);

        return $atCloudflare === null ? $lines : [...$lines, "  - $atCloudflare"];
    }

    /** @param string[] $questions */
    private static function inWords(array $questions): string
    {
        return implode(', ', array_map(static fn(string $asked) => self::QUESTIONS[$asked] ?? $asked, $questions));
    }

    private static function stateOf(KnownVersion $known, bool $hideNames): string
    {
        $now = time();
        $ready = self::readyPagesOf($known);
        $paused = $known->seen->pausedAt($now);
        $problem = $known->notes['problem'] ?? null;
        $difference = $known->notes['difference'] ?? null;
        $visitors = array_map(static fn(array $page) => count($page['by']), $known->seen->pages());
        $said = array_filter([match (true) {
            $ready !== [] && !$known->isCurrent(Craft::$app->getCache()) => 'not ready: something on it changed',
            $ready !== [] => self::readyTill($ready, $now),
            $paused !== null => 'made for each visitor until ' . gmdate('H:i', $paused['until']) . ' UTC, as '
                . self::reason($paused['why']),
            $visitors !== [] => 'not ready yet: ' . self::many(max($visitors)) . ' so far got the same',
            default => $problem === null ? 'not ready yet' : null,
        }]);
        if ($problem !== null && $problem !== ($paused['why'] ?? null)) {
            $said[] = ($problem === self::HAS_ERRORS ? '' : 'a visitor\'s page couldn\'t be kept, as ')
                . self::reason($problem);
        }
        if ($difference !== null && !$hideNames) {
            $said[] = "two visitors' pages differed after \"$difference\"";
        }

        return implode('; ', $said);
    }

    /** Visitors who got the same page. (No more than these are remembered.) */
    private static function many(int $visitors): string
    {
        return match ($visitors) {
            1 => '1 visitor',
            SeenPages::VISITORS_BY_CHANCE => "$visitors visitors or more",
            default => "$visitors visitors",
        };
    }

    /** @param non-empty-list<array{until: int, networks: string[]}> $ready */
    private static function readyTill(array $ready, int $now): string
    {
        $until = max(array_column($ready, 'until'));
        $time = gmdate('H:i', $until) . ' UTC';
        $isForAll = max(array_map(static fn(array $page) => count($page['networks']), $ready)) >= SeenPages::NETWORKS;

        return ($until > $now ? "ready until $time" : "was ready until $time, and is made again for the next visitor")
            . (count($ready) > 1 ? ' (' . count($ready) . ' pages: visitors get different ones)' : '')
            . ($isForAll ? '' : ', for the networks it was seen in (for all after three)');
    }

    /** @return list<array{until: int, networks: string[]}> Pages others get */
    private static function readyPagesOf(KnownVersion $known): array
    {
        return array_values(array_filter($known->seen->pages(), static fn(array $page) => $page['shared']));
    }

    /** @param string $why One of REASONS, some with a name: `cookie x` */
    private static function reason(string $why): string
    {
        [$what, $name] = explode(' ', $why, 2) + [1 => ''];
        $mayBeHarmless = in_array($what, ['call', 'ip'], true);

        return sprintf(self::REASONS[$what] ?? $why, $name)
            . ($mayBeHarmless ? " (if it's the same page for everyone, put `$what` in versionCacheIgnore)" : '');
    }
}
