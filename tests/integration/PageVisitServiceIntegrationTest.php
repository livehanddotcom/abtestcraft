<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\events\TemplateEvent;
use craft\helpers\StringHelper;
use craft\models\Site;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\TrackController;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\PageVisitService;
use livehand\abtestcraft\tests\Support\Statements;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Page-visit goals counted from the beacon on every page
 */
class PageVisitServiceIntegrationTest extends Unit
{
    private PageVisitService $service;

    /** @var int[] */
    private array $testIds = [];

    private string $visitorId;

    private string $originalMode;

    protected function _before(): void
    {
        $this->service = ABTestCraft::getInstance()->pageVisits;
        $this->visitorId = StringHelper::UUID();
        $_COOKIE['_abtestcraft_vid'] = $this->visitorId;

        $settings = ABTestCraft::getInstance()->getSettings();
        $this->originalMode = $settings->conversionCountingMode;
        $settings->conversionCountingMode = Settings::COUNTING_PER_GOAL_TYPE;
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        $this->testIds = [];
        unset($_COOKIE['_abtestcraft_vid']);
        ABTestCraft::getInstance()->getSettings()->conversionCountingMode = $this->originalMode;
    }

    public function testMatchingPageIsCountedForTheVisitorsVariant(): void
    {
        $testId = $this->createTest('/thank-you');
        $this->assignVisitor($testId, Test::VARIANT_VARIANT);

        $counted = $this->service->recordPageVisit('https://example.com/thank-you?from=form');

        $this->assertSame([['testHandle' => $this->handle($testId), 'variant' => 'variant']], $counted);
        $this->assertSame(1, $this->conversions($testId, 'variant'));
    }

    /**
     * With omitScriptNameInUrls off, Craft's links (and so the visitor's address) are /index.php?p=thank-you
     */
    public function testCraftsIndexPhpUrlsCount(): void
    {
        $testId = $this->createTest('/thank-you');
        $this->assignVisitor($testId, Test::VARIANT_VARIANT);

        $counted = $this->service->recordPageVisit('https://example.com/index.php?p=thank-you');

        $this->assertSame([['testHandle' => $this->handle($testId), 'variant' => 'variant']], $counted);
        $this->assertSame(1, $this->conversions($testId, 'variant'));
    }

    public function testNetworkPathsToSingleLabelHostsAreOffSite(): void
    {
        foreach ([Goal::MATCH_EXACT, Goal::MATCH_CONTAINS, Goal::MATCH_STARTS_WITH] as $match) {
            $url = $match === Goal::MATCH_EXACT ? '//booking/contact' : '//booking';
            $id = $this->createTest($url);
            GoalRecord::updateAll(['config' => ['pageUrl' => $url, 'matchType' => $match]], ['testId' => $id]);
            $this->assignVisitor($id);
            $this->assertSame([], $this->service->recordPageVisit('https://example.com/contact'), $match);
            $this->assertSame(0, $this->conversions($id));
        }
    }

    public function testOtherPagesAreNotCounted(): void
    {
        $testId = $this->createTest('/thank-you');
        $this->assignVisitor($testId);

        $this->assertSame([], $this->service->recordPageVisit('https://example.com/contact'));
        $this->assertSame(0, $this->conversions($testId));
    }

