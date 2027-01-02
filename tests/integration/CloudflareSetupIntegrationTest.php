<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\models\Site;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Api;
use livehand\abtestcraft\cloudflare\CloudflareException;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use Psr\Http\Message\RequestInterface;

/**
 * Adding the rules to a zone in Cloudflare, among its owner's own. (Its third rule: CloudflarePageListIntegrationTest.)
 */
class CloudflareSetupIntegrationTest extends Unit
{
    private const OWN_REWRITE = [
        'expression' => 'http.request.uri.path eq "/old"', 'action' => 'rewrite', 'enabled' => true,
        'action_parameters' => ['uri' => ['path' => ['value' => '/new']]],
    ];
    /** What README has recommended for a CDN that caches pages, and what mustn't be taken for one of ours */
    private const OWN_CACHE = [
        'expression' => 'http.cookie contains "_abtestcraft_on=1"', 'action' => 'set_cache_settings', 'enabled' => true,
        'action_parameters' => ['cache' => false],
    ];
    private const OWN_HEADER = [
        'expression' => 'true', 'action' => 'rewrite', 'enabled' => true,
        'action_parameters' => ['headers' => ['X-Site' => ['operation' => 'set', 'value' => 'example']]],
    ];

    private FakeCloudflare $cloudflare;
    /** @var \Closure[] */
    private array $restore = [];

    protected function _before(): void
    {
        $this->cloudflare = new FakeCloudflare();
        $transaction = Craft::$app->getDb()->beginTransaction();
        $this->restore[] = static fn() => $transaction->rollBack();
    }

    protected function _after(): void
    {
        foreach (array_reverse($this->restore) as $undo) {
            $undo();
        }
        $this->restore = [];
    }

    /** Cloudflare refuses an expression that's longer, or that uses its costly functions more than once */
    public function testTheRulesAreWithinCloudflaresLimits(): void
    {
        $others = array_map(static fn(int $i) => "SessionOfAnotherSite$i", range(1, 10));
        $pages = array_map(static fn(int $i) => "/a-page-with-a-long-name/number-$i", range(1, 300));
        $texts = [
            Rules::rewriteWhen(), Rules::rewriteWhen($others), Rules::rewriteTo(), Rules::cacheWhen(),
            NewVisitorRules::numberWhen('www.example.com', $pages), NewVisitorRules::numberTo(),
            NewVisitorRules::queryWhen(), NewVisitorRules::queryTo(),
        ];
        foreach ($texts as $text) {
            $this->assertLessThanOrEqual(4096, strlen($text));
            $plain = (string) preg_replace('/"[^"]*"/', '', $text);
            $this->assertStringNotContainsString('"', $plain);
            $this->assertSame(substr_count($plain, '('), substr_count($plain, ')'), $text);
            $this->assertLessThanOrEqual(1, substr_count($plain, 'wildcard_replace('));
            $this->assertStringNotContainsString('regex', $plain, 'Only on the larger plans');
        }

        // The cookies that keep a visitor on the server, whichever of the zone's sites adds the rule
        $session = Craft::$app->getConfig()->getGeneral()->phpSessionName;
        $this->assertContains($session, Rules::cookiesIn(Rules::rewriteWhen()));
        $this->assertEqualsCanonicalizing(
            [...Rules::personalCookies(), ...$others],
            Rules::cookiesIn(Rules::rewriteWhen([...$others, $session])),
        );
        $this->assertSame(Rules::rewriteWhen($others), Rules::rewriteWhen(array_reverse($others)));
    }

    public function testTheRulesGoAfterTheOwnersOwn(): void
    {
        $rewrite = $this->cloudflare->add(Setup::REWRITE, self::OWN_REWRITE);
        $cache = $this->cloudflare->add(Setup::CACHE, self::OWN_CACHE);
        $before = $this->cloudflare->rules;

        self::assertSame(['example.com', null], $this->asker()->connect('www.example.com'));

        // (The last is the third, which is off without any pages)
        self::assertSame([$rewrite, 'rule3', 'rule6'], $this->cloudflare->ids(Setup::REWRITE));
        self::assertSame([$cache, 'rule4'], $this->cloudflare->ids(Setup::CACHE));
        self::assertSame(['rule5'], $this->cloudflare->ids(Setup::HEADERS));
        self::assertSame($before[Setup::REWRITE][0], $this->cloudflare->rules[Setup::REWRITE][0]);
        self::assertSame($before[Setup::CACHE][0], $this->cloudflare->rules[Setup::CACHE][0]);
        $this->assertHasTheRules('www.example.com');
    }

