<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * What a site visitor gets: real HTTP requests to the front end of a running
 * Craft site (which shares this suite's database), checking the page shown,
 * cookies, cache headers, conversion tracking, served winners, bots and
 * consent.
 *
 * Needs ABTESTCRAFT_TEST_SITE_URL (in tests/.env) pointing at the site, and the
 * "Pages" section that tests/ci/seed.php creates (pages/{slug}, template
 * _page). Skipped otherwise. tests/ci/setup-site.sh sets both up.
 */
class FrontEndIntegrationTest extends Unit
{
    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 '
        . '(KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    private const MOBILE_ONLY = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];

    private string $baseUrl;

    /** @var array<string, Entry> */
    private array $pages = [];

    /** @var int[] Guides pages a test made */
    private array $guidePageIds = [];

    /** @var int[] */
    private array $testIds = [];

    private ?string $configFile = null;

    protected function _before(): void
    {
        $url = App::env('ABTESTCRAFT_TEST_SITE_URL');
        if (!$url) {
            $this->markTestSkipped('Set ABTESTCRAFT_TEST_SITE_URL to run the front-end tests (see tests/ci/setup-site.sh)');
        }
        $this->baseUrl = rtrim((string) $url, '/');

        foreach (['original-page', 'variant-page', 'contact'] as $slug) {
            $entry = Entry::find()->section('pages')->slug($slug)->status(null)->one();
            if (!$entry) {
                $this->markTestSkipped('Needs the Pages section from tests/ci/seed.php');
            }
            $this->pages[$slug] = $entry;
        }

        // Another test on the original page would take over its requests
        $others = TestRecord::find()->where(['controlEntryId' => $this->pages['original-page']->id])->count();
        $this->assertSame(0, (int) $others, 'No other tests on the original page');
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_visitor_goals}}', ['testId' => $id])->execute();
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_segment_stats}}', ['testId' => $id])->execute();
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        if ($this->configFile !== null) {
            @unlink($this->configFile);
        }
        foreach (array_reverse($this->guidePageIds) as $id) {
            $guide = Entry::find()->id($id)->status(null)->one();
            if ($guide) {
                Craft::$app->getElements()->deleteElement($guide, true);
            }
        }
        // Variant drafts made by the same-page tests
        if (isset($this->pages['original-page'])) {
            foreach (Entry::find()->draftOf($this->pages['original-page']->id)->status(null)->all() as $draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
        }
    }

    // ========================================
    // Running tests
    // ========================================

    public function testOverlappingFirstVisitsFromTheSameFormBrowserShareAnAssignment(): void
    {
        $this->useSiteConfig(['requireConsent' => true]);
        $test = $this->createTest();
        $session = fn() => $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['X-Requested-With: XMLHttpRequest']);
        $choice = ['_abtestcraft_consent' => '1', '_abtestcraft_first' => (string) time()];
        $cookies = $session()['cookies'] + $choice;
        $visit = fn(array $jar) => $this->get('/pages/original-page', $jar)['cookies']['_abtestcraft_vid'] ?? null;

        // Both requests left before Set-Cookie from either response reached the browser.
        $id = $visit($cookies);
        $this->assertNotNull($id);
        $this->assertTrue($id === $visit($cookies), 'Same browser got two visitor IDs');
        $this->assertSame(1, $this->visitorCount($test));
        $this->assertFalse($id === $visit($session()['cookies'] + $choice), 'Different browsers, same first second');
        $this->assertSame(2, $this->visitorCount($test));
        $this->assertFalse($visit($choice) === $visit($choice), 'The timestamp alone must never link visitors');

        $this->get('/pages/original-page', ['_abtestcraft_consent' => '0', '_abtestcraft_vid' => $id] + $cookies);
        $this->assertFalse($id === $visit($cookies), 'Consent withdrawal must break the link immediately');
    }

    public function testAVisitorIsAssignedAndKeepsTheirVersion(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        $response = $this->get('/pages/original-page');
        $this->assertSame(200, $response['status']);
        $this->assertSame('Variant page', $this->title($response), 'The variant replaces the original');
        $this->assertPrivate($response);
        $this->assertSame($this->cookieFor($test, 'variant'), $response['cookies']["_abtestcraft_{$test->siteId}_{$test->handle}"] ?? null);
        $this->assertSame('1', $response['cookies']['_abtestcraft_on'] ?? null);
        $visitorId = $response['cookies']['_abtestcraft_vid'] ?? null;
        $this->assertNotNull($visitorId, 'Visitor ID cookie');
        $this->assertStringContainsString('"testHandle":"' . $test->handle . '"', $response['body'], 'Tracking script');
        $this->assertStringContainsString('"variant":"variant"', $response['body']);

        // Coming back: same version, no new assignment, and the cookies' time starts again (R20-JL-2)
        for ($i = 0; $i < 3; $i++) {
            $again = $this->get('/pages/original-page', $response['cookies']);
            $this->assertSame('Variant page', $this->title($again));
            $this->assertSame($visitorId, $again['newCookies']['_abtestcraft_vid'] ?? null, 'The same visitor ID');
            $this->assertSame(
                $this->cookieFor($test, 'variant'),
                $again['newCookies']["_abtestcraft_{$test->siteId}_{$test->handle}"] ?? null
            );
        }

        $this->assertSame(1, $this->visitorCount($test), 'Counted once');
        $this->assertSame('variant', (new Query())->select(['variant'])->from('{{%abtestcraft_visitors}}')
            ->where(['testId' => $test->id, 'visitorId' => $visitorId])->scalar());
        $this->assertSame(['control' => 0, 'variant' => 1], $this->dailyVisitors($test));
    }

    /**
     * R14-C3: a visitor without a visitor ID (it expired, or was cleared) was linked to whatever version their test
     * cookie named, without checking the cookie was from this test, or that the version still gets visitors. A
     * cookie from a deleted test whose handle was reused skipped the split, and a version the guardrail switched off
     * gained visitors.
     */
    public function testAVisitorWithoutAnIdIsLinkedOnlyToThisTestsLiveVersions(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";

        // A cookie from a deleted test with the same handle
        $stranger = $this->get('/pages/original-page', [$cookie => 'control.0123456789ab']);
        $this->assertSame('Variant page', $this->title($stranger), 'Split as a new visitor');
        $this->assertSame($this->cookieFor($test, 'variant'), $stranger['newCookies'][$cookie] ?? null);
        $this->assertSame(['control' => 0, 'variant' => 1], $this->dailyVisitors($test));

        // This test's cookie, for a version the guardrail has switched off
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $test->getFirstVariant()->disabledAt = new \DateTime();
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $switchedOff = $this->get('/pages/original-page', [$cookie => $this->cookieFor($test, 'variant')]);
        $this->assertSame('Original page', $this->title($switchedOff));
        $this->assertSame(['control' => 1, 'variant' => 1], $this->dailyVisitors($test), 'Counted for the original');
    }

    /**
     * R17-JC-1: a cookie from before 1.10.0 has no code, and 1.9.0 never renewed the visitor ID, so it often expired
     * first. Those visitors were split again after the update, and many saw the other version.
     */
    public function testAVisitorFromBeforeTheUpdateKeepsTheirVersion(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";
        $where = ['track' => 'plugin:abtestcraft', 'name' => 'm261210_000001_orders_revenue_index'];
        $applied = (new Query())->select(['applyTime'])->from(Table::MIGRATIONS)->where($where)->scalar();
        $this->assertNotFalse($applied, 'The 1.10.0 migration has run');
        try {
            // The test was running before the site updated
            Db::update(Table::MIGRATIONS, ['applyTime' => Db::prepareDateForDb(new \DateTime('+1 day'))], $where, [], false);
            $before = $this->get('/pages/original-page', [$cookie => 'control']);
            $this->assertSame('Original page', $this->title($before), 'Keeps the version they saw');
            $this->assertSame($this->cookieFor($test, 'control'), $before['newCookies'][$cookie] ?? null);
            $this->assertSame(['control' => 1, 'variant' => 0], $this->dailyVisitors($test));

            // A test created since: a cookie without a code isn't its own
            Db::update(Table::MIGRATIONS, ['applyTime' => Db::prepareDateForDb(new \DateTime('-1 day'))], $where, [], false);
            $since = $this->get('/pages/original-page', [$cookie => 'control']);
            $this->assertSame('Variant page', $this->title($since), 'Split as a new visitor');
            $this->assertSame(['control' => 1, 'variant' => 1], $this->dailyVisitors($test));
        } finally {
            Db::update(Table::MIGRATIONS, ['applyTime' => $applied], $where, [], false);
        }
    }

    public function testTheOriginalIsShownToItsVisitors(): void
    {
        $test = $this->createTest(['trafficSplit' => 0]);

        $response = $this->get('/pages/original-page');
        $this->assertSame('Original page', $this->title($response));
        $this->assertSame($this->cookieFor($test, 'control'), $response['cookies']["_abtestcraft_{$test->siteId}_{$test->handle}"] ?? null);
        $this->assertSame(['control' => 1, 'variant' => 0], $this->dailyVisitors($test));
    }

    public function testVisitorsAreSplitBetweenBothVersions(): void
    {
        $test = $this->createTest(['trafficSplit' => 50]);

        $titles = [];
        for ($i = 0; $i < 30; $i++) {
            $titles[] = $this->title($this->get('/pages/original-page'));
        }

        // All 30 the same by chance: about 1 in 500 million
        $this->assertEqualsCanonicalizing(['Original page', 'Variant page'], array_values(array_unique($titles)));
        $this->assertSame(30, $this->visitorCount($test));
    }

    /**
     * Craft's `{% cache %}` blocks are stored by URL, and both versions share
     * the original's URL: on a tested page they're rendered for each visitor
     * (the template's #page-cached copy of the title is in one)
     */
    public function testCacheBlocksShowEachVisitorTheirOwnVersion(): void
    {
        $this->createTest(['trafficSplit' => 50]);

        $seen = [];
        for ($i = 0; $i < 20; $i++) {
            $response = $this->get('/pages/original-page');
            $this->assertMatchesRegularExpression('#<p id="page-cached">(.*?)</p>#', $response['body']);
            preg_match('#<p id="page-cached">(.*?)</p>#', $response['body'], $match);
            $title = $this->title($response);
            $this->assertSame($title, html_entity_decode($match[1]), 'The cached block shows the visitor\'s own version');
            $seen[$title] = true;
        }
        // All 20 the same by chance: about 1 in 500,000
        $this->assertCount(2, $seen, 'Both versions were shown');
    }

    public function testConversionsAreCountedOncePerVisitor(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookies = $this->get('/pages/original-page')['cookies'];

        $result = $this->post('/actions/abtestcraft/track/convert', ['testHandle' => $test->handle, 'conversionType' => 'phone'], $cookies);
        $this->assertTrue($result['json']['success'] ?? null, 'Phone click counted');
        $result = $this->post('/actions/abtestcraft/track/convert', ['testHandle' => $test->handle, 'conversionType' => 'phone'], $cookies);
        $this->assertSame(1, $this->convertedVisitors($test, 'phone'), 'A second click by the same visitor counts once');

        // Someone who was never assigned can't convert, and gets no cookie
        $stranger = $this->post('/actions/abtestcraft/track/convert', ['testHandle' => $test->handle, 'conversionType' => 'phone']);
        $this->assertFalse($stranger['json']['success'] ?? null);
        $this->assertArrayNotHasKey('_abtestcraft_vid', $stranger['newCookies']);

        // Unknown goal types are refused
        $bad = $this->post('/actions/abtestcraft/track/convert', ['testHandle' => $test->handle, 'conversionType' => 'nope'], $cookies);
        $this->assertFalse($bad['json']['success'] ?? null);

        $this->assertSame(1, $this->convertedVisitors($test, 'phone'));
    }

    /**
     * R21-JP-1: Craft runs a job queued during a site request from that request's own page. The winner found in a
     * tracking request had no page, so its email waited until someone opened the control panel
     */
    public function testAnEmailDecidedByAConversionDoesntWait(): void
    {
        $this->useSiteConfig(['notificationEmails' => 'smoke@example.com']);
        $test = $this->createTest(['trafficSplit' => 100]);
        $start = new DateTime('-20 days');
        Db::update('{{%abtestcraft_tests}}', ['startedAt' => Db::prepareDateForDb($start)], ['id' => $test->id]);
        foreach ([Test::VARIANT_CONTROL => 5000, Test::VARIANT_VARIANT => 6000] as $version => $converted) {
            foreach ([null, Goal::TYPE_PHONE] as $goalType) {
                $stats = new DailyStatsRecord();
                $stats->setAttributes([
                    'testId' => $test->id,
                    'date' => (clone $start)->modify('+1 day')->format('Y-m-d'),
                    'variant' => $version,
                    'goalType' => $goalType,
                    'impressions' => $goalType === null ? 50000 : 0,
                    'visitors' => $goalType === null ? 50000 : 0,
                    'conversions' => $converted,
                    'convertedVisitors' => $converted,
                ], false);
                $stats->save(false);
            }
        }
        $cookies = $this->get('/pages/original-page')['cookies'];
        $waiting = fn(): array => (new Query())->select(['id'])->from(Table::QUEUE)
            ->where(['like', 'description', 'ABTestCraft email'])->column();
        $before = $waiting();

        try {
            $conversion = ['testHandle' => $test->handle, 'conversionType' => 'phone'];
            $this->assertTrue($this->post('/actions/abtestcraft/track/convert', $conversion, $cookies)['json']['success'] ?? null);
            $decided = fn() => (new Query())->select(['significanceNotifiedAt'])->from('{{%abtestcraft_tests}}')
                ->where(['id' => $test->id])->scalar();
            $this->assertNotEmpty($decided(), 'The conversion found the winner');
            for ($i = 0; $i < 20 && array_diff($waiting(), $before) !== []; $i++) {
                usleep(250000);
            }
            $this->assertSame([], array_values(array_diff($waiting(), $before)), 'Its email is sent by that request');
        } finally {
            Db::delete(Table::QUEUE, ['id' => array_diff($waiting(), $before)]);
            ABTestCraft::getInstance()->state->delete('emailDeliveryFailure');
        }
    }

    public function testPagesRunTheQueueThemselvesUnlessNobodyRunsTheirScripts(): void
    {
        $runs = fn(bool ...$request): bool => \livehand\abtestcraft\helpers\QueuedJobs::isRunByPage(...$request);
        $this->assertTrue($runs(true, true, false, false), 'A page a visitor sees');
        $this->assertTrue($runs(true, false, false, true), 'A control panel page');
        $this->assertFalse($runs(true, true, false, true), 'A page sent to a bot');
        $this->assertFalse($runs(false, true, false, false), 'JSON, or a redirect');
        $this->assertFalse($runs(true, true, true, false), 'Part of a page');
    }

    public function testPageVisitGoals(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookies = $this->get('/pages/original-page')['cookies'];

        $other = $this->post('/actions/abtestcraft/track/page', ['url' => $this->baseUrl . '/pages/variant-page'], $cookies);
        $this->assertSame(0, $this->convertedVisitors($test, 'page'), 'Another page is not the goal');

        $result = $this->post('/actions/abtestcraft/track/page', ['url' => $this->baseUrl . '/pages/contact?from=menu'], $cookies);
        $this->assertTrue($result['json']['success'] ?? null);
        $this->assertSame(1, $this->convertedVisitors($test, 'page'), 'Visiting the goal page counts');
        $this->assertTrue($other['json']['success'] ?? null);
    }

    /**
     * The page-visit beacon is sent on every page view, so it has its own, higher limit: someone reading more
     * than ten pages a minute still has the goal page counted. Conversions keep the conversion limit.
     */
    public function testPageVisitsHaveTheirOwnRateLimit(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookies = $this->get('/pages/original-page')['cookies'];

        for ($i = 0; $i < 12; $i++) {
            $this->post('/actions/abtestcraft/track/page', ['url' => $this->baseUrl . '/pages/variant-page'], $cookies);
        }
        $result = $this->post('/actions/abtestcraft/track/page', ['url' => $this->baseUrl . '/pages/contact'], $cookies);
        $this->assertTrue($result['json']['success'] ?? null, (string) json_encode($result['json']));
        $this->assertSame(1, $this->convertedVisitors($test, 'page'), 'The 13th page view of the minute still counts');

        // The conversion limit (10 a minute by default) is separate and unchanged
        $conversion = ['testHandle' => $test->handle, 'conversionType' => 'phone'];
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($this->post('/actions/abtestcraft/track/convert', $conversion, $cookies)['json']['success'] ?? null);
        }
        $limited = $this->post('/actions/abtestcraft/track/convert', $conversion, $cookies);
        $this->assertSame('Rate limited', $limited['json']['error'] ?? null);
    }

    /**
     * With every conversion counted, the page script is told to send repeats on the same page too
     */
    /**
     * The conversion limit can't be dodged with made-up proxy headers
     * (CF-Connecting-IP, or X-Forwarded-For and Client-IP, which Craft trusts
     * from any host by default: a new one each time, or one too long to
     * store), and still applies to a test with a very long handle
     */
    public function testTheConversionLimitHoldsWhateverTheRequestSays(): void
    {
        foreach ([
            [null, fn(int $i) => ["CF-Connecting-IP: 203.0.113.{$i}"]],
            [null, fn() => ['CF-Connecting-IP: ' . str_repeat('1', 250)]],
            [null, fn(int $i) => ["X-Forwarded-For: 198.51.100.{$i}", "Client-IP: 192.0.2.{$i}"]],
            ['long' . str_repeat('h', 246), fn() => []],
        ] as [$handle, $headers]) {
            // One running test on the page at a time
            $test = $this->createTest(array_filter(['trafficSplit' => 100, 'handle' => $handle]));
            $cookies = $this->get('/pages/original-page')['cookies'];
            $conversion = ['testHandle' => $test->handle, 'conversionType' => 'phone'];
            for ($i = 0; $i < 10; $i++) {
                $result = $this->post('/actions/abtestcraft/track/convert', $conversion, $cookies, $headers($i));
                $this->assertTrue($result['json']['success'] ?? null, (string) json_encode($result['json']));
            }
            $limited = $this->post('/actions/abtestcraft/track/convert', $conversion, $cookies, $headers(10));
            $this->assertSame('Rate limited', $limited['json']['error'] ?? null, strlen($test->handle) . '-character handle');
            Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_COMPLETED], ['id' => $test->id]);
        }
    }

    public function testTheScriptSendsRepeatsOnlyWhenEveryConversionCounts(): void
    {
        $this->createTest(['trafficSplit' => 100]);
        $this->assertStringContainsString('"countEveryConversion":false', $this->get('/pages/original-page')['body']);

        $this->useSiteConfig(['conversionCountingMode' => 'unlimited']);
        $this->assertStringContainsString('"countEveryConversion":true', $this->get('/pages/original-page')['body']);
    }

    /**
     * The tracking script on a tested page is the compacted one (it's sent inline on every tested page)
     */
    /**
     * R20-JK-2: asked for another version (an update that hasn't reached every server), a server's own was kept for a
     * year under that version's address
     */
    public function testOnlyThisVersionOfTheScriptIsKept(): void
    {
        $path = '/index.php?p=actions/abtestcraft/track/script&v=';
        $own = $this->get($path . \livehand\abtestcraft\services\PageVisitService::scriptVersion());
        $this->assertStringContainsString('immutable', $own['headers']['cache-control'] ?? '');
        $other = $this->get($path . '0123456789ab');
        $this->assertSame([200, $own['body']], [$other['status'], $other['body']]);
        $this->assertStringContainsString('no-store', $other['headers']['cache-control'] ?? '');
        $this->assertStringNotContainsString('max-age', $other['headers']['cache-control'] ?? '');
    }

    public function testTheScriptOnATestedPageIsCompacted(): void
    {
        $this->createTest(['trafficSplit' => 100]);
        $body = $this->get('/pages/original-page')['body'];

        preg_match_all('#<script[^>]*>([\s\S]*?)</script>#', $body, $scripts);
        $tracking = array_values(array_filter($scripts[1], fn(string $s) => str_contains($s, 'trackConversion')
            && str_contains($s, 'trackingEndpoint')));
        $this->assertNotEmpty($tracking, 'The tracking script is on the page');
        $script = $tracking[0];
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/web/assets/tracking/tracking.js');

        $this->assertDoesNotMatchRegularExpression('#^\s*(//|/\*|\*)#m', $script, 'No comment lines');
        $this->assertDoesNotMatchRegularExpression('#^[ \t]+\S#m', $script, 'No indentation');
        $this->assertLessThan(strlen($source) * 0.7, strlen($script), 'Much smaller than the source');
    }

    public function testTheVariantsOwnUrlIsNotIndexed(): void
    {
        $this->createTest(['trafficSplit' => 100]);

        $response = $this->get('/pages/variant-page');
        $this->assertSame(200, $response['status']);
        $this->assertMatchesRegularExpression('/<meta name="robots" content="noindex,follow">/', $response['body']);
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="[^"]*/pages/original-page">#', $response['body']);
        $this->assertSame(1, substr_count($response['body'], 'rel="canonical"'));
        $this->assertSame('noindex, follow', $response['headers']['x-robots-tag'] ?? null);
        $this->assertMatchesRegularExpression('#<[^>]*/pages/original-page>; rel="canonical"#', $response['headers']['link'] ?? '');
        $this->assertPrivate($response);
    }

    /**
     * R23-H1: the winning entry given the original's place, with the original switched off: the live page told search
     * engines to leave it out until someone clicked "Stop showing"
     */
    public function testAShownWinnerThatTookTheOriginalsPlaceIsIndexed(): void
    {
        $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'endedAt' => '-1 day',
        ]);
        $variant = $this->pages['variant-page'];
        $seo = fn() => new \livehand\abtestcraft\services\SeoService();
        $this->assertStringContainsString('noindex', $this->get('/pages/variant-page')['body'], 'A copy while both are live');
        $this->assertTrue($seo()->isUnlistedEntry((int) $variant->id, (int) $variant->siteId));

        $original = Entry::find()->id($this->pages['original-page']->id)->status(null)->one();
        $original->enabled = false;
        $this->assertTrue(Craft::$app->getElements()->saveElement($original));
        try {
            $response = $this->get('/pages/variant-page');
            $this->assertSame('Variant page', $this->title($response));
            $this->assertStringNotContainsString('noindex', $response['body']);
            $this->assertArrayNotHasKey('x-robots-tag', $response['headers']);
            $this->assertFalse($seo()->isUnlistedEntry((int) $variant->id, (int) $variant->siteId));
        } finally {
            $original->enabled = true;
            Craft::$app->getElements()->saveElement($original);
        }
    }

    /**
     * R23-H6: another variant than the one shown is a page like any other
     */
    public function testAVariantThatLostIsIndexedWhileAnotherIsShown(): void
    {
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => 'variant2',
            'serveWinner' => true,
            'endedAt' => '-1 day',
        ]);
        Db::insert('{{%abtestcraft_variants}}', [
            'testId' => $test->id, 'key' => 'variant2', 'sortOrder' => 1, 'trafficShare' => 25,
            'entryId' => $this->pages['contact']->id,
        ]);
        $this->assertStringNotContainsString('noindex', $this->get('/pages/variant-page')['body']);
        $this->assertStringContainsString('noindex', $this->get('/pages/contact')['body']);
    }

    // ========================================
    // Visitors who aren't counted
    // ========================================

    public function testBotsSeeTheOriginalAndArentCounted(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        $agents = [
            'curl/8.5.0',
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            '',
            // Link previews found missing in the 1.9.1 test round
            'Mozilla/5.0 (compatible; Bluesky Cardyb/1.1; +mailto:support@bsky.app)',
            'Iframely/1.3.1 (+https://iframely.com/docs/about)',
            'Mozilla/5.0 (compatible; Google-PageRenderer Google (+https://developers.google.com/+/web/snippet/))',
            'http.rb/5.1.1 (Mastodon/4.2.10; +https://mastodon.social/)',
        ];
        foreach ($agents as $agent) {
            $response = $this->get('/pages/original-page', [], $agent);
            $this->assertSame('Original page', $this->title($response), "Bot: {$agent}");
            $this->assertSame([], $this->abtestcraftCookies($response), "No cookies for: {$agent}");
            $this->assertPrivate($response);
        }

        $this->assertSame(0, $this->visitorCount($test));
    }

    public function testHeadRequestsArentAssignedOrCounted(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        $response = $this->request('HEAD', '/pages/original-page', [], [], self::BROWSER);
        $this->assertSame(200, $response['status']);
        $this->assertSame([], $this->abtestcraftCookies($response));
        $this->assertPrivate($response);
        $this->assertSame(0, $this->visitorCount($test));
        $this->assertSame(['control' => 0, 'variant' => 0], $this->dailyVisitors($test));
    }

    public function testPrefetchesAreRefusedAndNotCounted(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        // Speculation rules (prefetch, prerender), the address bar's prerender, older browsers' prefetch links
        foreach (['Sec-Purpose: prefetch', 'Sec-Purpose: prefetch;prerender', 'Purpose: prefetch', 'X-Moz: prefetch'] as $header) {
            $response = $this->request('GET', '/pages/original-page', [], [], self::BROWSER, [$header], true);
            // (410, not 503: a CDN counts a 5xx as the server being down, R20-C2)
            $this->assertSame(410, $response['status'], "{$header}: refused, so the browser loads the page when it's opened");
            $this->assertSame([], $this->abtestcraftCookies($response), $header);
            $this->assertStringContainsString('no-store', $response['headers']['cache-control'] ?? '', $header);
        }
        $this->assertSame(0, $this->visitorCount($test));

        // Opening the page: a normal request, counted
        $response = $this->get('/pages/original-page');
        $this->assertSame(200, $response['status']);
        $this->assertSame('Variant page', $this->title($response));
        $this->assertSame(1, $this->visitorCount($test));

        // A page with no test is prefetched as usual
        $plain = $this->request('GET', '/pages/contact', [], [], self::BROWSER, ['Sec-Purpose: prefetch']);
        $this->assertSame(200, $plain['status']);
    }

    /**
     * R19-B2: Turbo fetches a link's page when the mouse is over it, and shows that answer if the link is clicked. A
     * refusal was shown as the page, and a page with a version in it would be a visit nobody made: it gets the page
     * with tags that make Turbo load it for real. htmx's preload extension drops a refusal, as browsers do.
     */
    public function testLinksFetchedOnHoverAreLoadedAgainWhenClicked(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        $turbo = $this->request('GET', '/pages/original-page', [], [], self::BROWSER, ['X-Sec-Purpose: prefetch'], true);
        $this->assertSame(200, $turbo['status']);
        $this->assertStringContainsString('<meta name="turbo-visit-control" content="reload">', $turbo['body']);
        $this->assertStringContainsString('<meta name="turbo-cache-control" content="no-preview">', $turbo['body']);
        $this->assertStringContainsString('no-store', $turbo['headers']['cache-control'] ?? '');
        $this->assertSame([], $this->abtestcraftCookies($turbo));

        $htmx = $this->request('GET', '/pages/original-page', [], [], self::BROWSER, ['HX-Request: true', 'HX-Preloaded: true'], true);
        $this->assertSame(410, $htmx['status']);
        $this->assertSame([], $this->abtestcraftCookies($htmx));
        $this->assertSame(0, $this->visitorCount($test));

        // The click itself, and a page with no test
        $click = $this->get('/pages/original-page');
        $this->assertStringNotContainsString('turbo-visit-control', $click['body']);
        $this->assertSame(1, $this->visitorCount($test));
        $plain = $this->request('GET', '/pages/contact', [], [], self::BROWSER, ['X-Sec-Purpose: prefetch']);
        $this->assertStringNotContainsString('turbo-visit-control', $plain['body']);
    }

    /**
     * R20-JL-1: a page whose own template sends the visitor elsewhere or turns them away wasn't seen, and counted
     */
    public function testAPageThatTurnsTheVisitorAwayIsntCounted(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        foreach (['login' => 302, 'redirect' => 302, '404' => 404] as $gate => $status) {
            $gate = (string) $gate;
            $away = $this->get('/pages/original-page?gate=' . $gate);
            $this->assertSame($status, $away['status'], $gate);
            $this->assertSame(0, $this->visitorCount($test), $gate);
            $this->assertSame([0, 0], [$this->dailyVisitors($test)['variant'], $this->impressions($test)], $gate);
        }

        // Let in: counted, in the version their cookie has (even after the split changed), and only for pages they saw
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 0], ['testId' => $test->id]);
        $seen = $this->get('/pages/original-page', $away['cookies']);
        $this->assertSame('Variant page', $this->title($seen));
        $this->assertSame([1, 1], [$this->dailyVisitors($test)['variant'], $this->impressions($test)]);
        $this->get('/pages/original-page?gate=redirect', $seen['cookies']);
        $this->assertSame([1, 1, 1], [$this->visitorCount($test), $this->dailyVisitors($test)['variant'], $this->impressions($test)]);
    }

    /**
     * R21-R-A: a template that shows something and stops with a plain `{% exit %}` did show the visitor the page. They
     * were never counted, not even when they came back, and their conversions were.
     */
    public function testAPageThatStopsEarlyIsCounted(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->assertSame(200, $this->get('/pages/original-page?gate=exit')['status']);
        $this->assertSame([1, 1, 1], [$this->visitorCount($test), $this->dailyVisitors($test)['variant'], $this->impressions($test)]);
    }

    /**
     * R20-L4: Turbo fetching a frame's link on hover, for someone in the test: their version, not counted. Told to
     * load the whole page, a click replaced the page instead of the frame.
     */
    public function testAFramesLinkFetchedOnHoverShowsAVisitorTheirVersion(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $headers = ['X-Sec-Purpose: prefetch', 'Turbo-Frame: list'];
        $hover = fn(array $cookies) => $this->request('GET', '/pages/original-page', [], $cookies, self::BROWSER, $headers);

        // Someone new is assigned when they open the page
        $new = $hover([]);
        $this->assertStringContainsString('turbo-visit-control', $new['body']);
        $this->assertSame([[], 0], [$this->abtestcraftCookies($new), $this->visitorCount($test)]);

        $cookies = $this->get('/pages/original-page')['cookies'];
        $frame = $hover($cookies);
        $this->assertSame('Variant page', $this->title($frame));
        $this->assertStringNotContainsString('turbo-visit-control', $frame['body']);
        $this->assertSame([1, 1], [$this->visitorCount($test), $this->impressions($test)], 'Not a view');
    }

    public function testConsentIsRequiredWhenSwitchedOn(): void
    {
        $this->useSiteConfig(['requireConsent' => true]);
        $test = $this->createTest(['trafficSplit' => 100]);

        $noAnswer = $this->get('/pages/original-page');
        $this->assertSame('Original page', $this->title($noAnswer), 'No consent yet: the original');
        $this->assertSame([], $this->abtestcraftCookies($noAnswer));

        $granted = $this->get('/pages/original-page', ['_abtestcraft_consent' => '1']);
        $this->assertSame('Variant page', $this->title($granted), 'Consent given: in the test');
        $this->assertArrayHasKey('_abtestcraft_vid', $granted['newCookies']);

        // Withdrawing consent removes the tracking cookies
        $cookies = array_merge($granted['cookies'], ['_abtestcraft_consent' => '0']);
        $withdrawn = $this->get('/pages/original-page', $cookies);
        $this->assertSame('Original page', $this->title($withdrawn));
        $this->assertSame('', $withdrawn['newCookies']['_abtestcraft_vid'] ?? null, 'Visitor ID cookie removed');

        $this->assertSame(1, $this->visitorCount($test));
    }

    /**
     * R24-JZ-1, KA-1: cookies accepted on the tested page, then its form sent: the answer (an error, the next step) was
     * the first view with consent, so the page turned into the variant in the middle of the form
     */
    public function testNobodyJoinsATestByPostingAForm(): void
    {
        $this->useSiteConfig(['requireConsent' => true]);
        $test = $this->createTest(['trafficSplit' => 100]);
        $session = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['X-Requested-With: XMLHttpRequest']);
        $form = ['CRAFT_CSRF_TOKEN' => $session['json']['csrfTokenValue'] ?? '', 'email' => 'x'];

        $cookies = array_merge($session['cookies'], ['_abtestcraft_consent' => '1']);
        $answer = $this->post('/pages/original-page', $form, $cookies);
        $this->assertSame([200, 'Original page'], [$answer['status'], $this->title($answer)], 'As it was when they filled it in');
        $this->assertSame([0, 0], [$this->visitorCount($test), $this->impressions($test)]);
        $this->assertArrayNotHasKey('_abtestcraft_vid', $answer['newCookies']);

        // The next time they open the page they do, and from then on a form's answer is their version's
        $opened = $this->get('/pages/original-page', $answer['cookies']);
        $this->assertSame('Variant page', $this->title($opened));
        $answer = $this->post('/pages/original-page', $form, $opened['cookies']);
        $this->assertSame([200, 'Variant page'], [$answer['status'], $this->title($answer)]);
        $this->assertSame(1, $this->visitorCount($test));
    }

    /**
     * R25-LB-1: the same when the form answers with a redirect back to the page (Formie 3's steps, "Add to cart")
     */
    public function testNobodyJoinsATestOnTheRedirectAfterAForm(): void
    {
        $this->useSiteConfig(['requireConsent' => true]);
        $test = $this->createTest(['trafficSplit' => 100]);
        $session = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['X-Requested-With: XMLHttpRequest']);
        $form = ['CRAFT_CSRF_TOKEN' => $session['json']['csrfTokenValue'] ?? '', 'email' => 'x'];
        $from = fn(string $path) => ["Referer: {$this->baseUrl}{$path}"];
        $send = fn(array $cookies, string $page) => $this->post('/pages/contact?gate=redirect', $form, $cookies, $from($page));

        // Without consent there's no cookie, and nobody joins
        $this->assertArrayNotHasKey('_abtestcraft_form', $send($session['cookies'], '/pages/original-page')['newCookies']);

        $cookies = array_merge($session['cookies'], ['_abtestcraft_consent' => '1']);
        $answer = $send($cookies, '/pages/original-page');
        $this->assertSame([302, (string) $test->id], [$answer['status'], $answer['newCookies']['_abtestcraft_form'] ?? null]);
        $shown = $this->get('/pages/original-page', $answer['cookies']);
        $this->assertSame('Original page', $this->title($shown), 'As it was when they filled it in');
        $this->assertSame([0, ''], [$this->visitorCount($test), $shown['newCookies']['_abtestcraft_form'] ?? null]);
        $this->assertArrayNotHasKey('_abtestcraft_vid', $shown['newCookies']);

        // Their next view is an ordinary one, and once they're in, a form changes nothing
        $opened = $this->get('/pages/original-page', array_filter($shown['cookies']));
        $this->assertSame(['Variant page', 1], [$this->title($opened), $this->visitorCount($test)]);
        $answer = $send($opened['cookies'], '/pages/original-page');
        $this->assertArrayNotHasKey('_abtestcraft_form', $answer['newCookies']);
        $this->assertSame('Variant page', $this->title($this->get('/pages/original-page', $answer['cookies'])));

        // A form on a page outside the test (a login that leads to the tested page, say)
        $answer = $send($cookies, '/pages/contact');
        $this->assertArrayNotHasKey('_abtestcraft_form', $answer['newCookies']);
        $this->assertSame('Variant page', $this->title($this->get('/pages/original-page', $answer['cookies'])));
    }

    public function testACookieFromADeletedTestDoesntLetSomeoneJoinOnAFormAnswer(): void
    {
        $this->useSiteConfig(['requireConsent' => true]);
        $test = $this->createTest(['trafficSplit' => 100]);
        $session = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['X-Requested-With: XMLHttpRequest']);
        $url = '/pages/original-page';
        $name = "_abtestcraft_{$test->siteId}_{$test->handle}";
        $cookies = $session['cookies'] + [$name => 'variant.aaaaaaaaaaaa'];
        $initial = $this->get($url, $cookies);
        $this->assertSame('Original page', $this->title($initial));
        $cookies = $initial['cookies'] + ['_abtestcraft_consent' => '1'];
        $this->assertSame('variant.aaaaaaaaaaaa', $cookies[$name]);
        $form = ['CRAFT_CSRF_TOKEN' => $session['json']['csrfTokenValue'] ?? ''];
        $answer = $this->post($url . '?gate=redirect', $form, $cookies);
        $this->assertSame(302, $answer['status']);
        $shown = $this->get($url, $answer['cookies']);
        $this->assertSame('Original page', $this->title($shown));
        $this->assertSame(0, $this->visitorCount($test));
        $this->assertSame('Variant page', $this->title($this->get($url, array_filter($shown['cookies']))));
    }

    public function testFormPostedToThePageWithoutAReferrerPath(): void
    {
        $this->useSiteConfig(['requireConsent' => true]);
        $test = $this->createTest(['trafficSplit' => 100]);
        $session = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['X-Requested-With: XMLHttpRequest']);
        $form = ['CRAFT_CSRF_TOKEN' => $session['json']['csrfTokenValue'] ?? ''];
        $cookies = array_merge($session['cookies'], ['_abtestcraft_consent' => '1']);
        foreach ([[], ["Referer: {$this->baseUrl}/"]] as $headers) {
            $answer = $this->post('/pages/original-page?gate=redirect', $form, $cookies, $headers);
            $this->assertSame(302, $answer['status']);
            $shown = $this->get('/pages/original-page?sent=1', $answer['cookies']);
            $this->assertSame('Original page', $this->title($shown));
            $this->assertSame(0, $this->visitorCount($test));
        }
        $this->assertSame('Variant page', $this->title($this->get('/pages/original-page', array_filter($shown['cookies']))));
        $this->assertSame(1, $this->visitorCount($test));
    }

    /**
     * R25-LB-2: a thank-you page below the tested page joined people who had just sent the form, and counted them as
     * converted for a version they never saw
     */
    public function testNobodyJoinsATestOnItsOwnGoalPage(): void
    {
        if (!Craft::$app->getEntries()->getSectionByHandle('guides')) {
            $this->markTestSkipped('Needs the Guides structure from tests/ci/seed.php');
        }
        $page = $this->guidePage('Brochure');
        [$thanks, $other] = [$this->guidePage('Thank you', $page), $this->guidePage('More', $page)];
        $test = $this->createTest(['trafficSplit' => 100]);
        TestRecord::updateAll(['controlEntryId' => (int) $page->id, 'siteId' => (int) $page->siteId], ['id' => $test->id]);
        $goal = ['testId' => $test->id, 'goalType' => Goal::TYPE_PAGE];
        GoalRecord::updateAll(['config' => ['pageUrl' => "/guides/{$thanks->slug}", 'matchType' => Goal::MATCH_EXACT]], $goal);
        $test = \livehand\abtestcraft\ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertTrue(\livehand\abtestcraft\ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));

        $shown = $this->get("/guides/{$thanks->slug}");
        $this->assertSame(['Thank you', 0], [$this->title($shown), $this->visitorCount($test)]);
        $this->assertArrayNotHasKey('_abtestcraft_vid', $shown['newCookies']);
        // Another page below it still does, and so does the tested page; the goal page then keeps their version
        $joined = $this->get("/guides/{$other->slug}", $shown['cookies']);
        $this->assertArrayHasKey('_abtestcraft_vid', $joined['newCookies']);
        $this->assertSame(1, $this->visitorCount($test));
        $this->assertStringContainsString('"variant":"variant"', $this->get("/guides/{$thanks->slug}", $joined['cookies'])['body']);
    }

    // ========================================
    // Choosing the version: what each outcome writes (the baseline for the VersionDecider refactor,
    // docs/internal/edge-p1/DESIGN.md section 3)
    // ========================================

    /**
     * Exactly the cookies and headers of a first view, a returning view and a page without a test
     */
    public function testAFirstAndAReturningViewSetExactlyTheseCookies(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";

        $first = $this->get('/pages/original-page');
        $this->assertSame(200, $first['status']);
        $set = $this->abtestcraftCookies($first);
        ksort($set);
        $this->assertSame([$cookie, '_abtestcraft_on', '_abtestcraft_vid'], array_keys($set));
        $this->assertSame([$this->cookieFor($test, 'variant'), '1'], [$set[$cookie], $set['_abtestcraft_on']]);
        $this->assertSame('private, no-cache', strtolower($first['headers']['cache-control'] ?? ''));
        $this->assertArrayNotHasKey('x-robots-tag', $first['headers']);
        $this->assertSame([1, 1, 1], [$this->visitorCount($test), $this->dailyVisitors($test)['variant'], $this->impressions($test)]);

        $again = $this->get('/pages/original-page', $first['cookies']);
        $renewed = $this->abtestcraftCookies($again);
        ksort($renewed);
        $this->assertSame($set, $renewed, 'The same three cookies, renewed');
        $this->assertSame('private, no-cache', strtolower($again['headers']['cache-control'] ?? ''));
        $this->assertSame([1, 1, 2], [$this->visitorCount($test), $this->dailyVisitors($test)['variant'], $this->impressions($test)]);

        $plain = $this->get('/pages/contact', $first['cookies']);
        $this->assertSame([], $this->abtestcraftCookies($plain), 'Nothing on a page without a test');
        $this->assertStringNotContainsString('private', strtolower($plain['headers']['cache-control'] ?? ''));
    }

    /**
     * Someone in a version the guardrail switched off sees the original, uncounted, and their cookies are still
     * renewed (the version is checked after the visitor is looked up)
     */
    public function testASwitchedOffVersionsVisitorStillHasTheirCookiesRenewed(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";
        $first = $this->get('/pages/original-page');
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime())], ['testId' => $test->id, 'key' => 'variant']);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);

        $again = $this->get('/pages/original-page', $first['cookies']);
        $this->assertSame('Original page', $this->title($again));
        $this->assertPrivate($again);
        $renewed = $this->abtestcraftCookies($again);
        ksort($renewed);
        $this->assertSame([$cookie, '_abtestcraft_on', '_abtestcraft_vid'], array_keys($renewed));
        $this->assertSame($this->cookieFor($test, 'variant'), $renewed[$cookie]);
        $this->assertSame([1, 1], [$this->visitorCount($test), $this->impressions($test)], 'Not counted again');
    }

    /**
     * A visitor ID with a row but without the test's own cookie: the cookie comes back from the row (whatever the split
     * says now), and they aren't counted again
     */
    public function testAVisitorWhoLostTheTestsCookieGetsItBackFromTheirRow(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";
        $first = $this->get('/pages/original-page');
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 0], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);

        $back = $this->get('/pages/original-page', ['_abtestcraft_vid' => $first['cookies']['_abtestcraft_vid']]);
        $this->assertSame('Variant page', $this->title($back), 'Their version, from the row');
        $this->assertSame($this->cookieFor($test, 'variant'), $back['newCookies'][$cookie] ?? null);
        $this->assertSame($first['cookies']['_abtestcraft_vid'], $back['newCookies']['_abtestcraft_vid'] ?? null);
        $this->assertSame('1', $back['newCookies']['_abtestcraft_on'] ?? null);
        $this->assertSame([1, 1, 2], [$this->visitorCount($test), $this->dailyVisitors($test)['variant'], $this->impressions($test)]);
    }

    /**
     * The form-answer cookie is used up where the plugin asks whether someone may join: for someone already in the test
     * too. A POST, an excluded visitor and an editor's preview never ask, so it stays.
     */
    public function testTheFormAnswerCookieIsUsedUpOnlyWhereJoiningIsAsked(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $form = ['_abtestcraft_form' => (string) $test->id];
        $first = $this->get('/pages/original-page');

        $returning = $this->get('/pages/original-page', $first['cookies'] + $form);
        $this->assertSame('Variant page', $this->title($returning));
        $this->assertSame('', $returning['newCookies']['_abtestcraft_form'] ?? null, 'Used up');
        $this->assertSame([1, 2], [$this->visitorCount($test), $this->impressions($test)]);

        $new = $this->get('/pages/original-page', $form);
        $this->assertSame('Original page', $this->title($new), 'Someone new waits for their next view');
        $this->assertSame('', $new['newCookies']['_abtestcraft_form'] ?? null);
        $this->assertArrayNotHasKey('_abtestcraft_vid', $new['newCookies']);

        $bot = $this->get('/pages/original-page', $form, 'curl/8.5.0');
        $this->assertArrayNotHasKey('_abtestcraft_form', $bot['newCookies'], 'Excluded: not asked');
        $this->assertSame([1, 2], [$this->visitorCount($test), $this->impressions($test)], 'Someone new and a bot: not counted');

        $session = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['X-Requested-With: XMLHttpRequest']);
        $post = $this->post('/pages/original-page', ['CRAFT_CSRF_TOKEN' => $session['json']['csrfTokenValue'] ?? ''], $session['cookies'] + $first['cookies'] + $form);
        $this->assertSame('Variant page', $this->title($post));
        $this->assertArrayNotHasKey('_abtestcraft_form', $post['newCookies'], 'A POST: not asked');
        $this->assertSame([1, 3], [$this->visitorCount($test), $this->impressions($test)], 'Someone in the test posting: counted');

        [$cookies, $user] = $this->editorSession();
        try {
            $preview = $this->get('/pages/original-page?abtestcraft=variant', $cookies + $form);
            $this->assertSame('Variant page', $this->title($preview));
            $this->assertArrayNotHasKey('_abtestcraft_form', $preview['newCookies'], 'An editor preview: not asked');
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
        $this->assertSame([1, 3], [$this->visitorCount($test), $this->impressions($test)], 'An editor preview: not counted');
    }

    /**
     * An expired preview link on a page showing an ended test's winner: the winner, as everyone gets it, with the
     * preview link's own headers and note
     */
    public function testAnExpiredPreviewLinkOnAPageShowingAWinnerShowsTheWinner(): void
    {
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'endedAt' => '-1 day',
        ]);
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $link = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 1);
        Db::update('{{%abtestcraft_share_links}}', ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $link->id]);

        $response = $this->get('/pages/original-page?abtestcraft-preview=' . rawurlencode($link->token));
        $this->assertSame('Variant page', $this->title($response), 'The winner');
        $this->assertStringContainsString('has expired or was revoked', $response['body']);
        $this->assertSame('noindex, nofollow', $response['headers']['x-robots-tag'] ?? null);
        $this->assertSame('no-referrer', $response['headers']['referrer-policy'] ?? null);
        $this->assertPrivate($response);
        $this->assertSame([], $this->abtestcraftCookies($response));
    }

    // ========================================
    // Tests that aren't running
    // ========================================

    public function testDraftsAndPausedTestsDontChangeThePage(): void
    {
        foreach ([Test::STATUS_DRAFT, Test::STATUS_PAUSED] as $status) {
            $test = $this->createTest(['status' => $status, 'trafficSplit' => 100]);

            $response = $this->get('/pages/original-page');
            $this->assertSame('Original page', $this->title($response), $status);
            $this->assertSame([], $this->abtestcraftCookies($response), $status);
            $this->assertStringNotContainsString('"testHandle"', $response['body'], "No tracking script: {$status}");

            TestRecord::deleteAll(['id' => $test->id]);
        }
    }

    public function testAServedWinnerIsShownToEveryoneWithoutCookies(): void
    {
        $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'endedAt' => '-1 day',
        ]);

        foreach ([self::BROWSER, 'curl/8.5.0'] as $agent) {
            $response = $this->get('/pages/original-page', [], $agent);
            $this->assertSame('Variant page', $this->title($response), "Winner shown to: {$agent}");
            $this->assertSame([], $this->abtestcraftCookies($response));
            $this->assertStringNotContainsString('private', strtolower($response['headers']['cache-control'] ?? ''), 'Cacheable');
        }
    }

    /**
     * R11-R6: an editor's look at the original (?abtestcraft=control) on a
     * page showing the winner stays out of `{% cache %}` blocks (stored by URL
     * without the query string) and page caches, which would otherwise show
     * it to everyone
     */
    public function testAnEditorsLookAtTheOriginalIsntCached(): void
    {
        $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'endedAt' => '-1 day',
        ]);
        [$cookies, $user] = $this->editorSession();
        try {
            $original = $this->get('/pages/original-page?abtestcraft=control', $cookies);
            $this->assertSame('Original page', $this->title($original), 'The editor sees the original');
            $this->assertPrivate($original);
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }

        $this->assertSame('Variant page', $this->title($this->get('/pages/original-page')), 'Everyone else the winner');
    }

    // ========================================
    // Who's in the test, and results by group (1.7.0)
    // ========================================

    public function testATargetedTestOnlyIncludesMatchingVisitors(): void
    {
        $test = $this->createTest(['trafficSplit' => 100, 'targeting' => self::MOBILE_ONLY]);

        $desktop = $this->get('/pages/original-page');
        $this->assertSame('Original page', $this->title($desktop), 'Not in a mobile-only test');
        $this->assertSame([], $this->abtestcraftCookies($desktop), 'No cookies');
        $this->assertPrivate($desktop);
        $this->assertStringNotContainsString('"testHandle"', $desktop['body'], 'No tracking script');

        $phone = $this->get('/pages/original-page', [], self::PHONE);
        $this->assertSame('Variant page', $this->title($phone));
        $this->assertSame(1, $this->visitorCount($test));

        // Back on a laptop: still in the test, with the same version
        $again = $this->get('/pages/original-page', $phone['cookies']);
        $this->assertSame('Variant page', $this->title($again));
        $this->assertSame(1, $this->visitorCount($test));
    }

    public function testAVisitorsGroupsAreRecordedWhenTheyreAssigned(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);

        $this->get(
            '/pages/original-page?utm_campaign=Spring-Sale&utm_source=Newsletter',
            ['_abtestcraft_first' => (string) (time() - 86400)],
            self::PHONE
        );

        $row = VisitorRecord::findOne(['testId' => $test->id]);
        $this->assertNotNull($row);
        $this->assertSame(
            ['mobile', 'returning', 'spring-sale', 'newsletter'],
            [$row->device, $row->visitorType, $row->utmCampaign, $row->utmSource]
        );
        $this->assertSame(1, (int) (new Query())->from('{{%abtestcraft_segment_stats}}')
            ->where(['testId' => $test->id, 'dimension' => 'campaign', 'value' => 'spring-sale', 'goalType' => '*'])
            ->sum('[[visitors]]'));
    }

    public function testATargetedWinnerCanBeShownToItsGroupOnly(): void
    {
        $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'serveWinnerToGroup' => true,
            'targeting' => self::MOBILE_ONLY,
            'endedAt' => '-1 day',
        ]);

        $phone = $this->get('/pages/original-page', [], self::PHONE);
        $this->assertSame('Variant page', $this->title($phone));
        $this->assertSame([], $this->abtestcraftCookies($phone));
        $this->assertPrivate($phone);
        // Phones and computers get different pages at this address
        $this->assertVariesByDevice($phone);

        $desktop = $this->get('/pages/original-page');
        $this->assertSame('Original page', $this->title($desktop));
        $this->assertPrivate($desktop);
        $this->assertVariesByDevice($desktop);
    }

    private function assertVariesByDevice(array $response): void
    {
        $vary = array_map('strtolower', array_map('trim', explode(',', $response['headers']['vary'] ?? '')));
        $this->assertContains('user-agent', $vary);
        $this->assertContains('sec-ch-ua-mobile', $vary);
    }

    public function testGoalsCanCountOnAnyPage(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $page = $this->get('/pages/original-page');
        $this->assertStringContainsString('_abtestcraft_first=', $page['body'], 'First-visit cookie script');

        // The page-visit script on another page gets this test's tracking
        $visit = $this->post('/actions/abtestcraft/track/page', ['url' => $this->baseUrl . '/pages/contact'], $page['cookies']);
        $this->assertSame($test->handle, $visit['json']['tests'][0]['testHandle'] ?? null);
        $this->assertSame('variant', $visit['json']['tests'][0]['variant'] ?? null);
        $script = $visit['json']['script'] ?? '';
        $this->assertStringStartsWith('/', $script, 'Root-relative script URL');

        $js = $this->get($script);
        $this->assertSame(200, $js['status']);
        $this->assertStringContainsString('javascript', $js['headers']['content-type'] ?? '');
        $this->assertStringContainsString('immutable', $js['headers']['cache-control'] ?? '');
        $this->assertStringContainsString('A.trackConversion = function', $js['body'], 'The tracking script');

        // A click goal reported from that page counts
        $click = $this->post('/actions/abtestcraft/track/convert', ['testHandle' => $test->handle, 'conversionType' => 'phone'], $page['cookies']);
        $this->assertTrue($click['json']['success'] ?? null);

        // Only the tested page: nothing to start elsewhere (a new test, as tests are cached)
        TestRecord::deleteAll(['id' => $test->id]);
        $this->createTest(['trafficSplit' => 100, 'goalScope' => Test::GOAL_SCOPE_TESTED]);
        $page = $this->get('/pages/original-page');
        $visit = $this->post('/actions/abtestcraft/track/page', ['url' => $this->baseUrl . '/pages/contact'], $page['cookies']);
        $this->assertTrue($visit['json']['success'] ?? null);
        $this->assertArrayNotHasKey('tests', $visit['json']);
    }

    // ========================================
    // Several variants (1.8.0)
    // ========================================

    public function testVisitorsAreSplitAcrossSeveralVariants(): void
    {
        $draftA = $this->variantDraft('Headline A');
        $draftB = $this->variantDraft('Headline B');
        $test = $this->createTest(['trafficSplit' => 33, 'variantDraftId' => (int) $draftA->draftId]);
        $this->addVariants($test, ['variant' => [(int) $draftA->draftId, 33], 'variant2' => [(int) $draftB->draftId, 33]]);

        $titles = [];
        for ($i = 0; $i < 45; $i++) {
            $response = $this->get('/pages/original-page');
            $titles[] = $this->title($response);
            $version = $response['cookies']["_abtestcraft_{$test->siteId}_{$test->handle}"] ?? null;
            $this->assertContains($version, array_map(fn($v) => $this->cookieFor($test, $v), ['control', 'variant', 'variant2']));
        }

        // All 45 missing one version by chance: about 1 in 80 million
        $this->assertEqualsCanonicalizing(['Original page', 'Headline A', 'Headline B'], array_values(array_unique($titles)));
        $this->assertSame(45, $this->visitorCount($test));
    }

    public function testTheWinningVariantOfSeveralIsShownToEveryone(): void
    {
        $draftA = $this->variantDraft('Headline A');
        $draftB = $this->variantDraft('Headline B');
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => 'variant2',
            'serveWinner' => true,
            'endedAt' => '-1 day',
            'variantDraftId' => (int) $draftA->draftId,
        ]);
        $this->addVariants($test, ['variant' => [(int) $draftA->draftId, 33], 'variant2' => [(int) $draftB->draftId, 33]]);

        $response = $this->get('/pages/original-page', [], 'curl/8.5.0');
        $this->assertSame('Headline B', $this->title($response));
        $this->assertSame([], $this->abtestcraftCookies($response));
    }

    public function testASwitchedOffVariantsVisitorsSeeTheOriginalUncounted(): void
    {
        $draftA = $this->variantDraft('Headline A');
        $draftB = $this->variantDraft('Headline B');
        $test = $this->createTest(['trafficSplit' => 0, 'variantDraftId' => (int) $draftA->draftId]);
        // Everyone new gets Variant B for now
        $this->addVariants($test, ['variant' => [(int) $draftA->draftId, 0], 'variant2' => [(int) $draftB->draftId, 100]]);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";

        $first = $this->get('/pages/original-page');
        $this->assertSame('Headline B', $this->title($first));
        $this->assertSame($this->cookieFor($test, 'variant2'), $first['cookies'][$cookie] ?? null);

        // The guardrail switches Variant B off
        Craft::$app->getDb()->createCommand()->update(
            '{{%abtestcraft_variants}}',
            ['disabledAt' => Db::prepareDateForDb(new DateTime()), 'disabledReason' => 'Converted worse'],
            ['testId' => $test->id, 'key' => 'variant2']
        )->execute();

        $again = $this->get('/pages/original-page', $first['cookies']);
        $this->assertSame('Original page', $this->title($again), 'Its visitors see the original');
        $this->assertStringNotContainsString('"testHandle":"' . $test->handle . '"', $again['body'], 'No tracking script');
        $this->assertSame(
            $this->cookieFor($test, 'variant2'),
            $again['cookies'][$cookie] ?? null,
            'Not moved to another version'
        );

        // New visitors never get it
        for ($i = 0; $i < 10; $i++) {
            $this->assertNotSame('Headline B', $this->title($this->get('/pages/original-page')));
        }
        $this->assertSame(11, $this->visitorCount($test), 'The returning visitor isn\'t counted again');
    }

    public function testNobodyIsAssignedWhileAVariantIsMissing(): void
    {
        $draftA = $this->variantDraft('Headline A');
        $test = $this->createTest(['trafficSplit' => 33, 'variantDraftId' => (int) $draftA->draftId]);
        // Variant B's draft was deleted (the foreign key set it to null)
        $this->addVariants($test, ['variant' => [(int) $draftA->draftId, 33], 'variant2' => [null, 33]]);

        for ($i = 0; $i < 5; $i++) {
            $response = $this->get('/pages/original-page');
            $this->assertSame('Original page', $this->title($response));
            $this->assertSame([], $this->abtestcraftCookies($response));
        }
        $this->assertSame(0, $this->visitorCount($test));
    }

    public function testAChildPageGetsTheVisitorsOwnVariantAsItsParent(): void
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('guides');
        if (!$section) {
            $this->markTestSkipped('Needs the Guides structure from tests/ci/seed.php');
        }
        $page = $this->guidePage('Guide original');
        $child = $this->guidePage('Guide child', $page);
        $grandchild = $this->guidePage('Guide grandchild', $child);
        $layoutB = $this->guidePage('Guide layout B');
        $layoutC = $this->guidePage('Guide layout C');

        $record = new TestRecord();
        $record->siteId = (int) $page->siteId;
        $record->name = 'Child pages';
        $record->handle = 'childPages' . StringHelper::randomString(8);
        $record->status = Test::STATUS_RUNNING;
        $record->controlEntryId = (int) $page->id;
        $record->variantType = Test::VARIANT_TYPE_ENTRY;
        $record->goalType = Goal::TYPE_PHONE;
        $record->startedAt = Db::prepareDateForDb(new DateTime('-1 day'));
        $record->save(false);
        $this->testIds[] = (int) $record->id;
        (new GoalRecord(['testId' => $record->id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => [], 'sortOrder' => 0]))->save(false);
        // Everyone gets Variant B, the second variant's own entry
        foreach (['variant' => [(int) $layoutB->id, 0], 'variant2' => [(int) $layoutC->id, 100]] as $key => [$entryId, $share]) {
            Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_variants}}', [
                'testId' => $record->id,
                'key' => $key,
                'sortOrder' => $key === 'variant' ? 0 : 1,
                'entryId' => $entryId,
                'trafficShare' => $share,
            ])->execute();
        }

        // Saving a test through the plugin maps the original page's child pages
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        // Mapped by ID and level, without loading the pages (R10: 50,000 ran out of memory)
        $depths = array_map('intval', (new \craft\db\Query())
            ->select(['descendantEntryId', 'depth'])
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['testId' => $record->id])
            ->pairs());
        $this->assertEquals([(int) $child->id => 1, (int) $grandchild->id => 2], $depths);

        $response = $this->get('/guides/' . $page->slug);
        $this->assertSame('Guide layout C', $this->title($response));
        // The variant has the original's children and place, still as queries (R13-A3, A8)
        $this->assertStringContainsString('<p id="page-children">Guide child</p>', $response['body']);
        $this->assertStringContainsString('<p id="page-level">' . $page->level . '</p>', $response['body']);

        $childResponse = $this->get('/guides/' . $child->slug, $response['cookies']);
        $this->assertSame('Guide child', $this->title($childResponse));
        $this->assertStringContainsString('<p id="page-parent">Guide layout C</p>', $childResponse['body'], 'Its parent is Variant B');
        $this->assertStringContainsString('<p id="page-siblings">Guide child</p>', $childResponse['body'], 'Whose children are the original\'s (R13-A2)');
        // ...at the original's address: a variant entry is usually a disabled copy with its own (R11-R1)
        $this->assertStringContainsString(
            '<a id="page-parent-url" href="' . $this->baseUrl . '/' . $page->uri . '">',
            $childResponse['body'],
            'Its parent\'s link is the original page'
        );
        $this->assertStringContainsString('<a id="page-url" href="' . $this->baseUrl . '/' . $page->uri . '">', $response['body'], 'The variant keeps the original\'s address');
        $this->assertStringContainsString('"variant":"variant2"', $childResponse['body'], 'Counted as Variant B');

        // A grandchild keeps its own parent (the child page); Variant B takes the original's place above it.
        // (It used to become the grandchild's parent too, so breadcrumbs skipped the child page.)
        $grandResponse = $this->get('/guides/' . $grandchild->slug, $response['cookies']);
        $this->assertSame('Guide grandchild', $this->title($grandResponse));
        $this->assertStringContainsString('<p id="page-parent">Guide child</p>', $grandResponse['body']);
        $this->assertStringContainsString('<p id="page-grandparent">Guide layout C</p>', $grandResponse['body']);

        $this->assertStringContainsString('variant2, showing the variant, below the tested page', $childResponse['body']);

        // Someone not in the test sees the real parent
        $plain = $this->get('/guides/' . $child->slug, [], 'curl/8.5.0');
        $this->assertStringContainsString('<p id="page-parent">Guide original</p>', $plain['body']);
        $plainGrand = $this->get('/guides/' . $grandchild->slug, [], 'curl/8.5.0');
        $this->assertStringContainsString('<p id="page-parent">Guide child</p>', $plainGrand['body']);
        $this->assertStringContainsString('<p id="page-grandparent">Guide original</p>', $plainGrand['body']);

        // Once its winner is shown, the template is told the same on child pages (R23-H2)
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, 'variant2', true));
        foreach ([$child, $grandchild] as $below) {
            $this->assertStringContainsString(
                'variant2, showing the variant, below the tested page',
                $this->get('/guides/' . $below->slug, [], 'curl/8.5.0')['body']
            );
        }
    }

    public function testAnalyticsGetTheVersionsName(): void
    {
        $this->useSiteConfig(['enableDataLayer' => true]);
        $draftA = $this->variantDraft('Headline A');
        $draftB = $this->variantDraft('Headline B');
        $test = $this->createTest(['trafficSplit' => 0, 'variantDraftId' => (int) $draftA->draftId]);
        $this->addVariants($test, ['variant' => [(int) $draftA->draftId, 0], 'variant2' => [(int) $draftB->draftId, 100]]);

        $body = $this->get('/pages/original-page')['body'];
        $this->assertStringContainsString('"variant":"variant2"', $body);
        $this->assertStringContainsString('"variantLabel":"Variant B"', $body);
        $this->assertStringContainsString('"testName":"Front-end test"', $body);
        $this->assertStringContainsString('"experienceVariant":"ABTestCraft-' . $test->handle . '-VariantB"', $body);
        $this->assertStringContainsString('experience_impression', $body, 'The tracking script pushes GA4\'s event');
    }

    public function testTheTestsNameStaysOutOfThePageWithoutTheDataLayer(): void
    {
        $test = $this->createTest(['trafficSplit' => 100]);
        $body = $this->get('/pages/original-page')['body'];
        $this->assertStringContainsString('"variantLabel":"Variant"', $body);
        $this->assertStringContainsString('"testName":null', $body);
        $this->assertStringNotContainsString('Front-end test', $body);
    }

    public function testAVariantDraftIsShownAtTheOriginalsAddress(): void
    {
        $draft = $this->variantDraft('Changed in a draft');
        $test = $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $draft->draftId]);

        $response = $this->get('/pages/original-page');
        $this->assertSame(200, $response['status']);
        $this->assertSame('Changed in a draft', $this->title($response), 'The draft replaces the page');
        $this->assertSame($this->cookieFor($test, 'variant'), $response['cookies']["_abtestcraft_{$test->siteId}_{$test->handle}"] ?? null);
        $this->assertPrivate($response);
        $this->assertSame(['control' => 0, 'variant' => 1], $this->dailyVisitors($test));
    }

    /**
     * R22-JT-1: a draft keeps the address the page had when it was made, so its links to itself (a canonical link, a
     * share button) led to a 404 once the page's slug had changed
     */
    public function testAVariantDraftHasThePagesAddressNow(): void
    {
        $draft = $this->variantDraft('Changed in a draft');
        $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $draft->draftId]);
        // As after the page, or a page above it, got another slug
        Db::update('{{%elements_sites}}', ['uri' => 'pages/an-older-address'], ['elementId' => $draft->id]);

        $response = $this->get('/pages/original-page');
        $this->assertSame('Changed in a draft', $this->title($response));
        preg_match('/id="page-url" href="([^"]+)"/', $response['body'], $link);
        $this->assertStringEndsWith('/pages/original-page', $link[1] ?? '');
    }

    public function testAVariantDraftCanBeShownToEveryone(): void
    {
        $draft = $this->variantDraft('Winning draft');
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'endedAt' => '-1 day',
            'variantDraftId' => (int) $draft->draftId,
        ]);

        $response = $this->get('/pages/original-page', [], 'curl/8.5.0');
        $this->assertSame('Winning draft', $this->title($response));
        $this->assertSame([], $this->abtestcraftCookies($response));
        // A template that shows the variant differently still does (R22-JS-4); nothing is tracked
        $this->assertStringContainsString('<p id="page-version">variant, showing the variant</p>', $response['body']);
        $this->assertStringNotContainsString('"testHandle"', $response['body']);
        $this->assertTrue(ABTestCraft::getInstance()->routing->isUsedInTemplates($test));
        $this->assertStringContainsString('<p id="page-version">none</p>', $this->get('/pages/contact')['body']);
    }

    /**
     * R23-R-F3: a `{% cache %}` block that asks which version is shown, with nothing of the entry's in it, kept the old
     * design once the winner was shown: it's cleared with the page now
     */
    public function testACachedBlockThatAsksForTheVersionBelongsToThePage(): void
    {
        $page = $this->pages['original-page'];
        $elements = Craft::$app->getElements();
        Craft::$app->getUrlManager()->setMatchedElement($page);
        $elements->startCollectingCacheInfo();
        try {
            (new \livehand\abtestcraft\variables\ABTestCraftVariable())->isShowingVariant();
        } finally {
            [$dependency] = $elements->stopCollectingCacheInfo();
            Craft::$app->getUrlManager()->setMatchedElement(false);
        }
        $this->assertContains("element::{$page->id}", $dependency->tags ?? []);
    }

    public function testAWinnerThatIsntServedLeavesTheOriginal(): void
    {
        $this->createTest(['status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT, 'endedAt' => '-1 day']);

        $this->assertSame('Original page', $this->title($this->get('/pages/original-page')));
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * @param array<string, mixed> $attributes
     */
    public function testPreviewLinksShowEitherVersionWithoutCounting(): void
    {
        $test = $this->createTest();
        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $path = '/pages/original-page?abtestcraft-preview=' . $link->token;

        $variant = $this->get($path);
        $this->assertSame(200, $variant['status']);
        $this->assertSame('Variant page', $this->title($variant), 'The variant by default');
        $this->assertStringContainsString('abtestcraft-preview-bar', $variant['body'], 'Preview bar');
        $this->assertStringContainsString('Preview only, not counted', $variant['body']);
        $this->assertSame([], $this->abtestcraftCookies($variant), 'No cookies');
        $this->assertStringNotContainsString('"testHandle"', $variant['body'], 'No tracking script');
        $this->assertStringContainsString('noindex', $variant['headers']['x-robots-tag'] ?? '', 'Kept out of search engines');
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $variant['body'], 'Also in the page');
        $this->assertSame('no-referrer', $variant['headers']['referrer-policy'] ?? null, "The token isn't sent to other sites");
        $this->assertPrivate($variant);

        $original = $this->get($path . '&abtestcraft-version=control');
        $this->assertSame('Original page', $this->title($original), 'Switched to the original');
        $this->assertSame([], $this->abtestcraftCookies($original));

        $this->assertSame(0, $this->visitorCount($test), 'Nobody assigned');
        $this->assertSame(['control' => 0, 'variant' => 0], $this->dailyVisitors($test), 'Nothing counted');
        $this->assertNotNull(ABTestCraft::getInstance()->shareLinks->getLinkById((int) $link->id)?->lastUsedAt, 'Last opened recorded');

        // Real visitors are still assigned and counted as usual
        $visitor = $this->get('/pages/original-page');
        $this->assertNotEmpty($this->abtestcraftCookies($visitor));
        $this->assertSame(1, $this->visitorCount($test));
    }

    public function testPreviewLinksWorkBeforeTheTestStarts(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT]);
        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_PREVIEW, null);

        $response = $this->get('/pages/original-page?abtestcraft-preview=' . $link->token);
        $this->assertSame('Variant page', $this->title($response));
        $this->assertSame([], $this->abtestcraftCookies($response));
        $this->assertSame('Original page', $this->title($this->get('/pages/original-page')), 'Everyone else: the original');
    }

    public function testExpiredRevokedAndMisusedPreviewLinksShowTheLivePage(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest(['trafficSplit' => 100]);

        $expired = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 1);
        Db::update('{{%abtestcraft_share_links}}', ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $expired->id]);
        $revoked = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $shareLinks->revoke($revoked);
        $report = $shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
        $cases = [
            'expired' => $expired->token,
            'revoked' => $revoked->token,
            'a results link' => $report->token,
            'tampered' => substr($expired->token, 0, -2) . 'xx',
            'junk' => '<script>',
        ];
        foreach ($cases as $case => $token) {
            $response = $this->get('/pages/original-page?abtestcraft-preview=' . rawurlencode($token));
            $this->assertSame('Original page', $this->title($response), "{$case}: the live page");
            $this->assertStringContainsString('has expired or was revoked', $response['body'], "{$case}: says so");
            $this->assertSame([], $this->abtestcraftCookies($response), "{$case}: not assigned");
        }

        // A valid link used on another page doesn't show the variant there
        $valid = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $response = $this->get('/pages/contact?abtestcraft-preview=' . $valid->token);
        $this->assertSame('Contact', $this->title($response));
        $this->assertStringContainsString('has expired or was revoked', $response['body']);

        $this->assertSame(0, $this->visitorCount($test), 'Nobody assigned');
    }

    public function testResultsLinks(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest();
        Db::update('{{%abtestcraft_tests}}', ['learnings' => 'Shorter forms won.'], ['id' => $test->id]);
        $link = $shareLinks->create($test, ShareLink::TYPE_REPORT, 30);

        $response = $this->get('/actions/abtestcraft/report?link=' . $link->token);
        $this->assertSame(200, $response['status'], substr(strip_tags($response['body']), 0, 500));
        $this->assertStringContainsString('<h1>Front-end test</h1>', $response['body']);
        $this->assertStringContainsString('id="abtc-verdict-title"', $response['body'], 'The verdict');
        $this->assertStringContainsString('Shorter forms won.', $response['body'], 'Learnings, read-only');
        $this->assertStringContainsString('Save as PDF', $response['body']);
        foreach (['End test', 'Edit test', 'Save learnings', 'Share with clients', 'abtestcraft/tests/'] as $admin) {
            $this->assertStringNotContainsString($admin, $response['body'], "No admin controls: {$admin}");
        }
        $this->assertStringContainsString('no-store', $response['headers']['cache-control'] ?? '');
        $this->assertStringContainsString('noindex', $response['headers']['x-robots-tag'] ?? '');
        $this->assertSame([], $this->abtestcraftCookies($response));

        $preview = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $shareLinks->revoke($link);
        foreach (['revoked' => $link->token, 'a preview link' => $preview->token, 'missing' => ''] as $case => $token) {
            $response = $this->get('/actions/abtestcraft/report?link=' . $token);
            $this->assertSame(404, $response['status'], $case);
            $this->assertStringContainsString('no longer available', $response['body'], $case);
            $this->assertStringNotContainsString('Front-end test', $response['body'], "{$case}: nothing about the test");
        }
    }

    private function createTest(array $attributes = []): Test
    {
        $record = new TestRecord();
        $record->siteId = (int) $this->pages['original-page']->siteId;
        $record->name = 'Front-end test';
        $record->handle = $attributes['handle'] ?? 'frontEnd' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $this->pages['original-page']->id;
        $record->variantType = isset($attributes['variantDraftId']) ? Test::VARIANT_TYPE_DRAFT : Test::VARIANT_TYPE_ENTRY;
        $record->goalType = Goal::TYPE_PHONE;
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        $record->winnerVariant = $attributes['winnerVariant'] ?? null;
        $record->serveWinner = $attributes['serveWinner'] ?? false;
        $record->serveWinnerToGroup = $attributes['serveWinnerToGroup'] ?? false;
        $record->targeting = $attributes['targeting'] ?? null;
        $record->goalScope = $attributes['goalScope'] ?? Test::GOAL_SCOPE_ANY;
        $record->startedAt = Db::prepareDateForDb(new DateTime('-1 day'));
        $record->endedAt = isset($attributes['endedAt']) ? Db::prepareDateForDb(new DateTime($attributes['endedAt'])) : null;
        $record->save(false);
        $this->testIds[] = (int) $record->id;
        TestVariants::add(
            $record->id,
            isset($attributes['variantDraftId']) ? null : $this->pages['variant-page']->id,
            $attributes['variantDraftId'] ?? null,
            $attributes['trafficSplit'] ?? 50,
        );

        $goals = [
            Goal::TYPE_PHONE => [],
            Goal::TYPE_PAGE => ['pageUrl' => '/pages/contact', 'matchType' => Goal::MATCH_EXACT],
        ];
        $order = 0;
        foreach ($goals as $type => $config) {
            $goal = new GoalRecord();
            $goal->testId = $record->id;
            $goal->goalType = $type;
            $goal->isEnabled = true;
            $goal->config = $config;
            $goal->sortOrder = $order++;
            $goal->save(false);
        }

        $test = \livehand\abtestcraft\ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
        $this->assertNotNull($test);

        return $test;
    }

    /**
     * Store a test's variants: key => [draftId, share]
     *
     * @param array<string, array{int|null, int}> $variants
     */
    private function addVariants(Test $test, array $variants): void
    {
        $i = 0;
        foreach ($variants as $key => [$draftId, $share]) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_variants}}', ['testId' => $test->id, 'key' => $key])->execute();
            Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_variants}}', [
                'testId' => $test->id,
                'key' => $key,
                'sortOrder' => $i++,
                'draftId' => $draftId,
                'trafficShare' => $share,
            ])->execute();
        }
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
    }

    /**
     * A page in the Guides structure (deleted after the test)
     */
    private function guidePage(string $title, ?Entry $parent = null): Entry
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('guides');
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => (int) $this->pages['original-page']->siteId,
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title) . '-' . strtolower(StringHelper::randomString(6)),
        ]);
        if ($parent !== null) {
            $entry->setParentId((int) $parent->id);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        $this->guidePageIds[] = (int) $entry->id;

        return $entry;
    }

    /**
     * A draft of the original page with another title
     */
    private function variantDraft(string $title): Entry
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->pages['original-page'], null, 'A/B test variant');
        $draft->title = $title;
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));

        return $draft;
    }

    /**
     * Settings in the site's config/abtestcraft.php (read on every request)
     *
     * @param array<string, mixed> $settings
     */
    private function useSiteConfig(array $settings): void
    {
        $file = CRAFT_ROOT_PATH . '/config/abtestcraft.php';
        if (file_exists($file)) {
            $this->markTestSkipped("The site already has {$file}");
        }
        file_put_contents($file, '<?php return ' . var_export($settings, true) . ';');
        $this->configFile = $file;
    }

    /**
     * @param array<string, string> $cookies
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function get(string $path, array $cookies = [], string $userAgent = self::BROWSER): array
    {
        return $this->request('GET', $path, [], $cookies, $userAgent);
    }

    /**
     * @param array<string, string> $data
     * @param array<string, string> $cookies
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function post(string $path, array $data, array $cookies = [], array $headers = []): array
    {
        return $this->request('POST', $path, $data, $cookies, self::BROWSER, $headers);
    }

    /**
     * @param array<string, string> $data
     * @param array<string, string> $cookies
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function request(
        string $method,
        string $path,
        array $data,
        array $cookies,
        string $userAgent,
        array $extraHeaders = [],
        bool $allowServerError = false,
    ): array {
        $headers = [];
        $setCookies = [];
        $curl = curl_init($this->baseUrl . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/json', ...$extraHeaders],
            CURLOPT_HEADERFUNCTION => function($curl, string $line) use (&$headers, &$setCookies): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    if ($name === 'set-cookie') {
                        // name=value; attributes. A removed cookie comes back empty.
                        [$pair] = explode(';', $value, 2);
                        [$cookieName, $cookieValue] = array_pad(explode('=', $pair, 2), 2, '');
                        $removed = preg_match('/max-age=0|expires=[^;]*19[67]0/i', $value) === 1;
                        $setCookies[urldecode($cookieName)] = $removed ? '' : urldecode($cookieValue);
                    } else {
                        // A header sent more than once (Vary, Link), as one list
                        $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
                    }
                }

                return strlen($line);
            },
        ]);
        if ($cookies) {
            curl_setopt($curl, CURLOPT_COOKIE, implode('; ', array_map(
                fn($name, $value) => $name . '=' . rawurlencode((string) $value),
                array_keys($cookies),
                $cookies,
            )));
        }
        if ($method === 'HEAD') {
            curl_setopt($curl, CURLOPT_NOBODY, true);
        }
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
        }

        $body = curl_exec($curl);
        $this->assertIsString($body, "{$method} {$path}: " . curl_error($curl));
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$allowServerError) {
            $this->assertLessThan(500, $status, "{$method} {$path} returned {$status}: " . substr(strip_tags($body), 0, 500));
        }

        return [
            'status' => $status,
            'headers' => $headers,
            // What the browser holds now, and what this response set
            'cookies' => array_merge($cookies, $setCookies),
            'newCookies' => $setCookies,
            'body' => $body,
            'json' => json_decode($body, true),
        ];
    }

    /**
     * A logged-in admin's session cookies (a temporary user: delete it after)
     *
     * @return array{0: array<string, string>, 1: \craft\elements\User}
     */
    private function editorSession(): array
    {
        $password = bin2hex(random_bytes(12));
        $user = new \craft\elements\User();
        $user->username = 'r11editor' . strtolower(\craft\helpers\StringHelper::randomString(6));
        $user->email = $user->username . '@example.com';
        $user->admin = true;
        $user->active = true;
        $user->pending = false;
        $user->newPassword = $password;
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false), 'Temporary editor');

        try {
            $info = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['Accept: application/json']);
            $login = $this->post('/actions/users/login', [
                'loginName' => $user->username,
                'password' => $password,
                'CRAFT_CSRF_TOKEN' => $info['json']['csrfTokenValue'] ?? '',
            ], $info['cookies'], ['Accept: application/json']);
            $this->assertTrue(
                (bool) ($login['json']['success'] ?? isset($login['json']['returnUrl'])),
                'Logged in: ' . substr($login['body'], 0, 200)
            );
        } catch (\Throwable $e) {
            // A failed login mustn't leave the temporary admin behind
            Craft::$app->getElements()->deleteElement($user, true);
            throw $e;
        }

        return [$login['cookies'], $user];
    }

    /**
     * @param array{body: string} $response
     */
    /**
     * A test's cookie: the version, a dot, and the first 12 characters of the test's UID
     */
    private function cookieFor(Test $test, string $version): string
    {
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertNotEmpty($test?->uid);

        return $version . '.' . substr(str_replace('-', '', strtolower($test->uid)), 0, 12);
    }

    private function title(array $response): string
    {
        $this->assertMatchesRegularExpression('#<h1 id="page-title">(.*?)</h1>#', $response['body'], 'Page title');
        preg_match('#<h1 id="page-title">(.*?)</h1>#', $response['body'], $match);

        return html_entity_decode($match[1]);
    }

    /**
     * ABTestCraft cookies the response set
     *
     * @param array<string, mixed> $response
     * @return array<string, string>
     */
    private function abtestcraftCookies(array $response): array
    {
        return array_filter(
            $response['newCookies'],
            fn($name) => str_starts_with((string) $name, '_abtestcraft_'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param array{headers: array<string, string>} $response
     */
    private function assertPrivate(array $response): void
    {
        $cacheControl = strtolower($response['headers']['cache-control'] ?? '');
        $this->assertStringContainsString('private', $cacheControl, 'Not stored by shared caches');
        $this->assertStringContainsString('no-cache', $cacheControl);
    }

    private function visitorCount(Test $test): int
    {
        return (int) VisitorRecord::find()->where(['testId' => $test->id])->count();
    }

    /**
     * @return array{control: int, variant: int}
     */
    private function dailyVisitors(Test $test): array
    {
        $counts = ['control' => 0, 'variant' => 0];
        $rows = (new Query())->select(['variant', 'visitors' => 'SUM([[visitors]])'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => null])
            ->groupBy(['variant'])->all();
        foreach ($rows as $row) {
            $counts[$row['variant']] = (int) $row['visitors'];
        }

        return $counts;
    }

    private function impressions(Test $test): int
    {
        return (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => null])->sum('[[impressions]]');
    }

    private function convertedVisitors(Test $test, string $goalType): int
    {
        return (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => $goalType])
            ->sum('[[convertedVisitors]]');
    }
}
