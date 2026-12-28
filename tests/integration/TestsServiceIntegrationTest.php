<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\TestedPages;
use DateTime;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Integration tests for TestsService
 *
 * These tests verify test lifecycle management with real database operations.
 * Uses raw SQL inserts to bypass foreign key constraints on entry IDs.
 */
class TestsServiceIntegrationTest extends Unit
{
    private TestsService $service;
    private array $createdTestIds = [];

    protected function _before(): void
    {
        $this->service = ABTestCraft::getInstance()->tests;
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
        foreach ($this->createdTestIds as $testId) {
            DailyStatsRecord::deleteAll(['testId' => $testId]);
            VisitorRecord::deleteAll(['testId' => $testId]);
            GoalRecord::deleteAll(['testId' => $testId]);
            TestRecord::deleteAll(['id' => $testId]);
        }
        $this->createdTestIds = [];

        // Also clean up by handle pattern
        $testRecords = TestRecord::find()
            ->where(['like', 'handle', 'tests-service-test%', false])
            ->all();
        foreach ($testRecords as $record) {
            DailyStatsRecord::deleteAll(['testId' => $record->id]);
            VisitorRecord::deleteAll(['testId' => $record->id]);
            GoalRecord::deleteAll(['testId' => $record->id]);
            $record->delete();
        }
    }

    /**
     * Two entry IDs for the tests' pages. Falls back to any elements (the
     * foreign keys only need elements), creating dummy ones if needed.
     */
    private function getValidEntryIds(): array
    {
        // Real entries in the primary site first: a test can't start while a variant entry is missing
        $elements = (new Query())
            ->select(['e.id'])
            ->from(['e' => '{{%elements}}'])
            ->innerJoin(['en' => '{{%entries}}'], '[[en.id]] = [[e.id]]')
            ->innerJoin(['es' => '{{%elements_sites}}'], '[[es.elementId]] = [[e.id]]')
            ->where([
                'e.draftId' => null,
                'e.revisionId' => null,
                'e.canonicalId' => null,
                'e.dateDeleted' => null,
                'es.siteId' => Craft::$app->getSites()->getPrimarySite()->id,
            ])
            ->orderBy(['e.id' => SORT_ASC])
            ->limit(2)
            ->column();
        if (count($elements) < 2) {
            $elements = (new Query())->select(['id'])->from('{{%elements}}')->limit(2)->column();
        }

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
    private function createTestRecord(array $attributes = []): TestRecord
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        [$controlEntryId, $variantEntryId] = $this->getValidEntryIds();
        $handle = $attributes['handle'] ?? 'tests-service-test-' . uniqid();

        $record = new TestRecord();
        $record->siteId = $siteId;
        $record->name = $attributes['name'] ?? 'Tests Service Test';
        $record->handle = $handle;
        $record->status = $attributes['status'] ?? Test::STATUS_DRAFT;
        $record->controlEntryId = $attributes['controlEntryId'] ?? $controlEntryId;
        $record->goalType = $attributes['goalType'] ?? Goal::TYPE_PAGE;
        $record->hypothesis = $attributes['hypothesis'] ?? null;
        $record->variantDescription = $attributes['variantDescription'] ?? null;
        $record->learnings = $attributes['learnings'] ?? null;
        $record->startedAt = $attributes['startedAt'] ?? null;
        $record->endedAt = $attributes['endedAt'] ?? null;
        $record->winnerVariant = $attributes['winnerVariant'] ?? null;
        $record->dateDeleted = $attributes['dateDeleted'] ?? null;
        $record->save(false);
        TestVariants::add($record->id, $attributes['variantEntryId'] ?? $variantEntryId, null, $attributes['trafficSplit'] ?? 50);

        $this->createdTestIds[] = $record->id;

        return $record;
    }

    /**
     * Create an enabled goal for a test
     */
    private function createEnabledGoal(int $testId): void
    {
        $goal = new Goal();
        $goal->testId = $testId;
        $goal->goalType = Goal::TYPE_PAGE;
        $goal->isEnabled = true;
        $goal->setPageConfig('/thank-you', Goal::MATCH_EXACT);
        ABTestCraft::getInstance()->goals->saveGoal($goal);
    }

    // ========================================
    // Get Tests Tests
    // ========================================

    /**
     * Test getAllTests returns tests with pagination
     */
    public function testGetAllTestsPagination(): void
    {
        // Create 5 tests
        for ($i = 0; $i < 5; $i++) {
            $this->createTestRecord(['name' => "Pagination Test $i"]);
        }

        // Get with limit
        $tests = $this->service->getAllTests(null, 3, 0);
        $this->assertGreaterThanOrEqual(3, count($tests), 'Should return at least 3 tests with limit');

        // Get with offset
        $tests = $this->service->getAllTests(null, 2, 2);
        $this->assertGreaterThanOrEqual(2, count($tests), 'Should return at least 2 tests with offset');
    }