    /**
     * R24-R-2: a goal of another site's front page was compared by its path: every view of the own home page counted
     */
    public function testAPageOnAnotherSiteIsntCountedAsAVisitToThisOne(): void
    {
        foreach (['https://partner.example/', 'www.partner.example', 'partner.example/?hotel=12', 'https://book.example.com'] as $address) {
            $testId = $this->createTest($address);
            $this->assignVisitor($testId);
            $this->assertSame([], $this->service->recordPageVisit('https://example.com/'), $address);
        }
        $testId = $this->createTest('//partner.example/contact');
        $this->assignVisitor($testId);
        $this->assertSame([], $this->service->recordPageVisit('https://example.com/contact'));
        $this->assertSame(0, $this->conversions($testId));

        $testId = $this->createTest('https://partner.example:8506/contact');
        $this->assignVisitor($testId);
        $this->assertSame([], $this->service->recordPageVisit('https://example.com/contact'));
        $this->assertSame(0, $this->conversions($testId));

        // The site's own address, as typed: the domain the visitor is on, or the one Craft has for the site
        $own = (string) Craft::$app->getSites()->getPrimarySite()->getBaseUrl();
        $goals = ['https://example.com/offer', 'www.example.com/offer', 'http://example.com:80/offer', rtrim($own, '/') . '/offer'];
        foreach ($goals as $address) {
            $testId = $this->createTest($address);
            $this->assignVisitor($testId);
        }
        $this->assertCount(4, $this->service->recordPageVisit('https://www.example.com/offer'));

        $testId = $this->createTest('https://müller.example/danke');
        $this->assignVisitor($testId);
        $this->assertCount(1, $this->service->recordPageVisit('https://xn--mller-kva.example/danke'));
    }

    /**
     * R25-R-2: the same for another Craft site with its own domain
     */
    public function testAPageOnAnotherCraftSitesDomainIsntCountedOnThisOne(): void
    {
        $sites = Craft::$app->getSites();
        $shop = new Site([
            'groupId' => $sites->getPrimarySite()->groupId,
            'name' => 'Shop',
            'handle' => 'abtcShop' . StringHelper::randomString(6),
            'language' => 'en-US',
            'hasUrls' => true,
            'baseUrl' => 'https://shop.example.test/',
        ]);
        $this->assertTrue($sites->saveSite($shop));
        try {
            $home = $this->createTest('https://shop.example.test/');
            $offer = $this->createTest('https://shop.example.test/offer');
            $this->assignVisitor($home);
            $this->assignVisitor($offer);
            $this->assertSame([], $this->service->recordPageVisit('https://example.com/'));
            $this->assertSame([], $this->service->recordPageVisit('https://example.com/offer'));
            // A visit on the goal's own domain matches
            $this->assertCount(1, $this->service->recordPageVisit('https://shop.example.test/offer'));
            $this->assertSame(0, $this->conversions($home));
            $this->assertSame(1, $this->conversions($offer));
        } finally {
            $sites->deleteSite($shop);
        }
    }

    public function testOnlyRunningTestsWithAnEnabledGoalCount(): void
    {
        $paused = $this->createTest('/thank-you', Test::STATUS_PAUSED);
        $disabled = $this->createTest('/thank-you', Test::STATUS_RUNNING, false);
        $this->assignVisitor($paused);
        $this->assignVisitor($disabled);

        $this->assertSame([], $this->service->recordPageVisit('https://example.com/thank-you'));
    }

    public function testUnassignedVisitorCountsNothing(): void
    {
        $assigned = $this->createTest('/thank-you');
        $this->assignVisitor($assigned);

        $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID(); // a different visitor
        $this->assertSame([], $this->service->recordPageVisit('https://example.com/thank-you'));

        unset($_COOKIE['_abtestcraft_vid']);
        $this->assertSame([], $this->service->recordPageVisit('https://example.com/thank-you'));
        $this->assertSame(0, $this->conversions($assigned));
    }

    public function testRepeatVisitsCountOnceInPerGoalTypeMode(): void
    {
        $testId = $this->createTest('/thank-you');
        $this->assignVisitor($testId);

        $this->service->recordPageVisit('https://example.com/thank-you');
        $this->service->recordPageVisit('https://example.com/thank-you');
        $this->assertSame(1, $this->conversions($testId));
    }

    public function testBeaconScriptIsTheSameForEveryVisitor(): void
    {
        $script = $this->service->getBeaconScript();
        unset($_COOKIE['_abtestcraft_vid']);

        $this->assertSame($script, $this->service->getBeaconScript());
        $this->assertStringContainsString('_abtestcraft_on=1', $script);
        $this->assertStringContainsString('abtestcraft', $script);
        $this->assertDoesNotMatchRegularExpression('#fetch\("https?:#', $script, 'Endpoint is root-relative');
    }

