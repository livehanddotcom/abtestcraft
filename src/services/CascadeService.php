<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\Entry;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestDescendantRecord;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\jobs\RebuildCascadeJob;

/**
 * Cascade service - manages descendant relationships for nested entry support in split tests
 */
class CascadeService extends Component
{
    /**
     * Threshold for using async queue job vs synchronous rebuild
     */
    private const ASYNC_THRESHOLD = 50;

    /**
     * State key (plus the test's ID) of a queued rebuild that hasn't started yet: when, and whether it clears the
     * test's pages when done. Ignored after an hour, in case the job was lost.
     */
    public const QUEUED_REBUILD_KEY = 'cascadeRebuildQueued.';
    private const QUEUED_REBUILD_FOR = 3600;

    /**
     * Rebuild all descendant mappings for a test
     * Called when test is saved or entry structure changes
     *
     * @param bool $clearPageCacheWhenQueued When the rebuild is queued, clear
     * the test's page cache once it finishes (set when a test starts, since
     * child pages may be cached before they're mapped)
     */
    public function rebuildDescendants(Test $test, bool $clearPageCacheWhenQueued = false): bool
    {
        return $this->rebuildOrQueue($test, $clearPageCacheWhenQueued) !== 'failed';
    }

    /**
     * @return string 'done' (rebuilt now), 'queued', 'waiting' (a queued rebuild that hasn't started yet covers it)
     * or 'failed'
     */
    private function rebuildOrQueue(Test $test, bool $clearPageCacheWhenQueued): string
    {
        if (!$test->id || !$test->controlEntryId || !self::variantPageId($test)) {
            return 'failed';
        }

        $controlEntry = Entry::find()
            ->id($test->controlEntryId)
            ->siteId($test->siteId)
            ->status(null)
            ->one();

        if (!$controlEntry) {
            return 'failed';
        }

        // Count descendants to decide sync vs async
        $descendantCount = Entry::find()
            ->descendantOf($controlEntry)
            ->siteId($test->siteId)
            ->status(null)
            ->count();

        if ($descendantCount > self::ASYNC_THRESHOLD) {
            return $this->queueRebuild($test, $clearPageCacheWhenQueued);
        }

        // Process synchronously
        return $this->doRebuildDescendants($test) ? 'done' : 'failed';
    }

    /**
     * Many pages saved in a row below a big tested page (an import): a queued rebuild that hasn't started yet reads
     * the structure when it runs, so it covers them all. One job, not one per page (R14-P10).
     *
     * @return string 'queued' or 'waiting'
     */
    private function queueRebuild(Test $test, bool $clearPageCache): string
    {
        $state = ABTestCraft::getInstance()->state;
        $key = self::QUEUED_REBUILD_KEY . $test->id;
        $waiting = json_decode((string) $state->get($key), true);
        if (
            is_array($waiting)
            && (int) ($waiting['at'] ?? 0) > time() - self::QUEUED_REBUILD_FOR
            && (!empty($waiting['clear']) || !$clearPageCache)
        ) {
            return 'waiting';
        }
        $state->set($key, (string) json_encode(['at' => time(), 'clear' => $clearPageCache]));
        QueuedJobs::push(new RebuildCascadeJob([
            'testId' => $test->id,
            'clearPageCache' => $clearPageCache,
        ]));

        return 'queued';
    }

    /**
     * Actually rebuild the descendants (called sync or from queue job)
     */
    public function doRebuildDescendants(Test $test): bool
    {
        $variantPageId = self::variantPageId($test);
        if (!$test->id || !$test->controlEntryId || !$variantPageId) {
            return false;
        }

        $controlEntry = Entry::find()
            ->id($test->controlEntryId)
            ->siteId($test->siteId)
            ->status(null)
            ->one();

        $variantEntry = Entry::find()
            ->id($variantPageId)
            ->siteId($test->siteId)
            ->status(null)
            ->one();

        if (!$controlEntry || !$variantEntry) {
            return false;
        }

        // Replace the mappings in one transaction, so a visitor on a child
        // page never sees it unmapped mid-rebuild (R13-B2)
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $count = $this->replaceDescendants($test, $controlEntry, $variantEntry);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        Craft::info(
            "ABTestCraft: Rebuilt {$count} descendant mappings for test '{$test->handle}'",
            __METHOD__
        );

        return true;
    }

