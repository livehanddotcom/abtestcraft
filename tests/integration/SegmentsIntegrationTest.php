<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\SegmentsService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Results by group (1.7.0): visitors counted in their groups when assigned,
 * conversions credited to those groups, who's in a targeted test, and the
 * breakdown's verdicts.
 */
class SegmentsIntegrationTest extends Unit
{
    private const TABLE = '{{%abtestcraft_segment_stats}}';

    /** @var int[] */
    private array $testIds = [];

    private ?string $previousSince = null;

    protected function _before(): void
    {
        $this->previousSince = ABTestCraft::getInstance()->state->get(SegmentsService::SINCE_STATE_KEY);
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            Craft::$app->getDb()->createCommand()->delete(self::TABLE, ['testId' => $id])->execute();
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_visitor_goals}}', ['testId' => $id])->execute();
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        unset($_COOKIE['_abtestcraft_vid']);
        foreach (array_keys($_COOKIE) as $name) {
            if (str_starts_with((string) $name, '_abtestcraft_')) {
                unset($_COOKIE[$name]);
            }
        }
        $this->visitorIn(null);
        ABTestCraft::getInstance()->state->set(SegmentsService::SINCE_STATE_KEY, $this->previousSince ?? '');
    }

    // ========================================
    // Counting
    // ========================================

    public function testNewVisitorsAreCountedInEachOfTheirGroups(): void
    {
        $test = $this->createTest();
        $this->visitorIn(['device' => 'mobile', 'visitorType' => 'new', 'campaign' => 'spring-sale', 'source' => '']);

        $variant = ABTestCraft::getInstance()->assignment->getOrAssignVariant($test);

        $this->assertNotNull($variant);
        $row = VisitorRecord::findOne(['testId' => $test->id]);
        $this->assertSame(['mobile', 'new', 'spring-sale', ''], [$row->device, $row->visitorType, $row->utmCampaign, $row->utmSource]);
        $this->assertSame([
            "campaign|spring-sale|{$variant}|*|1|0",
            "device|mobile|{$variant}|*|1|0",
            "source||{$variant}|*|1|0",
            "visitorType|new|{$variant}|*|1|0",
        ], $this->segmentRows($test));
    }

    /**
     * R16-L2: a new visitor whose count failed (today's stats locked) was recorded anyway, so they were never counted:
     * their next visit found them already known. Their record now goes too, and the next visit counts them, in the
     * version their cookie shows.
     */
    public function testAVisitorWhoseCountFailedIsCountedOnTheirNextVisit(): void
    {
        $test = $this->createTest();
        $this->visitorIn(['device' => 'mobile', 'visitorType' => 'new', 'campaign' => '', 'source' => '']);
        $plugin = ABTestCraft::getInstance();
        $tracking = $plugin->tracking;
        $plugin->set('tracking', new class extends TrackingService {
            public function recordNewVisitor(Test $test, string $variant): bool
            {
                return false;
            }
        });
        try {
            $variant = $plugin->assignment->getOrAssignVariant($test);
        } finally {
            $plugin->set('tracking', $tracking);
        }
        $this->assertNotNull($variant, 'Shown the test');
        $this->assertFalse(VisitorRecord::find()->where(['testId' => $test->id])->exists(), 'Not kept uncounted');
        $this->assertSame([], $this->segmentRows($test), 'Not in a group either');

        $this->assertSame($variant, $plugin->assignment->getOrAssignVariant($test), 'The next visit keeps their version');
        $this->assertSame(1, (int) VisitorRecord::find()->where(['testId' => $test->id])->count());
        $this->assertSame(1, (int) DailyStatsRecord::find()->where(['testId' => $test->id, 'variant' => $variant])->sum('visitors'), 'and counts them');
    }

    public function testConversionsAreCreditedToTheGroupsAtAssignment(): void
    {
        $test = $this->createTest();
        $this->visitorIn(['device' => 'mobile', 'visitorType' => 'new', 'campaign' => 'spring-sale', 'source' => 'email']);
        $variant = ABTestCraft::getInstance()->assignment->getOrAssignVariant($test);

        // Converts later from a laptop, arriving directly
        $this->visitorIn(['device' => 'desktop', 'visitorType' => 'returning', 'campaign' => '', 'source' => '']);
        $this->assertTrue(ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PHONE));
        $this->assertTrue(ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PHONE), 'Twice');

        $converted = (new Query())->select(['dimension', 'value', 'goalType', 'convertedVisitors'])
            ->from(self::TABLE)->where(['testId' => $test->id])->andWhere(['>', 'convertedVisitors', 0])
            ->orderBy(['dimension' => SORT_ASC, 'goalType' => SORT_ASC])->all();
        $this->assertSame([
            ['campaign', 'spring-sale', '*', 1],
            ['campaign', 'spring-sale', 'phone', 1],
            ['device', 'mobile', '*', 1],
            ['device', 'mobile', 'phone', 1],
            ['source', 'email', '*', 1],
            ['source', 'email', 'phone', 1],
            ['visitorType', 'new', '*', 1],
            ['visitorType', 'new', 'phone', 1],
        ], array_map(fn($r) => [$r['dimension'], $r['value'], $r['goalType'], (int) $r['convertedVisitors']], $converted));
        $this->assertNotNull($variant);
    }

    /**
     * R10: the group counts are written again when the database undoes them for a deadlock (MySQL at 200 visitors at
     * once lost about 2% of them), and only then
     */
    public function testOnlyDeadlocksAreRetried(): void
    {
        $this->assertTrue(SegmentsService::isDeadlock(new \yii\db\Exception('Deadlock', ['40001', 1213, 'Deadlock found'])));
        $this->assertTrue(SegmentsService::isDeadlock(new \yii\db\Exception('Deadlock', ['40P01', 7, 'deadlock detected'])));
        $this->assertFalse(SegmentsService::isDeadlock(new \yii\db\Exception('Missing', ['42S02', 1146, 'Table missing'])));
        $this->assertFalse(SegmentsService::isDeadlock(new \yii\db\Exception('Duplicate', ['23000', 1062, 'Duplicate'])));
        $this->assertFalse(SegmentsService::isDeadlock(new \yii\db\Exception('No info')));
    }

    /**
     * R10: a visitor's groups are written in one statement. Later visitors and conversions in the same groups add
     * to the day's rows, and a campaign is stored as sent, whatever characters it has (values are bound, never
     * written into the SQL).
     */
    /**
     * R18-D2: on a database set to repeatable read, a count another request changed first is refused, and the daily
     * stats lost it (the groups' counts were tried again)
     */
    public function testARefusedDailyCountIsTriedAgain(): void
    {
        $test = $this->createTest();
        $tracking = ABTestCraft::getInstance()->tracking;
        $count = fn(): int => (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'variant' => 'control', 'goalType' => null])->sum('[[impressions]]');
        $db = Craft::$app->getDb();
        $before = $db->commandClass;
        $db->commandClass = RefusingCommand::class;
        try {
            // The day's first (a new row), then one added to it
            foreach ([1, 2] as $views) {
                RefusingCommand::$refuse = 2;
                $tracking->recordImpression($test, 'control');
                $this->assertSame(0, RefusingCommand::$refuse, 'The statement was refused twice');
                $this->assertSame($views, $count());
            }
        } finally {
            RefusingCommand::$refuse = 0;
            $db->commandClass = $before;
        }
    }

    /**
     * R18-D5: a database that isn't utf8mb4 refuses an emoji, and the visitor was left out of the test
     */
    public function testAnEmojiCampaignIsStoredInWordsWhereTheDatabaseCantHoldIt(): void
    {
        $segments = ABTestCraft::getInstance()->segments;
        $db = Craft::$app->getDb();
        $this->visitorIn(['device' => 'mobile', 'visitorType' => 'new', 'campaign' => 'sale 🎉', 'source' => 'é']);
        $this->assertSame('sale 🎉', $segments->getCurrentGroupsToStore()['campaign']);
        if ($db->getIsPgsql()) {
            return;
        }
        $db->setSupportsMb4(false);
        try {
            $groups = $segments->getCurrentGroupsToStore();
            $this->assertSame(['sale :tada:', 'é'], [$groups['campaign'], $groups['source']]);
            $this->assertSame('sale 🎉', $segments->getCurrentGroups()['campaign'], 'Targeting compares it as it came');
        } finally {
            $db->setSupportsMb4(true);
        }
    }

    public function testLaterVisitorsAddToTheDaysRowsAndOddCampaignsAreKept(): void
    {
        $test = $this->createTest();
        $campaign = "it's {{%tests}} [[id]] :r0c0 \\ ;--";
        $groups = ['device' => 'mobile', 'visitorType' => 'new', 'campaign' => $campaign, 'source' => 'email'];
        $assigned = [];
        for ($i = 0; $i < 3; $i++) {
            unset($_COOKIE['_abtestcraft_vid']);
            foreach (array_keys($_COOKIE) as $name) {
                if (str_starts_with((string) $name, '_abtestcraft_')) {
                    unset($_COOKIE[$name]);
                }
            }
            $this->visitorIn($groups);
            $assigned[] = ABTestCraft::getInstance()->assignment->getOrAssignVariant($test);
            $this->assertTrue(ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PHONE));
        }

        $totals = [];
        foreach ((new Query())->from(self::TABLE)->where(['testId' => $test->id])->all() as $row) {
            $key = "{$row['dimension']}|{$row['value']}|{$row['goalType']}";
            $totals[$key] = [($totals[$key][0] ?? 0) + (int) $row['visitors'], ($totals[$key][1] ?? 0) + (int) $row['convertedVisitors']];
        }
        ksort($totals);
        $this->assertSame([
            "campaign|{$campaign}|*" => [3, 3],
            "campaign|{$campaign}|phone" => [0, 3],
            'device|mobile|*' => [3, 3],
            'device|mobile|phone' => [0, 3],
            'source|email|*' => [3, 3],
            'source|email|phone' => [0, 3],
            'visitorType|new|*' => [3, 3],
            'visitorType|new|phone' => [0, 3],
        ], $totals);
        $versions = count(array_unique($assigned));
        $this->assertSame(8 * $versions, (int) (new Query())->from(self::TABLE)->where(['testId' => $test->id])->count(),
            'One row per group, goal and version for the day');
    }

    public function testVisitorsFromBefore170AreLeftOutOfTheBreakdown(): void
    {
        $test = $this->createTest();
        $visitorId = StringHelper::UUID();
        $_COOKIE['_abtestcraft_vid'] = $visitorId;
        $record = new VisitorRecord();
        $record->testId = $test->id;
        $record->visitorId = $visitorId;
        $record->variant = Test::VARIANT_CONTROL;
        $record->converted = false;
        $record->save(false);

        $this->assertTrue(ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PHONE));

        $this->assertSame([], $this->segmentRows($test), 'Counted in the overall results only');
    }

    // ========================================
    // Who's in the test
    // ========================================

    public function testOnlyMatchingVisitorsAreAssigned(): void
    {
        $test = $this->createTest(['targeting' => ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []]]);
        $assignment = ABTestCraft::getInstance()->assignment;

        $this->visitorIn(['device' => 'desktop', 'visitorType' => 'new', 'campaign' => '', 'source' => '']);
        $this->assertNull($assignment->getOrAssignVariant($test), 'A desktop visitor is not in a mobile-only test');
        $this->assertSame(0, (int) VisitorRecord::find()->where(['testId' => $test->id])->count());
        $this->assertArrayNotHasKey('_abtestcraft_vid', $_COOKIE, 'No visitor cookie');

        $this->visitorIn(['device' => 'mobile', 'visitorType' => 'new', 'campaign' => '', 'source' => '']);
        $variant = $assignment->getOrAssignVariant($test);
        $this->assertNotNull($variant);

        // Once in, they stay in, even on a visit that doesn't match
        $this->visitorIn(['device' => 'desktop', 'visitorType' => 'returning', 'campaign' => '', 'source' => '']);
        $this->assertSame($variant, $assignment->getOrAssignVariant($test));

        // Lost the test cookie but kept the visitor ID: still in
        unset($_COOKIE["_abtestcraft_{$test->siteId}_{$test->handle}"]);
        $this->assertSame($variant, $assignment->getOrAssignVariant($test));
        $this->assertSame(1, (int) VisitorRecord::find()->where(['testId' => $test->id])->count());
    }

    public function testTargetingIsSavedAndReadBack(): void
    {
        $test = $this->createTest();
        $test->targeting = VisitorGroups::normalizeTargeting([
            'enabled' => '1', 'device' => 'mobile', 'campaigns' => "Spring-Sale\nEaster",
        ]);
        $test->goalScope = Test::GOAL_SCOPE_TESTED;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));

        $saved = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame('Mobile visitors from the spring-sale or easter campaigns', $saved->getTargetingDescription());
        $this->assertSame(Test::GOAL_SCOPE_TESTED, $saved->goalScope);

        $saved->targeting = VisitorGroups::normalizeTargeting(['enabled' => '']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($saved));
        $this->assertNull(TestRecord::findOne($test->id)->targeting, 'Everyone again');
    }

    public function testATargetedWinnerCanBeShownToItsGroupOnly(): void
    {
        $test = $this->createTest(['targeting' => ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []]]);

        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT, true, true));
        $this->assertTrue($test->isServingWinnerToGroup());

        $this->assertTrue(ABTestCraft::getInstance()->tests->setServeWinner($test, true, false));
        $this->assertTrue($test->isServingWinner());
        $this->assertFalse($test->isServingWinnerToGroup(), 'Shown to everyone instead');

        // An untargeted test can't serve "to its group"
        $plain = $this->createTest();
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($plain, Test::VARIANT_VARIANT, true, true));
        $this->assertFalse($plain->serveWinnerToGroup);
    }

    // ========================================
    // The breakdown
    // ========================================

    public function testBreakdownVerdicts(): void
    {
        $test = $this->createTest();
        // Mobile: 10% vs 12.5% on 20,000 visitors each (planned sample about 14,750)
        $this->addRow($test, 'device', 'mobile', 'control', 20000, 2000);
        $this->addRow($test, 'device', 'mobile', 'variant', 20000, 2500);
        // Desktop: the same rate in both
        $this->addRow($test, 'device', 'desktop', 'control', 20000, 2000);
        $this->addRow($test, 'device', 'desktop', 'variant', 20000, 2010);
        // New visitors: a big difference, but on too few visitors
        $this->addRow($test, 'visitorType', 'new', 'control', 300, 30);
        $this->addRow($test, 'visitorType', 'new', 'variant', 300, 60);

        $breakdown = ABTestCraft::getInstance()->segments->getBreakdown($test);

        $device = array_column($breakdown['device']['rows'], 'verdict', 'value');
        $this->assertSame(['mobile' => 'better', 'desktop' => 'noDifference'], $device);
        $this->assertSame(25.0, $breakdown['device']['rows'][0]['difference']);
        $this->assertSame(['control' => 40000, 'variant' => 40000], $breakdown['device']['total']['visitors']);

        $visitorType = array_column($breakdown['visitorType']['rows'], 'verdict', 'value');
        $this->assertSame(['new' => 'tooFew', 'returning' => 'tooFew'], $visitorType, 'Both groups always listed');

        $this->assertFalse($breakdown['campaign']['hasData']);
    }

    /**
     * R4-2: a group where the original has no conversions has no relative difference, but a variant can
     * still clearly be better there (it always said "No clear difference")
     */
    public function testAVariantCanBeBetterWhereTheOriginalHasNoConversions(): void
    {
        $test = $this->createTest();
        $this->addRow($test, 'device', 'mobile', 'control', 5000, 0);
        $this->addRow($test, 'device', 'mobile', 'variant', 5000, 40);
        // And a variant without visitors in a group has no difference either
        $this->addRow($test, 'visitorType', 'new', 'control', 300, 30);

        $breakdown = ABTestCraft::getInstance()->segments->getBreakdown($test);
        $mobile = $breakdown['device']['rows'][0];

        $this->assertSame('mobile', $mobile['value']);
        $this->assertNull($mobile['difference'], 'No rate in the original to be relative to');
        $this->assertSame('better', $mobile['verdict']);
        $this->assertNull($breakdown['visitorType']['rows'][0]['differences']['variant'], 'Not -100%');
    }

    public function testCorrectionForManyGroups(): void
    {
        $test = $this->createTest();
        // One group significant on its own (p about 0.03), alongside nine without a difference:
        // after correcting for ten comparisons it isn't
        $this->addRow($test, 'campaign', 'lucky', 'control', 20000, 2000);
        $this->addRow($test, 'campaign', 'lucky', 'variant', 20000, 2130);
        for ($i = 1; $i <= 9; $i++) {
            $this->addRow($test, 'campaign', "c{$i}", 'control', 20000, 2000);
            $this->addRow($test, 'campaign', "c{$i}", 'variant', 20000, 2000);
        }

        $rows = array_column(ABTestCraft::getInstance()->segments->getBreakdown($test)['campaign']['rows'], null, 'value');

        $this->assertLessThan(0.05, $rows['lucky']['pValue']);
        $this->assertSame('noDifference', $rows['lucky']['verdict']);
    }

    public function testCampaignsShowTheTopTenThenEverythingElse(): void
    {
        $test = $this->createTest();
        for ($i = 1; $i <= 12; $i++) {
            $this->addRow($test, 'campaign', "campaign-{$i}", 'control', 100 + $i, 5);
            $this->addRow($test, 'campaign', "campaign-{$i}", 'variant', 100 + $i, 5);
        }
        $this->addRow($test, 'source', '', 'control', 500, 10);

        $breakdown = ABTestCraft::getInstance()->segments->getBreakdown($test);
        $rows = $breakdown['campaign']['rows'];

        $this->assertCount(11, $rows);
        $this->assertSame('campaign-12', $rows[0]['value'], 'Most visitors first');
        $this->assertSame(SegmentsService::OTHER_KEY, $rows[10]['value']);
        $this->assertSame(['control' => 203, 'variant' => 203], $rows[10]['visitors'], 'campaign-1 and campaign-2 together');
        $this->assertSame('mixed', $rows[10]['verdict']);
        $this->assertTrue($breakdown['campaign']['hasTags']);
        $this->assertFalse($breakdown['source']['hasTags'], 'Only "(none)": the tab is hidden');
    }

    /**
     * R10: past the top ten, campaigns are added up as they're read (200,000
     * ran the page out of memory). Ties keep the order the breakdown always
     * had: by name, with "no campaign" last.
     */
    public function testManyTiedCampaignsKeepTheSameTopTen(): void
    {
        $test = $this->createTest();
        $this->addRow($test, 'campaign', '', 'control', 3, 0);
        for ($i = 30; $i >= 1; $i--) {
            $name = sprintf('c%02d', $i);
            $this->addRow($test, 'campaign', $name, 'control', 3, 1);
            $this->addRow($test, 'campaign', $name, 'variant', 3, 0);
        }
        $this->addRow($test, 'campaign', 'big', 'variant', 50, 5);

        $rows = ABTestCraft::getInstance()->segments->getBreakdown($test)['campaign']['rows'];

        $this->assertSame(
            ['big', 'c01', 'c02', 'c03', 'c04', 'c05', 'c06', 'c07', 'c08', 'c09', SegmentsService::OTHER_KEY],
            array_column($rows, 'value')
        );
        $other = $rows[10];
        $this->assertSame(['control' => 21 * 3 + 3, 'variant' => 21 * 3], $other['visitors'], 'c10 to c30 and "no campaign"');
        $this->assertSame(21, $other['converted']['control']);
    }

    public function testBreakdownStartsAtTheUpgradeForOlderTests(): void
    {
        ABTestCraft::getInstance()->state->set(SegmentsService::SINCE_STATE_KEY, (new DateTime('-3 days'))->format('Y-m-d'));

        $older = $this->createTest(['startedAt' => '-10 days']);
        $newer = $this->createTest(['startedAt' => '-1 day']);

        $since = ABTestCraft::getInstance()->segments->getBreakdownSince($older);
        $this->assertNotNull($since);
        $this->assertSame((new DateTime('-3 days'))->format('Y-m-d'), $since->format('Y-m-d'));
        $this->assertNull(ABTestCraft::getInstance()->segments->getBreakdownSince($newer));
    }

    /**
     * R11-R3: a test's cookie without its visitor behind it. Conversions are
     * recorded against the visitor ID and its row, so such a visitor kept
     * their version but nothing they did counted. R13-F2: a new ID is counted
     * as a visitor, so converted visitors never outnumber visitors.
     */
    public function testACookieWithoutItsVisitorIsLinkedOrAssignedAgain(): void
    {
        $test = $this->createTest();
        $this->visitorIn(['device' => 'desktop', 'visitorType' => 'new', 'campaign' => '', 'source' => '']);
        $assignment = ABTestCraft::getInstance()->assignment;
        $visitors = fn() => (int) DailyStatsRecord::find()->where(['testId' => $test->id, 'goalType' => null])->sum('visitors');

        $variant = $assignment->getOrAssignVariant($test);
        $first = $_COOKIE['_abtestcraft_vid'];
        $this->assertSame(1, $visitors());

        // The visitor ID (set by an earlier test) expired before this test's cookie
        unset($_COOKIE['_abtestcraft_vid']);
        $this->assertSame($variant, $assignment->getOrAssignVariant($test), 'Same version');
        $second = $_COOKIE['_abtestcraft_vid'] ?? null;
        $this->assertNotNull($second, 'A new visitor ID');
        $this->assertNotSame($first, $second);
        $this->assertSame($variant, VisitorRecord::findOne(['testId' => $test->id, 'visitorId' => $second])?->variant, 'Linked to it');
        $this->assertSame(2, $visitors(), 'Counted: their first ID\'s row can\'t be found again');
        $this->assertTrue(ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PHONE), 'Their conversion counts');
        $converted = (int) DailyStatsRecord::find()->where(['testId' => $test->id, 'goalType' => null])->sum('conversions');
        $this->assertLessThanOrEqual($visitors(), $converted);

        // A visitor ID but no row, with this test's cookie: the database was restored from a backup made before
        // they came. They keep their version (J4-1: half of them switched), linked and counted again
        VisitorRecord::deleteAll(['testId' => $test->id]);
        $this->assertSame($variant, $assignment->getOrAssignVariant($test), 'Same version after a restore');
        $this->assertSame($variant, VisitorRecord::findOne(['testId' => $test->id, 'visitorId' => $second])?->variant, 'In the test');
        $this->assertSame(3, $visitors(), 'Counted as new to it');
    }

    /**
     * Phase 1 (docs/internal/edge-p1/DESIGN.md): reading the visitor writes nothing, and assigning them from what was
     * read is the same as asking in one step
     */
    public function testFindingAVisitorWritesNothingAndCommittingAssignsThem(): void
    {
        $test = $this->createTest();
        $this->visitorIn(['device' => 'desktop', 'visitorType' => 'new', 'campaign' => '', 'source' => '']);
        $assignment = ABTestCraft::getInstance()->assignment;
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";
        $rows = fn() => (int) VisitorRecord::find()->where(['testId' => $test->id])->count();

        $before = $_COOKIE;
        $new = $assignment->findVisitor($test);
        $this->assertSame([null, null, null, false, null], [$new->cookieVersion, $new->cookieCode, $new->visitorId, $new->hasRow, $new->rowVersion]);
        $this->assertSame($before, $_COOKIE, 'No cookies');
        $this->assertSame(0, $rows(), 'No rows');

        $variant = $assignment->commit($test, $new);
        $this->assertNotNull($variant);
        $visitorId = $_COOKIE['_abtestcraft_vid'];
        $this->assertSame(1, $rows());

        $before = $_COOKIE;
        $back = $assignment->findVisitor($test);
        $this->assertSame([$variant, explode('.', $_COOKIE[$cookie])[1], $visitorId, true, $variant], [$back->cookieVersion, $back->cookieCode, $back->visitorId, $back->hasRow, $back->rowVersion]);
        $this->assertSame($before, $_COOKIE);
        $this->assertSame($variant, $assignment->commit($test, $back), 'Kept');
        $this->assertSame(1, $rows());

        // Not joining: nothing written for someone new
        unset($_COOKIE[$cookie], $_COOKIE['_abtestcraft_vid'], $_COOKIE['_abtestcraft_on']);
        $this->assertNull($assignment->commit($test, $assignment->findVisitor($test), false));
        $this->assertArrayNotHasKey($cookie, $_COOKIE);
        $this->assertArrayNotHasKey('_abtestcraft_vid', $_COOKIE);
        $this->assertSame(1, $rows());
    }

    /**
     * A visitor ID but no row, with a cookie from another test: a deleted test's handle reused on the same site.
     * They're new to this test, so the split picks their version
     */
    public function testACookieFromADeletedTestWithTheSameHandleIsNotKept(): void
    {
        $old = $this->createTest();
        $assignment = ABTestCraft::getInstance()->assignment;
        $assignment->getOrAssignVariant($old);
        $visitorId = $_COOKIE['_abtestcraft_vid'];
        $cookie = "_abtestcraft_{$old->siteId}_{$old->handle}";
        $oldValue = $_COOKIE[$cookie];

        // Deleted for good, and a new test made with its handle
        VisitorRecord::deleteAll(['testId' => $old->id]);
        TestRecord::deleteAll(['id' => $old->id]);
        $_COOKIE['_abtestcraft_vid'] = $visitorId;
        $new = $this->createTest(['handle' => $old->handle]);
        $_COOKIE['_abtestcraft_vid'] = $visitorId;
        $this->assertNotSame($old->uid, $new->uid);

        // Everyone new gets the original, so a kept cookie would show as the variant here
        $_COOKIE[$cookie] = explode('.', $oldValue)[0] === 'variant' ? $oldValue : 'variant.' . explode('.', $oldValue)[1];
        Db::update(\livehand\abtestcraft\services\VariantsService::TABLE, ['trafficShare' => 0], ['testId' => $new->id]);
        ABTestCraft::getInstance()->variants->forget((int) $new->id);
        $new = ABTestCraft::getInstance()->tests->getTestById((int) $new->id);

        $this->assertSame('control', $assignment->getOrAssignVariant($new), 'Assigned by the split, not the old cookie');
        $this->assertSame('control', VisitorRecord::findOne(['testId' => $new->id, 'visitorId' => $visitorId])?->variant);
        $this->assertStringStartsWith('control.', $_COOKIE[$cookie], 'A cookie for the new test');
        $this->assertStringEndsNotWith(explode('.', $oldValue)[1], $_COOKIE[$cookie]);

        // A cookie from before 1.10.0 has no code: it isn't kept either
        VisitorRecord::deleteAll(['testId' => $new->id]);
        $_COOKIE[$cookie] = 'variant';
        $this->assertSame('control', $assignment->getOrAssignVariant($new));
    }

    // ========================================
    // Helpers
    // ========================================

    private function createTest(array $attributes = []): Test
    {
        $entryIds = (new Query())->select(['id'])->from('{{%entries}}')->limit(2)->column();
        $this->assertCount(2, $entryIds, 'Needs two entries');

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Segments test';
        $record->handle = $attributes['handle'] ?? 'segments' . StringHelper::randomString(8);
        $record->status = Test::STATUS_RUNNING;
        // A page no other test runs on (the tests never render it)
        $record->controlEntryId = (int) $entryIds[0];
        $record->goalType = Goal::TYPE_PHONE;
        $record->goalScope = Test::GOAL_SCOPE_ANY;
        $record->targeting = $attributes['targeting'] ?? null;
        $record->startedAt = Db::prepareDateForDb(new DateTime($attributes['startedAt'] ?? '-1 day'));
        $record->save(false);
        TestVariants::add($record->id, (int) $entryIds[1]);
        $this->testIds[] = (int) $record->id;

        $goal = new GoalRecord();
        $goal->testId = $record->id;
        $goal->goalType = Goal::TYPE_PHONE;
        $goal->isEnabled = true;
        $goal->save(false);

        // A fresh visitor
        unset($_COOKIE['_abtestcraft_vid']);

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    /**
     * Pretend the current request comes from a visitor in these groups
     */
    private function visitorIn(?array $groups): void
    {
        $property = new \ReflectionProperty(SegmentsService::class, 'currentGroups');
        $property->setValue(ABTestCraft::getInstance()->segments, $groups);
    }

    private function addRow(Test $test, string $dimension, string $value, string $variant, int $visitors, int $converted): void
    {
        foreach ([['*', $visitors, $converted], [Goal::TYPE_PHONE, 0, $converted]] as [$goalType, $v, $c]) {
            Craft::$app->getDb()->createCommand()->insert(self::TABLE, [
                'testId' => $test->id,
                'date' => (new DateTime())->format('Y-m-d'),
                'variant' => $variant,
                'dimension' => $dimension,
                'value' => $value,
                'goalType' => $goalType,
                'visitors' => $v,
                'convertedVisitors' => $c,
            ])->execute();
        }
    }

    /**
     * @return string[] dimension|value|variant|goal|visitors|converted
     */
    private function segmentRows(Test $test): array
    {
        $rows = (new Query())->from(self::TABLE)->where(['testId' => $test->id])
            ->orderBy(['dimension' => SORT_ASC, 'value' => SORT_ASC, 'goalType' => SORT_ASC])->all();

        return array_map(fn($r) => implode('|', [
            $r['dimension'], $r['value'], $r['variant'], $r['goalType'], (int) $r['visitors'], (int) $r['convertedVisitors'],
        ]), $rows);
    }
}

/**
 * Refuses the next statements on the daily stats, as a database set to repeatable read does
 */
class RefusingCommand extends \craft\db\Command
{
    public static int $refuse = 0;

    public function execute(): int
    {
        if (self::$refuse > 0 && str_contains($this->getRawSql(), 'abtestcraft_daily_stats')) {
            self::$refuse--;
            throw new \yii\db\Exception('could not serialize access due to concurrent update', ['40001', 7, 'refused']);
        }

        return parent::execute();
    }
}