    /** Only that host: another site in the zone is asked for by itself */
    public function testTheHostIsConnectedOnceItsRulesAreIn(): void
    {
        $this->cloudflare->readOnly = [Setup::CACHE];
        $this->problem(fn() => $this->asker()->connect('www.example.com'));
        self::assertNull(Connection::since('www.example.com'));

        $this->cloudflare->readOnly = [];
        $this->asker()->connect('www.example.com');

        self::assertEqualsWithDelta(time(), Connection::since('www.example.com'), 5);
        self::assertNull(Connection::since('example.com'));

        $long = str_repeat('a', 60) . '.' . str_repeat('b', 60) . '.example.com';
        $this->asker()->connect($long);
        self::assertNotNull(Connection::since($long), 'Longer than there is room for');
        Connection::end($long);
        self::assertNull(Connection::since($long));
        self::assertNotNull(Connection::since('www.example.com'));
    }

    public function testAZoneWithoutAnyRulesYet(): void
    {
        $this->asker()->connect('example.com');

        $this->assertHasTheRules();
        self::assertSame([
            ...array_fill(0, 3, 'POST /zones/zone-example.com/rulesets'),
            'POST /zones/zone-example.com/rulesets/set-' . Setup::REWRITE . '/rules',
        ], $this->cloudflare->changes);
    }

    public function testAZoneWhoseRulesWereAllRemoved(): void
    {
        $this->cloudflare->rules = [Setup::REWRITE => [], Setup::CACHE => [], Setup::HEADERS => []];

        $this->asker()->connect('example.com');

        $this->assertHasTheRules();
    }

    public function testASecondTimeChangesNothing(): void
    {
        $this->asker()->connect('example.com');
        $this->cloudflare->changes = [];

        $this->asker()->connect('example.com');

        self::assertSame([], $this->cloudflare->changes);
    }

