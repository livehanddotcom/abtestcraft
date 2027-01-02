<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\FormSubmissionService;
use DateTime;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Server-side counting of smart-mode form goals (Freeform/Formie success events)
 */
class FormSubmissionServiceIntegrationTest extends Unit
{
    private FormSubmissionService $service;

    /** @var int[] */
    private array $testIds = [];

    private string $visitorId;

    /** @var array{0: array{id: int, uri: string}, 1: array{id: int, uri: string}, 2: array{id: int, uri: string}} */
    private array $entries;

    private string $originalMode;

    protected function _before(): void
    {
        $this->service = ABTestCraft::getInstance()->formSubmissions;
        $this->visitorId = StringHelper::UUID();
        $_COOKIE['_abtestcraft_vid'] = $this->visitorId;

        $settings = ABTestCraft::getInstance()->getSettings();
        $this->originalMode = $settings->conversionCountingMode;
        $settings->conversionCountingMode = Settings::COUNTING_PER_GOAL_TYPE;

        $this->entries = $this->getEntriesWithUris();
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
        ABTestCraft::getInstance()->getSettings()->trackFormSubmissions = true;
    }

    public function testSelectedFormCountsWhereverSubmitted(): void
    {
        $testId = $this->createRunningTest(['freeform:contact']);
        $this->assignVisitor($testId);

        // Submitted on an untested page (or with no referrer at all)
        $this->assertSame(1, $this->service->recordFormSubmission('freeform', 'contact', ['https://example.com/elsewhere']));
        $this->assertSame(1, $this->conversions($testId));
    }

    /**
     * Their browser put them in a test, on a copy of its page from Cloudflare, and its report of that got lost. This
     * server only knows them from another test.
     */
    public function testATestThatOnlyTheirCookiesKnowOfCountsItToo(): void
    {
        $known = $this->createRunningTest(['freeform:contact']);
        $this->assignVisitor($known);
        $new = $this->createRunningTest(['freeform:contact']);
        $plugin = ABTestCraft::getInstance();
        [$cookie, $value] = $plugin->assignment->cookieOf($plugin->tests->getTestById($new), 'variant');
        $_COOKIE[$cookie] = $value;
        try {
            $this->assertSame(2, $this->service->recordFormSubmission('freeform', 'contact'));
        } finally {
            unset($_COOKIE[$cookie]);
        }
        $this->assertSame([1, 1], [$this->conversions($known), $this->conversions($new)]);
    }

    public function testUnselectedFormIsIgnored(): void
    {
        $testId = $this->createRunningTest(['freeform:contact']);
        $this->assignVisitor($testId);

        $this->assertSame(0, $this->service->recordFormSubmission('freeform', 'newsletter'));
        $this->assertSame(0, $this->service->recordFormSubmission('formie', 'contact'));
        $this->assertSame(0, $this->conversions($testId));
    }

    /**
     * With no forms selected, any form counts, but only on a tested page:
     * the control entry, one of its child pages or the variant's own URL
     */
    public function testNoFormsSelectedCountsOnlyOnTestedPages(): void
    {
        $testId = $this->createRunningTest([]);
        $this->assignVisitor($testId);
        [$control, , $other] = $this->entries;

        $this->assertSame(0, $this->service->recordFormSubmission('formie', 'anything', [$this->url($other['uri'])]));
        $this->assertSame(0, $this->service->recordFormSubmission('formie', 'anything', []));
        $this->assertSame(1, $this->service->recordFormSubmission('formie', 'anything', [
            $this->url($other['uri']),
            UrlHelper::urlWithParams($this->url($control['uri']), ['utm_source' => 'x']),
        ]));
        $this->assertSame(1, $this->conversions($testId));
    }

