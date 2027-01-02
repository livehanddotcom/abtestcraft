<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\ABTestCraft;
use DateTime;
use livehand\abtestcraft\tests\Support\TestVariants;
use yii\queue\ExecEvent;
use yii\queue\Queue;

/**
 * Integration tests for TrackingService
 *
 * These tests verify impression and conversion recording with real database operations.
 */
class TrackingServiceIntegrationTest extends Unit
{
    private TrackingService $service;
    private ?int $testRecordId = null;

    protected function _before(): void
    {
        $this->service = ABTestCraft::getInstance()->tracking;
        $this->cleanupTestData();
    }

    protected function _after(): void
    {
        $this->cleanupTestData();
    }

    /**
     * Clean up test data
     */
    private function cleanupTestData(): void
    {
        if ($this->testRecordId) {
            DailyStatsRecord::deleteAll(['testId' => $this->testRecordId]);
            VisitorRecord::deleteAll(['testId' => $this->testRecordId]);
            GoalRecord::deleteAll(['testId' => $this->testRecordId]);
            TestRecord::deleteAll(['id' => $this->testRecordId]);
            $this->testRecordId = null;
        }

        // Also clean up any test records created by handle
        TestRecord::deleteAll(['handle' => 'tracking-test']);
    }

    /**
     * Get valid element IDs from the database for FK constraints
     * Uses any element type since FK references the elements table.
     * Creates dummy elements if not enough exist.
     */
    private function getValidEntryIds(): array
    {
        $elements = (new Query())
            ->select(['id'])
            ->from('{{%elements}}')
            ->limit(2)
            ->column();

        // If we don't have 2 elements, create dummy ones for testing
        while (count($elements) < 2) {
            $id = $this->createDummyElement();
            if ($id) {
                $elements[] = $id;
            } else {
                break;
            }
        }

        if (count($elements) < 2) {
            $this->markTestSkipped('Need at least 2 elements in the database for integration tests');
        }

        return [(int)$elements[0], (int)$elements[1]];
    }

    /**
     * Create a dummy element for FK constraint testing
     */
    private function createDummyElement(): ?int
    {
        $uid = StringHelper::UUID();
        $now = (new DateTime())->format('Y-m-d H:i:s');

        Craft::$app->getDb()->createCommand()->insert('{{%elements}}', [
            'type' => 'craft\\elements\\Entry',
            'enabled' => true,
            'archived' => false,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => $uid,
        ])->execute();

        return (int) Craft::$app->getDb()->getLastInsertID();
    }

    /**
     * Create a test record for testing
     */
    /**
     * R17-K2: a visitor's parallel first views of a test (the page and a second tab, say) both found no record, and
     * the second insert failed on the unique key: that page showed without the test (possibly the other version)
     * and an error was logged. It now takes the version the first request stored.
     */
    public function testAVisitorRecordedByAParallelRequestKeepsThatVersion(): void
    {
        $record = $this->createTestRecord(['handle' => 'tracking-test']);
        $test = ABTestCraft::getInstance()->tests->getTestById($record->id);
        $visitorId = StringHelper::UUID();
        $_COOKIE['_abtestcraft_vid'] = $visitorId;
        $db = Craft::$app->getDb();
        // The parallel request inserts between this one's lookup and its insert
        $handler = function () use ($db, $record, $visitorId) {
            $other = new \PDO($db->dsn, $db->username, $db->password);
            $table = $db->quoteTableName($db->getSchema()->getRawTableName(VisitorRecord::tableName()));
            $q = fn(string $c) => $db->quoteColumnName($c);
            $now = (new DateTime())->format('Y-m-d H:i:s');
            $other->exec("INSERT INTO $table ({$q('testId')}, {$q('visitorId')}, {$q('variant')}, {$q('converted')}, "
                . "{$q('dateCreated')}, {$q('dateUpdated')}, {$q('uid')}) VALUES (" . (int) $record->id
                . ", '$visitorId', 'control', false, '$now', '$now', '" . StringHelper::UUID() . "')");
        };
        \yii\base\Event::on(VisitorRecord::class, VisitorRecord::EVENT_BEFORE_INSERT, $handler);
        try {
            $variant = ABTestCraft::getInstance()->assignment->assignVariant($test);
        } finally {
            \yii\base\Event::off(VisitorRecord::class, VisitorRecord::EVENT_BEFORE_INSERT, $handler);
            unset($_COOKIE['_abtestcraft_vid']);
        }

        $this->assertSame('control', $variant, 'The version the first request stored');
        $this->assertSame(1, (int) VisitorRecord::find()->where(['testId' => $record->id, 'visitorId' => $visitorId])->count());
    }

