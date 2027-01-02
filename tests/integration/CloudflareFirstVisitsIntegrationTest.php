<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\helpers\Db;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\FirstCopies;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\ProbeVisit;
use livehand\abtestcraft\readypages\Traits;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\tests\Support\CloudflareFirstVisits;

/**
 * Copies of ready pages at Cloudflare for people who are new to the site. Cloudflare has drawn a number for them.
 */
final class CloudflareFirstVisitsIntegrationTest extends Unit
{
    use CloudflareFirstVisits;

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
                    $bodies[$version][] = $this->timeless($copy);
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
        $this->assertSame($this->timeless($this->open(2, 2)), $this->timeless($copy));

        $refused = ['a bot' => $this->open(1, 2, browser: 'HeadlessChrome/126.0', headers: $ahead)];
        $this->check(Probe::PASSED, Probe::NOT_LISTED);
        $refused['no copies'] = $this->open(1, 2, headers: $ahead);
        foreach ($refused as $why => $page) {
            $this->assertSame([410, 'no-store'], [$page['status'], $page['headers'][self::SAYS] ?? null], $why);
            $this->assertStringNotContainsString(self::JOINS, $page['body'], $why);
        }
        $this->assertSame($before, $this->counted());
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
        $this->firstOfAKindCome(self::AD, isCountedHere: true);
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
        $other = $this->open(5, 3, 'gclid=abc123');
        $this->assertSame($this->timeless($copy), $this->timeless($other), 'Whichever ad it was');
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
        $this->firstOfAKindCome(self::AD, isCountedHere: true);
        $this->assertIsCopy($this->open(1, 2));
        $page = $this->open(2, 2, self::AD);
        $this->assertIsTheirOwn($page, 'variant', isCountedHere: true);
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
        $this->assertIsTheirOwn($this->open(1, 2), 'variant', isCountedHere: true);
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
     * Anyone can send a request by hand that gets another page: a part of it, or one without its script. It never
     * becomes the copy, however many of them are sent, and doesn't keep others from having one.
     *
     * @dataProvider requestsByHand
     * @param string[] $headers
     */
    public function testAPageForARequestSentByHandIsNobodyElses(string $twig, array $headers): void
    {
        $this->haveCopies($twig, versions: []);
        $this->visitorsCome(headers: $headers);
        foreach (self::NUMBERS as $version => [$number]) {
            $this->assertIsTheirOwn($this->open(1, $number, headers: $headers), $version, isCountedHere: true);
            $this->assertIsTheirOwn($this->open(2, $number), $version, isCountedHere: true);
        }
        $this->visitorsCome();
        foreach (self::NUMBERS as $version => [$number]) {
            $copy = $this->open(3, $number);
            $this->assertIsCopy($copy, $version);
            $this->assertStringContainsString('the whole page', $copy['body']);
            $this->open(4, $number, headers: $headers);
            $this->assertIsCopy($this->open(5, $number), $version);
        }
    }

    /** @return array<string, array{0: string, 1: string[]}> */
    public static function requestsByHand(): array
    {
        $hash = static fn(string $file) => sprintf('%x', crc32($file));
        // (Others look like an ID, and a request with one of those isn't learned from anyway)
        $files = array_map(static fn(int $i) => "/js/the whole page-$i.js", range(1, 99));
        $file = current(array_filter($files, static fn(string $file) => Traits::isPlain($hash($file))));

        return [
            'a part for htmx' => [
                "{{ craft.app.request.headers.has('HX-Request') ? 'a part' : 'the whole page' }}", ['HX-Request: true'],
            ],
            'a part for a script' => [
                "{{ craft.app.request.isAjax ? 'a part' : 'the whole page' }}",
                ['X-Requested-With: XMLHttpRequest', 'Sec-Fetch-Dest: empty'],
            ],
            'without a script that’s there already' => ["{% js '$file' %}", ['X-Registered-Js-Files: ' . $hash($file)]],
        ];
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
        foreach ($visitors as $who => $page) {
            $this->assertFalse(self::isCopy($this->open(3, 2)), "Not before $who has reported their version");
            $this->reportMark($this->mark($page), $page['cookies']);
        }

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
