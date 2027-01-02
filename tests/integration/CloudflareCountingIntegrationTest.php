<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\services\Gc;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\GivenCopies;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\tests\Support\CloudflareFirstVisits;

/**
 * Who counts people who are new to a page that has copies at Cloudflare: their browser, or this server. It has to be
 * the same in each version of a test, or the one that's counted less often seems to have fewer visitors.
 */
final class CloudflareCountingIntegrationTest extends Unit
{
    use CloudflareFirstVisits;

    private const FORM = '<form method="post">{{ csrfInput() }}{{ actionInput(\'users/login\') }}</form>';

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
        $this->assertSame(['control' => 0, 'variant' => 0], $this->missed());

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

    /**
     * Cloudflare asks for a page while it still hands out an old copy, and nobody sees the answer if it isn't one to
     * keep. So whoever gets a page of their own is counted by their browser too.
     */
    public function testWhoeverGetsAPageOfTheirOwnIsCountedByTheirBrowserToo(): void
    {
        $this->haveCopies();
        $this->firstOfAKindCome(self::AD, isCountedHere: true);
        $this->checkForAds();
        $this->assertIsCopy($this->open(1, 2));
        $this->assertIsCopy($this->open(1, 2, self::AD));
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

    /** ... also where the site itself compresses its pages */
    public function testACompressedPageIsCountedByTheirBrowserToo(): void
    {
        $this->haveCopies(code: <<<'PHP'
            \yii\base\Event::on(\craft\web\Response::class, 'afterPrepare', static function ($event) {
                $response = $event->sender;
                $isAsked = Craft::$app->getRequest()->getHeaders()->get('Accept-Encoding') === 'gzip';
                if ($isAsked && !str_starts_with($response->content, "\x1f\x8b")) {
                    $response->content = gzencode($response->content);
                    $response->headers->set('Content-Encoding', 'gzip');
                    $response->headers->set('Content-Length', (string) strlen($response->content));
                }
            });
            PHP);
        $this->assertIsCopy($this->open(1, 2));
        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $before = $this->counted();

        $page = $this->open(1, 2, headers: ['Accept-Encoding: gzip']);

        $this->assertSame((string) strlen($page['body']), $page['headers']['content-length']);
        $this->assertIsTheirOwn(['body' => gzdecode($page['body'])] + $page, 'variant');
        $this->assertSame($before, $this->counted());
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
        foreach (array_keys(self::NUMBERS) as $version) {
            ABTestCraft::getInstance()->cloudflareCheck->refresh($this->baseUrl . $path, $version);
        }
        // (As if Cloudflare had a copy: no page of this one is ready)
        $copies = GivenCopies::KEY . sha1($this->baseUrl . $path);
        ABTestCraft::getInstance()->state->set($copies, (string) ($this->now() + 600));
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
        GivenCopies::forget($this->baseUrl . $path);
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

    /**
     * A page of one version can't have copies: then the server counts everyone, in each version. Not every browser
     * reports a page, so the other version would seem to have fewer visitors otherwise.
     *
     * @dataProvider whatOneVersionHas
     */
    public function testEveryVersionsVisitorsAreCountedTheSameWay(string $twig): void
    {
        $this->haveCopies("{% if entry.slug == 'variant-page' %}$twig{% endif %}");
        foreach (self::NUMBERS as $version => [$number]) {
            $this->assertIsTheirOwn($this->open(1 + $number, $number), $version, isCountedHere: true);
        }
    }

    /** @return array<string, string[]> */
    public static function whatOneVersionHas(): array
    {
        return [
            'a form with a token' => ['<form method="post">{{ csrfInput() }}</form>'],
            'a policy' => ['{% header "Content-Security-Policy: script-src \'self\'" %}'],
            'a policy in the page' => [
                '<meta http-equiv="Content-Security-Policy" content="script-src https:">',
            ],
            // (Their browsers put them in the test, and can't say so)
            'a policy that lets the script run, but not report' => [
                '{% header "Content-Security-Policy: script-src \'unsafe-inline\'; connect-src https://api.example.com" %}',
            ],
            'something for phones' => ["{{ craft.app.request.isMobileBrowser() ? 'Call us' }}"],
        ];
    }

    /** (Facebook's embed code has one, also without a policy: the plugin's scripts get it too) */
    public function testTheNonceOfAPagesOwnScriptChangesNothing(): void
    {
        $this->haveCopies("{% if entry.slug == 'variant-page' %}<script nonce=\"Xy7\">var a;</script>{% endif %}");
        $copy = $this->open(1, 2);
        $this->assertIsCopy($copy);
        $this->assertSame(1, substr_count($copy['body'], self::JOINS));
        $this->assertStringContainsString('<script nonce="Xy7">var a;', $copy['body']);
        $this->assertIsCopy($this->open(2, 0), 'control');
    }

    /** Their page has the script put in: what's theirs in it, further on, has to be where it was */
    public function testAFormThatIsNewOnAPageWithCopiesCanBeSent(): void
    {
        $this->haveCopies();
        $this->assertIsCopy($this->open(1, 2));
        $this->addToPage(self::FORM);
        $made = $this->open(1, 2);
        $this->visitorsCome();
        $ready = $this->open(2, 2);
        $this->assertSame([false, true], [self::isReady($made), self::isReady($ready)]);
        foreach ([$made, $ready] as $page) {
            $this->assertIsTheirOwn($page, 'variant');
            $this->assertCanSendForm($page);
        }
    }

    /** ... and people from the ad never get a copy, so they're counted here from the first on */
    public function testAFormForPeopleFromAnAdCanBeSent(): void
    {
        $isFromAd = "craft.app.request.getQueryParam('utm_source') == 'mail'";
        $this->haveCopies("{% if $isFromAd %}" . self::FORM . '{% endif %}');
        $this->visitorsCome(query: self::AD);
        foreach (self::NUMBERS as $version => [$number]) {
            $this->assertIsCopy($this->open(1, $number), $version);
            $page = $this->open(2, $number, self::AD);
            $this->assertTrue(self::isReady($page));
            $this->assertIsTheirOwn($page, $version, isCountedHere: true);
            $this->assertCanSendForm($page);
        }
    }

    /** @param array<string, mixed> $page */
    private function assertCanSendForm(array $page): void
    {
        $answer = $this->sendForm($page, ['loginName' => 'nobody', 'password' => 'a wrong one']);
        $this->assertStringContainsString('Invalid username or password', $answer['body']);
    }

    /**
     * Their browser can't count them any more, though Cloudflare can still have a copy: then it's done here for
     * everyone who comes, and the page has no copies
     *
     * @dataProvider whatChanged
     */
    public function testTheServerCountsThemOnceTheirBrowserCant(string $what): void
    {
        $this->haveCopies(code: <<<'PHP'
            $policy = Craft::$app->getCache()->get('abtestcraft.test.policy');
            if ($policy) {
                Craft::$app->getResponse()->getHeaders()->set('Content-Security-Policy', $policy);
            }
            PHP);
        $this->assertIsCopy($this->open(1, 2));
        $this->assertIsCopy($this->open(2, 0), 'control');
        $cache = Craft::$app->getCache();
        $script = ABTestCraft::getInstance()->pageVisits->getQueueScript();
        $silence = [10, $this->now() - 61];
        match ($what) {
            'a version has no room for the script' => $this->addToPage(
                "{% if entry.slug == 'variant-page' %}{% verbatim %}$script{% endverbatim %}{% endif %}",
            ),
            'the site has a policy since' => $cache->set('abtestcraft.test.policy', "script-src 'self'", 300),
            'the site says since where scripts can send to' =>
                $cache->set('abtestcraft.test.policy', "connect-src https://api.example.com", 300),
            'nobody’s browser reports the page' => array_map(
                fn(string $version) => $cache->set($this->checksKey("silent.$version"), $silence, 300),
                array_keys(self::NUMBERS),
            ),
            'nobody’s browser reports one version' => $cache->set($this->checksKey('silent.variant'), $silence, 300),
        };
        $before = $this->counted();
        try {
            $this->assertIsTheirOwn($this->open(3, 2), 'variant', isCountedHere: true);
            $this->assertIsTheirOwn($this->open(4, 0), 'control', isCountedHere: true);
        } finally {
            $cache->delete('abtestcraft.test.policy');
        }
        $this->assertSame([$before[0] + 2, $before[1] + 2], $this->counted());
    }

    /** @return array<string, string[]> */
    public static function whatChanged(): array
    {
        $all = [
            'a version has no room for the script', 'the site has a policy since',
            'the site says since where scripts can send to', 'nobody’s browser reports the page',
            'nobody’s browser reports one version',
        ];

        return array_combine($all, array_map(static fn(string $what) => [$what], $all));
    }

    /** A few in a row are bots, mostly. One report, and it's known again that browsers send them. */
    public function testAPageHasCopiesForAsLongAsBrowsersReportIt(): void
    {
        $this->haveCopies();
        $silent = $this->checksKey('silent.variant');
        $cache = Craft::$app->getCache();
        $copy = $this->open(1, 2);
        $this->open(2, 2);
        $this->open(3, 0);
        $this->assertSame([2, 1], [$cache->get($silent)[0], $cache->get($this->checksKey('silent.control'))[0]]);
        $this->join($copy);
        $this->assertFalse($cache->get($silent));

        // Within a minute, all of them can be on their way
        $cache->set($silent, [10, $this->now() - 30], 300);
        $this->assertIsCopy($this->open(1, 2));
        $cache->set($silent, [10, $this->now() - 61], 300);
        $this->checksQueued(isTaken: true);
        $this->assertFalse(self::isCopy($this->open(1, 2)));
        $this->assertSame(1, $this->checksQueued(isTaken: true), 'It says why');
        $this->assertFalse(self::isCopy($this->open(1, 2)));

        $this->browsersReport('variant');
        $this->assertIsCopy($this->open(1, 2));
    }

    /**
     * Something in one version stops its reports (here they get lost), while browsers report the other one all the
     * time. It may not seem to have fewer visitors: of those, the ones who reach a goal are found by their cookies.
     */
    public function testOneVersionsReportsSayNothingAboutTheOthers(): void
    {
        $this->haveCopies();
        $before = $this->dailyVisitors($this->test);
        $unreported = 0;
        for ($i = 0; $i < 20; $i++) {
            $this->later($i % 2 === 1 ? 15 : 0);
            foreach (self::NUMBERS as $version => $numbers) {
                $page = $this->open(200 + $i, $numbers[$i % 2]);
                $isJoining = str_contains($page['body'], self::JOINS);
                if ($isJoining && $version === 'control') {
                    $this->assertTrue($this->join($page)['json']['success']);
                }
                $unreported += $isJoining && $version === 'variant' ? 1 : 0;
            }
        }
        $after = $this->dailyVisitors($this->test);
        $this->assertSame(10, $unreported, 'From then on, this server counts both');
        $this->assertSame([20, 20 - $unreported], [
            $after['control'] - $before['control'], $after['variant'] - $before['variant'],
        ]);
        $why = 'New ones get it from this server, because of Variant: no visitor’s browser has reported it lately';
        $this->assertStringContainsString($why, $this->getHelp());
    }

    /** Craft's cache is each server's own, often, and "Clear caches" and deployments empty it */
    public function testEveryServerKnowsThatThereAreCopies(): void
    {
        $this->haveCopies();
        $this->firstOfAKindCome(self::AD, isCountedHere: true);
        $this->assertIsCopy($this->open(1, 2));
        Craft::$app->getCache()->flush();
        self::withoutFreeformsJobs(Craft::$app->getCache());
        // (The first request after that finds out which pages are tested. Its own version is picked here.)
        $this->visit(3, path: '/');
        $before = $this->counted();

        $this->assertIsTheirOwn($this->open(1, 2), 'variant');
        $this->assertSame($before, $this->counted());
        $this->assertIsTheirOwn($this->open(1, 2, self::AD), 'variant', isCountedHere: true);
        $this->haveNoCopiesLeft();
        $this->assertIsTheirOwn($this->open(1, 2), 'variant', isCountedHere: true);
    }

    public function testWhichCopiesThereWereIsForgottenLater(): void
    {
        [$old, $new] = ['https://www.example.com/old', 'https://www.example.com/new'];
        // (Another test's can be there, and as old)
        $keys = [GivenCopies::KEY . sha1($old), GivenCopies::KEY . 'ads.' . sha1($new)];
        $rows = static fn(): array => (new Query())->select(['key'])->from('{{%abtestcraft_state}}')
            ->where(['key' => $keys])->column();
        GivenCopies::note($old, false);
        GivenCopies::note($new, true);
        try {
            $this->assertEqualsCanonicalizing($keys, $rows());
            $this->assertSame(
                [true, false, false, true],
                [
                    GivenCopies::canBeOut($old, false), GivenCopies::canBeOut($old, true),
                    GivenCopies::canBeOut($new, false), GivenCopies::canBeOut($new, true),
                ],
            );
            Db::update(
                '{{%abtestcraft_state}}',
                ['dateUpdated' => Db::prepareDateForDb(new \DateTime('-2 days'))],
                ['key' => $keys[0]],
                updateTimestamp: false,
            );
            Craft::$app->getGc()->trigger(Gc::EVENT_RUN);
            $this->assertSame([$keys[1]], $rows());
            $this->assertTrue(GivenCopies::canBeOut($new, true));
        } finally {
            array_map(GivenCopies::forget(...), [$old, $new]);
        }
    }

    /**
     * Their first report was lost, or is still on its way. What they do counts all the same, and so do they: once.
     */
    public function testWhatSomeoneDoesBeforeTheyWereReportedCounts(): void
    {
        $this->haveCopies();
        $before = $this->counted();
        $convert = ['testHandle' => $this->test->handle, 'conversionType' => Goal::TYPE_PHONE];
        $contact = ['url' => "$this->baseUrl/pages/contact"];
        foreach (
            [
                Goal::TYPE_PHONE => ['/actions/abtestcraft/track/convert', $convert],
                Goal::TYPE_PAGE => ['/actions/abtestcraft/track/page', $contact],
            ] as $goal => [$action, $data]
        ) {
            $copy = $this->open(1, 2);
            $cookies = $this->cookiesFrom($copy);
            $answer = $this->post($action, $data, $cookies);
            $this->assertTrue($answer['json']['success']);
            $this->assertSame(1, $this->convertedVisitors($this->test, $goal));
            $this->assertSame([++$before[0], $before[1]], $this->counted(), 'Nobody has seen a view of theirs yet');
            // (R57-O3-1: of those whose report never comes, only such are known of)
            $this->assertSame(['control' => 0, 'variant' => 1], $this->missed());
            $this->join($copy, cookies: $cookies);
            $this->assertSame([$before[0], ++$before[1]], $this->counted());
            $this->assertSame(['control' => 0, 'variant' => 0], $this->missed(), 'It was only late');
        }

        // Someone who isn't in a test, and someone who made it up
        $made = ["_abtestcraft_{$this->test->siteId}_{$this->test->handle}" => 'variant.000000000000'];
        foreach ([[], $made] as $cookies) {
            $cookies += ['_abtestcraft_on' => '1', '_abtestcraft_vid' => StringHelper::UUID()];
            $this->post('/actions/abtestcraft/track/convert', $convert, $cookies);
        }
        $this->assertSame($before, $this->counted());
        $this->assertSame(1, $this->convertedVisitors($this->test, Goal::TYPE_PHONE));
    }

    /** Their first report never got here. They come back, and this server knows them by the cookie from the page. */
    public function testWhoeverComesBackIsCountedIfTheirReportWasLost(): void
    {
        $this->haveCopies();
        $before = $this->counted();
        $cookie = "_abtestcraft_{$this->test->siteId}_{$this->test->handle}";
        $cookies = $this->cookiesFrom($this->open(1, 2));
        $this->assertMatchesRegularExpression('/^variant\.\w+\.\d{10}$/D', $cookies[$cookie], 'The browser’s');

        $page = $this->visit(1, $cookies, headers: [self::RAY]);

        $this->assertStringContainsString('<p id="page-version">variant', $page['body']);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counted());
        $this->assertSame(['control' => 0, 'variant' => 1], $this->missed());
        $this->assertSame($this->cookieFor($this->test, 'variant'), $page['newCookies'][$cookie], 'This server’s');
        $this->assertSame($cookies['_abtestcraft_vid'], $page['cookies']['_abtestcraft_vid']);
        $page = $this->visit(1, $page['cookies'], headers: [self::RAY]);
        $this->assertSame([$before[0] + 1, $before[1] + 2], $this->counted());
        $this->assertSame(['control' => 0, 'variant' => 1], $this->missed());

        // Someone else's browser still has the name of a copy for people who come back, from before they were new again:
        // that copy's report can be the first that's known of them
        $name = $this->reportMark($this->mark($page), $page['cookies'])['newCookies'][self::COOKIE];
        $path = self::PAGE . '?__abtc=' . explode('~', $name)[1];
        $copy = $this->visit(1, $page['cookies'], $path, headers: [self::RAY]);
        $this->assertIsCopy($copy);
        $this->reportMark($this->mark($copy), $this->cookiesFrom($this->open(2, 2)));
        $this->assertSame($before[0] + 2, $this->counted()[0]);
        $this->assertSame(['control' => 0, 'variant' => 2], $this->missed());
    }

    /**
     * R58-C3-3: nobody is counted for a page that sends them elsewhere. But they saw the one before, and were never
     * counted at all, whatever they did later.
     *
     * @dataProvider waysToBeTurnedAway
     */
    public function testWhoeverIsTurnedAwayTheNextTimeIsCountedIfTheirReportWasLost(string $gate, int $status): void
    {
        $this->haveCopies();
        $before = $this->counted();

        $cookies = $this->cookiesFrom($this->open(1, 2));
        $away = $this->visit(1, $cookies, self::PAGE . "?gate=$gate", headers: [self::RAY]);

        $this->assertSame($status, $away['status']);
        $this->assertSame([$before[0] + 1, $before[1]], $this->counted(), 'A visitor, and no view');
        $this->assertSame(['control' => 0, 'variant' => 1], $this->missed());
        $call = ['testHandle' => $this->test->handle, 'conversionType' => Goal::TYPE_PHONE];
        $this->post('/actions/abtestcraft/track/convert', $call, $away['cookies']);
        $this->assertSame(1, $this->convertedVisitors($this->test, Goal::TYPE_PHONE));
        $this->assertSame([$before[0] + 1, $before[1]], $this->counted());
    }

    /** @return array<string, array{string, int}> */
    public static function waysToBeTurnedAway(): array
    {
        return [
            'sent to another page' => ['redirect', 302],
            'asked to log in' => ['login', 302],
            'told that there is no such page' => ['404', 404],
        ];
    }

    /** @return array<string, int> Of each version's visitors, those who were missed when they came */
    private function missed(): array
    {
        return ABTestCraft::getInstance()->stats->getSummaryStats($this->test)['missedVisitors'];
    }

    /**
     * Their first report never got here, and then they came to the page of another test: this server put them in that
     * one. Their cookies know that it isn't the only one.
     */
    public function testWhatSomeoneDoesCountsInATestThatOnlyTheirCookiesKnowOf(): void
    {
        $pages = $this->pages;
        $this->pages['original-page'] = $this->guidePage('Another original');
        $this->pages['variant-page'] = $this->guidePage('Another variant');
        $other = $this->createTest();
        $path = '/' . $this->pages['original-page']->uri;
        $this->pages = $pages;
        $this->haveCopies();
        $copy = $this->open(1, 2);
        $this->assertIsCopy($copy);
        $before = $this->counted();
        $page = $this->visit(1, $this->cookiesFrom($copy), $path, headers: [self::RAY]);
        $this->assertSame([1, $before], [$this->visitorCount($other), $this->counted()]);

        $contact = ['url' => "$this->baseUrl/pages/contact"];
        $this->assertTrue($this->post('/actions/abtestcraft/track/page', $contact, $page['cookies'])['json']['success']);

        $this->assertSame([1, 1], [
            $this->convertedVisitors($this->test, Goal::TYPE_PAGE), $this->convertedVisitors($other, Goal::TYPE_PAGE),
        ]);
        $this->assertSame([$before[0] + 1, $before[1]], $this->counted());
        // The report was only late
        $this->join($copy, cookies: $page['cookies']);
        $this->assertSame([$before[0] + 1, $before[1] + 1], $this->counted());
        $this->assertSame(1, $this->visitorCount($other));
    }

    /** Cloudflare can hand out an old copy for some minutes, whose script doesn't know that it has to ask first */
    public function testNobodyKeepsTheCookiesOfACopyFromBeforeTheSiteAskedForConsent(): void
    {
        $this->haveCopies();
        $copy = $this->open(1, 2);
        $this->keepReady(['requireConsent' => true]);
        $before = $this->counted();

        $answer = $this->join($copy);

        $this->assertFalse($answer['json']['success']);
        $this->assertSame([''], array_values(array_unique($answer['newCookies'])));
        $this->assertSame([], array_diff_key($this->cookiesFrom($copy), $answer['newCookies']));
        $this->assertSame($before, $this->counted());
        // Someone who agreed, and has them from before, isn't asked again
        $agreed = $this->cookiesFrom($copy) + ['_abtestcraft_consent' => '1'];
        $answer = $this->join($copy, cookies: $agreed);
        $this->assertTrue($answer['json']['success']);
        $this->assertNotContains('', $answer['newCookies']);
    }
}