    /** Two administrators, each with the settings page open: both find no rules there */
    public function testWhoeverConnectsAtTheSameMomentDoesntAddThemAgain(): void
    {
        $said = null;
        $this->cloudflare->before = function (RequestInterface $request) use (&$said): ?Response {
            if ($said === null && $request->getMethod() === 'POST') {
                $said = [];
                foreach (['connect', 'removeRules'] as $action) {
                    $said[] = $this->problem(fn() => $this->asker()->$action('example.com'));
                }
            }

            return null;
        };

        self::assertSame(['example.com', null], $this->asker()->connect('example.com'));

        $refused = 'Somebody else is changing ABTestCraft’s rules at Cloudflare right now. Try again in a minute.';
        self::assertSame([$refused, $refused], $said);
        $this->assertHasTheRules();
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE));
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        // Whoever only had to wait finds them there
        $this->cloudflare->changes = [];
        self::assertSame(['example.com', null], $this->asker()->connect('example.com'));
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testARuleThatIsOffChangedOrNotTheLastIsPutRight(): void
    {
        $changes = [
            static fn(array $rule) => ['enabled' => false] + $rule,
            static fn(array $rule) => ['expression' => $rule['expression'] . ' and http.host eq "x"'] + $rule,
            static fn(array $rule) => ['action_parameters' => $rule['action_parameters'] + ['extra' => 1]] + $rule,
        ];
        $phases = [
            Setup::REWRITE => self::OWN_REWRITE, Setup::CACHE => self::OWN_CACHE, Setup::HEADERS => self::OWN_HEADER,
        ];
        foreach ($phases as $phase => $own) {
            foreach ($changes as $change) {
                $this->cloudflare = new FakeCloudflare();
                $this->asker()->connect('example.com');
                $this->cloudflare->rules[$phase][0] = $change($this->cloudflare->rules[$phase][0]);
                $ids = $this->cloudflare->ids($phase);
                $this->asker()->connect('example.com');
                self::assertEqualsCanonicalizing($ids, $this->cloudflare->ids($phase));
                $this->assertHasTheRules();
            }
            $later = $this->cloudflare->add($phase, $own);
            $this->asker()->connect('example.com');
            self::assertSame($later, $this->cloudflare->ids($phase)[0], 'Moved after the later rule');
            self::assertCount(count($ids) + 1, $this->cloudflare->ids($phase));
            $this->assertHasTheRules();
        }
    }

    public function testOneOfTwoCopiesOfARuleGoes(): void
    {
        $this->asker()->connect('example.com');
        [, $third] = $this->cloudflare->ids(Setup::REWRITE);
        $own = $this->cloudflare->add(Setup::REWRITE, self::OWN_REWRITE);
        $again = $this->cloudflare->add(Setup::REWRITE, Rules::rewrite());

        $this->asker()->connect('example.com');

        self::assertSame([$own, $again, $third], $this->cloudflare->ids(Setup::REWRITE));
    }

    public function testASiteInTheSameZoneWithAnotherSessionCookie(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $original = $general->phpSessionName;
        try {
            $this->asker()->connect('example.com');
            $general->phpSessionName = 'ShopSession';
            $this->asker()->connect('shop.example.com');
            // (The third is off, for either)
            [$id] = $this->cloudflare->active(Setup::REWRITE);
            $rule = array_column($this->cloudflare->rules[Setup::REWRITE], 'expression', 'id')[$id];
            self::assertStringContainsString("not http.cookie contains \"$original=\"", $rule);
            self::assertStringContainsString('not http.cookie contains "ShopSession="', $rule);
            self::assertCount(1, $this->cloudflare->active(Setup::REWRITE));

            // Neither takes the other's away again
            $this->cloudflare->changes = [];
            $this->asker()->connect('shop.example.com');
            $general->phpSessionName = $original;
            $this->asker()->connect('example.com');
            self::assertSame([], $this->cloudflare->changes);
        } finally {
            $general->phpSessionName = $original;
        }
    }

    public function testRemovingLeavesTheOwnersOwn(): void
    {
        $rewrite = $this->cloudflare->add(Setup::REWRITE, self::OWN_REWRITE);
        $cache = $this->cloudflare->add(Setup::CACHE, self::OWN_CACHE);
        $header = $this->cloudflare->add(Setup::HEADERS, self::OWN_HEADER);
        $this->asker()->connect('www.example.com');

        self::assertSame(['example.com', null], $this->remove('www.example.com'));

        self::assertSame([$rewrite], $this->cloudflare->ids(Setup::REWRITE));
        self::assertSame([$cache], $this->cloudflare->ids(Setup::CACHE));
        self::assertSame([$header], $this->cloudflare->ids(Setup::HEADERS));
        $this->cloudflare->changes = [];
        $this->remove('www.example.com');
        self::assertSame([], $this->cloudflare->changes);
    }

    /** An owner whose rule would mix up our copies can leave them out of it, by the same names our rules use */
    public function testARuleThatLeavesOurCopiesAloneIsTheOwners(): void
    {
        $not = 'not starts_with(http.request.uri.query, "__abtc=") and not http.cookie contains "_abtestcraft_copy="';
        $own = [
            Setup::REWRITE => ['expression' => $not] + self::OWN_REWRITE,
            Setup::CACHE => ['expression' => "http.host eq \"example.com\" and $not"] + self::OWN_CACHE,
        ];
        foreach ($own as $phase => $rule) {
            $first = $this->cloudflare->add($phase, $rule);
            $this->asker()->connect('example.com');
            $last = $this->cloudflare->add($phase, $rule);
            $before = $this->cloudflare->rules[$phase];

            $this->asker()->connect('example.com');
            self::assertCount(count($before), $this->cloudflare->rules[$phase]);
            $this->assertHasTheRules();
            $this->remove('example.com');

            self::assertSame([$first, $last], $this->cloudflare->ids($phase));
            self::assertSame([$before[0], end($before)], $this->cloudflare->rules[$phase]);
        }
    }

    /** Pasted into Cloudflare's own form, which has its own ideas about spaces and brackets, and no description */
    public function testRulesAddedByHandAreOurs(): void
    {
        $rewrite = ['description' => 'Rule 1', 'expression' => Rules::rewriteWhen()] + Rules::rewrite();
        $cache = ['description' => 'Rule 2', 'expression' => str_replace([' and ', '('], ["\n  and ", '(('], Rules::cacheWhen())];
        $fourth = ['description' => 'Rule 4'] + NewVisitorRules::query();
        $ids = [
            $this->cloudflare->add(Setup::REWRITE, $rewrite),
            $this->cloudflare->add(Setup::REWRITE, ['description' => 'Rule 3'] + NewVisitorRules::number('example.com', ['/a'])),
            $this->cloudflare->add(Setup::CACHE, $cache + Rules::cache()),
            $this->cloudflare->add(Setup::HEADERS, $fourth),
        ];
        $phases = [Setup::REWRITE, Setup::CACHE, Setup::HEADERS];

        $this->asker()->connect('example.com');
        self::assertSame($ids, array_merge(...array_map($this->cloudflare->ids(...), $phases)));
        $this->remove('example.com');

        self::assertSame([], array_merge(...array_map($this->cloudflare->ids(...), $phases)));
    }

    public function testATokenThatCanOnlySeeOnePhaseChangesNothing(): void
    {
        $this->cloudflare->hidden = [Setup::CACHE];

        $message = $this->problem(fn() => $this->asker()->connect('example.com'));

        self::assertStringContainsString('Cache Rules: Edit', $message);
        self::assertSame([], $this->cloudflare->changes);
        self::assertSame([], $this->cloudflare->rules);
    }

    /** @dataProvider refusals */
    public function testTheFirstTwoAreAddedOrNeither(\Closure $prepare, string $expected): void
    {
        $prepare($this->cloudflare);
        $before = $this->cloudflare->rules;

        $message = $this->problem(fn() => $this->asker()->connect('example.com'));

        self::assertStringContainsString($expected, $message);
        self::assertSame([], $this->cloudflare->changes);
        self::assertSame($before, $this->cloudflare->rules);
    }

    public static function refusals(): array
    {
        return [
            'no room for the second' => [
                static function (FakeCloudflare $cloudflare) {
                    $cloudflare->most = 2;
                    $cloudflare->add(Setup::CACHE, self::OWN_CACHE);
                    $cloudflare->add(Setup::CACHE, self::OWN_CACHE);
                },
                'The domain’s plan at Cloudflare allows 2 active Cache Rules, and there’s no room for another.',
            ],
            'the second can only be read' => [
                static fn(FakeCloudflare $cloudflare) => $cloudflare->readOnly = [Setup::CACHE],
                'Cache Rules: Edit',
            ],
        ];
    }

    /** Those for new visitors are more: the others do without them */
    public function testNoRoomForTheFourth(): void
    {
        $this->cloudflare->add(Setup::HEADERS, self::OWN_HEADER);
        $this->cloudflare->most = 1;

        [$zone, $problem] = $this->asker()->connect('example.com');

        self::assertSame('example.com', $zone);
        self::assertStringStartsWith('New visitors still get their first page from this server. ', $problem);
        self::assertStringContainsString('allows 1 active Request Header Transform Rules', $problem);
        self::assertCount(1, $this->cloudflare->ids(Setup::REWRITE), 'Both or neither');
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        self::assertNotNull(Connection::since('example.com'));
        self::assertNull(Connection::pages('example.com'));

        // Once there is
        $this->cloudflare->most = 2;
        self::assertSame(['example.com', null], $this->asker()->connect('example.com'));
        $this->assertHasTheRules();
        self::assertSame([], Connection::pages('example.com')['paths']);
    }

    public function testEachChangeIsTriedFirst(): void
    {
        $expected = [];
        foreach ([fn() => $this->asker()->connect('example.com'), fn() => $this->remove('example.com')] as $do) {
            $do();
            self::assertCount(4, $this->cloudflare->changes);
            self::assertSame($this->cloudflare->changes, $this->cloudflare->trials);
            $expected[] = $this->cloudflare->changes;
            [$this->cloudflare->changes, $this->cloudflare->trials] = [[], []];
        }
        self::assertStringStartsWith('POST ', $expected[0][0]);
        self::assertStringStartsWith('DELETE ', $expected[1][0]);
    }

    public function testAllOfThemAreRemovedOrNone(): void
    {
        $this->asker()->connect('example.com');
        $this->cloudflare->changes = [];
        $this->cloudflare->readOnly = [Setup::CACHE];

        $this->problem(fn() => $this->remove('example.com'));

        self::assertSame([], $this->cloudflare->changes);
        $this->assertHasTheRules();
    }

    public function testTheNearestDomainThatIsAZone(): void
    {
        $this->cloudflare = new FakeCloudflare(['example.co.uk' => 'active', 'shop.example.co.uk' => 'pending']);
        self::assertSame(['example.co.uk', null], $this->asker()->connect('eu.shop.example.co.uk:8443'));

        $message = $this->problem(fn() => $this->asker()->connect('www.example.org'));
        self::assertStringContainsString('no active domain for www.example.org', $message);
    }

    public function testProblemsAreExplainedWithoutTheToken(): void
    {
        $answers = [
            'Cloudflare refused this' => FakeCloudflare::error(403, 10000, 'Authentication error'),
            'has expired' => FakeCloudflare::error(401, 1000, 'The token has expired'),
            'Invalid request headers' => FakeCloudflare::error(400, 6003, 'Invalid request headers'),
            'too many requests' => FakeCloudflare::error(429, 971, 'Please wait'),
            'answered 502' => new Response(502, [], '<html>Bad gateway</html>'),
            'answered 400. A rule can’t do that' => FakeCloudflare::error(400, 20015, 'A rule can’t do that'),
            'allows 10 active Cache Rules, and there’s no room' => FakeCloudflare::error(
                400,
                50001,
                'exceeded the maximum number of rules in the phase http_request_cache_settings: 11 out of 10',
            ),
        ];
        foreach ($answers as $expected => $answer) {
            $this->cloudflare->before = static fn() => $answer;
            self::assertStringContainsString($expected, $this->problem(fn() => $this->asker()->connect('example.com')));
        }
        $this->cloudflare->before = static function (RequestInterface $request) {
            throw new ConnectException('Failed with ' . $request->getHeaderLine('Authorization'), $request);
        };
        self::assertStringContainsString(
            'Couldn’t reach Cloudflare',
            $this->problem(fn() => $this->asker()->connect('example.com')),
        );
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testEachHostIsCheckedWithATestedPageThatOpens(): void
    {
        $site = $this->siteAt('https://www.example.com/');
        $page = static fn(array $of) => new Entry($of + ['enabled' => true, 'postDate' => new \DateTime('-1 day')]);
        $pages = [
            $page(['uri' => 'off', 'enabled' => false]),
            $page(['uri' => 'later', 'postDate' => new \DateTime('+1 day')]),
            null,
            $page(['uri' => 'pricing']),
            $page(['uri' => 'contact']),
        ];
        $home = [$page(['uri' => Entry::HOMEPAGE_URI])];
        $expected = ['/pricing' => $pages, '/' => array_slice($pages, 0, 3), '/?' => $home, '/!' => []];
        foreach ($expected as $path => $tested) {
            $this->haveRunningTests($tested, (int) $site->id);
            self::assertSame('https://www.example.com' . rtrim($path, '?!'), Setup::hosts()['www.example.com'], $path);
        }
    }

    public function testASiteThatIsSwitchedOffHasNothingToCheck(): void
    {
        $this->siteAt('https://www.example.com/');
        // As Craft has one: known in the control panel and the console, and not to visitors
        $request = Craft::$app->getRequest();
        $this->restore[] = static fn() => Craft::$app->set('request', $request);
        Craft::$app->set('request', new \craft\console\Request());
        $sites = Craft::$app->getSites();
        $known = new \ReflectionProperty($sites, '_allSitesById');
        $was = $known->getValue($sites);
        $this->restore[] = static fn() => $known->setValue($sites, $was);
        $later = new Site(['id' => 9999, 'handle' => 'later', 'language' => 'de', 'hasUrls' => true, 'enabled' => false]);
        $later->setBaseUrl('https://later.example.com/');
        $known->setValue($sites, $was + [$later->id => $later]);
        self::assertSame('https://later.example.com/preise', Address::ofPage($later->id, 'preise'));

        $page = new Entry(['uri' => 'preise', 'enabled' => true, 'postDate' => new \DateTime('-1 day')]);
        $this->haveRunningTests([$page], $later->id);

        self::assertArrayNotHasKey('later.example.com', Setup::hosts());
        self::assertArrayHasKey('www.example.com', Setup::hosts());
    }

    /** With a slash at the end or without: both are the page, and a cookie is for one of them */
    public function testTheAddressAVisitorIsAt(): void
    {
        $site = $this->siteAt('https://www.example.com/nl/');
        $request = Craft::$app->getRequest();
        $host = $request->getHostInfo();
        $this->restore[] = static fn() => $request->setHostInfo($host);
        $visited = static fn(string $url) => Address::visited((int) $site->id, 'pricing', $url);
        $page = 'https://www.example.com/nl/pricing';

        $request->setHostInfo('https://www.example.com');
        self::assertSame([$page, "$page/"], [$visited("$page?utm_source=x"), $visited('/nl/pricing/')]);
        foreach (['/nl/%70ricing', '/nl/pricing//', '/pricing', '/nl/pricing/team', '/index.php/nl/pricing'] as $other) {
            self::assertNull($visited($other), $other);
        }

        $request->setHostInfo('https://other.example.com');
        self::assertNull($visited('/nl/pricing'));
        self::assertNull($visited($page), 'Whatever the address says');
    }

    /** @dataProvider addresses */
    public function testTheAddressOfAPage(?string $expected, string $base, string $page): void
    {
        $site = $this->siteAt($base);

        self::assertSame($expected, Address::ofPage((int) $site->id, $page));
    }

    public static function addresses(): array
    {
        return [
            ['https://www.example.com/pricing', 'https://www.example.com/', 'pricing'],
            ['https://www.example.com/', 'https://www.example.com/', ''],
            ['https://www.example.com/', 'https://WWW.Example.com', ''],
            ['https://www.example.com:8443/nl/prijzen/zakelijk', 'https://www.example.com:8443/nl/', 'prijzen/zakelijk'],
            ['https://www.example.com/caf%C3%A9', 'https://www.example.com/', 'café'],
            'six levels' => ['https://www.example.com/a/b/c/d/e/f', 'https://www.example.com/', 'a/b/c/d/e/f'],
            'seven' => [null, 'https://www.example.com/', 'a/b/c/d/e/f/g'],
            'a host only the request knows' => [null, '/', 'pricing'],
            'no scheme' => [null, '//www.example.com/', 'pricing'],
            'an address the rule can’t hold' => [null, 'https://www.example.com/', 'a;b'],
        ];
    }

    public function testAHostThatOnlyTheRequestKnowsGetsNone(): void
    {
        $site = $this->siteAt('/');
        $request = Craft::$app->getRequest();
        $was = $request->isWebAliasSetDynamically;
        $this->restore[] = static fn() => $request->isWebAliasSetDynamically = $was;
        $request->isWebAliasSetDynamically = true;
        $general = Craft::$app->getConfig()->getGeneral();
        $aliases = $general->aliases;
        $this->restore[] = static fn() => $general->aliases = $aliases;
        $general->aliases = ['@abtcTest' => '@web', '@abtcFixed' => 'https://www.example.com'] + $aliases;
        Craft::setAlias('@abtcTest', 'https://www.example.com');
        Craft::setAlias('@abtcFixed', 'https://www.example.com');
        putenv('ABTC_TEST_URL=@web');
        try {
            foreach (['@web/', '$ABTC_TEST_URL/', '@abtcTest/'] as $base) {
                $site->setBaseUrl($base);
                self::assertNull(Address::ofPage((int) $site->id, 'pricing'), $base);
            }
            $site->setBaseUrl('@abtcFixed/');
            self::assertSame('https://www.example.com/pricing', Address::ofPage((int) $site->id, 'pricing'));
        } finally {
            putenv('ABTC_TEST_URL');
            // Craft 5.0.0 can't take an alias away with setAlias(…, null)
            unset(Craft::$aliases['@abtcTest'], Craft::$aliases['@abtcFixed']);
        }
    }

    /** Copies are made of ready pages, so connecting switches those on, where the site's settings can change */
    public function testReadyPagesAreSwitchedOnWhereTheyCanBe(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $general = Craft::$app->getConfig()->getGeneral();
        $config = Craft::$app->getProjectConfig();
        $key = 'plugins.abtestcraft.settings';
        $was = [$settings->versionCache, $general->allowAdminChanges, $config->get($key)];
        $this->restore[] = static function () use ($settings, $general, $config, $key, $was) {
            [$settings->versionCache, $general->allowAdminChanges] = [$was[0], true];
            $config->set($key, $was[2]);
            $general->allowAdminChanges = $was[1];
        };
        [$settings->versionCache, $general->allowAdminChanges] = [false, false];
        self::assertFalse(Setup::keepPagesReady());
        self::assertSame($was[2], $config->get($key));

        $general->allowAdminChanges = true;
        self::assertTrue(Setup::keepPagesReady());
        self::assertTrue($settings->versionCache);
        self::assertEquals(['versionCache' => true] + (array) $was[2], $config->get($key), 'The others stay as they are');
    }

    /** The primary site with another base URL, until the test is over; the other sites have none */
    private function siteAt(string $base): Site
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $was = [$general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls];
        $this->restore[] = static fn() => [$general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls] = $was;
        [$general->omitScriptNameInUrls, $general->addTrailingSlashesToUrls] = [true, false];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $theirs = $site->getBaseUrl(false);
            $this->restore[] = static fn() => $site->setBaseUrl($theirs);
            $site->setBaseUrl($site->primary ? $base : null);
        }

        return Craft::$app->getSites()->getPrimarySite();
    }

    /** @param array<Entry|null> $pages The tested pages, one for each test */
    private function haveRunningTests(array $pages, int $siteId): void
    {
        $plugin = ABTestCraft::getInstance();
        $was = $plugin->tests;
        $this->restore[] = static fn() => $plugin->set('tests', $was);
        $plugin->set('tests', new class ($pages, $siteId) extends TestsService {
            public function __construct(private readonly array $pages, private readonly int $siteId)
            {
                parent::__construct();
            }

            public function getActiveTests(int|string|null $siteId = null): array
            {
                return array_map(fn(?Entry $page) => new class ($page, $this->siteId) extends Test {
                    public function __construct(private readonly ?Entry $page, int $siteId)
                    {
                        parent::__construct(['siteId' => $siteId]);
                    }

                    public function getControlEntry(): ?Entry
                    {
                        return $this->page;
                    }
                }, $this->pages);
            }
        });
    }

    /**
     * As the buttons do
     *
     * @return array{0: string, 1: null}
     */
    private function remove(string $host): array
    {
        Connection::end($host);

        return $this->asker()->removeRules($host);
    }

    private function asker(): Setup
    {
        return new Setup(new Api(FakeCloudflare::TOKEN, $this->cloudflare->client()));
    }

    private function problem(\Closure $work): string
    {
        try {
            $work();
        } catch (CloudflareException $e) {
            self::assertStringNotContainsString(FakeCloudflare::TOKEN, (string) $e);

            return $e->getMessage();
        }
        self::fail('Nothing went wrong');
    }

    /** ... for a site without any tested pages, after the owner's */
    private function assertHasTheRules(string $host = 'example.com'): void
    {
        $rules = [
            Setup::REWRITE => [Rules::rewrite(), NewVisitorRules::number($host, [])],
            Setup::CACHE => [Rules::cache()],
            Setup::HEADERS => [NewVisitorRules::query()],
        ];
        foreach ($rules as $phase => $expected) {
            // (In any order: no two of them are for the same visitor)
            $last = array_column(array_slice($this->cloudflare->rules[$phase], -count($expected)), null, 'description');
            foreach ($expected as $rule) {
                self::assertEquals($rule, array_intersect_key($last[$rule['description']] ?? [], $rule));
            }
        }
        self::assertSame([], preg_grep('/^PUT/', $this->cloudflare->changes), 'That replaces the owner’s rules');
    }
}