    /**
     * A template calling ABTestCraft.trackConversion() in its body (a {% js %}
     * block, which Craft writes before </body> ahead of the beacon, or an
     * inline script) finds it defined: the queue is set up in <head> (R11-T2)
     */
    public function testTrackConversionIsDefinedBeforeThePagesOwnScripts(): void
    {
        $page = '<!DOCTYPE html><html><head lang="en"><title>x</title></head><body><p>Hi</p>'
            . "<script>window.ABTestCraft.trackConversion('signup');</script></body></html>";
        $event = new \craft\events\TemplateEvent(['template' => 'pages/_entry', 'output' => $page]);
        ABTestCraft::getInstance()->afterRenderPage($event);

        $out = $event->output;
        $queue = strpos($out, 'A.trackConversion=A.trackConversion||');
        $this->assertNotFalse($queue, 'The queue is on the page');
        $this->assertLessThan(strpos($out, '</head>'), $queue, 'It\'s set up in <head>');
        $this->assertGreaterThan(strpos($out, '<head lang="en">'), $queue, 'After the opening tag');
        $this->assertLessThan(strpos($out, "trackConversion('signup')"), $queue, 'Before the page\'s own call');
        $this->assertStringEndsWith('</body></html>', $out);

        // A page with no <head> still gets it with the beacon
        $event = new \craft\events\TemplateEvent(['template' => 'x', 'output' => '<body><p>Hi</p></body>']);
        ABTestCraft::getInstance()->afterRenderPage($event);
        $this->assertStringContainsString('A.trackConversion=A.trackConversion||', $event->output);
    }

    public function testThePageIsntReportedWhileTheBrowserPrerendersIt(): void
    {
        // A page prerendered ahead of a possible visit (speculation rules, the address bar) runs its scripts at
        // once; the beacon waits until it's shown, so a goal page the visitor never opens isn't counted
        // (checked in Chrome in the 1.9.1 test round: counted once on opening, not before)
        $script = $this->service->getBeaconScript();
        $this->assertStringContainsString(
            "if(document.prerendering){document.addEventListener('prerenderingchange',go,{once:true});}",
            $script
        );
        $this->assertLessThan(strpos($script, 'document.prerendering'), strpos($script, 'fetch('), 'The report is inside go()');
    }

    public function testConversionsPostToTheSitesOwnActionUrl(): void
    {
        $test = ABTestCraft::getInstance()->tests->getTestById($this->createTest('/thank-you'));
        $this->assertNotNull($test);
        $general = Craft::$app->getConfig()->getGeneral();
        $triggerBefore = $general->actionTrigger;
        try {
            $endpoint = ABTestCraft::getInstance()->getTrackingConfig($test, 'control')['trackingEndpoint'];
            // ("index.php?p=actions/..." where the script name isn't left out of URLs)
            $this->assertStringContainsString('actions/abtestcraft/track/convert', $endpoint);
            $this->assertStringStartsWith('/', $endpoint, 'Root-relative, for pages cached under another host name');

            // A site with its own action trigger: "/actions/..." would be a 404, and no click would count
            $general->actionTrigger = 'do';
            $endpoint = ABTestCraft::getInstance()->getTrackingConfig($test, 'control')['trackingEndpoint'];
            $this->assertStringContainsString('do/abtestcraft/track/convert', $endpoint);
            $this->assertStringNotContainsString('actions/', $endpoint);
        } finally {
            $general->actionTrigger = $triggerBefore;
        }
    }

    // ========================================
    // Helpers
    // ========================================

    // ========================================
    // Forms with "Thank You Page Redirect" (advanced mode), reported by the beacon on the next page
    // ========================================

    public function testAFormSentOnThePreviousPageCountsOnItsThankYouPage(): void
    {
        $testId = $this->createFormTest(Goal::SUCCESS_REDIRECT, '/thank-you');
        $this->assignVisitor($testId, Test::VARIANT_VARIANT);

        $counted = $this->service->recordFormRedirects('https://example.com/thank-you/?ref=form', $this->remembered($testId));

        $this->assertSame([['testHandle' => $this->handle($testId), 'variant' => 'variant']], $counted);
        $this->assertSame(1, $this->conversions($testId, 'variant', Goal::TYPE_FORM));
    }