    /**
     * Test getAllTests excludes soft-deleted tests by default
     */
    public function testGetAllTestsExcludesTrashed(): void
    {
        $activeRecord = $this->createTestRecord(['name' => 'Active Test']);
        $trashedRecord = $this->createTestRecord([
            'name' => 'Trashed Test',
            'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $tests = $this->service->getAllTests();

        $foundActive = false;
        $foundTrashed = false;
        foreach ($tests as $test) {
            if ($test->id === $activeRecord->id) {
                $foundActive = true;
            }
            if ($test->id === $trashedRecord->id) {
                $foundTrashed = true;
            }
        }

        $this->assertTrue($foundActive, 'Active test should be found');
        $this->assertFalse($foundTrashed, 'Trashed test should not be found');
    }

    /**
     * Test getAllTests with includeTrashed flag
     */
    public function testGetAllTestsIncludesTrashed(): void
    {
        $trashedRecord = $this->createTestRecord([
            'name' => 'Trashed Test',
            'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $tests = $this->service->getAllTests(null, 0, 0, true);

        $found = false;
        foreach ($tests as $t) {
            if ($t->id === $trashedRecord->id) {
                $found = true;
                break;
            }
        }

        $this->assertTrue($found, 'Trashed test should be found when includeTrashed=true');
    }

    /**
     * Test getTestsByStatus returns correct tests for 'active' filter
     */
    public function testGetTestsByStatusActive(): void
    {
        $draftRecord = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
        $runningRecord = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);
        $completedRecord = $this->createTestRecord([
            'status' => Test::STATUS_COMPLETED,
            'endedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $activeTests = $this->service->getTestsByStatus('active');

        $foundDraft = false;
        $foundRunning = false;
        $foundCompleted = false;

        foreach ($activeTests as $test) {
            if ($test->id === $draftRecord->id) {
                $foundDraft = true;
            }
            if ($test->id === $runningRecord->id) {
                $foundRunning = true;
            }
            if ($test->id === $completedRecord->id) {
                $foundCompleted = true;
            }
        }

        $this->assertTrue($foundDraft, 'Draft should be in active');
        $this->assertTrue($foundRunning, 'Running should be in active');
        $this->assertFalse($foundCompleted, 'Completed should not be in active');
    }

    /**
     * Test getTestsByStatus returns correct tests for 'completed' filter
     */
    public function testGetTestsByStatusCompleted(): void
    {
        $draftRecord = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
        $completedRecord = $this->createTestRecord([
            'status' => Test::STATUS_COMPLETED,
            'endedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $completedTests = $this->service->getTestsByStatus('completed');

        $foundCompleted = false;
        $foundDraft = false;

        foreach ($completedTests as $test) {
            if ($test->id === $completedRecord->id) {
                $foundCompleted = true;
            }
            if ($test->id === $draftRecord->id) {
                $foundDraft = true;
            }
        }

        $this->assertTrue($foundCompleted, 'Completed test should be found');
        $this->assertFalse($foundDraft, 'Draft test should not be in completed');
    }

    /**
     * Test getTestsByStatus returns trashed tests
     */
    public function testGetTestsByStatusTrashed(): void
    {
        $trashedRecord = $this->createTestRecord([
            'name' => 'Trashed Test',
            'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $trashedTests = $this->service->getTestsByStatus('trashed');

        $found = false;
        foreach ($trashedTests as $t) {
            if ($t->id === $trashedRecord->id) {
                $found = true;
                $this->assertNotNull($t->dateDeleted, 'Trashed test should have dateDeleted');
                break;
            }
        }

        $this->assertTrue($found, 'Trashed test should be in trashed list');
    }

    /**
     * Test getTestCounts returns correct distribution
     */
    public function testGetTestCounts(): void
    {
        // Create tests with different statuses
        $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
        $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);
        $this->createTestRecord([
            'status' => Test::STATUS_COMPLETED,
            'endedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);
        $this->createTestRecord([
            'status' => Test::STATUS_DRAFT,
            'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $counts = $this->service->getTestCounts();

        $this->assertArrayHasKey('active', $counts);
        $this->assertArrayHasKey('completed', $counts);
        $this->assertArrayHasKey('trashed', $counts);
        $this->assertArrayHasKey('all', $counts);

        // We added 2 active (draft, running), 1 completed, 1 trashed
        $this->assertGreaterThanOrEqual(2, $counts['active']);
        $this->assertGreaterThanOrEqual(1, $counts['completed']);
        $this->assertGreaterThanOrEqual(1, $counts['trashed']);
    }

    // ========================================
    // Get Test By Methods Tests
    // ========================================

    /**
     * Test getTestById returns correct test
     */
    public function testGetTestById(): void
    {
        $record = $this->createTestRecord(['name' => 'Find By ID Test']);

        $retrieved = $this->service->getTestById($record->id);

        $this->assertNotNull($retrieved);
        $this->assertEquals($record->id, $retrieved->id);
        $this->assertEquals('Find By ID Test', $retrieved->name);
    }

    /**
     * Test getTestById returns null for non-existent ID
     */
    public function testGetTestByIdNotFound(): void
    {
        $retrieved = $this->service->getTestById(999999);

        $this->assertNull($retrieved);
    }

    /**
     * Test getTestByHandle returns correct test
     */
    public function testGetTestByHandle(): void
    {
        $record = $this->createTestRecord(['handle' => 'find-by-handle-test']);

        $retrieved = $this->service->getTestByHandle('find-by-handle-test');

        $this->assertNotNull($retrieved);
        $this->assertEquals($record->id, $retrieved->id);
    }

    /**
     * Test getTestByHandle returns null for non-existent handle
     */
    public function testGetTestByHandleNotFound(): void
    {
        $retrieved = $this->service->getTestByHandle('non-existent-handle-12345');

        $this->assertNull($retrieved);
    }

    // ========================================
    // Start Test Tests
    // ========================================

    /**
     * Test startTest requires enabled goals
     */
    public function testStartTestRequiresGoals(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
        $test = $this->service->getTestById($record->id);
        // No goals created

        $result = $this->service->startTest($test);

        $this->assertIsString($result, 'startTest should return error message');
        $this->assertStringContainsString('goal', strtolower($result));
        $this->assertEquals(Test::STATUS_DRAFT, $test->status, 'Status should not change');
    }

    /**
     * Test startTest sets status to running when goals exist
     */
    public function testStartTestSetsStatus(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
        $this->createEnabledGoal($record->id);

        $test = $this->service->getTestById($record->id);
        $result = $this->service->startTest($test);

        $this->assertTrue($result, 'startTest should return true');
        $this->assertEquals(Test::STATUS_RUNNING, $test->status);
        $this->assertNotNull($test->startedAt, 'startedAt should be set');
    }

    /**
     * Test startTest from paused state
     */
    public function testStartTestFromPaused(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_PAUSED,
            'startedAt' => (new DateTime('-1 day'))->format('Y-m-d H:i:s'),
        ]);
        $this->createEnabledGoal($record->id);

        $test = $this->service->getTestById($record->id);
        $firstStart = $test->startedAt?->getTimestamp();
        $this->assertNotNull($firstStart);
        $result = $this->service->startTest($test);

        $this->assertTrue($result, 'Should be able to start from paused');
        $this->assertEquals(Test::STATUS_RUNNING, $test->status);
        $this->assertSame(
            $firstStart,
            $this->service->getTestById($record->id)?->startedAt?->getTimestamp(),
            'Resuming keeps the first start, so the day count and minimum duration carry on',
        );
    }

    // ========================================
    // Pause Test Tests
    // ========================================

    /**
     * Test pauseTest from running state
     */
    public function testPauseTestFromRunning(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $test = $this->service->getTestById($record->id);
        $result = $this->service->pauseTest($test);

        $this->assertTrue($result, 'pauseTest should return true');
        $this->assertEquals(Test::STATUS_PAUSED, $test->status);
    }

    /**
     * Test pauseTest from non-running state fails
     */
    public function testPauseTestFromDraft(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);

        $test = $this->service->getTestById($record->id);
        $result = $this->service->pauseTest($test);

        $this->assertFalse($result, 'Cannot pause a draft test');
        $this->assertEquals(Test::STATUS_DRAFT, $test->status, 'Status should not change');
    }

    // ========================================
    // Complete Test Tests
    // ========================================

    /**
     * Test completeTest sets status and winner
     */
    public function testCompleteTestSetsWinner(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-1 day'))->format('Y-m-d H:i:s'),
        ]);

        $test = $this->service->getTestById($record->id);
        $result = $this->service->completeTest($test, Test::VARIANT_VARIANT);

        $this->assertTrue($result, 'completeTest should return true');
        $this->assertEquals(Test::STATUS_COMPLETED, $test->status);
        $this->assertNotNull($test->endedAt, 'endedAt should be set');
        $this->assertEquals(Test::VARIANT_VARIANT, $test->winnerVariant);

        // Verify in database
        $dbRecord = TestRecord::findOne($record->id);
        $this->assertEquals(Test::STATUS_COMPLETED, $dbRecord->status);
        $this->assertEquals(Test::VARIANT_VARIANT, $dbRecord->winnerVariant);
    }

    /**
     * Test completeTest with no winner
     */
    public function testCompleteTestNoWinner(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $test = $this->service->getTestById($record->id);
        $result = $this->service->completeTest($test, null);

        $this->assertTrue($result);
        $this->assertEquals(Test::STATUS_COMPLETED, $test->status);
        $this->assertNull($test->winnerVariant);
    }

    // ========================================
    // Delete/Restore Tests
    // ========================================

    /**
     * Test deleteTest soft deletes
     */
    public function testDeleteTestSoftDeletes(): void
    {
        $record = $this->createTestRecord();
        $test = $this->service->getTestById($record->id);

        $result = $this->service->deleteTest($test);

        $this->assertTrue($result, 'deleteTest should return true');
        $this->assertNotNull($test->dateDeleted, 'dateDeleted should be set');

        // Verify record still exists
        $dbRecord = TestRecord::findOne($record->id);
        $this->assertNotNull($dbRecord, 'Record should still exist');
        $this->assertNotNull($dbRecord->dateDeleted, 'Record should have dateDeleted');
    }

    /**
     * Test restoreTest clears dateDeleted
     */
    public function testRestoreTestFromTrash(): void
    {
        $record = $this->createTestRecord([
            'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $test = $this->service->getTestById($record->id);
        // Need to get test with includeTrashed
        $tests = $this->service->getAllTests(null, 0, 0, true);
        $test = null;
        foreach ($tests as $t) {
            if ($t->id === $record->id) {
                $test = $t;
                break;
            }
        }

        $this->assertNotNull($test, 'Should find trashed test');
        $this->assertNotNull($test->dateDeleted, 'Should be trashed first');

        $result = $this->service->restoreTest($test);

        $this->assertTrue($result, 'restoreTest should return true');
        $this->assertNull($test->dateDeleted, 'dateDeleted should be cleared');

        // Verify in database
        $dbRecord = TestRecord::findOne($record->id);
        $this->assertNull($dbRecord->dateDeleted);
    }

    /**
     * A test trashed while running comes back paused, so restoring it never
     * silently restarts the test; other statuses are restored unchanged.
     */
    public function testRestoreRunningTestComesBackPaused(): void
    {
        $trashedAt = (new DateTime())->format('Y-m-d H:i:s');
        $running = $this->createTestRecord(['status' => Test::STATUS_RUNNING, 'dateDeleted' => $trashedAt]);
        $completed = $this->createTestRecord(['status' => Test::STATUS_COMPLETED, 'dateDeleted' => $trashedAt]);

        $runningTest = $this->service->getTestById($running->id);
        $this->assertTrue($this->service->restoreTest($runningTest));
        $this->assertSame(Test::STATUS_PAUSED, $runningTest->status);
        $this->assertSame(Test::STATUS_PAUSED, TestRecord::findOne($running->id)->status);
        $this->assertTrue($runningTest->canStart(), 'A restored test can be started again');

        $completedTest = $this->service->getTestById($completed->id);
        $this->assertTrue($this->service->restoreTest($completedTest));
        $this->assertSame(Test::STATUS_COMPLETED, TestRecord::findOne($completed->id)->status);
    }

    /**
     * Permanently deleting a test removes its goals, visitors and stats too
     */
    public function testHardDeleteRemovesRelatedData(): void
    {
        $record = $this->createTestRecord(['dateDeleted' => (new DateTime())->format('Y-m-d H:i:s')]);
        $testId = $record->id;
        $this->createdTestIds = array_filter($this->createdTestIds, fn($id) => $id !== $testId);

        $db = Craft::$app->getDb();
        $now = (new DateTime())->format('Y-m-d H:i:s');
        $visitorId = StringHelper::UUID();
        $this->createEnabledGoal($testId);
        $db->createCommand()->insert('{{%abtestcraft_visitors}}', [
            'testId' => $testId, 'visitorId' => $visitorId, 'variant' => 'control', 'converted' => false,
            'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ])->execute();
        $db->createCommand()->insert('{{%abtestcraft_visitor_goals}}', [
            'testId' => $testId, 'visitorId' => $visitorId, 'goalType' => Goal::TYPE_PHONE,
            'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ])->execute();

        $this->assertTrue($this->service->hardDeleteTest($this->service->getTestById($testId)));

        foreach (['abtestcraft_goals', 'abtestcraft_visitors', 'abtestcraft_visitor_goals'] as $table) {
            $count = (new Query())->from("{{%{$table}}}")->where(['testId' => $testId])->count();
            $this->assertEquals(0, $count, "{$table} rows should be deleted with the test");
        }
    }

    /**
     * Test restoreTest fails for non-trashed test
     */
    public function testRestoreTestNotTrashed(): void
    {
        $record = $this->createTestRecord();
        $test = $this->service->getTestById($record->id);

        $result = $this->service->restoreTest($test);

        $this->assertFalse($result, 'Cannot restore a non-trashed test');
    }

    /**
     * Test hardDeleteTest permanently removes test
     */
    public function testHardDeleteRemovesRecord(): void
    {
        $record = $this->createTestRecord();
        $testId = $record->id;
        $test = $this->service->getTestById($testId);

        // Remove from tracking since we're hard deleting
        $this->createdTestIds = array_filter($this->createdTestIds, fn($id) => $id !== $testId);

        $result = $this->service->hardDeleteTest($test);

        $this->assertTrue($result, 'hardDeleteTest should return true');

        // Verify record is gone
        $dbRecord = TestRecord::findOne($testId);
        $this->assertNull($dbRecord, 'Record should be permanently deleted');
    }

    // ========================================
    // Total Count Tests
    // ========================================

    /**
     * Test getTotalTestCount returns correct count
     */
    public function testGetTotalTestCount(): void
    {
        $initialCount = $this->service->getTotalTestCount();

        // Create some tests
        $this->createTestRecord();
        $this->createTestRecord();

        $newCount = $this->service->getTotalTestCount();

        $this->assertEquals($initialCount + 2, $newCount, 'Count should increase by 2');
    }

    /**
     * Test getTotalTestCount excludes trashed by default
     */
    public function testGetTotalTestCountExcludesTrashed(): void
    {
        $initialCount = $this->service->getTotalTestCount();

        $record = $this->createTestRecord();

        $countBeforeTrash = $this->service->getTotalTestCount();
        $this->assertEquals($initialCount + 1, $countBeforeTrash);

        // Soft delete via service
        $test = $this->service->getTestById($record->id);
        $this->service->deleteTest($test);

        $countAfterTrash = $this->service->getTotalTestCount();
        $this->assertEquals($initialCount, $countAfterTrash, 'Count should exclude trashed');
    }

    // ========================================
    // Active Tests Query
    // ========================================

    /**
     * Test getActiveTests returns only running tests
     */
    public function testGetActiveTestsReturnsRunning(): void
    {
        $runningRecord = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);
        $draftRecord = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);

        $activeTests = $this->service->getActiveTests();

        $foundRunning = false;
        $foundDraft = false;

        foreach ($activeTests as $test) {
            if ($test->id === $runningRecord->id) {
                $foundRunning = true;
            }
            if ($test->id === $draftRecord->id) {
                $foundDraft = true;
            }
        }

        $this->assertTrue($foundRunning, 'Running test should be in active tests');
        $this->assertFalse($foundDraft, 'Draft test should not be in active tests');
    }

    // ========================================
    // How a page takes part in live tests (R10)
    // ========================================

    /**
     * One query says whether a page is a live test's original page, below it, or a variant's own page; a test that
     * ended without showing its winner, or is in the trash, is no longer live. Each part matches the lookup it stands
     * in for, so pages in no test can skip them all.
     */
    public function testLiveRolesForEntry(): void
    {
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        // Pages no test on this install uses, so only this test's rows decide
        $used = (new Query())->select(['controlEntryId'])->from(TestRecord::tableName())
            ->union((new Query())->select(['entryId'])->from('{{%abtestcraft_variants}}')->where(['not', ['entryId' => null]]))
            ->union((new Query())->select(['descendantEntryId'])->from('{{%abtestcraft_test_descendants}}'))
            ->column();
        $free = (new Query())->select(['e.id'])->from(['e' => '{{%entries}}'])
            ->innerJoin(['el' => '{{%elements}}'], '[[el.id]] = [[e.id]]')
            ->where(['el.draftId' => null, 'el.revisionId' => null, 'el.dateDeleted' => null])
            ->andWhere(['not in', 'e.id', array_map('intval', $used) ?: [0]])
            ->orderBy(['e.id' => SORT_ASC])->limit(4)->column();
        if (count($free) < 4) {
            $this->markTestSkipped('Needs four entries no test uses');
        }
        [$controlId, $variantId, $childId, $otherId] = array_map('intval', $free);

        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'controlEntryId' => $controlId,
            'variantEntryId' => $variantId,
        ]);
        $now = (new DateTime())->format('Y-m-d H:i:s');
        Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_test_descendants}}', [
            'testId' => $record->id, 'controlEntryId' => $controlId, 'descendantEntryId' => $childId,
            'variantAncestorId' => $variantId, 'depth' => 1, 'siteId' => $siteId,
            'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ])->execute();

        $roles = function(int $entryId) use ($siteId): array {
            $roles = $this->service->getLiveRolesForEntry($entryId, $siteId);
            // (What's kept in Craft's cache says the same: a saved test makes that new, a row put in by hand doesn't)
            TestedPages::forget();
            $this->assertSame($roles, TestedPages::rolesOf($entryId, $siteId));

            return array_keys(array_filter($roles));
        };
        try {
            $this->assertSame(['control'], $roles($controlId));
            $this->assertSame(['variant'], $roles($variantId));
            $this->assertSame(['descendant'], $roles($childId));
            $this->assertSame([], $roles($otherId), 'A page in no test');

            $record->status = Test::STATUS_COMPLETED;
            $record->winnerVariant = Test::VARIANT_VARIANT;
            $record->serveWinner = false;
            $record->save(false);
            foreach ([$controlId, $variantId, $childId] as $id) {
                $this->assertSame([], $roles($id), 'Ended without showing its winner');
            }

            $record->serveWinner = true;
            $record->save(false);
            $this->assertSame(['control'], $roles($controlId), 'Showing its winner');
            $this->assertSame(['variant'], $roles($variantId));
            $this->assertSame(['descendant'], $roles($childId));

            $record->dateDeleted = Db::prepareDateForDb(new DateTime());
            $record->save(false);
            foreach ([$controlId, $variantId, $childId] as $id) {
                $this->assertSame([], $roles($id), 'In the trash');
            }
        } finally {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_test_descendants}}', ['testId' => $record->id])->execute();
        }
    }

    // ========================================
    // Handle uniqueness / string IDs
    // ========================================

    /**
     * Build an unsaved Test with valid entry IDs
     */
    private function makeNewTest(string $handle): Test
    {
        [$controlEntryId, $variantEntryId] = $this->getValidEntryIds();

        $test = new Test();
        $test->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $test->name = 'Handle Uniqueness Test';
        $test->handle = $handle;
        $test->controlEntryId = $controlEntryId;
        $test->getFirstVariant()->entryId = $variantEntryId;

        return $test;
    }

    /**
     * A duplicate handle is a validation error, not a DB IntegrityException (HTTP 500)
     */
    public function testSaveTestRejectsDuplicateHandle(): void
    {
        $existing = $this->createTestRecord();

        $test = $this->makeNewTest($existing->handle);

        $this->assertFalse($this->service->saveTest($test));
        $this->assertStringContainsString('already used', (string) $test->getFirstError('handle'));
    }

    /**
     * Trashed tests still hold their handle (unique index covers them)
     */
    public function testSaveTestRejectsHandleOfTrashedTest(): void
    {
        $trashed = $this->createTestRecord([
            'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
        ]);

        $test = $this->makeNewTest($trashed->handle);

        $this->assertFalse($this->service->saveTest($test));
        $this->assertStringContainsString('trash', (string) $test->getFirstError('handle'));
    }

    /**
     * Re-saving a test must not flag its own handle as a duplicate
     */
    public function testSaveExistingTestKeepsOwnHandle(): void
    {
        $record = $this->createTestRecord();

        // String ID, as it arrives from a CP form post (#1 / #5)
        $test = $this->service->getTestById((string) $record->id);
        $this->assertNotNull($test);
        $this->assertSame($record->id, $test->id, 'Hydrated ID should be an int');

        $test->name = 'Renamed';
        $this->assertTrue($this->service->saveTest($test), json_encode($test->getErrors()));
    }

    // ========================================
    // Trashed running tests are inert
    // ========================================

    /**
     * Trashing a running test must stop it serving variants on the front end
     */
    public function testTrashedRunningTestIsNotServed(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_RUNNING]);
        $this->createEnabledGoal($record->id); // so it can be started again after restoring
        $siteId = $record->siteId;

        $this->assertNotNull(
            $this->service->getTestByControlEntryId($record->controlEntryId, $siteId),
            'Running test should be found before trashing'
        );

        $test = $this->service->getTestById($record->id);
        $this->assertTrue($this->service->deleteTest($test));

        $this->assertNull(
            $this->service->getTestByControlEntryId($record->controlEntryId, $siteId),
            'Trashed test must not be served'
        );
        $this->assertFalse($this->service->getTestById($record->id)->isRunning());

        // Conversions for a trashed test are ignored
        $this->assertFalse(
            ABTestCraft::getInstance()->tracking->recordConversionByHandle($record->handle, 'phone')
        );

        // Restoring brings it back paused; it's served again once started
        $restored = $this->service->getTestById($record->id);
        $this->assertTrue($this->service->restoreTest($restored));
        $this->assertNull(
            $this->service->getTestByControlEntryId($record->controlEntryId, $siteId),
            'A restored test is paused, not served'
        );
        $this->assertTrue($this->service->startTest($restored));
        $this->assertNotNull($this->service->getTestByControlEntryId($record->controlEntryId, $siteId));
    }

    // ========================================
    // Disabled entries (PR #7)
    // ========================================

    /**
     * A disabled variant entry must still be returned: variants are normally
     * kept disabled so they're only reachable through the test
     */
    public function testDisabledVariantEntryIsStillReturned(): void
    {
        $entry = \craft\elements\Entry::find()->status(null)->site('*')->one();
        if (!$entry) {
            $this->markTestSkipped('Needs at least one entry');
        }

        $db = Craft::$app->getDb();
        $wasEnabled = (bool) (new Query())->select(['enabled'])->from('{{%elements_sites}}')
            ->where(['elementId' => $entry->id, 'siteId' => $entry->siteId])->scalar();

        $test = new Test();
        $test->siteId = $entry->siteId;
        $test->getFirstVariant()->entryId = $entry->id;
        $test->controlEntryId = $entry->id;

        try {
            $db->createCommand()->update('{{%elements_sites}}', ['enabled' => false], [
                'elementId' => $entry->id,
                'siteId' => $entry->siteId,
            ])->execute();

            $this->assertNotNull($test->getVariantEntry(), 'Disabled variant entry should still load');
            $this->assertNotNull($test->getControlEntry(), 'Disabled control entry should still load');
        } finally {
            $db->createCommand()->update('{{%elements_sites}}', ['enabled' => $wasEnabled], [
                'elementId' => $entry->id,
                'siteId' => $entry->siteId,
            ])->execute();
        }
    }

    /**
     * significanceNotifiedAt must be loaded, or NotificationService's cooldown
     * never applies and every conversion sends another significance email
     */
    public function testSignificanceNotifiedAtIsLoaded(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_RUNNING]);
        Craft::$app->getDb()->createCommand()->update(
            '{{%abtestcraft_tests}}',
            ['significanceNotifiedAt' => '2026-01-02 03:04:05'],
            ['id' => $record->id]
        )->execute();

        $test = $this->service->getTestById($record->id);

        $this->assertNotNull($test->significanceNotifiedAt);
        // Stored in UTC, like every Craft date
        $this->assertSame(
            '2026-01-02 03:04:05',
            (clone $test->significanceNotifiedAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
        );
    }

    // ========================================
    // One change at a time (R5): a page opened before someone else's change acts on the test as it's stored
    // ========================================

    /**
     * Two copies of one test, as two admins' open pages have it
     *
     * @return array{Test, Test}
     */
    private function twoCopies(int $testId): array
    {
        $first = $this->service->getTestById($testId);
        $second = $this->service->getTestById($testId);
        $this->assertNotNull($first);
        $this->assertNotNull($second);

        return [$first, $second];
    }

    private function activityCount(int $testId, string $type): int
    {
        return count(array_filter(
            ABTestCraft::getInstance()->activity->getForTest($testId),
            fn($activity) => $activity->type === $type,
        ));
    }

    public function testPausingOnAPageOpenedBeforeTheTestEndedLeavesItEnded(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        [$ending, $stale] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->completeTest($ending, null));
        $this->assertFalse($this->service->pauseTest($stale));

        $stored = $this->service->getTestById($record->id);
        $this->assertSame(Test::STATUS_COMPLETED, $stored?->status);
        $this->assertNull($stored?->pausedAt, 'An ended test has no pause left open');
    }

    public function testResumingOnAPageOpenedBeforeTheTestEndedLeavesItEnded(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_PAUSED,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        $this->createEnabledGoal($record->id);
        [$ending, $stale] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->completeTest($ending, null));
        $this->assertIsString($this->service->startTest($stale));

        $this->assertSame(Test::STATUS_COMPLETED, $this->service->getTestById($record->id)?->status);
        $this->assertSame(0, $this->activityCount($record->id, 'resumed'));
    }