    private function replaceDescendants(Test $test, Entry $controlEntry, Entry $variantEntry): int
    {
        $this->clearDescendants($test->id);

        // Every page below the original: IDs, then levels from its structure, a thousand at a time
        // (loading them as entries ran out of memory with 50,000 pages, R10)
        $descendantIds = Entry::find()
            ->descendantOf($controlEntry)
            ->siteId($test->siteId)
            ->status(null)
            ->orderBy(['structureelements.lft' => SORT_ASC])
            ->ids();
        // Not the test's own variant entries, if one was moved below the original after the test started: they're
        // shown in the original's place, not as its child pages (R15-P3)
        $variantIds = array_filter(array_map(fn($variant) => (int) $variant->entryId, $test->getVariants()));
        $descendantIds = array_values(array_diff(array_map('intval', $descendantIds), $variantIds));

        if (empty($descendantIds)) {
            return 0; // No descendants to map
        }

        $count = 0;
        $controlLevel = $controlEntry->level ?? 1;
        foreach (array_chunk($descendantIds, 1000) as $ids) {
            $levels = (new Query())
                ->select(['elementId', 'level'])
                ->from('{{%structureelements}}')
                ->where(['structureId' => $controlEntry->structureId, 'elementId' => $ids])
                ->pairs();
            $rows = [];
            foreach ($ids as $id) {
                $level = isset($levels[$id]) ? (int) $levels[$id] : $controlLevel + 1;
                $depth = max(1, $level - $controlLevel);
                $rows[] = [$test->id, $controlEntry->id, $id, $variantEntry->id, $depth, $test->siteId];
            }
            $count += Craft::$app->getDb()->createCommand()->batchInsert(
                TestDescendantRecord::tableName(),
                ['testId', 'controlEntryId', 'descendantEntryId', 'variantAncestorId', 'depth', 'siteId'],
                $rows
            )->execute();
        }
        TestedPages::forget();

        return $count;
    }

    /**
     * Get cascade info for an entry if it's a descendant of a running test
     * Returns null if no test affects this entry
     */
    public function getCascadeInfo(int $entryId, ?int $siteId = null, bool $servingWinner = false): ?array
    {
        $siteId = $siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        // Running tests, or (with $servingWinner) completed tests showing
        // their winning variant to everyone
        $testCondition = $servingWinner
            ? [
                't.status' => Test::STATUS_COMPLETED,
                't.serveWinner' => true,
                't.winnerVariant' => Variant::KEYS,
            ]
            : ['t.status' => Test::STATUS_RUNNING];

        // Get all cascade records for this entry, ordered by depth (nearest first)
        $records = (new Query())
            ->select(['td.*', 't.status', 't.handle'])
            ->from(['td' => '{{%abtestcraft_test_descendants}}'])
            ->innerJoin(['t' => '{{%abtestcraft_tests}}'], '[[td.testId]] = [[t.id]]')
            ->where([
                'td.descendantEntryId' => $entryId,
                'td.siteId' => $siteId,
                't.dateDeleted' => null,
            ] + $testCondition)
            ->orderBy(['td.depth' => SORT_ASC])
            ->all();

        if (empty($records)) {
            return null;
        }

        // Return the nearest running test (first one)
        $record = $records[0];

        return [
            'testId' => (int) $record['testId'],
            'controlEntryId' => (int) $record['controlEntryId'],
            'descendantEntryId' => (int) $record['descendantEntryId'],
            'variantAncestorId' => (int) $record['variantAncestorId'],
            'depth' => (int) $record['depth'],
            'siteId' => (int) $record['siteId'],
            'testHandle' => $record['handle'],
        ];
    }

    /**
     * Check if an entry is a descendant in any running test
     */
    public function isDescendantOfRunningTest(int $entryId, ?int $siteId = null): bool
    {
        return $this->getCascadeInfo($entryId, $siteId) !== null;
    }