    /** Their browser put them in the test, and that hasn't got here yet (cloudflare\JoinScript) */
    public function testAFormCountsInATestThatOnlyTheirCookiesKnowOf(): void
    {
        $testId = $this->createFormTest(Goal::SUCCESS_REDIRECT, '/thank-you');
        $plugin = ABTestCraft::getInstance();
        [$cookie, $value] = $plugin->assignment->cookieOf($plugin->tests->getTestById($testId), 'variant');
        $_COOKIE[$cookie] = $value;
        try {
            $this->assertCount(1, $this->service->recordFormRedirects('https://example.com/thank-you', $this->remembered($testId)));
        } finally {
            unset($_COOKIE[$cookie]);
        }
        $this->assertSame(1, $this->conversions($testId, 'variant', Goal::TYPE_FORM));
    }

    public function testAFormTheServerTurnedDownDoesntCount(): void
    {
        // The form posted back to its own page, which shows it again with errors
        $testId = $this->createFormTest(Goal::SUCCESS_REDIRECT, '/thank-you');
        $this->assignVisitor($testId);

        $this->assertSame([], $this->service->recordFormRedirects('https://example.com/contact?error=1', $this->remembered($testId)));
        $this->assertSame(0, $this->conversions($testId, null, Goal::TYPE_FORM));
    }

    /**
     * R21-U1: before 1.10.0 the goal counted when the form was sent, whatever its address. With one that's wrong (the
     * form filled in "/thank-you") it counted nothing after updating, and nothing said so
     */
    public function testAThankYouPageNobodyReachesIsSaid(): void
    {
        $testId = $this->createFormTest(Goal::SUCCESS_REDIRECT, '/thank-you');
        $this->assignVisitor($testId);
        $test = fn(): Test => ABTestCraft::getInstance()->tests->getTestById($testId);
        $send = function (string $url, int $times, bool $isOneVisitor = false) use ($testId): void {
            for ($i = 0; $i < $times; $i++) {
                if (!$isOneVisitor) {
                    $this->visitorId = $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();
                    $this->assignVisitor($testId);
                }
                $this->service->recordFormRedirects($url, $this->remembered($testId));
            }
        };
        $missed = fn(): ?array => $this->service->getMissedThankYouPages([$test()])[$testId] ?? null;

        $send('https://example.com/message-sent?x=1', 4);
        $this->assertNull($missed(), 'A few people leave, or get the form back with errors');
        $send('https://example.com/message-sent?x=1', 9, true);
        $this->assertNull($missed(), 'One visitor who keeps getting the form back counts once (R22-R-4)');
        $send('https://example.com/message-sent?x=1', 1);
        $this->assertSame(['address' => '/thank-you', 'count' => 5, 'page' => '/message-sent'], $missed());

        $send('https://example.com/thank-you', 1);
        $this->assertNull($missed(), 'One arrived: the address is right');

        $send('https://example.com/<b>sent</b>', 6);
        $this->assertSame(6, $missed()['count'] ?? null);
        $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType($testId, Goal::TYPE_FORM);
        $goal->config = ['successSelector' => '/message-sent'] + $goal->config;
        $this->assertTrue(ABTestCraft::getInstance()->goals->saveGoal($goal));
        $this->assertNull($missed(), 'The address has been corrected since');
    }

    public function testOnlyRedirectFormGoalsOfTheVisitorsRunningTestsCount(): void
    {
        $element = $this->createFormTest(Goal::SUCCESS_ELEMENT, '.thanks');
        $this->assignVisitor($element);
        $notAssigned = $this->createFormTest(Goal::SUCCESS_REDIRECT, '/thank-you');
        $paused = $this->createFormTest(Goal::SUCCESS_REDIRECT, '/thank-you', Test::STATUS_PAUSED);
        $this->assignVisitor($paused);

        foreach ([$element, $notAssigned, $paused] as $testId) {
            $this->assertSame([], $this->service->recordFormRedirects('https://example.com/thank-you', $this->remembered($testId)));
        }
        $this->assertSame([], $this->service->recordFormRedirects('https://example.com/thank-you', 'not json'));
        $this->assertSame([], $this->service->recordFormRedirects('https://example.com/thank-you', '[{"t":["x"]}]'));
    }