    public function testStartingTwiceFromTwoPagesStartsOnce(): void
    {
        $record = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
        $this->createEnabledGoal($record->id);
        [$first, $second] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->startTest($first));
        $this->assertIsString($this->service->startTest($second));

        $this->assertSame(1, $this->activityCount($record->id, 'started'));
    }

    public function testASecondTestOnTheSamePageDoesNotStartOnAPageOpenedBeforeTheFirstStarted(): void
    {
        [$controlEntryId, $variantEntryId] = $this->getValidEntryIds();
        $one = $this->createTestRecord(['controlEntryId' => $controlEntryId, 'variantEntryId' => $variantEntryId]);
        $two = $this->createTestRecord(['controlEntryId' => $controlEntryId, 'variantEntryId' => $variantEntryId]);
        $this->createEnabledGoal($one->id);
        $this->createEnabledGoal($two->id);
        $first = $this->service->getTestById($one->id);
        $second = $this->service->getTestById($two->id);

        $this->assertTrue($this->service->startTest($first));
        $this->assertIsString($this->service->startTest($second));

        $this->assertSame(Test::STATUS_DRAFT, $this->service->getTestById($two->id)?->status);
    }

    public function testAManualPauseAfterTheGuardrailPausedKeepsTheGuardrailsReason(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        [$guardrail, $stale] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->changeExclusively($guardrail, function () use ($guardrail) {
            $guardrail->guardrailTriggeredAt = new DateTime();
            $guardrail->guardrailMessage = 'The variant converted 40% worse.';
            return $this->service->pauseTest($guardrail);
        }));
        $this->assertFalse($this->service->pauseTest($stale));

        $stored = $this->service->getTestById($record->id);
        $this->assertNotNull($stored?->guardrailTriggeredAt);
        $this->assertSame('The variant converted 40% worse.', $stored?->guardrailMessage);
        $this->assertSame(1, $this->activityCount($record->id, 'paused'));
    }

    public function testPausingOnAPageOpenedBeforeAVariantWasSwitchedOffKeepsItOff(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        [$guardrail, $stale] = $this->twoCopies($record->id);
        $stale->getVariants();

        // As the guardrail switches a variant off
        $variant = $guardrail->getVariants()[0];
        $variant->disabledAt = new DateTime();
        $variant->disabledReason = 'Converted 40% worse.';
        $guardrail->setVariants([$variant]);
        $this->assertTrue($this->service->saveSettings($guardrail));

        $this->assertTrue($this->service->pauseTest($stale));

        ABTestCraft::getInstance()->variants->forget($record->id);
        $stored = $this->service->getTestById($record->id)?->getVariants()[0];
        $this->assertNotNull($stored?->disabledAt, 'The pause saved the variant as its page had it');
        $this->assertSame('Converted 40% worse.', $stored?->disabledReason);
    }

    public function testEndingOnAPageOpenedBeforeTheTestWentInTheTrashIsRefused(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        [$trashing, $stale] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->deleteTest($trashing));
        $this->assertFalse($this->service->completeTest($stale, Test::VARIANT_VARIANT, true));

        $this->assertStringContainsString('trash', (string) $stale->getFirstError('status'));
        $stored = $this->service->getTestById($record->id);
        $this->assertSame(Test::STATUS_RUNNING, $stored?->status);
        $this->assertFalse((bool) $stored?->serveWinner);
    }

    public function testATestThatNeverStartedCannotBeEnded(): void
    {
        // A draft, and one scheduled to start (a draft with a start time)
        foreach (['draft' => null, 'scheduled' => '+1 day'] as $label => $startsIn) {
            $record = $this->createTestRecord(['status' => Test::STATUS_DRAFT]);
            if ($startsIn !== null) {
                TestRecord::updateAll(
                    ['scheduledStartAt' => (new DateTime($startsIn))->format('Y-m-d H:i:s')],
                    ['id' => $record->id],
                );
            }
            $test = $this->service->getTestById($record->id);

            $this->assertFalse($this->service->completeTest($test, Test::VARIANT_VARIANT, true), $label);

            $this->assertSame('Only a running or paused test can be ended.', $test?->getFirstError('status'), $label);
            $stored = $this->service->getTestById($record->id);
            $this->assertSame(Test::STATUS_DRAFT, $stored?->status, $label);
            $this->assertFalse((bool) $stored?->serveWinner, $label);
        }
    }

    public function testRestoringATestDeletedForGoodMeanwhileFailsCleanly(): void
    {
        $record = $this->createTestRecord(['dateDeleted' => (new DateTime())->format('Y-m-d H:i:s')]);
        [$deleting, $stale] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->hardDeleteTest($deleting));
        $this->assertFalse($this->service->restoreTest($stale));

        $this->assertSame('This test no longer exists.', $stale->getFirstError('status'));
        $this->assertNull(TestRecord::findOne($record->id));
    }

    public function testDeletingForGoodFromTheTrashLeavesATestRestoredMeanwhile(): void
    {
        $record = $this->createTestRecord(['dateDeleted' => (new DateTime())->format('Y-m-d H:i:s')]);
        [$restoring, $stale] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->restoreTest($restoring));
        $this->assertFalse($this->service->hardDeleteTest($stale));

        $this->assertNotNull(TestRecord::findOne($record->id));
    }

    public function testSavingSettingsKeepsAPauseMadeSinceThePageOpened(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        [$pausing, $editing] = $this->twoCopies($record->id);

        $this->assertTrue($this->service->pauseTest($pausing));
        $editing->name = 'Renamed while paused';
        $this->assertTrue($this->service->saveSettings($editing));

        $stored = $this->service->getTestById($record->id);
        $this->assertSame(Test::STATUS_PAUSED, $stored?->status);
        $this->assertNotNull($stored?->pausedAt);
        $this->assertSame('Renamed while paused', $stored?->name);
    }

    /**
     * A check (or a person) that had read a test before someone saved its settings put all the old ones back
     */
    public function testPausingOnAPageOpenedBeforeSettingsWereSavedKeepsThem(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
            'name' => 'Old name',
            'hypothesis' => 'Old hypothesis',
        ]);
        TestRecord::updateAll(['scheduledEndAt' => Db::prepareDateForDb(new DateTime('+2 days'))], ['id' => $record->id]);
        [$editing, $stale] = $this->twoCopies($record->id);
        $stale->getVariants();

        $end = new DateTime('+14 days');
        $editing->name = 'New name';
        $editing->hypothesis = null;
        $editing->scheduledEndAt = $end;
        $editing->whenWinnerFound = Test::WINNER_END;
        $editing->guardrail = ['enabled' => true, 'drop' => 30];
        $editing->targeting = VisitorGroups::normalizeTargeting(['device' => VisitorGroups::DEVICE_MOBILE]);
        $editing->getVariants()[0]->trafficShare = 20;
        $this->assertTrue($this->service->saveSettings($editing), json_encode($editing->getErrors()));

        $this->assertTrue($this->service->pauseTest($stale));

        $stored = $this->service->getTestById($record->id);
        foreach ([$stored, $stale] as $test) {
            $this->assertSame(Test::STATUS_PAUSED, $test->status);
            $this->assertSame(['New name', null], [$test->name, $test->hypothesis]);
            $this->assertSame($end->getTimestamp(), $test->scheduledEndAt?->getTimestamp());
            $this->assertSame(Test::WINNER_END, $test->whenWinnerFound);
            $this->assertSame(30, $test->getGuardrail()['drop']);
            $this->assertTrue($test->isTargeted());
            $this->assertSame(20, $test->getVariants()[0]->trafficShare);
        }
    }

    /**
     * Two people save different settings of a test read at the same moment: both changes stay
     */
    public function testASaveWritesOnlyWhatWasChanged(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
            'hypothesis' => 'Old hypothesis',
        ]);
        [$first, $second] = $this->twoCopies($record->id);
        // The guardrail switches the variant off, as someone writes down what the test taught them
        $second->getVariants();
        $first->getVariants()[0]->disabledAt = new DateTime();
        $first->hypothesis = 'New hypothesis';
        $this->assertTrue($this->service->saveSettings($first));

        $second->learnings = 'Shorter forms win';
        $second->scheduledEndAt = new DateTime('+3 days');
        $second->scheduledEndAt->modify('+1 day');
        $this->assertTrue($this->service->saveSettings($second));

        $stored = $this->service->getTestById($record->id);
        $this->assertSame(['New hypothesis', 'Shorter forms win'], [$stored?->hypothesis, $stored?->learnings]);
        $this->assertGreaterThan(new DateTime('+3 days 12 hours'), $stored?->scheduledEndAt);
        $this->assertNotNull($stored?->getVariants()[0]->disabledAt, 'Still switched off');

        // A later save from the same copy: what it saved before isn't a change any more
        $this->assertTrue($this->service->saveSettings($first));
        $first->hypothesis = 'Newer hypothesis';
        $this->assertTrue($this->service->saveSettings($first));
        $second->name = 'Renamed';
        $this->assertTrue($this->service->saveSettings($second));
        $stored = $this->service->getTestById($record->id);
        $this->assertSame(
            ['Newer hypothesis', 'Shorter forms win', 'Renamed'],
            [$stored?->hypothesis, $stored?->learnings, $stored?->name],
        );
    }

    public function testSavingSettingsOpenedBeforeSomeoneElseSavedIsRefused(): void
    {
        $record = $this->createTestRecord();
        $test = $this->service->getTestById($record->id);
        $openedAt = time() - 10;
        TestRecord::updateAll(
            ['dateUpdated' => (new DateTime('@' . time()))->format('Y-m-d H:i:s'), 'name' => 'Theirs'],
            ['id' => $record->id],
        );

        $test->name = 'Mine';
        $this->assertFalse($this->service->saveSettings($test, $openedAt));

        $this->assertTrue($test->hasErrors('savedAt'));
        $this->assertSame('Theirs', $this->service->getTestById($record->id)?->name);
    }

    public function testANewEndTimeThatHasPassedIsRefused(): void
    {
        $record = $this->createTestRecord();
        $test = $this->service->getTestById($record->id);
        $test->scheduledStartAt = new DateTime('-3 minutes');
        $test->scheduledEndAt = new DateTime('-2 minutes');

        $this->assertFalse($this->service->saveSettings($test));

        $this->assertStringContainsString('already passed', (string) $test->getFirstError('scheduledEndAt'));
        $this->assertNull($this->service->getTestById($record->id)?->scheduledEndAt);
    }

    public function testATestWhoseEndIsDueCanStillBeSaved(): void
    {
        $record = $this->createTestRecord([
            'status' => Test::STATUS_RUNNING,
            'startedAt' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
        ]);
        TestRecord::updateAll(['scheduledEndAt' => (new DateTime('-1 minute'))->format('Y-m-d H:i:00')], ['id' => $record->id]);
        $test = $this->service->getTestById($record->id);

        $test->name = 'Renamed before the check ends it';
        $this->assertTrue($this->service->saveSettings($test));

        $this->assertSame('Renamed before the check ends it', $this->service->getTestById($record->id)?->name);
    }

    public function testAStartTimeThatPassedInTheTrashIsClearedOnRestore(): void
    {
        $passed = $this->createTestRecord(['dateDeleted' => (new DateTime())->format('Y-m-d H:i:s')]);
        $ahead = $this->createTestRecord(['dateDeleted' => (new DateTime())->format('Y-m-d H:i:s')]);
        TestRecord::updateAll(['scheduledStartAt' => (new DateTime('-1 hour'))->format('Y-m-d H:i:s')], ['id' => $passed->id]);
        TestRecord::updateAll(['scheduledStartAt' => (new DateTime('+1 day'))->format('Y-m-d H:i:s')], ['id' => $ahead->id]);

        $this->assertTrue($this->service->restoreTest($this->service->getTestById($passed->id)));
        $this->assertTrue($this->service->restoreTest($this->service->getTestById($ahead->id)));

        $this->assertNull($this->service->getTestById($passed->id)?->scheduledStartAt);
        $this->assertNotNull($this->service->getTestById($ahead->id)?->scheduledStartAt);
    }

    /**
     * A test restored after its end time ended by itself at the next check, and an ended test can't be started again
     */
    public function testAnEndTimeThatPassedInTheTrashIsClearedOnRestore(): void
    {
        $restored = [];
        foreach ([
            'running' => [Test::STATUS_RUNNING, '-1 hour'],
            'paused' => [Test::STATUS_PAUSED, '-1 hour'],
            'ahead' => [Test::STATUS_RUNNING, '+1 day'],
            'draft' => [Test::STATUS_DRAFT, '-1 hour'],
        ] as $case => [$status, $end]) {
            $record = $this->createTestRecord([
                'status' => $status,
                'dateDeleted' => (new DateTime())->format('Y-m-d H:i:s'),
            ]);
            TestRecord::updateAll(['scheduledEndAt' => Db::prepareDateForDb(new DateTime($end))], ['id' => $record->id]);
            $test = $this->service->getTestById($record->id);
            $this->assertTrue($this->service->restoreTest($test));
            $restored[$case] = $test;
        }

        ABTestCraft::getInstance()->rules->runSchedules();

        $stored = array_map(fn(Test $test) => $this->service->getTestById($test->id), $restored);
        $this->assertSame(
            ['running' => 'paused', 'paused' => 'paused', 'ahead' => 'paused', 'draft' => 'draft'],
            array_map(fn(Test $test) => $test->status, $stored),
        );
        $hasEnd = ['running' => false, 'paused' => false, 'ahead' => true, 'draft' => true];
        $this->assertSame($hasEnd, array_map(fn(Test $test) => $test->scheduledEndAt !== null, $stored));
        $this->assertSame($hasEnd, array_map(fn(Test $test) => $test->scheduledEndAt !== null, $restored));
    }
}