    public function testTestedPageUrlRecognisesControlVariantAndChildPages(): void
    {
        $testId = $this->createRunningTest([]);
        $test = ABTestCraft::getInstance()->tests->getTestById($testId);
        [$control, $variant, $other] = $this->entries;

        $this->assertTrue($this->service->isTestedPageUrl($test, $this->url($control['uri'])));
        $this->assertTrue($this->service->isTestedPageUrl($test, $this->url($variant['uri'])));
        $this->assertFalse($this->service->isTestedPageUrl($test, $this->url($other['uri'])));
        $this->assertFalse($this->service->isTestedPageUrl($test, 'not a url'));

        // Rewritten, index.php/ and ?p= URL styles all resolve to the same page
        $base = rtrim((string) Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
        $this->assertTrue($this->service->isTestedPageUrl($test, "{$base}/{$control['uri']}"));
        $this->assertTrue($this->service->isTestedPageUrl($test, "{$base}/index.php/{$control['uri']}?x=1"));
        $this->assertTrue($this->service->isTestedPageUrl($test, "{$base}/index.php?p={$control['uri']}"));
        $this->assertFalse($this->service->isTestedPageUrl($test, "{$base}/index.php?p={$other['uri']}"));

        // An address with accented letters, as browsers send it (percent-encoded) (R11-T1)
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $uri = 'über-r11-' . strtolower(StringHelper::randomString(6));
        Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', ['uri' => $uri], ['elementId' => $control['id'], 'siteId' => $siteId])->execute();
        try {
            $encoded = implode('/', array_map('rawurlencode', explode('/', $uri)));
            $this->assertTrue($this->service->isTestedPageUrl($test, "{$base}/{$encoded}"), 'Percent-encoded');
            $this->assertTrue($this->service->isTestedPageUrl($test, "{$base}/index.php/{$encoded}"));
            $this->assertTrue($this->service->isTestedPageUrl($test, "{$base}/{$uri}"), 'As typed');
        } finally {
            Craft::$app->getDb()->createCommand()->update('{{%elements_sites}}', ['uri' => $control['uri']], ['elementId' => $control['id'], 'siteId' => $siteId])->execute();
        }

        // A child page mapped by the cascade
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $now = (new DateTime())->format('Y-m-d H:i:s');
        Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_test_descendants}}', [
            'testId' => $testId, 'controlEntryId' => $control['id'], 'descendantEntryId' => $other['id'],
            'variantAncestorId' => $variant['id'], 'depth' => 1, 'siteId' => $siteId,
            'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ])->execute();
        $this->assertTrue($this->service->isTestedPageUrl($test, $this->url($other['uri'])));
    }

    public function testVisitorNotAssignedOrTestNotRunningIsIgnored(): void
    {
        $running = $this->createRunningTest(['freeform:contact']);
        $paused = $this->createRunningTest(['freeform:contact'], Test::STATUS_PAUSED);
        $this->assignVisitor($paused);

        // Assigned only to the paused test; not assigned to the running one
        $this->assertSame(0, $this->service->recordFormSubmission('freeform', 'contact'));
        $this->assertSame(0, $this->conversions($running));
        $this->assertSame(0, $this->conversions($paused));

        $this->assignVisitor($running);
        unset($_COOKIE['_abtestcraft_vid']);
        $this->assertSame(0, $this->service->recordFormSubmission('freeform', 'contact'), 'No visitor cookie');
    }

    /** Their browser put them in the test (a copy of the page from Cloudflare), and its report hasn't arrived */
    public function testSomeoneTheServerHasntHeardOfYetIsCountedByTheirCookies(): void
    {
        $testId = $this->createRunningTest(['freeform:contact']);
        $test = ABTestCraft::getInstance()->tests->getTestById($testId);
        [$cookie, $value] = ABTestCraft::getInstance()->assignment->cookieOf($test, 'variant');
        try {
            foreach (['variant.000000000000' => 0, $value => 1] as $has => $counted) {
                $_COOKIE[$cookie] = $has;
                $this->assertSame($counted, $this->service->recordFormSubmission('freeform', 'contact'), $has);
            }
            $this->assertSame(1, $this->conversions($testId));
            $this->assertSame(['variant'], array_column(VisitorRecord::findAll(['testId' => $testId]), 'variant'));
        } finally {
            unset($_COOKIE[$cookie]);
        }
    }

    public function testCountsForEveryRunningTestTheVisitorIsIn(): void
    {
        $a = $this->createRunningTest(['freeform:contact']);
        $b = $this->createRunningTest(['freeform:contact', 'formie:quote']);
        $this->assignVisitor($a);
        $this->assignVisitor($b);

        $this->assertSame(2, $this->service->recordFormSubmission('freeform', 'contact'));
        $this->assertSame(1, $this->conversions($a));
        $this->assertSame(1, $this->conversions($b));
    }

    public function testDuplicateSubmissionCountsOnceInPerGoalTypeMode(): void
    {
        $testId = $this->createRunningTest(['freeform:contact']);
        $this->assignVisitor($testId);

        $this->service->recordFormSubmission('freeform', 'contact');
        $this->service->recordFormSubmission('freeform', 'contact');
        $this->assertSame(1, $this->conversions($testId));
    }

    public function testAdvancedModeAndDisabledGoalsAreLeftToTheBrowser(): void
    {
        $advanced = $this->createRunningTest(null);
        $disabled = $this->createRunningTest(['freeform:contact'], Test::STATUS_RUNNING, false);
        $this->assignVisitor($advanced);
        $this->assignVisitor($disabled);

        $this->assertSame(0, $this->service->recordFormSubmission('freeform', 'contact'));
    }

    public function testTrackFormSubmissionsSettingOffCountsNothing(): void
    {
        $testId = $this->createRunningTest(['freeform:contact']);
        $this->assignVisitor($testId);
        ABTestCraft::getInstance()->getSettings()->trackFormSubmissions = false;

        $this->assertSame(0, $this->service->recordFormSubmission('freeform', 'contact'));
    }

    /**
     * The tracking endpoint refuses browser reports of smart-mode form goals
     * (counted on the server), but still accepts advanced-mode ones
     */
    public function testEndpointRefusesSmartModeFormReports(): void
    {
        $smart = $this->createRunningTest(['freeform:contact']);
        $advanced = $this->createRunningTest(null);
        $this->assignVisitor($smart);
        $this->assignVisitor($advanced);
        $tracking = ABTestCraft::getInstance()->tracking;

        $this->assertFalse($tracking->recordConversionByHandle($this->handle($smart), Goal::TYPE_FORM));
        $this->assertSame(0, $this->conversions($smart));
        // Other goal types still count from the browser, once the test has them
        $this->assertFalse($tracking->recordConversionByHandle($this->handle($smart), Goal::TYPE_PHONE));
        $phone = new GoalRecord();
        $phone->testId = $smart;
        $phone->goalType = Goal::TYPE_PHONE;
        $phone->isEnabled = true;
        $phone->sortOrder = 1;
        $phone->save(false);
        $this->assertTrue($tracking->recordConversionByHandle($this->handle($smart), Goal::TYPE_PHONE));

        $this->assertTrue($tracking->recordConversionByHandle($this->handle($advanced), Goal::TYPE_FORM));
        $this->assertSame(1, $this->conversions($advanced, Goal::TYPE_FORM));
    }

    /**
     * The endpoint is open to anyone: a report of a goal type the test doesn't have, or has turned off,
     * doesn't count (not even towards "any goal"), and a page cached before the goals were saved again
     * (which gives them new IDs) still counts, under the goal's current ID
     */
    public function testEndpointOnlyCountsGoalsTheTestHas(): void
    {
        $test = $this->createRunningTest(null);
        $this->assignVisitor($test);
        $tracking = ABTestCraft::getInstance()->tracking;
        $handle = $this->handle($test);

        foreach ([Goal::TYPE_CUSTOM, Goal::TYPE_PHONE, Goal::TYPE_DOWNLOAD, Goal::TYPE_PAGE] as $type) {
            $this->assertFalse($tracking->recordConversionByHandle($handle, $type), "Counted a {$type} report");
        }
        $this->assertSame(0, $this->conversions($test));

        $this->assertTrue($tracking->recordConversionByHandle($handle, Goal::TYPE_FORM, 999999));
        $this->assertSame(1, $this->conversions($test, Goal::TYPE_FORM));
        $goalId = (int) GoalRecord::findOne(['testId' => $test, 'goalType' => Goal::TYPE_FORM])->id;
        $this->assertSame($goalId, (int) VisitorRecord::findOne(['testId' => $test])->goalId);

        $disabled = $this->createRunningTest(null, goalEnabled: false);
        $this->assignVisitor($disabled);
        $this->assertFalse($tracking->recordConversionByHandle($this->handle($disabled), Goal::TYPE_FORM));
        $this->assertSame(0, $this->conversions($disabled));
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * @param string[]|null $forms Selected forms (smart mode), or null for advanced mode
     */
    /**
     * "Count goals on: Only the tested page" applies to selected forms too
     */
    public function testOnlyTheTestedPageAppliesToSelectedForms(): void
    {
        $testId = $this->createRunningTest(['freeform:contact'], goalScope: Test::GOAL_SCOPE_TESTED);
        $this->assignVisitor($testId);
        [$control, , $other] = $this->entries;

        $this->assertSame(0, $this->service->recordFormSubmission('freeform', 'contact', [$this->url($other['uri'])]));
        $this->assertSame(1, $this->service->recordFormSubmission('freeform', 'contact', [$this->url($control['uri'])]));
    }

    /**
     * "Count goals on: Any page" counts any form anywhere when none are selected
     */
    public function testAnyPageCountsAnyFormAnywhere(): void
    {
        $testId = $this->createRunningTest([], goalScope: Test::GOAL_SCOPE_ANY);
        $this->assignVisitor($testId);
        [, , $other] = $this->entries;

        $this->assertSame(1, $this->service->recordFormSubmission('formie', 'newsletter', [$this->url($other['uri'])]));
        $this->assertSame(1, $this->conversions($testId));
    }

    /**
     * R13-C3: a Page Visits goal naming another site is counted by the page script (a click on a link to
     * it), so the script starts on the site's other pages; one naming a page of this site is counted by the
     * beacon, and needs no script
     */
    public function testAnyPageStartsTheScriptForAGoalOnAnotherSite(): void
    {
        $testId = $this->createRunningTest([], goalScope: Test::GOAL_SCOPE_ANY);
        $this->assignVisitor($testId);
        GoalRecord::updateAll(['goalType' => Goal::TYPE_PAGE, 'config' => ['pageUrl' => '/thank-you', 'matchType' => 'exact']], ['testId' => $testId]);
        $pageVisits = ABTestCraft::getInstance()->pageVisits;
        $this->assertSame([], $pageVisits->getAnyPageTrackingConfigs(), 'A page of this site: no script');

        GoalRecord::updateAll(['config' => ['pageUrl' => 'https://partner.example/landing', 'matchType' => 'exact']], ['testId' => $testId]);
        $this->assertCount(1, $pageVisits->getAnyPageTrackingConfigs(), 'Another site: the script');
    }

    /**
     * R19-B6: an Easy-mode form on another page is counted on the server, but its analytics event is pushed by the
     * page script: without it, GA4 had fewer form conversions than the results
     */
    public function testAnyPageStartsTheScriptForFormsWhenAnalyticsGetEvents(): void
    {
        $testId = $this->createRunningTest([], goalScope: Test::GOAL_SCOPE_ANY);
        $this->assignVisitor($testId);
        $settings = ABTestCraft::getInstance()->getSettings();
        $pageVisits = ABTestCraft::getInstance()->pageVisits;
        $before = $settings->enableDataLayer;
        try {
            $settings->enableDataLayer = false;
            $this->assertSame([], $pageVisits->getAnyPageTrackingConfigs(), 'Counted on the server: no script');
            $settings->enableDataLayer = true;
            $this->assertCount(1, $pageVisits->getAnyPageTrackingConfigs(), 'Its event needs the script');
            $settings->trackFormSubmissions = false;
            $this->assertSame([], $pageVisits->getAnyPageTrackingConfigs(), 'Forms switched off');
        } finally {
            $settings->enableDataLayer = $before;
        }
    }

    /**
     * "Any page of the site" means the test's own site: a form sent on another
     * site of the install doesn't count, a page of the test's site does, and
     * a URL no site matches (a proxy's host) still counts
     */
    public function testAnyPageMeansTheTestsOwnSite(): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        $primary = Craft::$app->getSites()->getPrimarySite();
        $other = null;
        foreach ($sites as $site) {
            // One whose address can be told apart (an alias like @web/eu/ may not resolve to a host in tests)
            if ($site->id !== $primary->id && parse_url((string) $site->getBaseUrl(), PHP_URL_HOST)) {
                $other = $site;
                break;
            }
        }
        // None (a single-site install, say): a temporary second site on another host
        $made = null;
        if ($other === null) {
            $made = new \craft\models\Site([
                'groupId' => $primary->groupId,
                'name' => 'Second site',
                'handle' => 'abtcSecond' . StringHelper::randomString(6),
                'language' => $primary->language,
                'hasUrls' => true,
                'baseUrl' => 'https://second-site.example.test/',
                'primary' => false,
            ]);
            $this->assertTrue(Craft::$app->getSites()->saveSite($made), 'Second site: ' . json_encode($made->getErrors()));
            $other = $made;
        }

        try {
            $this->checkAnyPageSites($primary, $other);
        } finally {
            if ($made !== null) {
                Craft::$app->getSites()->deleteSite($made);
            }
        }
    }

    private function checkAnyPageSites(\craft\models\Site $primary, \craft\models\Site $other): void
    {
        $testId = $this->createRunningTest([], goalScope: Test::GOAL_SCOPE_ANY);
        $this->assignVisitor($testId);

        $otherPage = rtrim((string) $other->getBaseUrl(), '/') . '/some-page';
        $this->assertSame(0, $this->service->recordFormSubmission('formie', 'newsletter', [$otherPage]));
        $this->assertSame(0, $this->conversions($testId));

        $pageVisits = ABTestCraft::getInstance()->pageVisits;
        $this->assertFalse($pageVisits->isOnTestsSite((int) $primary->id, $otherPage));
        $this->assertTrue($pageVisits->isOnTestsSite((int) $other->id, $otherPage));
        $this->assertTrue($pageVisits->isOnTestsSite((int) $primary->id, 'https://proxy.example.net/some-page'));
        $this->assertTrue($pageVisits->isOnTestsSite((int) $primary->id, null));

        $primaryPage = rtrim((string) $primary->getBaseUrl(), '/') . '/some-page';
        $this->assertSame(1, $this->service->recordFormSubmission('formie', 'newsletter', [$primaryPage]));
        $this->assertSame(1, $this->conversions($testId));
    }

    private function createRunningTest(
        ?array $forms,
        string $status = Test::STATUS_RUNNING,
        bool $goalEnabled = true,
        ?string $goalScope = null,
    ): int {
        [$control, $variant] = $this->entries;

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Form submission test';
        $record->handle = 'formSubmissionTest' . StringHelper::randomString(8);
        $record->status = $status;
        $record->controlEntryId = $control['id'];
        $record->goalType = Goal::TYPE_FORM;
        // Null: a test from before 1.7.0's "Count goals on" setting
        $record->goalScope = $goalScope;
        $record->save(false);
        TestVariants::add($record->id, $variant['id']);
        $this->testIds[] = (int) $record->id;

        $goal = new GoalRecord();
        $goal->testId = $record->id;
        $goal->goalType = Goal::TYPE_FORM;
        $goal->isEnabled = $goalEnabled;
        $goal->config = $forms === null
            ? ['mode' => Goal::MODE_ADVANCED, 'formSelector' => '#contact', 'successMethod' => Goal::SUCCESS_ANY]
            : ['mode' => Goal::MODE_SMART, 'forms' => $forms];
        $goal->sortOrder = 0;
        $goal->save(false);

        return (int) $record->id;
    }

    private function assignVisitor(int $testId): void
    {
        $_COOKIE['_abtestcraft_vid'] = $this->visitorId;

        $visitor = new VisitorRecord();
        $visitor->testId = $testId;
        $visitor->visitorId = $this->visitorId;
        $visitor->variant = Test::VARIANT_VARIANT;
        $visitor->converted = false;
        $visitor->save(false);
    }

    private function conversions(int $testId, ?string $goalType = null): int
    {
        return (int) (new Query())
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $testId, 'goalType' => $goalType])
            ->sum('conversions');
    }

    private function handle(int $testId): string
    {
        return (string) TestRecord::findOne($testId)->handle;
    }

    private function url(string $uri): string
    {
        return UrlHelper::siteUrl($uri, null, null, Craft::$app->getSites()->getPrimarySite()->id);
    }

    /**
     * Three live entries with URIs on the primary site (control, variant, other)
     *
     * @return array{0: array{id: int, uri: string}, 1: array{id: int, uri: string}, 2: array{id: int, uri: string}}
     */
    private function getEntriesWithUris(): array
    {
        $rows = (new Query())
            ->select(['es.elementId', 'es.uri'])
            ->from(['es' => '{{%elements_sites}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[es.elementId]]')
            ->innerJoin(['en' => '{{%entries}}'], '[[en.id]] = [[e.id]]')
            ->where([
                'es.siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'e.dateDeleted' => null,
                'e.draftId' => null,
                'e.revisionId' => null,
                'e.enabled' => true,
                'es.enabled' => true,
            ])
            ->andWhere(['not', ['es.uri' => null]])
            ->andWhere(['not', ['es.uri' => '__home__']])
            ->andWhere(['not like', 'es.uri', '{'])
            ->orderBy(['es.elementId' => SORT_ASC])
            ->limit(3)
            ->all();

        if (count($rows) < 3) {
            $this->markTestSkipped('Needs three entries with URLs on the primary site');
        }

        return array_map(fn($r) => ['id' => (int) $r['elementId'], 'uri' => (string) $r['uri']], $rows);
    }
}