    public function testTheBeaconReportsAndForgetsRememberedForms(): void
    {
        $script = $this->service->getBeaconScript();

        $this->assertStringContainsString("sessionStorage.removeItem(F)", $script);
        $this->assertStringContainsString("d.append('formRedirect',f)", $script);
    }

    /**
     * R19-B4: on a site that allows scripts by nonce, the browser blocked ours: visitors were counted and their goals
     * weren't. They get the nonce of the page's own scripts, or the policy's
     */
    public function testScriptsGetThePagesNonce(): void
    {
        $inject = function (string $html): string {
            $event = new TemplateEvent(['template' => '_page', 'output' => $html]);
            (new \ReflectionMethod(ABTestCraft::class, 'injectTrackingScript'))->invoke(ABTestCraft::getInstance(), $event);

            return $event->output;
        };
        $ours = fn(string $html): array => array_values(array_filter(
            preg_match_all('/<script[^>]*>(?=.)/', $html, $tags) > 0 ? $tags[0] : [],
            fn(string $tag) => !str_contains($tag, 'data-own')
        ));
        $page = '<html><head>%s</head><body>%s</body></html>';
        $headers = Craft::$app->getResponse()->getHeaders();
        $sent = $headers->get('Content-Security-Policy', null, false);
        $headers->remove('Content-Security-Policy');

        try {
            $this->assertSame(['<script>', '<script>'], $ours($inject(sprintf($page, '', ''))), 'No policy: no nonce');

            $own = $inject(sprintf($page, '', '<script data-own nonce="cGFnZQ==">var a;</script>'));
            $this->assertSame(['<script nonce="cGFnZQ==">', '<script nonce="cGFnZQ==">'], $ours($own), 'The page\'s own scripts\'');

            $meta = '<meta http-equiv="Content-Security-Policy" content="default-src \'self\'; script-src \'nonce-bWV0YQ\'">';
            $this->assertSame(['<script nonce="bWV0YQ">', '<script nonce="bWV0YQ">'], $ours($inject(sprintf($page, $meta, ''))), 'Its meta tag\'s');

            $headers->set('Content-Security-Policy', "style-src 'nonce-c3R5bGU'; script-src 'self' 'nonce-aGVhZGVy'");
            $this->assertSame(['<script nonce="aGVhZGVy">', '<script nonce="aGVhZGVy">'], $ours($inject(sprintf($page, '', ''))), 'The header\'s, for scripts');

            $element = ['<script nonce="ZWxlbQ">', '<script nonce="ZWxlbQ">'];
            $headers->set('Content-Security-Policy', "script-src 'nonce-YmFzZQ'; script-src-elem 'nonce-ZWxlbQ'");
            $this->assertSame($element, $ours($inject(sprintf($page, '', ''))));
            $headers->remove('Content-Security-Policy');
            $meta = '<meta http-equiv="Content-Security-Policy" content="script-src-elem \'nonce-ZWxlbQ\'">';
            $this->assertSame($element, $ours($inject(sprintf($page, $meta, ''))));
            $meta = '<meta http-equiv = "Content-Security-Policy" content="script-src-elem \'nonce-ZWxlbQ\'">';
            $this->assertSame($element, $ours($inject(sprintf($page, $meta, ''))));
            $meta = "<meta http-equiv='Content-Security-Policy' content='script-src-elem &#39;nonce-ZWxlbQ&#39;'>";
            $this->assertSame($element, $ours($inject(sprintf($page, $meta, ''))));
        } finally {
            $headers->remove('Content-Security-Policy');
            foreach ((array) $sent as $policy) {
                $headers->add('Content-Security-Policy', $policy);
            }
        }
    }