    /**
     * Get the variant ancestor entry for a descendant
     */
    public function getVariantAncestor(int $descendantEntryId, int $testId): ?Entry
    {
        $record = TestDescendantRecord::findOne([
            'descendantEntryId' => $descendantEntryId,
            'testId' => $testId,
        ]);

        if (!$record) {
            return null;
        }

        return Entry::find()
            ->id($record->variantAncestorId)
            ->status(null)
            ->one();
    }

    /**
     * Get the control entry for a test
     */
    public function getControlEntry(int $testId): ?Entry
    {
        $test = ABTestCraft::getInstance()->tests->getTestById($testId);

        if (!$test) {
            return null;
        }

        return $test->getControlEntry();
    }

    /**
     * Clear all descendant mappings for a test
     */
    public function clearDescendants(int $testId): bool
    {
        $cleared = (bool) TestDescendantRecord::deleteAll(['testId' => $testId]);
        // The pages kept out of Blitz before routing (and again by replaceDescendants() once there are new ones)
        TestedPages::forget();

        return $cleared;
    }

    /**
     * A page moved, or put in the structure, or published (a child page
     * created in the control panel goes in the structure as an unpublished
     * draft, and publishing it moves nothing): remap the tests it's below now
     * or was below. Running tests and those showing their winner, on every
     * site: a structure is shared by all of its sites, whichever site the
     * control panel had selected.
     */
    public function handleEntryMoved(Entry $entry): void
    {
        // (an unpublished page changes nothing by itself, but there can be published ones below it)
        if (!self::isPage($entry) && !($entry->getIsUnpublishedDraft() && $entry->getHasDescendants())) {
            return;
        }

        $plugin = ABTestCraft::getInstance();
        $tests = array_merge($plugin->tests->getActiveTests(), $plugin->tests->getServingTests());

        // Tests it was mapped under (its depth may have changed too)
        $affected = array_map('intval', (new Query())
            ->select(['testId'])
            ->distinct()
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['descendantEntryId' => $entry->id])
            ->column());

        // A "Change this page" test's child pages aren't in it: a page added below it changes nothing (R14-P8)
        $tests = array_filter($tests, fn(Test $test) => $test->controlEntryId && !$test->isDraftVariant()
            && !in_array((int) $test->id, $affected, true));
        foreach ($this->testsAbove($entry, $tests) as $test) {
            $affected[] = (int) $test->id;
        }

