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
        $record->handle = 'segments' . StringHelper::randomString(8);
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
