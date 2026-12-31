<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\FirstCopies;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\ProbeVisit;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\tests\Support\CloudflareVisits;

/**
 * Copies of ready pages at Cloudflare for people who are new to the site. Cloudflare has drawn a number for them.
 */
final class CloudflareFirstVisitsIntegrationTest extends Unit
{
    use CloudflareVisits {
        _after as private leaveCloudflare;
    }

    /** The numbers of each version's visitors at 50/50 */
    private const NUMBERS = ['control' => [0, 1], 'variant' => [2, 3]];

    private const AD = 'utm_source=mail&utm_campaign=spring';

    /** Cookie banners do this. Nobody new has the cookie. */
    private const BANNER = "{{ craft.app.request.rawCookies.has('banner') ? 'Hello again' }}";

    /** In the script that puts someone new in the test */
    private const JOINS = 'A._first=A._joining=';

    protected function _after(): void
    {
        $this->checksQueued(isTaken: true);
        $this->leaveCloudflare();
    }

    /** How many checks wait in the site's queue */
    private function checksQueued(bool $isTaken = false): int
    {
        $checks = ['description' => 'Checking Cloudflare for an A/B test'];
        $queued = (int) (new Query())->from(Table::QUEUE)->where($checks)->count();
        if ($isTaken) {
            Craft::$app->getDb()->createCommand()->delete(Table::QUEUE, $checks)->execute();
        }

        return $queued;
    }

    /**
     * The site is connected, and the page has passed the check. Enough new visitors came to it for everyone new to get
     * the same page in these versions, on computers and on phones, and one's browser reported it.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $test
     * @param string[] $versions
     * @param string $code The site's own (keepReady())
     */
    private function haveCopies(
        string $twig = '',
        array $settings = [],
        array $test = [],
        array $versions = ['control', 'variant'],
        string $code = '',
    ): void {
        $this->keepReady($settings, $code);
        $this->test = $this->createTest($test);
        if ($twig !== '') {
            $this->addToPage($twig);
        }
        Connection::begin(Address::host($this->baseUrl));
        $this->check(Probe::PASSED, Probe::PASSED);
        $this->visitorsCome($versions);
        ABTestCraft::getInstance()->cloudflareCheck->refresh($this->baseUrl . self::PAGE);
    }

    /** @param string[] $versions */
    private function visitorsCome(array $versions = ['control', 'variant']): void
    {
        foreach ($versions as $version) {
            foreach ([self::BROWSER, self::PHONE, self::BROWSER, self::PHONE] as $i => $browser) {
                $this->later($i === 2 ? 61 : 0);
                $this->open(101 + $i, self::NUMBERS[$version][0], browser: $browser);
            }
        }
    }

    /** Someone of a kind that wasn't there before in each of the versions: their page is made and compared */
    private function firstOfAKindCome(string $query = '', array $headers = []): void
    {
        foreach (self::NUMBERS as $version => $numbers) {
            $this->assertIsTheirOwn($this->open(40 + $numbers[0], $numbers[0], $query, headers: $headers), $version);
        }
    }

    /**
     * Someone new opens the page, as Cloudflare passes it on
     *
     * @param string $query What an ad had added to its address
     * @param string[] $headers
     * @return array<string, mixed>
     */
    private function open(
        int $who,
        int $number,
        string $query = '',
        string $browser = self::BROWSER,
        array $headers = [],
    ): array {
        $path = self::PAGE . '?__abtc=' . ($query === '' ? 'r' : 'ra') . $number;

        return $this->visit($who, [], $path, $browser, [self::RAY, "X-ABTestCraft-Query: ?$query", ...$headers]);
    }

    /**
     * What the script in someone's copy does: it gives them the cookies, and reports them
     *
     * @param array<string, mixed> $copy
     * @param array<string, string>|null $cookies Other ones than the copy's
     * @return array<string, mixed>
     */
    private function join(array $copy, string $query = '', ?array $cookies = null, bool $isView = true): array
    {
        $this->assertSame(1, preg_match('/\bvar c=(\{[^}]+\}),end=/', $copy['body'], $given), $copy['body']);
        $this->assertSame(1, preg_match("/\\.append\\('mark',(\"[^\"]+\")\\)/", $copy['body'], $mark));
        $cookies ??= Json::decode($given[1]) + ['_abtestcraft_vid' => StringHelper::UUID()];

        return $this->reportMark(Json::decode($mark[1]), $cookies, $isView, $query === '' ? '' : "?$query");
    }