    private function createTestRecord(array $attributes = []): TestRecord
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        [$controlEntryId, $variantEntryId] = $this->getValidEntryIds();

        $record = new TestRecord();
        $record->siteId = $siteId;
        $record->name = $attributes['name'] ?? 'Tracking Test';
        $record->handle = $attributes['handle'] ?? 'tracking-test';
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $attributes['controlEntryId'] ?? $controlEntryId;
        $record->goalType = $attributes['goalType'] ?? Goal::TYPE_PAGE;
        $record->save(false);
        TestVariants::add($record->id, $attributes['variantEntryId'] ?? $variantEntryId, null, $attributes['trafficSplit'] ?? 50);

        $this->testRecordId = $record->id;

        return $record;
    }

    /**
     * Create a Test model from a TestRecord
     */
    private function createTestModel(TestRecord $record): Test
    {
        $test = new Test();
        $test->id = $record->id;
        $test->siteId = $record->siteId;
        $test->name = $record->name;
        $test->handle = $record->handle;
        $test->status = $record->status;
        $test->controlEntryId = $record->controlEntryId;
        // (its variants load from the variants table)
        $test->goalType = $record->goalType;

        return $test;
    }

    /**
     * Create a visitor record for testing conversions
     */
    private function createVisitorRecord(int $testId, string $variant, string $visitorId): VisitorRecord
    {
        $record = new VisitorRecord();
        $record->testId = $testId;
        $record->visitorId = $visitorId;
        $record->variant = $variant;
        $record->converted = false;
        $record->save(false);

        return $record;
    }

    // ========================================
    // Impression Recording Tests
    // ========================================

    /**
     * Test that recording an impression creates a new DailyStatsRecord
     */
    public function testRecordImpressionCreatesNewRecord(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        // Record impression for control variant
        $result = $this->service->recordImpression($test, Test::VARIANT_CONTROL);

        $this->assertTrue($result, 'recordImpression should return true');

        // Verify record was created
        $statsRecord = DailyStatsRecord::findOne([
            'testId' => $test->id,
            'variant' => Test::VARIANT_CONTROL,
        ]);

        $this->assertNotNull($statsRecord, 'DailyStatsRecord should be created');
        $this->assertEquals(1, $statsRecord->impressions, 'Impressions should be 1');
        $this->assertEquals(0, $statsRecord->conversions, 'Conversions should be 0');
        $this->assertEquals((new DateTime())->format('Y-m-d'), $statsRecord->date, 'Date should be today');
    }

    /**
     * Test that subsequent impressions increment the counter
     */
    public function testRecordImpressionIncrementsExisting(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        // Record multiple impressions
        $this->service->recordImpression($test, Test::VARIANT_CONTROL);
        $this->service->recordImpression($test, Test::VARIANT_CONTROL);
        $this->service->recordImpression($test, Test::VARIANT_CONTROL);

        // Verify counter was incremented
        $statsRecord = DailyStatsRecord::findOne([
            'testId' => $test->id,
            'variant' => Test::VARIANT_CONTROL,
        ]);

        $this->assertEquals(3, $statsRecord->impressions, 'Impressions should be 3 after 3 calls');
    }

    /**
     * Test that impressions are tracked separately per variant
     */
    public function testRecordImpressionTracksVariantsSeparately(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        // Record impressions for both variants
        $this->service->recordImpression($test, Test::VARIANT_CONTROL);
        $this->service->recordImpression($test, Test::VARIANT_CONTROL);
        $this->service->recordImpression($test, Test::VARIANT_VARIANT);

        // Verify separate tracking
        $controlStats = DailyStatsRecord::findOne([
            'testId' => $test->id,
            'variant' => Test::VARIANT_CONTROL,
        ]);

        $variantStats = DailyStatsRecord::findOne([
            'testId' => $test->id,
            'variant' => Test::VARIANT_VARIANT,
        ]);

        $this->assertEquals(2, $controlStats->impressions, 'Control should have 2 impressions');
        $this->assertEquals(1, $variantStats->impressions, 'Variant should have 1 impression');
    }

    // ========================================
    // Total Impressions/Conversions Tests
    // ========================================

    /**
     * Test getTotalImpressions returns correct values
     */
    public function testGetTotalImpressions(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        // Create stats records directly
        $today = (new DateTime())->format('Y-m-d');

        $controlStats = new DailyStatsRecord();
        $controlStats->testId = $test->id;
        $controlStats->date = $today;
        $controlStats->variant = Test::VARIANT_CONTROL;
        $controlStats->impressions = 100;
        $controlStats->conversions = 10;
        $controlStats->save(false);

        $variantStats = new DailyStatsRecord();
        $variantStats->testId = $test->id;
        $variantStats->date = $today;
        $variantStats->variant = Test::VARIANT_VARIANT;
        $variantStats->impressions = 150;
        $variantStats->conversions = 20;
        $variantStats->save(false);

        // Get totals
        $impressions = $this->service->getTotalImpressions($test);

        $this->assertEquals(100, $impressions['control'], 'Control impressions should be 100');
        $this->assertEquals(150, $impressions['variant'], 'Variant impressions should be 150');
    }

    /**
     * Test getTotalConversions returns correct values (excludes goal-specific)
     */
    public function testGetTotalConversions(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        $today = (new DateTime())->format('Y-m-d');

        // Create general stats (goalType = null)
        $generalStats = new DailyStatsRecord();
        $generalStats->testId = $test->id;
        $generalStats->date = $today;
        $generalStats->variant = Test::VARIANT_CONTROL;
        $generalStats->impressions = 100;
        $generalStats->conversions = 10;
        $generalStats->goalType = null;
        $generalStats->save(false);

        // Create goal-specific stats (should be excluded)
        $goalStats = new DailyStatsRecord();
        $goalStats->testId = $test->id;
        $goalStats->date = $today;
        $goalStats->variant = Test::VARIANT_CONTROL;
        $goalStats->impressions = 0;
        $goalStats->conversions = 5;
        $goalStats->goalType = 'form';
        $goalStats->save(false);

        // Get totals - should only include general stats
        $conversions = $this->service->getTotalConversions($test);

        $this->assertEquals(10, $conversions['control'], 'Control conversions should be 10 (general only)');
    }

    /**
     * Test getUniqueVisitors returns correct counts
     */
    public function testGetUniqueVisitors(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        // Create visitor records
        $this->createVisitorRecord($test->id, Test::VARIANT_CONTROL, 'visitor-1');
        $this->createVisitorRecord($test->id, Test::VARIANT_CONTROL, 'visitor-2');
        $this->createVisitorRecord($test->id, Test::VARIANT_VARIANT, 'visitor-3');

        // Get unique visitors
        $visitors = $this->service->getUniqueVisitors($test);

        $this->assertEquals(2, $visitors['control'], 'Control should have 2 unique visitors');
        $this->assertEquals(1, $visitors['variant'], 'Variant should have 1 unique visitor');
    }

    /**
     * Test that empty test returns zeros
     */
    public function testGetTotalImpressionsReturnsZerosForEmptyTest(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        $impressions = $this->service->getTotalImpressions($test);

        $this->assertEquals(0, $impressions['control'], 'Control should be 0');
        $this->assertEquals(0, $impressions['variant'], 'Variant should be 0');
    }

    // ========================================
    // Record by Handle Tests
    // ========================================

    /**
     * Test recordConversionByHandle with non-existent handle
     */
    public function testRecordConversionByHandleWithInvalidHandle(): void
    {
        $result = $this->service->recordConversionByHandle('non-existent-test', 'form');

        $this->assertFalse($result, 'Should return false for non-existent handle');
    }

    /**
     * Test recordConversionByHandle with non-running test
     */
    public function testRecordConversionByHandleWithNonRunningTest(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);

        $result = $this->service->recordConversionByHandle('tracking-test', 'form');

        $this->assertFalse($result, 'Should return false for non-running test');
    }

    // ========================================
    // Multi-day Aggregation Tests
    // ========================================

    /**
     * Test that impressions are aggregated across multiple days
     */
    public function testImpressionsAggregateAcrossDays(): void
    {
        $record = $this->createTestRecord();
        $test = $this->createTestModel($record);

        // Create stats for multiple days
        $statsDay1 = new DailyStatsRecord();
        $statsDay1->testId = $test->id;
        $statsDay1->date = '2025-01-01';
        $statsDay1->variant = Test::VARIANT_CONTROL;
        $statsDay1->impressions = 50;
        $statsDay1->conversions = 5;
        $statsDay1->save(false);

        $statsDay2 = new DailyStatsRecord();
        $statsDay2->testId = $test->id;
        $statsDay2->date = '2025-01-02';
        $statsDay2->variant = Test::VARIANT_CONTROL;
        $statsDay2->impressions = 75;
        $statsDay2->conversions = 8;
        $statsDay2->save(false);

        // Get totals - should aggregate
        $impressions = $this->service->getTotalImpressions($test);

        $this->assertEquals(125, $impressions['control'], 'Control should aggregate to 125');
    }

    // ========================================
    // Conversion counting modes (visitor goal slots)
    // ========================================

    /**
     * Record a sequence of conversions for one visitor under a counting mode;
     * returns the total conversions counted for the test.
     *
     * @param string[] $types
     */
    private function convertSequence(string $mode, array $types): int
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_RUNNING]);
        $test = $this->createTestModel($record);
        $visitorId = StringHelper::UUID();
        $this->createVisitorRecord($test->id, Test::VARIANT_VARIANT, $visitorId);
        $_COOKIE['_abtestcraft_vid'] = $visitorId;

        $settings = ABTestCraft::getInstance()->getSettings();
        $originalMode = $settings->conversionCountingMode;
        $settings->conversionCountingMode = $mode;

        try {
            foreach ($types as $type) {
                $this->assertTrue($this->service->recordConversion($test, $type));
            }
        } finally {
            $settings->conversionCountingMode = $originalMode;
            unset($_COOKIE['_abtestcraft_vid']);
        }

        return $this->service->getTotalConversions($test)['variant'];
    }

    /**
     * Default mode: alternating goal types used to be counted again and again
     * (phone, email, phone, email, phone counted 5); each type counts once.
     */
    public function testPerGoalTypeCountsEachTypeOnce(): void
    {
        $this->assertSame(2, $this->convertSequence(Settings::COUNTING_PER_GOAL_TYPE, ['phone', 'email', 'phone', 'email', 'phone']));
    }

    public function testFirstOnlyCountsOneConversion(): void
    {
        $this->assertSame(1, $this->convertSequence(Settings::COUNTING_FIRST_ONLY, ['phone', 'email', 'form']));
    }

    public function testUnlimitedCountsEveryConversion(): void
    {
        $this->assertSame(4, $this->convertSequence(Settings::COUNTING_UNLIMITED, ['phone', 'phone', 'email', 'phone']));
    }

    /**
     * R10: a test's rules are checked after a conversion at most once a
     * minute (on a test with 400,000 buyers the check took 0.6 s and 54 MB
     * per converting visitor); the once-a-minute check covers the rest
     */
    public function testTheRulesAreCheckedAfterConversionsAtMostOnceAMinute(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_RUNNING]);
        $test = $this->createTestModel($record);
        $plugin = ABTestCraft::getInstance();
        $rulesBefore = $plugin->rules;
        $rules = new class extends \livehand\abtestcraft\services\TestRulesService {
            public int $checks = 0;

            public function checkTest(Test $test): ?string
            {
                $this->checks++;
                return null;
            }
        };
        $plugin->set('rules', $rules);
        $key = "abtestcraft-rules-after-conversion-{$test->id}";
        Craft::$app->getCache()->delete($key);
        $convert = function () use ($test): void {
            $visitorId = StringHelper::UUID();
            $this->createVisitorRecord($test->id, Test::VARIANT_VARIANT, $visitorId);
            $_COOKIE['_abtestcraft_vid'] = $visitorId;
            $this->assertTrue($this->service->recordConversion($test, 'phone'));
        };
        try {
            $convert();
            $convert();
            $this->assertSame(1, $rules->checks, 'Two visitors converting in the same minute: one check');

            // The minute is up
            Craft::$app->getCache()->set($key, time() - 61, 60);
            $convert();
            $this->assertSame(2, $rules->checks);
        } finally {
            unset($_COOKIE['_abtestcraft_vid']);
            Craft::$app->getCache()->delete($key);
            $plugin->set('rules', $rulesBefore);
        }
    }

    /**
     * Their browser put them in the test, on a copy of the page from Cloudflare, and its report hasn't arrived: what
     * they do counts by their cookies. Not in a test that's over, nor in a queue job, which is about somebody else.
     */
    public function testWhoeverOnlyTheirCookiesKnowOfCountsInTheirOwnRequest(): void
    {
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $this->createTestRecord()->id);
        $over = clone $test;
        $over->status = Test::STATUS_COMPLETED;
        [$cookie, $value] = ABTestCraft::getInstance()->assignment->cookieOf($test, 'variant');
        $_COOKIE = ['_abtestcraft_vid' => StringHelper::UUID(), $cookie => $value] + $_COOKIE;
        $buy = fn(Test $test): bool => $this->service->recordConversion($test, Goal::TYPE_CUSTOM);
        $visitors = static fn(): int => (int) VisitorRecord::find()->where(['testId' => $test->id])->count();
        $queue = Craft::$app->getQueue();
        $job = new ExecEvent(['id' => 'r57', 'ttr' => 300, 'attempt' => 1]);
        try {
            $this->assertSame([false, 0], [$buy($over), $visitors()]);
            $queue->trigger(Queue::EVENT_BEFORE_EXEC, $job);
            $this->assertSame([false, 0], [$buy($test), $visitors()]);
            $queue->trigger(Queue::EVENT_AFTER_EXEC, $job);
            $this->assertSame([true, 1], [$buy($test), $visitors()]);
        } finally {
            unset($_COOKIE['_abtestcraft_vid'], $_COOKIE[$cookie]);
        }
    }

    /**
     * They're only known of once they come back or reach a goal. The traffic split there was when they came gave them
     * their version, so that's when they joined. (The results go by it: ConvertedVisitors.)
     *
     * @dataProvider timesTheyCame
     */
    public function testWhoeverWasMissedJoinedWhenTheyCame(string $says, string $is): void
    {
        $record = $this->createTestRecord();
        $record->startedAt = Db::prepareDateForDb(new DateTime('-5 days'));
        $record->save(false);
        $plugin = ABTestCraft::getInstance();
        $test = $plugin->tests->getTestById((int) $record->id);
        [$cookie, $value] = $plugin->assignment->cookieOf($test, 'variant');
        $value = preg_replace('/\d{10}$/D', (string) (new DateTime($says))->getTimestamp(), $value);
        $sent = ['_abtestcraft_vid' => StringHelper::UUID(), $cookie => $value];
        $_COOKIE = $sent + $_COOKIE;
        try {
            $this->assertTrue($this->service->recordConversion($test, Goal::TYPE_CUSTOM));
            $joined = DateTimeHelper::toDateTime($plugin->assignment->findVisitor($test)?->dateCreated);
            $this->assertEqualsWithDelta((new DateTime($is))->getTimestamp(), $joined?->getTimestamp(), 5);
        } finally {
            $_COOKIE = array_diff_key($_COOKIE, $sent);
        }
    }

    public static function timesTheyCame(): array
    {
        return [
            'three days ago' => ['-3 days', '-3 days'],
            // Anyone can write what they like into a cookie
            'before the test began' => ['-9 days', '-5 days'],
            'tomorrow' => ['+1 day', 'now'],
        ];
    }

    /** If they can't be counted either (R16-L2), nobody was missed yet: that's said when they are */
    public function testWhoeverCantBeCountedYetIsMissedOnce(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $plugin->tests->getTestById((int) $this->createTestRecord()->id);
        [$cookie, $value] = $plugin->assignment->cookieOf($test, 'variant');
        // (Anybody can send a cookie that arrives as a list)
        $sent = ['_abtestcraft_vid' => StringHelper::UUID(), $cookie => $value, '_abtestcraft_1_list' => ['a.b.1']];
        $counts = static function () use ($plugin, $test, $sent): array {
            $tests = $plugin->assignment->findTests($sent['_abtestcraft_vid']);
            $stats = $plugin->stats->getSummaryStats($test);

            return [count($tests), $stats['visitors']['variant'], $stats['missedVisitors']['variant']];
        };
        $tracking = $plugin->tracking;
        $_COOKIE = $sent + $_COOKIE;
        try {
            $plugin->set('tracking', new class extends TrackingService {
                public function recordNewVisitor(Test $test, string $variant): bool
                {
                    return false;
                }
            });
            $this->assertSame([0, 0, 0], $counts());
            $plugin->set('tracking', $tracking);
            $this->assertSame([1, 1, 1], $counts());
            $this->assertSame([1, 1, 1], $counts());
        } finally {
            $plugin->set('tracking', $tracking);
            $_COOKIE = array_diff_key($_COOKIE, $sent);
        }
    }

    /** ... however often that's said, and no longer once their report has come after all */
    public function testAMissedVisitorIsNotedOnce(): void
    {
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $this->createTestRecord()->id);
        $missed = static fn(): int => (int) DailyStatsRecord::findOne([
            'testId' => $test->id, 'variant' => 'variant', 'goalType' => TrackingService::MISSED,
        ])->visitors;
        [$one, $another] = [StringHelper::UUID(), StringHelper::UUID()];
        foreach ([$one, $another, $one] as $visitorId) {
            $this->service->recordMissedVisitor($test, 'variant', $visitorId);
        }
        $this->assertSame(2, $missed());
        foreach ([$one, $one] as $visitorId) {
            $this->service->forgetMissedVisitor($test, 'variant', $visitorId);
        }
        $this->assertSame(1, $missed());
    }

    /**
     * Slots are removed with the test (FK cascade), so nothing is left behind.
     * One conversion claims two slots: its goal type and '*' (any goal).
     */
    public function testVisitorGoalSlotsAreDeletedWithTest(): void
    {
        $this->convertSequence(Settings::COUNTING_PER_GOAL_TYPE, ['phone']);
        $testId = $this->testRecordId;
        $this->assertSame(2, (int) (new Query())->from('{{%abtestcraft_visitor_goals}}')->where(['testId' => $testId])->count());

        TestRecord::deleteAll(['id' => $testId]);
        $this->assertSame(0, (int) (new Query())->from('{{%abtestcraft_visitor_goals}}')->where(['testId' => $testId])->count());
    }
}