    /**
     * R18-JF3: the page script asks on every page view, and each test the visitor had ever been in cost 4 to 6 queries
     */
    public function testAVisitorInManyTestsCostsNoMoreQueries(): void
    {
        $add = function (string $status): void {
            $id = $this->createTest('/thank-you', $status);
            TestRecord::updateAll(['goalScope' => Test::GOAL_SCOPE_ANY], ['id' => $id]);
            $goal = new GoalRecord();
            $goal->setAttributes(['testId' => $id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'sortOrder' => 1], false);
            $goal->save(false);
            $this->assignVisitor($id, 'variant');
        };
        $db = Craft::$app->getDb();
        $before = $db->commandClass;
        $request = Craft::$app->getRequest();
        $console = $request->getIsConsoleRequest();
        $cookieKey = $request->cookieValidationKey;
        $queries = function () use ($db, $before, $request, $console, $cookieKey): array {
            ABTestCraft::getInstance()->variants->forget();
            CountingCommand::$count = 0;
            $db->commandClass = CountingCommand::class;
            // As on a page view: variants aren't remembered in the console
            $request->setIsConsoleRequest(false);
            $request->cookieValidationKey = 'abtestcraft-test-cookie-key';
            try {
                $this->assertSame([], $this->service->recordPageVisit('https://example.com/about'));
                $configs = $this->service->getAnyPageTrackingConfigs();
            } finally {
                $request->setIsConsoleRequest($console);
                $request->cookieValidationKey = $cookieKey;
                $db->commandClass = $before;
            }

            return [CountingCommand::$count, count($configs), array_keys($configs[0]['goals'] ?? [])];
        };

        $add(Test::STATUS_RUNNING);
        $queries(); // The tables' columns are looked up once
        [$one, $configs, $goals] = $queries();
        $this->assertSame([1, ['page', 'phone']], [$configs, $goals]);
        $this->assertGreaterThan(0, $one);
        foreach ([1, 2, 3] as $ignored) {
            $add(Test::STATUS_RUNNING);
            $add(Test::STATUS_COMPLETED);
        }
        [$many, $configs] = $queries();
        $this->assertSame(4, $configs, 'The ended ones are left out');
        $this->assertSame($one, $many);
    }

    /**
     * The page script's request needs the visitor's tests twice: for the goals reached, and for those that count on any
     * page. Everywhere else they're read each time, as a request may change them in between. Their cookies only cost
     * another look if their browser made one that isn't from these: not for a test that's paused, say (R57-C2-T1).
     */
    public function testThePageScriptsRequestReadsTheVisitorsTestsOnce(): void
    {
        $id = $this->createTest('/thank-you');
        TestRecord::updateAll(['goalScope' => Test::GOAL_SCOPE_ANY], ['id' => $id]);
        $goal = new GoalRecord();
        $goal->setAttributes(['testId' => $id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'sortOrder' => 1], false);
        $goal->save(false);
        $this->assignVisitor($id, 'variant');

        $request = Craft::$app->getRequest();
        [$console, $cookieKey, $controller] = [$request->getIsConsoleRequest(), $request->cookieValidationKey, Craft::$app->controller];
        $reads = function () use ($id): array {
            $service = new PageVisitService();
            $sent = Statements::ofThePlugin(function () use ($service): void {
                $this->assertSame([], $service->recordPageVisit('https://example.com/about'));
                $this->assertSame(['page', 'phone'], array_keys($service->getAnyPageTrackingConfigs()[0]['goals']));
            });
            // The version's own values are remembered for the request in any case
            $counts = array_map(
                fn(string $table): int => count(preg_grep("/FROM [`\"]?\w*{$table}[`\"]?/", $sent) ?: []),
                ['visitors' => 'abtestcraft_visitors', 'tests' => 'abtestcraft_tests', 'goals' => 'abtestcraft_goals']
            );
            TestRecord::updateAll(['status' => Test::STATUS_PAUSED], ['id' => $id]);
            $this->assertCount(
                Craft::$app->controller instanceof TrackController ? 1 : 0,
                $service->getAnyPageTrackingConfigs()
            );
            TestRecord::updateAll(['status' => Test::STATUS_RUNNING], ['id' => $id]);

            return $counts;
        };
        $plugin = ABTestCraft::getInstance();
        [$cookie, $value] = $plugin->assignment->cookieOf($plugin->tests->getTestById($id), 'variant');
        try {
            $request->setIsConsoleRequest(false);
            $request->cookieValidationKey = 'abtestcraft-test-cookie-key';
            $_COOKIE[$cookie] = $value;
            $_COOKIE['_abtestcraft_1_paused'] = 'variant.0a1b2c3d4e5f';
            $this->assertSame(['visitors' => 2, 'tests' => 2, 'goals' => 2], $reads());
            Craft::$app->controller = new TrackController('track', ABTestCraft::getInstance());
            $this->assertSame(['visitors' => 1, 'tests' => 1, 'goals' => 1], $reads());
        } finally {
            unset($_COOKIE[$cookie], $_COOKIE['_abtestcraft_1_paused']);
            $request->setIsConsoleRequest($console);
            $request->cookieValidationKey = $cookieKey;
            Craft::$app->controller = $controller;
        }
    }