    /**
     * @param array<string, mixed> $page For one person
     * @param bool $isCountedHere Whether they're in the test now, or their browser puts them in it
     */
    private function assertIsTheirOwn(array $page, string $version, bool $isCountedHere = false): void
    {
        $this->assertSame('no-store', $page['headers'][self::SAYS] ?? null);
        $this->assertStringContainsString('private', $page['headers']['cache-control']);
        $this->assertStringContainsString("<p id=\"page-version\">$version", $page['body']);
        $this->assertSame($isCountedHere ? 0 : 1, substr_count($page['body'], self::JOINS));
        $this->assertSame($isCountedHere, $page['newCookies'] !== []);
    }

    /** @param array<string, mixed> $page */
    private static function isCopy(array $page): bool
    {
        return str_starts_with($page['headers'][self::SAYS] ?? '', 'public');
    }

    public function testTheirNumberSaysWhichVersionTheyGet(): void
    {
        $this->keepReady();
        $this->test = $this->createTest();
        foreach (self::NUMBERS as $version => $numbers) {
            foreach ($numbers as $number) {
                $before = $this->counted();
                $page = $this->open(1 + $number, $number);
                $this->assertIsTheirOwn($page, $version, isCountedHere: true);
                $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counted());
                $cookie = "_abtestcraft_{$this->test->siteId}_{$this->test->handle}";
                $this->assertStringStartsWith("$version.", $page['newCookies'][$cookie]);
                $this->assertArrayNotHasKey(self::COOKIE, $page['newCookies']);
                // It stays theirs: Cloudflare draws none for people with cookies
                $again = $this->visit(1 + $number, $page['cookies'], headers: [self::RAY]);
                $this->assertStringContainsString("<p id=\"page-version\">$version", $again['body']);
            }
        }
    }

    public function testOnceEveryoneNewGetsTheSamePageItsACopy(): void
    {
        $this->haveCopies();
        $before = $this->counted();
        $bodies = [];
        foreach (self::NUMBERS as $version => $numbers) {
            foreach ($numbers as $number) {
                foreach ([self::BROWSER, self::PHONE] as $i => $browser) {
                    $copy = $this->open(1 + 2 * $number + $i, $number, browser: $browser);
                    $this->assertIsCopy($copy, $version);
                    $this->assertSame('copy', $copy['headers']['x-abtestcraft-page']);
                    $this->assertSame('private, no-cache', $copy['headers']['cache-control'], 'Browsers ask each time');
                    $bodies[$version][] = $copy['body'];
                }
            }
            $this->assertCount(1, array_unique($bodies[$version]), 'The same, whoever asks for it');
            $this->assertStringNotContainsString(self::RAY, $bodies[$version][0]);
        }
        $this->assertSame($before, $this->counted(), 'Their browsers count them');
        // It's their page, with a script more
        $own = $this->visit(9, $this->in($this->test, 'variant'));
        $script = '#<script data-cfasync="false">\(function\(\)\{\nvar A=window.ABTestCraft=.*?</script>#s';
        $this->assertSame($own['body'], preg_replace($script, '', $bodies['variant'][0], count: $count));
        $this->assertSame(1, $count);
    }

    /** (A search engine's results.) Whoever it's for may never open it. */
    public function testABrowserThatAsksAheadOfAClickGetsACopyOrNothing(): void
    {
        $this->haveCopies();
        $before = $this->counted();
        $ahead = ['Sec-Purpose: prefetch;anonymous-client-ip'];
        $copy = $this->open(1, 2, headers: $ahead);
        $this->assertIsCopy($copy);
        $this->assertSame($this->open(2, 2)['body'], $copy['body']);

        $refused = ['a bot' => $this->open(1, 2, browser: 'HeadlessChrome/126.0', headers: $ahead)];
        $this->check(Probe::PASSED, Probe::NOT_LISTED);
        $refused['no copies'] = $this->open(1, 2, headers: $ahead);
        foreach ($refused as $why => $page) {
            $this->assertSame([410, 'no-store'], [$page['status'], $page['headers'][self::SAYS] ?? null], $why);
            $this->assertStringNotContainsString(self::JOINS, $page['body'], $why);
        }
        $this->assertSame($before, $this->counted());
    }

    public function testTheirBrowserPutsThemInTheTestAndCountsThem(): void
    {
        $this->haveCopies();
        $before = $this->counted();
        $copy = $this->open(1, 2);

        $answer = $this->join($copy);

        $this->assertTrue($answer['json']['success']);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counted());
        $cookie = "_abtestcraft_{$this->test->siteId}_{$this->test->handle}";
        $this->assertStringStartsWith('variant.', $answer['newCookies'][$cookie], 'Renewed, as with any page');
        $this->assertArrayNotHasKey(self::COOKIE, $answer['newCookies'], 'Their next page has their copy’s name');
        $visitor = VisitorRecord::findOne(['visitorId' => $answer['cookies']['_abtestcraft_vid']]);
        $this->assertSame('variant', $visitor?->variant);

        // The same page again, in the browser's own memory
        $this->join($copy, cookies: $answer['cookies'], isView: false);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counted());
        // From then on they're someone who comes back
        $page = $this->visit(1, $answer['cookies'], headers: [self::RAY]);
        $this->assertStringContainsString('<p id="page-version">variant', $page['body']);
        $answer = $this->reportMark($this->mark($page), $page['cookies']);
        $this->assertMatchesRegularExpression('/^2~c[a-f0-9]{19}~$/D', $answer['newCookies'][self::COOKIE] ?? '');
        $this->assertSame([$before[0] + 1, $before[1] + 2], $this->counted());
    }

    /** Cloudflare asks for their copy by the number alone, and says beside it what the ad had added */
    public function testWhatAnAdAddsReachesThePage(): void
    {
        $this->keepReady();
        $this->test = $this->createTest();
        $this->addToPage('<p id="extra">{{ craft.app.request.url }} {{ craft.app.request.queryString }}</p>');
        // (The second one is written in another way than PHP would)
        foreach ([self::AD, 'utm_term=red%20shoes&gclid=a.b_c&utm_content'] as $i => $query) {
            $page = $this->open(1 + $i, 2, $query);
            $this->assertIsTheirOwn($page, 'variant', isCountedHere: true);
            $this->assertSame(self::PAGE . "?$query $query", $this->extra($page));
        }
        $this->assertSame(self::PAGE . ' ', $this->extra($this->open(3, 2)));
        $visitors = VisitorRecord::findAll(['testId' => $this->test->id, 'utmSource' => 'mail']);
        $this->assertSame(['spring'], array_column($visitors, 'utmCampaign'));
    }

    /** ... which may not matter for the page: the check opens it with all of that, and then it's still the same */
    public function testVisitorsFromAdsGetCopiesOnceThePageIsKnownToBeTheSame(): void
    {
        $this->haveCopies();
        $this->firstOfAKindCome(self::AD);
        $this->assertSame(0, $this->checksQueued());

        $this->assertIsTheirOwn($this->open(1, 2, self::AD), 'variant');
        $this->assertIsTheirOwn($this->open(2, 0, self::AD), 'control');
        $this->assertSame(1, $this->checksQueued(isTaken: true), 'Now it’s worth finding out');
        $before = $this->counted();
        $this->checkForAds();
        $this->assertSame($before, $this->counted());

        $copy = $this->open(3, 2, self::AD);
        $this->assertIsCopy($copy);
        $this->assertIsCopy($this->open(4, 0, self::AD), 'control');
        $this->assertSame($copy['body'], $this->open(5, 3, 'gclid=abc123')['body'], 'Whichever ad it was');
        $answer = $this->join($copy, self::AD);
        $visitor = VisitorRecord::findOne(['visitorId' => $answer['cookies']['_abtestcraft_vid']]);
        $this->assertSame(
            ['mail', 'spring', 'desktop', 'new'],
            [$visitor->utmSource, $visitor->utmCampaign, $visitor->device, $visitor->visitorType],
        );
        // The first ones of another campaign show whether it has a page of its own
        $this->firstOfAKindCome('utm_campaign=autumn');
        $this->assertIsCopy($this->open(6, 2, 'utm_campaign=autumn&utm_term=shoes'));

        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $this->visitorsCome(['variant']);
        $this->assertIsCopy($this->open(7, 2));
        $this->assertFalse(self::isCopy($this->open(8, 2, self::AD)), 'It’s another page now');
    }

    /** @dataProvider adsPages */
    public function testAPageThatAdsCanChangeHasCopiesForOthersOnly(string $twig): void
    {
        $this->haveCopies("<p id=\"extra\">$twig</p>");
        $this->checkForAds();
        $this->firstOfAKindCome(self::AD);
        $this->assertIsCopy($this->open(1, 2));
        $page = $this->open(2, 2, self::AD);
        $this->assertIsTheirOwn($page, 'variant');
        $this->assertSame('mail', $this->extra($page));
        $this->assertSame(0, $this->checksQueued(), 'There’s nothing to find out');
    }

    /** @return array<string, string[]> */
    public static function adsPages(): array
    {
        return [
            'a field that’s filled in' => ["{{ craft.app.request.getParam('utm_source') }}"],
            'something for one campaign' => [
                "{% if craft.app.request.getQueryParam('utm_source') == 'mail' %}mail{% endif %}",
            ],
            // (Nothing in the site's code says so)
            'its own address in a link' => ["{{ craft.app.request.url|split('utm_source=')|last|slice(0, 4) }}"],
        ];
    }

    /** @dataProvider reasons */
    public function testWhoGetsTheirOwnPageInstead(string $why): void
    {
        $this->haveCopies(
            settings: $why === 'visitors are asked first' ? ['requireConsent' => true] : [],
            test: match ($why) {
                'only phones are tested' => ['targeting' => Json::encode(['device' => 'mobile'])],
                'the split can’t be shared out' => ['trafficSplit' => 40],
                default => [],
            },
        );
        $plugin = ABTestCraft::getInstance();
        $this->check(...match ($why) {
            'the check failed' => ['mixed', null],
            'the check failed for new visitors' => [Probe::PASSED, 'kept-for-new'],
            'the check wasn’t made for new visitors' => [Probe::PASSED, null],
            default => [Probe::PASSED, Probe::PASSED],
        });
        match ($why) {
            'the site was disconnected' => Connection::end(Address::host($this->baseUrl)),
            'the test was paused' => $plugin->tests->pauseTest($this->test),
            'no browser has reported the page' => Craft::$app->getCache()->delete($this->checksKey('reported')),
            default => null,
        };
        [$number, $query] = ['r2', ''];
        $headers = $why === 'signed in with a password' ? ['Authorization: Basic YTpi'] : [];
        $cookies = $why === 'they have a cookie' ? ['theme' => 'dark'] : [];
        [$number, $query] = match ($why) {
            'there’s no such number' => ['r4', '?'],
            'a number is in their own link' => ['r2', '?__abtc=r2'],
            'the fourth rule is missing' => ['r2', null],
            default => ['r2', '?'],
        };
        $path = self::PAGE . "?__abtc=$number";
        $headers = [self::RAY, ...($query === null ? [] : ["X-ABTestCraft-Query: $query"]), ...$headers];

        $page = $this->visit(1, $cookies, $path, headers: $headers);

        $this->assertSame('no-store', $page['headers'][self::SAYS] ?? null);
        $this->assertNotSame('copy', $page['headers']['x-abtestcraft-page'] ?? null);
        $this->assertStringNotContainsString(self::JOINS, $page['body']);
        $this->assertStringNotContainsString('__abtc', $page['body']);
    }

    /**
     * Cloudflare asks for a page while it still hands out an old copy, and nobody sees the answer if it isn't one to
     * keep. So whoever gets a page of their own is counted by their browser too.
     */
    public function testWhoeverGetsAPageOfTheirOwnIsCountedByTheirBrowserToo(): void
    {
        $this->haveCopies();
        [$people, $views] = $this->counted();
        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $made = $this->open(1, 2, self::AD);
        $this->assertSame('Edited', $this->title($made));
        // (Then it's ready for others with a computer. No phone was there yet, so it's not a copy for everyone.)
        foreach ([1, 2, 3] as $who) {
            $this->assertIsTheirOwn($this->open($who, 0), 'control');
            $this->assertIsTheirOwn($this->open($who, 2), 'variant');
            $this->later(31);
        }
        $ready = $this->open(4, 2);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame([$people, $views], $this->counted());

        $copies = ABTestCraft::getInstance()->cloudflareCopies;
        $fromCloudflare = $copies->viewsToday();
        foreach ([[$made, self::AD, 'mail'], [$ready, '', '']] as [$page, $query, $source]) {
            $this->assertIsTheirOwn($page, 'variant');
            $answer = $this->join($page, $query);
            $this->assertSame([++$people, ++$views], $this->counted());
            $visitor = VisitorRecord::findOne(['visitorId' => $answer['cookies']['_abtestcraft_vid']]);
            $this->assertSame(['variant', $source], [$visitor?->variant, $visitor?->utmSource]);
        }
        $this->assertSame($fromCloudflare, $copies->viewsToday(), 'Those weren’t');
    }

    /** ... also when there are no more copies of the page: Cloudflare goes on asking until the last one is gone */
    public function testNobodyIsCountedForAPageThatCloudflareAsksForAfterItsLastCopy(): void
    {
        $this->haveCopies();
        $this->assertIsCopy($this->open(1, 2));
        $before = $this->counted();
        $audience = fn(?string $of) => TestRecord::updateAll(['targeting' => $of], ['id' => $this->test->id]);
        foreach (
            [
                'nothing is known about it any more' => static fn() => ABTestCraft::getInstance()->cloudflareCheck->forget(),
                'its check failed' => fn() => $this->check('mixed'),
                'its check failed for new visitors' => fn() => $this->check(Probe::PASSED, 'kept-for-new'),
                'the test is for some now' => fn() => $audience(Json::encode(['device' => 'desktop'])),
            ] as $why => $change
        ) {
            $change();
            $this->assertIsTheirOwn($this->open(1, 2), 'variant');
            $this->assertSame($before, $this->counted(), $why);
        }

        // Where browsers can't count them, it's done here ...
        $audience(null);
        $this->check(Probe::PASSED, Probe::POLICY);
        $this->assertIsTheirOwn($this->open(2, 2), 'variant', isCountedHere: true);
        // ... and once the last copy is gone
        $this->check('mixed');
        $this->assertIsTheirOwn($this->open(3, 2), 'variant');
        $this->haveNoCopiesLeft();
        $this->assertIsTheirOwn($this->open(3, 2), 'variant', isCountedHere: true);
        $this->assertSame([$before[0] + 2, $before[1] + 2], $this->counted());
    }

    /** ... unless there's no room for the script in it */
    public function testACompressedPageIsCountedHere(): void
    {
        $this->haveCopies(code: <<<'PHP'
            \yii\base\Event::on(\craft\web\Response::class, 'afterPrepare', static function ($event) {
                $response = $event->sender;
                $isAsked = Craft::$app->getRequest()->getHeaders()->get('Accept-Encoding') === 'gzip';
                if ($isAsked && !str_starts_with($response->content, "\x1f\x8b")) {
                    $response->content = gzencode($response->content);
                    $response->headers->set('Content-Encoding', 'gzip');
                }
            });
            PHP);
        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $before = $this->counted();

        $page = $this->open(1, 2, headers: ['Accept-Encoding: gzip']);

        $this->assertIsTheirOwn(['body' => gzdecode($page['body'])] + $page, 'variant', isCountedHere: true);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counted());
    }

    /** Whoever comes to a page below the tested one first, and that's the test's goal, hasn't seen a version of it */
    public function testNobodyJoinsOnTheGoalsPage(): void
    {
        $this->keepReady();
        $this->pages['original-page'] = $this->guidePage('Original guide');
        $this->pages['variant-page'] = $this->guidePage('Variant guide');
        $path = '/' . $this->guidePage('Guide below', $this->pages['original-page'])->uri;
        $this->test = $this->createTest();
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($this->test));
        Connection::begin(Address::host($this->baseUrl));
        $this->check(Probe::PASSED, Probe::PASSED, path: $path);
        ABTestCraft::getInstance()->cloudflareCheck->refresh($this->baseUrl . $path);
        $open = fn(): array => $this->visit(1, [], "$path?__abtc=r2", headers: [self::RAY, 'X-ABTestCraft-Query: ?']);
        $this->assertStringContainsString(self::JOINS, $open()['body']);

        GoalRecord::updateAll(
            ['config' => ['pageUrl' => $path, 'matchType' => Goal::MATCH_EXACT]],
            ['testId' => $this->test->id, 'goalType' => Goal::TYPE_PAGE],
        );

        $page = $open();
        $this->assertSame(200, $page['status']);
        $this->assertStringNotContainsString(self::JOINS, $page['body']);
        $this->assertSame([], $page['newCookies']);
        $this->assertSame([0, 0], $this->counted());
    }

    /** What it would do isn't known */
    public function testASiteThatAssignsVersionsItselfHasNoneForNewVisitors(): void
    {
        $test = $this->createTest();
        $plugin = ABTestCraft::getInstance();
        $this->assertNull(FirstCopies::obstacle($test));
        $own = $plugin->assignment;
        $plugin->set('assignment', new class extends AssignmentService {
        });
        try {
            $this->assertSame(FirstCopies::OWN_RULES, FirstCopies::obstacle($test));
        } finally {
            $plugin->set('assignment', $own);
        }
    }

    /** @return array<string, string[]> */
    public static function reasons(): array
    {
        $all = [
            'there’s no such number', 'a number is in their own link', 'the fourth rule is missing', 'they have a cookie',
            'signed in with a password', 'the check failed', 'the check failed for new visitors',
            'the check wasn’t made for new visitors', 'no browser has reported the page', 'the site was disconnected',
            'the test was paused', 'visitors are asked first', 'only phones are tested', 'the split can’t be shared out',
        ];

        return array_combine($all, array_map(static fn(string $why) => [$why], $all));
    }

    /** The version whose page comes from close by would seem the better one */
    public function testNoVersionHasCopiesUntilAllHave(): void
    {
        $this->haveCopies(versions: ['variant']);
        $this->assertIsTheirOwn($this->open(1, 2), 'variant');
        $this->visitorsCome(versions: ['control']);
        $this->assertIsCopy($this->open(2, 2));
        $this->assertIsCopy($this->open(3, 0), 'control');
    }

    /** Someone with a trait that nobody had so far shows whether their page is the same: then others like them get it */
    public function testSomeoneOfANewKindHasTheirPageMadeFirst(): void
    {
        $this->haveCopies();
        $german = ['Accept-Language: de-DE,de;q=0.9'];
        $this->firstOfAKindCome(headers: $german);
        $this->assertIsCopy($this->open(1, 2, headers: $german));
        $this->assertIsCopy($this->open(2, 0, headers: $german), 'control');
    }

    /**
     * Whoever gets a page under a number, it has to be the same for all of them
     *
     * @dataProvider questions
     */
    public function testWhatAPageMayAskAboutThem(string $twig, bool $hasCopies = false): void
    {
        $this->haveCopies($twig);
        $this->assertSame($hasCopies, self::isCopy($this->open(1, 2)));
    }

    /** @return array<string, array{0: string, 1?: bool}> */
    public static function questions(): array
    {
        $ask = static fn(string $what) => "<p>{{ craft.app.request.$what ? 'yes' : 'no' }}</p>";

        return [
            'a cookie: they have none' => [$ask("rawCookies.has('banner')"), true],
            'a parameter: their address has none' => [$ask("getParam('color')"), true],
            'whether a script asks for it' => [$ask('isAjax'), true],
            'what it can be written in' => ["{% header 'Vary: Accept-Encoding' %}", true],
            'whether it’s a phone' => [$ask('isMobileBrowser()')],
            'the browser' => [$ask("headers.has('User-Agent')")],
            'the language' => [$ask("headers.has('Accept-Language')")],
            'where they came from' => [$ask("headers.has('Referer')")],
            'dark mode' => [$ask("headers.has('Sec-CH-Prefers-Color-Scheme')")],
            'it says so to caches' => ["{% header 'Vary: Accept-Language' %}"],
            'a form’s own token' => ['<form method="post">{{ csrfInput() }}</form>'],
        ];
    }

    /**
     * Nobody who comes back gets a copy of a page that looks at a cookie. New ones can, once it's checked: whoever gets
     * it from here in the meantime has something to report, but no copy to ask for.
     */
    public function testAPageThatLooksAtACookieIsCheckedForThoseWhoHaveNone(): void
    {
        // (Else the check runs as soon as the report has its answer, and asks this server through Cloudflare)
        $this->keepReady(code: 'Craft::$app->getConfig()->getGeneral()->runQueueAutomatically = false;');
        $this->test = $this->createTest();
        $this->addToPage(self::BANNER);
        Connection::begin(Address::host($this->baseUrl));
        $this->assertSame('', $this->mark($this->open(1, 2)), 'It isn’t ready');
        $this->visitorsCome();
        $visitors = ['someone new' => $this->open(1, 2)];
        $this->assertIsTheirOwn($visitors['someone new'], 'variant', isCountedHere: true);
        $visitors['someone who comes back'] = $this->visit(2, $this->in($this->test, 'control'), headers: [self::RAY]);
        foreach ($visitors as $who => $page) {
            $this->assertTrue(self::isReady($page), $who);
            $this->assertNotSame('', $this->mark($page), $who);
            $answer = $this->reportMark($this->mark($page), $page['cookies']);
            $this->assertTrue($answer['json']['success']);
            $this->assertSame(1, $this->checksQueued(isTaken: true), $who);
            $this->assertArrayNotHasKey(self::COOKIE, $answer['newCookies'], $who);
            ABTestCraft::getInstance()->cloudflareCheck->forget();
        }
        $this->check(Probe::PASSED, Probe::PASSED);
        $this->assertFalse(self::isCopy($this->open(3, 2)), 'Nobody has reported it since');
        $this->reportMark($this->mark($page), $page['cookies']);

        $this->assertIsCopy($this->open(4, 2));
        $this->assertIsCopy($this->open(5, 0), 'control');
        $answer = $this->reportMark($this->mark($page), $page['cookies']);
        $this->assertArrayNotHasKey(self::COOKIE, $answer['newCookies'], 'They still get it from here');
        $this->assertSame(0, $this->checksQueued());
    }

    /**
     * Nobody gets a copy of these, so there's nothing to check
     *
     * @dataProvider pagesForNobody
     */
    public function testAPageThatNobodyGetsACopyOfHasNothingToReport(string $twig): void
    {
        $this->haveCopies(self::BANNER . $twig);
        $page = $this->visit(1, $this->in($this->test, 'variant'), headers: [self::RAY]);
        $this->assertTrue(self::isReady($page));
        $this->assertSame('', $this->mark($page));
    }

    /** @return array<string, string[]> */
    public static function pagesForNobody(): array
    {
        return [
            'it looks at the language too' => ["{{ craft.app.request.headers.has('Accept-Language') ? 'Hello' }}"],
            'it has a form’s token' => ['{{ csrfInput() }}'],
        ];
    }

    public function testWhereNewVisitorsGetNoCopiesThereIsNothingToReportForThem(): void
    {
        $this->haveCopies(self::BANNER);
        $mark = fn(): string => $this
            ->mark($this->visit(1, $this->in($this->test, 'variant'), headers: [self::RAY]));
        $this->assertNotSame('', $mark());
        $ofTest = ['id' => $this->test->id];
        TestRecord::updateAll(['targeting' => Json::encode(['device' => 'desktop'])], $ofTest);
        $this->assertSame('', $mark(), 'It’s for some of them');
        TestRecord::updateAll(['targeting' => null], $ofTest);
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 40], ['testId' => $this->test->id]);
        $this->assertSame('', $mark(), 'Cloudflare can’t share out this split');
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 25], ['testId' => $this->test->id]);
        $this->assertNotSame('', $mark());
    }

    /** They opened the page twice at once, and have the first one's cookies: that one counts */
    public function testAViewOfTheOtherVersionIsntCounted(): void
    {
        $this->haveCopies();
        $copy = $this->open(1, 2);
        $before = $this->counted();
        $cookies = $this->in($this->test, 'control') + ['_abtestcraft_vid' => StringHelper::UUID()];

        $answer = $this->join($copy, cookies: $cookies);

        $this->assertTrue($answer['json']['success']);
        $this->assertSame([$before[0] + 1, $before[1]], $this->counted(), 'Its own report counts the view');
        $visitor = VisitorRecord::findOne(['visitorId' => $cookies['_abtestcraft_vid']]);
        $this->assertSame('control', $visitor?->variant);
        $address = $this->baseUrl . self::PAGE;
        $this->assertTrue(ABTestCraft::getInstance()->cloudflareCheck->hasPassed($address), 'Nothing is wrong with it');
    }

    /** Bots, and everyone the site doesn't count: they can get a copy, as they can get any page */
    public function testAReportFromABotCountsNobody(): void
    {
        $this->haveCopies();
        $copy = $this->open(1, 2);
        $before = $this->counted();
        preg_match("/\\.append\\('mark',(\"[^\"]+\")\\)/", $copy['body'], $mark);
        $data = ['url' => $this->baseUrl . self::PAGE, 'mark' => Json::decode($mark[1]), 'view' => '1'];
        $cookies = $this->in($this->test, 'variant') + ['_abtestcraft_vid' => StringHelper::UUID()];

        $answer = $this->request('POST', '/actions/abtestcraft/track/page', $data, $cookies, 'Googlebot/2.1', [self::RAY]);

        $this->assertFalse($answer['json']['success']);
        $this->assertSame($before, $this->counted());
    }

    /** One number each, and the one that's left is drawn, so that it comes out as the test says */
    public function testThreeVersionsAlikeHaveANumberEach(): void
    {
        $this->keepReady();
        [$one, $two] = [$this->variantDraft('Headline A')->draftId, $this->variantDraft('Headline B')->draftId];
        $this->test = $this->createTest(['trafficSplit' => 33, 'variantDraftId' => (int) $one]);
        $this->addVariants($this->test, ['variant' => [(int) $one, 33], 'variant2' => [(int) $two, 33]]);
        $titles = ['Original page', 'Headline A', 'Headline B'];
        foreach ($titles as $number => $title) {
            $this->assertSame($title, $this->title($this->open(1 + $number, $number)));
        }
        $this->assertContains($this->title($this->open(4, 3)), $titles);
    }

    /** The check asks as someone new would: the page, a number that's new each time, and never anything to keep */
    public function testTheCheckIsAnsweredWithThePage(): void
    {
        $this->haveCopies();
        $before = $this->counted();
        $address = $this->baseUrl . self::PAGE;
        foreach (['?utm_content=x' => 'private\.query|query\.private', '?utm_content=y' => 'private'] as $query => $says) {
            $seal = $this->withSitesKey(static fn() => ProbeVisit::seal($address, '?utm_content=x'));
            $headers = [self::RAY, "X-ABTestCraft-Query: $query", "X-ABTestCraft-Check: $seal"];
            $page = $this->visit(1, [], self::PAGE . '?__abtc=ra2', 'ABTestCraft check', $headers);
            $this->assertMatchesRegularExpression(
                "/^ra2\\.[a-f0-9]{16}\\.(?:$says)$/D",
                $page['headers']['x-abtestcraft-check'] ?? '',
            );
            $this->assertSame(['no-store', []], [$page['headers'][self::SAYS], $page['newCookies']]);
            $this->assertSame('Original page', $this->title($page));
        }
        // ... and one of the versions, if it says which
        foreach (['Original page', 'Variant page', 'Original page'] as $version => $title) {
            $seal = $this->withSitesKey(static fn() => ProbeVisit::seal($address, '', $version));
            $page = $this->visit(1, [], browser: 'ABTestCraft check (bot)', headers: ["X-ABTestCraft-Check: $seal"]);
            $this->assertSame([$title, []], [$this->title($page), $page['newCookies']]);
            $which = str_contains($page['headers']['x-abtestcraft-check'], '.' . $version + 1 . '/2');
            $this->assertSame($version < 2, $which, 'There are two');
        }
        $this->assertSame($before, $this->counted());
    }
}