        $this->rebuildLive($affected);
    }

    /**
     * Not a draft or a revision. A page being written, which hasn't been published yet, is canonical to Craft, and
     * testsAbove() finds the pages above it: each autosave would map a tested page's child pages again and clear its
     * cached pages, for a page that isn't one of them until it's published.
     */
    private static function isPage(Entry $entry): bool
    {
        return $entry->id && !$entry->getIsDraft() && !$entry->getIsRevision();
    }

    /**
     * Those of the tests whose page is above this one, at any level: one query for each site they're on, not one for
     * each test
     *
     * @param Test[] $tests
     * @return Test[]
     */
    private function testsAbove(Entry $entry, array $tests): array
    {
        $above = [];
        foreach (array_unique(array_map(fn(Test $test) => (int) $test->siteId, $tests)) as $siteId) {
            $onSite = array_filter($tests, fn(Test $test) => (int) $test->siteId === $siteId);
            $ids = array_map('intval', Entry::find()
                ->ancestorOf($entry->id)
                ->id(array_map(fn(Test $test) => (int) $test->controlEntryId, $onSite))
                ->siteId($siteId)
                ->status(null)
                ->ids());
            array_push($above, ...array_filter(
                $onSite,
                fn(Test $test) => in_array((int) $test->controlEntryId, $ids, true)
            ));
        }

        return $above;
    }

    /**
     * A page below a tested one saved, though it isn't mapped under that test: it was just added to the test's site
     * (it was mapped only for the sites it was on). Mapped ones are left alone, so an ordinary save rebuilds nothing
     * (R14-P5).
     */
    public function handleUnmappedEntrySaved(Entry $entry): void
    {
        if (!self::isPage($entry)) {
            return;
        }
        $plugin = ABTestCraft::getInstance();
        $tests = array_filter(
            array_merge($plugin->tests->getActiveTests(), $plugin->tests->getServingTests()),
            fn(Test $test) => $test->controlEntryId && !$test->isDraftVariant()
                && (int) $test->controlEntryId !== (int) $entry->id,
        );
        if ($tests === []) {
            return;
        }
        $mapped = array_map('intval', (new Query())
            ->select(['testId'])
            ->distinct()
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['descendantEntryId' => $entry->id])
            ->column());

        $affected = [];
        $tests = array_filter($tests, fn(Test $test) => !in_array((int) $test->id, $mapped, true));
        foreach ($this->testsAbove($entry, $tests) as $test) {
            // (the test's own variant entries are never mapped: see replaceDescendants)
            $variantIds = array_map(fn($variant) => (int) $variant->entryId, $test->getVariants());
            if (!in_array((int) $entry->id, $variantIds, true)) {
                $affected[] = (int) $test->id;
            }
        }

        $this->rebuildLive($affected);
    }

    /**
     * Every running test's, and shown winner's, child pages mapped again: after the plugin was switched off, when
     * nothing kept them up to date (R14-P6)
     */
    public function rebuildAllLive(): void
    {
        $testIds = array_map('intval', (new Query())
            ->select(['id'])
            ->from('{{%abtestcraft_tests}}')
            ->column());
        // (a rebuild that was queued then may have come up while it was off, and done nothing)
        $state = ABTestCraft::getInstance()->state;
        $marks = $state->getMany(array_map(fn(int $id) => self::QUEUED_REBUILD_KEY . $id, $testIds));
        foreach (array_keys($marks) as $key) {
            $state->delete($key);
        }
        $this->rebuildLive($testIds);
    }

    /**
     * Rebuild the mappings of the running tests, and those showing their
     * winner, among $testIds, then clear their pages: a page that moved
     * under a tested page may be cached as an ordinary page (R13-B2)
     *
     * @param int[] $testIds
     */
    private function rebuildLive(array $testIds): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach (array_unique($testIds) as $testId) {
            $test = $plugin->tests->getTestById((int) $testId);
            if (!$test || $test->isTrashed() || !($test->isRunning() || $test->isServingWinner())) {
                continue;
            }
            // A queued rebuild clears them again once it's done. One that was already waiting has cleared them
            // since it was queued, and clears them when it's done: an import isn't a full purge per page (R14-P10).
            try {
                $result = $this->rebuildOrQueue($test, true);
            } catch (\yii\db\Exception $e) {
                // The mappings were locked: the page's save goes on without waiting, so a job does it. Left alone, the
                // page stayed out of the test until its next save (R19-Q8).
                FailOpen::log("Updating the pages below test #{$test->id} now", $e);
                $result = $this->queueRebuild($test, true);
            }
            if ($result !== 'waiting') {
                $plugin->pageCache->clearTestPages($test);
            }
        }
    }

    /**
     * A page restored from the trash: rebuild the tests it's the original or
     * variant of (deleting it removed their child pages' mappings), and those
     * it's below now (R13-A5)
     */
    public function handleEntryRestored(Entry $entry): void
    {
        if (!$entry->id || !$entry->getIsCanonical()) {
            return;
        }

        $this->rebuildLive(self::testsOf($entry->id));
        $this->handleEntryMoved($entry);
    }

    /** @return int[] The tests an entry is the original or a variant of */
    private static function testsOf(int $entryId): array
    {
        $testIds = (new Query())
            ->select(['id'])
            ->from('{{%abtestcraft_tests}}')
            ->where(['controlEntryId' => $entryId, 'dateDeleted' => null])
            ->union((new Query())
                ->select(['testId'])
                ->from(VariantsService::TABLE)
                ->where(['entryId' => $entryId]))
            ->column();

        return array_map('intval', $testIds);
    }

    /**
     * Handle entry deletion - clean up cascade mappings
     *
     * @param bool $isBlock Whether it was in a field of another entry: hardly ever a page then
     */
    public function handleEntryDeleted(int $entryId, bool $isBlock = false): void
    {
        // Tests it was below: the pages under it move up a level (R13-A6)
        $below = (new Query())
            ->select(['testId'])
            ->distinct()
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['descendantEntryId' => $entryId])
            ->column();

        // Remove any mappings where this entry was a descendant
        TestDescendantRecord::deleteAll(['descendantEntryId' => $entryId]);

        // Tests whose mappings were recorded against it as a variant: recorded again against another variant's
        // entry, not dropped (R14-P2)
        $variantOf = (new Query())
            ->select(['testId'])
            ->distinct()
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['variantAncestorId' => $entryId])
            ->column();

        // Remove any mappings where this entry was the original page, or the test's only variant entry
        TestDescendantRecord::deleteAll(['controlEntryId' => $entryId]);
        foreach ($variantOf as $testId) {
            $test = ABTestCraft::getInstance()->tests->getTestById((int) $testId);
            if (!$test || self::variantPageId($test) === null) {
                TestDescendantRecord::deleteAll(['testId' => (int) $testId]);
            }
        }

        if (!$isBlock || $below !== [] || $variantOf !== [] || self::testsOf($entryId) !== []) {
            TestedPages::forget();
        }
        $this->rebuildLive(array_map('intval', array_merge($below, $variantOf)));
    }

    /**
     * Get all tests that have a specific entry as a descendant
     */
    public function getTestsAffectingDescendant(int $entryId, ?int $siteId = null): array
    {
        $siteId = $siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        $testIds = (new Query())
            ->select(['testId'])
            ->distinct()
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['descendantEntryId' => $entryId, 'siteId' => $siteId])
            ->column();

        if (empty($testIds)) {
            return [];
        }

        $tests = [];
        foreach ($testIds as $testId) {
            $test = ABTestCraft::getInstance()->tests->getTestById($testId);
            if ($test && $test->isRunning()) {
                $tests[] = $test;
            }
        }

        return $tests;
    }

    /**
     * The entry whose child pages a test's visitors see: the first variant's
     * (null for a "Change this page" test, whose child pages aren't tested)
     */
    /**
     * The variant entry the mappings are recorded against: the first variant's whose entry is still there. Routing
     * finds each variant's own entry; this only has to exist (R14-P2: deleting the first variant's entry, a loser
     * cleaned up while another variant runs on or is shown to everyone, dropped every child page).
     */
    private static function variantPageId(Test $test): ?int
    {
        if ($test->isDraftVariant()) {
            return null;
        }
        $ids = array_values(array_filter(array_map(fn($variant) => (int) $variant->entryId, $test->getVariants())));
        if ($ids === []) {
            return null;
        }
        $existing = array_map('intval', Entry::find()->id($ids)->siteId($test->siteId)->status(null)->ids());
        foreach ($ids as $id) {
            if (in_array($id, $existing, true)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Check if an entry is the variant entry in any running test
     */
    public function isVariantEntry(int $entryId, ?int $siteId = null): ?Test
    {
        $siteId = $siteId ?? Craft::$app->getSites()->getCurrentSite()->id;

        $record = (new Query())
            ->select(['*'])
            ->from('{{%abtestcraft_tests}}')
            ->where([
                'siteId' => $siteId,
                'status' => Test::STATUS_RUNNING,
                'dateDeleted' => null,
            ])
            ->andWhere(['id' => (new Query())
                ->select(['testId'])
                ->from(VariantsService::TABLE)
                ->where(['entryId' => $entryId])])
            ->one();

        if (!$record) {
            return null;
        }

        return ABTestCraft::getInstance()->tests->getTestById($record['id']);
    }

    /**
     * Get the control entry's children for a variant entry
     * Used to "borrow" children when variant has none
     */
    public function getControlChildren(Entry $variantEntry): array
    {
        $test = $this->isVariantEntry($variantEntry->id, $variantEntry->siteId);

        if (!$test) {
            return [];
        }

        $controlEntry = $test->getControlEntry();

        if (!$controlEntry) {
            return [];
        }

        // Return control's children with default status filtering
        return $controlEntry->getChildren()->all();
    }
}