    private function createFormTest(string $successMethod, string $successSelector, string $status = Test::STATUS_RUNNING): int
    {
        $testId = $this->createTest('/unused', $status);
        GoalRecord::deleteAll(['testId' => $testId]);
        $goal = new GoalRecord();
        $goal->testId = $testId;
        $goal->goalType = Goal::TYPE_FORM;
        $goal->isEnabled = true;
        $goal->config = ['mode' => Goal::MODE_ADVANCED, 'formSelector' => 'form.contact', 'successMethod' => $successMethod, 'successSelector' => $successSelector];
        $goal->sortOrder = 0;
        $goal->save(false);

        return $testId;
    }

    /**
     * What the tracking script remembers for the next page
     */
    private function remembered(int $testId): string
    {
        $goalId = (int) GoalRecord::find()->select(['id'])->where(['testId' => $testId, 'goalType' => Goal::TYPE_FORM])->scalar();

        return json_encode([['t' => $this->handle($testId), 'g' => $goalId]]);
    }

    private function createTest(string $pageUrl, string $status = Test::STATUS_RUNNING, bool $goalEnabled = true): int
    {
        $entryIds = (new Query())->select(['id'])->from('{{%elements}}')->limit(2)->column();

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Page visit test';
        $record->handle = 'pageVisitTest' . StringHelper::randomString(8);
        $record->status = $status;
        $record->controlEntryId = (int) $entryIds[0];
        $record->goalType = Goal::TYPE_PAGE;
        $record->save(false);
        TestVariants::add($record->id, (int) $entryIds[1]);
        $this->testIds[] = (int) $record->id;

        $goal = new GoalRecord();
        $goal->testId = $record->id;
        $goal->goalType = Goal::TYPE_PAGE;
        $goal->isEnabled = $goalEnabled;
        $goal->config = ['pageUrl' => $pageUrl, 'matchType' => Goal::MATCH_EXACT];
        $goal->sortOrder = 0;
        $goal->save(false);

        return (int) $record->id;
    }

    private function assignVisitor(int $testId, string $variant = Test::VARIANT_CONTROL): void
    {
        $visitor = new VisitorRecord();
        $visitor->testId = $testId;
        $visitor->visitorId = $this->visitorId;
        $visitor->variant = $variant;
        $visitor->converted = false;
        $visitor->save(false);
    }

    private function conversions(int $testId, ?string $variant = null, string $goalType = Goal::TYPE_PAGE): int
    {
        $query = (new Query())
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $testId, 'goalType' => $goalType]);
        if ($variant !== null) {
            $query->andWhere(['variant' => $variant]);
        }

        return (int) $query->sum('conversions');
    }

    private function handle(int $testId): string
    {
        return (string) TestRecord::findOne($testId)->handle;
    }
}

class CountingCommand extends \craft\db\Command
{
    public static int $count = 0;

    protected function queryInternal($method, $fetchMode = null)
    {
        self::$count++;

        return parent::queryInternal($method, $fetchMode);
    }
}
