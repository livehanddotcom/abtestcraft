<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\VisitorGroups;
use DateTime;

/**
 * Tests service - CRUD operations for split tests
 */
class TestsService extends Component
{
    /**
     * Held while a test starts or a winner is shown, so the check that its page isn't in another running
     * test and the save that follows happen for one test at a time
     */
    private const PAGES_LOCK = 'abtestcraft-pages';

    /**
     * State key, followed by a page's ID: a test whose variants were drafts of it has been deleted for good, or has
     * another page now. The drafts are still there, see pagesEverTested()
     */
    public const ONCE_TESTED_KEY = 'onceTested.';

    /** The locks this request holds (see exclusively()) */
    private array $heldLocks = [];

    /**
     * Whether the last start failed for a reason that passes by itself: someone else was changing the test, the
     * database was busy (a locked table, a deadlock), or a test on its page is about to end. The schedule tries
     * those again (R19-Q5).
     */
    private bool $failedForNow = false;

    public function didStartFailForNow(): bool
    {
        return $this->failedForNow;
    }

    /**
     * Change a test with no one else changing it. Two people, or a person and the scheduled check, the
     * guardrail or "When a winner is found", acting on a test at once would each save it as they loaded it:
     * a pause loaded before the test ended un-ended it, and a resume restarted it. Inside the test's lock
     * its state (status, dates, winner, guardrail, trash) is read again, so the change is checked against
     * what's stored now and keeps what others changed. So are its settings, except the ones changed in $test
     * since it was read, and its variants (one the guardrail switched off, a draft that was published), unless
     * $withVariants is false and they were changed: a settings save, whose variants are the ones edited. A
     * change made inside another (the guardrail pausing) runs on what the outer one read.
     *
     * Returns what $fn returns, or null, with the reason on the test's status, if the test is being changed
     * for longer than 10 seconds or no longer exists.
     */
    public function changeExclusively(Test $test, callable $fn, bool $withVariants = true): mixed
    {
        if ($test->id === null) {
            return $fn();
        }
        $name = "abtestcraft-test-{$test->id}";
        $outer = !isset($this->heldLocks[$name]);
        $gone = false;
        $result = $this->exclusively($name, function () use ($test, $fn, $outer, $withVariants, &$gone) {
            if ($outer && !$this->refreshState($test, $withVariants)) {
                $gone = true;
                return null;
            }
            return $fn();
        });
        if ($result === null && !$test->hasErrors('status')) {
            $this->failedForNow = !$gone;
            $test->addError('status', $gone
                ? Craft::t('abtestcraft', 'This test no longer exists.')
                : Craft::t('abtestcraft', 'Someone else is changing this test. Reload the page and try again.'));
        }

        return $result;
    }

    /**
     * Run $fn holding a named lock, waiting up to 10 seconds for it (null if it couldn't be had). One held
     * already by this request just runs $fn.
     */
    private function exclusively(string $name, callable $fn): mixed
    {
        if (isset($this->heldLocks[$name])) {
            return $fn();
        }
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire($name, 10)) {
            return null;
        }
        $this->heldLocks[$name] = true;
        try {
            return $fn();
        } finally {
            unset($this->heldLocks[$name]);
            $mutex->release($name);
        }
    }

    /**
     * Read a test again from the database: its state, and the settings and variants that weren't changed in $test
     * (false if it no longer exists)
     */
    private function refreshState(Test $test, bool $withVariants): bool
    {
        $record = TestRecord::findOne($test->id);
        if (!$record) {
            return false;
        }
        $test->status = $record->status;
        $test->startedAt = self::dbDate($record->startedAt);
        $test->endedAt = self::dbDate($record->endedAt);
        $test->pausedAt = self::dbDate($record->pausedAt);
        $test->pausedSeconds = (int) $record->pausedSeconds;
        $test->winnerVariant = $record->winnerVariant;
        $test->serveWinner = (bool) $record->serveWinner;
        $test->serveWinnerToGroup = (bool) $record->serveWinnerToGroup;
        $test->guardrailTriggeredAt = self::dbDate($record->guardrailTriggeredAt);
        $test->guardrailMessage = $record->guardrailMessage;
        $test->dateDeleted = self::dbDate($record->dateDeleted);
        $test->dateUpdated = self::dbDate($record->dateUpdated);
        $test->takeStoredSettings($this->createModelFromRecord($record));
        if ($withVariants || !$test->hasChangedVariants()) {
            $variants = ABTestCraft::getInstance()->variants;
            $variants->forget((int) $test->id);
            if ($stored = $variants->getStoredVariants((int) $test->id)) {
                $test->setStoredVariants($stored);
            }
        }

        return true;
    }

    /**
     * Save a test's settings (or learnings, or variants the guardrail switched off) without undoing a change
     * made since it was loaded: its state is read again first, under its lock (see changeExclusively()).
     * With $openedAt, when the settings form was opened, it's refused if the test was saved after that.
     */
    public function saveSettings(Test $test, ?int $openedAt = null): bool
    {
        if ($test->id === null) {
            return $this->endTimeIsAhead($test, null) && $this->saveTest($test);
        }

        return (bool) $this->changeExclusively($test, function () use ($test, $openedAt): bool {
            $storedEnd = TestRecord::find()->select(['scheduledEndAt'])->where(['id' => $test->id])->scalar();
            if (!$this->endTimeIsAhead($test, self::dbDate($storedEnd ?: null))) {
                return false;
            }
            if ($openedAt !== null && $test->dateUpdated !== null && $test->dateUpdated->getTimestamp() > $openedAt) {
                $test->addError('savedAt', Craft::t(
                    'abtestcraft',
                    'Someone else saved this test after you opened it, so saving would undo their changes. '
                        . 'Reload the page to see them, then make your changes again.'
                ));
                return false;
            }

            if (!$this->saveTest($test)) {
                return false;
            }
            // Also when only its goals, split or variants changed, which are kept elsewhere: an older form undid those
            // without a word (R22-F-1)
            $now = new DateTime();
            Db::update('{{%abtestcraft_tests}}', ['dateUpdated' => Db::prepareDateForDb($now)], ['id' => $test->id]);
            $test->dateUpdated = $now;

            return true;
        }, withVariants: false);
    }

    /**
     * A new end time must still be ahead: one that has passed would end the test at the next check (a draft
     * would start and end in the same minute, with no visitors). One already saved can stay (a test whose
     * end is due is saved as it is until the check ends it), and an ended test's no longer matters.
     */
    private function endTimeIsAhead(Test $test, ?DateTime $stored): bool
    {
        $end = $test->scheduledEndAt;
        $unchanged = $end !== null && $stored !== null && $stored->getTimestamp() === $end->getTimestamp();
        if ($end === null || $test->isCompleted() || $end > new DateTime() || $unchanged) {
            return true;
        }
        $test->addError('scheduledEndAt', Craft::t(
            'abtestcraft',
            'This end time has already passed. Choose a later one, or end the test from its results page.'
        ));

        return false;
    }

    /**
     * Get all tests with optional pagination
     *
     * @param int|string|null $siteId Filter by site ID
     * @param int $limit Maximum number of tests to return (0 for unlimited)
     * @param int $offset Number of tests to skip
     * @param bool $includeTrashed Include soft-deleted tests
     * @return Test[]
     */
    public function getAllTests(
        int|string|null $siteId = null,
        int $limit = 0,
        int $offset = 0,
        bool $includeTrashed = false,
    ): array {
        $query = TestRecord::find();

        if ($siteId) {
            $query->where(['siteId' => (int) $siteId]);
        }

        if (!$includeTrashed) {
            $query->andWhere(['dateDeleted' => null]);
        }

        $query->orderBy(['dateCreated' => SORT_DESC]);

        if ($limit > 0) {
            $query->limit($limit)->offset($offset);
        }

        return array_map(fn($record) => $this->createModelFromRecord($record), $query->all());
    }

    /**
     * Get total count of tests
     *
     * @param int|string|null $siteId Filter by site ID
     * @param bool $includeTrashed Include soft-deleted tests
     * @return int Total number of tests
     */
    public function getTotalTestCount(int|string|null $siteId = null, bool $includeTrashed = false): int
    {
        $query = (new Query())->from('{{%abtestcraft_tests}}');

        if ($siteId) {
            $query->where(['siteId' => (int) $siteId]);
        }

        if (!$includeTrashed) {
            $query->andWhere(['dateDeleted' => null]);
        }

        return (int) $query->count();
    }

    /**
     * Get active tests (running)
     */
    public function getActiveTests(int|string|null $siteId = null): array
    {
        $query = TestRecord::find()
            ->where(['status' => Test::STATUS_RUNNING])
            ->andWhere(['dateDeleted' => null]);

        if ($siteId) {
            $query->andWhere(['siteId' => (int) $siteId]);
        }

        return array_map(fn($record) => $this->createModelFromRecord($record), $query->all());
    }

    /**
     * The running tests a visitor is in, each with the version they see. Two or three queries however many tests
     * they've been in: the page script asks on every page view (R18-JF3).
     *
     * @return array<array{0: Test, 1: string}>
     */
    public function getRunningTestsOfVisitor(string $visitorId): array
    {
        $versions = (new Query())
            ->select(['v.testId', 'v.variant'])
            ->from(['v' => '{{%abtestcraft_visitors}}'])
            ->innerJoin(['t' => '{{%abtestcraft_tests}}'], '[[t.id]] = [[v.testId]]')
            ->where(['v.visitorId' => $visitorId, 't.status' => Test::STATUS_RUNNING, 't.dateDeleted' => null])
            ->orderBy(['v.id' => SORT_ASC])
            ->pairs();
        if ($versions === []) {
            return [];
        }
        ABTestCraft::getInstance()->variants->preload(array_keys($versions));

        $tests = [];
        /** @var TestRecord $record */
        foreach (TestRecord::find()->where(['id' => array_keys($versions)])->indexBy('id')->all() as $id => $record) {
            $tests[$id] = $this->createModelFromRecord($record);
        }

        $found = [];
        foreach ($versions as $id => $variant) {
            if (isset($tests[$id]) && $tests[$id]->isRunning()) {
                $found[] = [$tests[$id], (string) $variant];
            }
        }

        return $found;
    }

    /**
     * Completed tests showing their winning variant to everyone (or to a group)
     *
     * @return Test[]
     */
    public function getServingTests(): array
    {
        $query = TestRecord::find()->where([
            'status' => Test::STATUS_COMPLETED,
            'serveWinner' => true,
            'winnerVariant' => Variant::KEYS,
            'dateDeleted' => null,
        ]);

        return array_map(fn($record) => $this->createModelFromRecord($record), $query->all());
    }

    /**
     * Get tests filtered by status category
     *
     * @param string $filter 'active' (draft/running/paused), 'completed', 'trashed', or 'all'
     */
    public function getTestsByStatus(string $filter = 'active', int|string|null $siteId = null): array
    {
        $query = TestRecord::find();

        if ($siteId) {
            $query->where(['siteId' => (int) $siteId]);
        }

        if ($filter === 'trashed') {
            $query->andWhere(['not', ['dateDeleted' => null]]);
        } else {
            // Exclude trashed for all other filters
            $query->andWhere(['dateDeleted' => null]);

            if ($filter === 'active') {
                $query->andWhere(['in', 'status', [Test::STATUS_DRAFT, Test::STATUS_RUNNING, Test::STATUS_PAUSED]]);
            } elseif ($filter === 'completed') {
                $query->andWhere(['status' => Test::STATUS_COMPLETED]);
            }
            // 'all' applies no status filter (but still excludes trashed)
        }

        $query->orderBy(['dateCreated' => SORT_DESC]);

        return array_map(fn($record) => $this->createModelFromRecord($record), $query->all());
    }

    /**
     * Get test counts by status category
     *
     * @return array{active: int, completed: int, trashed: int, all: int}
     */
    public function getTestCounts(int|string|null $siteId = null): array
    {
        $baseQuery = (new Query())->from('{{%abtestcraft_tests}}');

        if ($siteId) {
            $baseQuery->where(['siteId' => (int) $siteId]);
        }

        // Non-trashed query base
        $notTrashedQuery = (clone $baseQuery)->andWhere(['dateDeleted' => null]);

        $activeCount = (clone $notTrashedQuery)
            ->andWhere(['in', 'status', [Test::STATUS_DRAFT, Test::STATUS_RUNNING, Test::STATUS_PAUSED]])
            ->count();

        $completedCount = (clone $notTrashedQuery)
            ->andWhere(['status' => Test::STATUS_COMPLETED])
            ->count();

        $trashedCount = (clone $baseQuery)
            ->andWhere(['not', ['dateDeleted' => null]])
            ->count();

        return [
            'active' => (int) $activeCount,
            'completed' => (int) $completedCount,
            'trashed' => (int) $trashedCount,
            'all' => (int) $activeCount + (int) $completedCount,
        ];
    }

    /**
     * Get a test by ID
     *
     * Accepts strings because IDs often arrive from request params or
     * DB columns as strings, and this file uses strict_types.
     */
    public function getTestById(int|string $id): ?Test
    {
        $record = TestRecord::findOne((int) $id);

        if (!$record) {
            return null;
        }

        return $this->createModelFromRecord($record);
    }

    /**
     * Get a test by handle
     */
    public function getTestByHandle(string $handle): ?Test
    {
        $record = TestRecord::findOne(['handle' => $handle]);

        if (!$record) {
            return null;
        }

        return $this->createModelFromRecord($record);
    }

    /**
     * How a page takes part in tests that are running or showing their winning
     * variant to everyone, in one query: as a test's original page, as a page
     * below a "Use a different entry" test's page, or as a variant's own page.
     * Pages in no test (most of a site) need no other lookups.
     *
     * Each part is at least as wide as the lookup it stands in for (the
     * running and served-winner lookups by original page, by page below, and
     * by variant page), so a false part means that lookup finds nothing.
     *
     * @return array{control: bool, descendant: bool, variant: bool}
     */
    public function getLiveRolesForEntry(int $entryId, int $siteId): array
    {
        $live = ['or',
            ['t.status' => Test::STATUS_RUNNING],
            ['t.status' => Test::STATUS_COMPLETED, 't.serveWinner' => true, 't.winnerVariant' => Variant::KEYS],
        ];
        $tests = static fn() => (new Query())
            ->from(['t' => TestRecord::tableName()])
            ->where(['t.dateDeleted' => null])
            ->andWhere($live);

        $control = $tests()
            ->select(['role' => new \yii\db\Expression("'control'")])
            ->andWhere(['t.controlEntryId' => $entryId, 't.siteId' => $siteId]);
        // Not by the test's site: the lookup for pages below doesn't filter on it either
        $descendant = $tests()
            ->select(['role' => new \yii\db\Expression("'descendant'")])
            ->innerJoin(['td' => '{{%abtestcraft_test_descendants}}'], '[[td.testId]] = [[t.id]]')
            ->andWhere(['td.descendantEntryId' => $entryId, 'td.siteId' => $siteId]);
        $variant = $tests()
            ->select(['role' => new \yii\db\Expression("'variant'")])
            ->innerJoin(['v' => VariantsService::TABLE], '[[v.testId]] = [[t.id]]')
            ->andWhere(['v.entryId' => $entryId, 't.siteId' => $siteId]);

        $roles = $control->union($descendant, true)->union($variant, true)->column();

        return [
            'control' => in_array('control', $roles, true),
            'descendant' => in_array('descendant', $roles, true),
            'variant' => in_array('variant', $roles, true),
        ];
    }

    /**
     * Get test by control entry ID
     */
    public function getTestByControlEntryId(int|string $entryId, int|string|null $siteId = null): ?Test
    {
        $query = TestRecord::find()
            ->where(['controlEntryId' => (int) $entryId])
            ->andWhere(['status' => Test::STATUS_RUNNING])
            ->andWhere(['dateDeleted' => null]);

        if ($siteId) {
            $query->andWhere(['siteId' => (int) $siteId]);
        }

        $record = $query->one();

        if (!$record) {
            return null;
        }

        return $this->createModelFromRecord($record);
    }

    /**
     * Save a test
     */
    public function saveTest(Test $test): bool
    {
        $test->generateHandle();

        if (!$test->validate()) {
            return false;
        }

        if (!$this->validateUniqueHandle($test)) {
            return false;
        }

        if ($test->id) {
            $record = TestRecord::findOne($test->id);
            if (!$record) {
                return false;
            }
        } else {
            $record = new TestRecord();
        }
        // The drafts it had and held before this save (see Test::getHeldDraftIds())
        $previous = $record->getIsNewRecord() ? null : $this->createModelFromRecord($record);
        $previousDraftIds = $previous?->getVariantDraftIds() ?? [];
        $previouslyHeld = $previous?->getHeldDraftIds() ?? [];
        $previousLabels = $previous?->getVariantDraftLabels() ?? [];
        $previousPages = $previous ? self::variantPages($previous) : [];

        // A page can only be in one running test at a time. Checked when this save starts the test or changes
        // its pages: a running test's other saves (the guardrail switching off a variant, new learnings) must
        // still work after its page is moved above or below another running test's page
        $startsOrMoves = $record->getIsNewRecord()
            || $record->status !== Test::STATUS_RUNNING
            || $record->dateDeleted !== null
            || (int) $record->controlEntryId !== (int) $test->controlEntryId
            || (int) $record->siteId !== (int) ($test->siteId ?? $record->siteId)
            || $previousPages !== self::variantPages($test);
        if ($test->isRunning() && $startsOrMoves && ($overlapping = $this->getOverlappingRunningTest($test))) {
            $test->addError('controlEntryId', $this->overlapMessage($overlapping));
            return false;
        }

        // "Change this page": a variant's draft is created when someone chooses to (a new test or
        // variant, or a new draft for one that hasn't ended), never as a side effect of saving a test
        // whose draft is gone
        $createdDrafts = [];
        if ($test->isDraftVariant() && !$test->isCompleted()) {
            foreach ($test->getVariants() as $i => $variant) {
                $wanted = $variant->createDraft || ($i === 0 && $test->createVariantDraft);
                if ($variant->draftId || !$wanted) {
                    continue;
                }
                $draft = ABTestCraft::getInstance()->variantDrafts->createForTest($test, $variant);
                if (!$draft) {
                    foreach ($createdDrafts as $created) {
                        Craft::$app->getElements()->deleteElement($created, true);
                    }
                    $test->addError('variantDraftIds', 'Couldn’t create the variant draft of the original page.');
                    return false;
                }
                $createdDrafts[] = $draft;
                $variant->draftId = (int) $draft->draftId;
                $variant->createDraft = false;
                if ($i === 0) {
                    $test->createVariantDraft = false;
                }
            }
        }

        // Compare with what's stored, to clear the page cache only when this
        // save starts the test or changes which pages it covers (not on e.g.
        // saving learnings)
        $wasRunning = !$record->getIsNewRecord()
            && $record->status === Test::STATUS_RUNNING
            && $record->dateDeleted === null;
        $wasServing = !$record->getIsNewRecord()
            && $record->status === Test::STATUS_COMPLETED
            && $record->serveWinner
            && Variant::isVariantKey($record->winnerVariant)
            && $record->dateDeleted === null;
        $pagesChanged = $record->getIsNewRecord()
            || (int) $record->controlEntryId !== (int) $test->controlEntryId
            || $previousPages !== self::variantPages($test)
            || (int) $record->siteId !== (int) ($test->siteId ?? $record->siteId);

        $record->siteId = $test->siteId ?? Craft::$app->getSites()->getCurrentSite()->id;
        $record->name = $test->name;
        $record->handle = $test->handle;
        $record->hypothesis = $test->hypothesis;
        $record->variantDescription = $test->variantDescription;
        $record->learnings = $test->learnings;
        $record->status = $test->status;
        $record->controlEntryId = $test->controlEntryId;
        $record->variantType = $test->variantType;
        $record->goalType = $test->goalType;
        $record->goalValue = $test->goalValue;
        $record->primaryGoalType = $test->primaryGoalType;
        $record->scheduledStartAt = $test->scheduledStartAt;
        $record->scheduledEndAt = $test->scheduledEndAt;
        $record->serveWinner = $test->serveWinner;
        $record->whenWinnerFound = $test->whenWinnerFound;
        $record->guardrail = $test->guardrail;
        $record->guardrailTriggeredAt = $test->guardrailTriggeredAt;
        $record->guardrailMessage = $test->guardrailMessage;
        $record->targeting = $test->isTargeted() ? $test->targeting : null;
        $record->goalScope = $test->goalScope;
        $record->serveWinnerToGroup = $test->serveWinnerToGroup;
        $record->startedAt = $test->startedAt;
        $record->endedAt = $test->endedAt;
        $record->pausedAt = $test->pausedAt;
        $record->pausedSeconds = $test->pausedSeconds;
        $record->winnerVariant = $test->winnerVariant;
        $isNew = $record->getIsNewRecord();

        // The test and its variants are saved together, or not at all
        $transaction = Craft::$app->getDb()->beginTransaction();
        $savingVariants = false;
        try {
            $saved = $record->save();
            if ($saved) {
                $test->id = (int) $record->id;
                $savingVariants = true;
                ABTestCraft::getInstance()->variants->saveForTest($test);
            }
        } catch (\Throwable $e) {
            Craft::error("Couldn't save test '{$test->handle}': " . $e->getMessage(), __METHOD__);
            // (a locked table or a deadlock, not a row the database refuses)
            $this->failedForNow = $e instanceof \yii\db\Exception && !$e instanceof \yii\db\IntegrityException;
            if ($e instanceof \yii\db\Exception && SegmentsService::isDeadlock($e)) {
                $test->addError(
                    'name',
                    'Couldn’t save the test, because something else was being saved at the same moment. Try again.'
                );
            } elseif ($savingVariants) {
                $test->addError(
                    'variantEntries_' . Variant::KEY_FIRST,
                    'Couldn’t save the test’s variants. Check that each variant’s entry still exists.'
                );
            } else {
                $test->addError('name', 'Couldn’t save the test. The error is in Craft’s logs.');
            }
            $saved = false;
        }

        if (!$saved) {
            $transaction->rollBack();
            ABTestCraft::getInstance()->variants->forget($test->id);
            if ($isNew) {
                $test->id = null;
            }
            $test->addErrors($record->getErrors());
            // Don't leave drafts behind for a test that wasn't saved
            $createdIds = array_map(fn(Entry $draft) => (int) $draft->draftId, $createdDrafts);
            foreach ($createdDrafts as $created) {
                Craft::$app->getElements()->deleteElement($created, true);
            }
            foreach ($test->getVariants() as $variant) {
                if (in_array($variant->draftId, $createdIds, true)) {
                    $variant->draftId = null;
                }
            }
            return false;
        }
        $transaction->commit();
        if ($previous !== null && ($previous->controlEntryId !== $test->controlEntryId || !$test->isDraftVariant())) {
            self::noteOnceTested($previous);
        }
        ABTestCraft::getInstance()->variantDrafts->syncAfterSave(
            $test,
            $previousDraftIds,
            $previouslyHeld,
            $previousLabels
        );
        $test->dateCreated = self::dbDate($record->dateCreated);
        $test->dateUpdated = self::dbDate($record->dateUpdated);
        $test->uid = $record->uid;
        $test->rememberStored();

        if ($isNew) {
            ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_CREATED);
        }

        // A running test's pages must not be served from a full-page cache
        // (e.g. Blitz), or visitors keep getting one cached variant. Covers
        // starting a test and pointing a running one at different entries.
        $clearPageCache = $test->isRunning() && (!$wasRunning || $pagesChanged);

        // Rebuild cascade descendant mappings for this test. They're only read
        // for a running test or one showing its winner, so they're rebuilt when
        // it becomes one or its pages change, not on every save: with a large
        // structure each rebuild is a queue job. If it's queued, the job clears
        // the page cache again once child pages are mapped, as some may be
        // cached in the meantime.
        if ($test->controlEntryId && !$test->isDraftVariant() && $test->getFirstVariant()->entryId) {
            if (($test->isRunning() || $test->isServingWinner()) && (!($wasRunning || $wasServing) || $pagesChanged)) {
                // Showing a winner too: a child page visited before a queued rebuild maps it was cached without
                // the winner (R14-P4)
                ABTestCraft::getInstance()->cascade->rebuildDescendants(
                    $test,
                    $clearPageCache || $test->isServingWinner()
                );
            }
        } elseif ($test->isDraftVariant() && $pagesChanged) {
            // Child pages aren't part of a "Change this page" test: drop mappings from a former variant entry
            ABTestCraft::getInstance()->cascade->clearDescendants((int) $test->id);
        }

        if ($clearPageCache) {
            ABTestCraft::getInstance()->pageCache->clearTestPages($test);
        }

        // Its variant entries leave or rejoin SEOmatic's sitemaps
        $keptOut = SeoService::keepsVariantsOutOfSitemaps($test);
        $wasKeptOut = $previous !== null && SeoService::keepsVariantsOutOfSitemaps($previous);
        // (When the state is unchanged, a change of pages matters only while they're kept out)
        if ($keptOut !== $wasKeptOut || ($pagesChanged && $keptOut)) {
            ABTestCraft::getInstance()->seo->clearSitemaps(...array_filter([$test, $previous]));
        }

        return true;
    }

    /**
     * Another running test that covers this test's page: the same control
     * entry, or one test's page being a child page of the other's. Only one
     * test can run on a page; otherwise one of them silently gets no traffic.
     */
    public function getOverlappingRunningTest(Test $test): ?Test
    {
        if (!$test->controlEntryId) {
            return null;
        }

        // Running tests, and completed tests showing their winner to everyone
        $query = TestRecord::find()
            ->where(['dateDeleted' => null])
            ->andWhere(['or',
                ['status' => Test::STATUS_RUNNING],
                ['status' => Test::STATUS_COMPLETED, 'serveWinner' => true, 'winnerVariant' => Variant::KEYS],
            ])
            ->andWhere(['siteId' => $test->siteId ?? Craft::$app->getSites()->getCurrentSite()->id]);
        if ($test->id) {
            $query->andWhere(['not', ['id' => $test->id]]);
        }

        /** @var TestRecord[] $others */
        $others = $query->all();
        if ($others === []) {
            return null;
        }

        $byControl = [];
        foreach ($others as $record) {
            if ((int) $record->controlEntryId === (int) $test->controlEntryId) {
                return $this->createModelFromRecord($record);
            }
            $byControl[(int) $record->controlEntryId] = $record;
        }

        // This page is a child page of another running test's page
        $parentTestId = (new Query())
            ->select(['testId'])
            ->from('{{%abtestcraft_test_descendants}}')
            ->where([
                'descendantEntryId' => $test->controlEntryId,
                'testId' => array_map(fn(TestRecord $record) => (int) $record->id, $others),
            ])
            ->scalar();
        if ($parentTestId) {
            foreach ($others as $record) {
                if ((int) $record->id === (int) $parentTestId) {
                    return $this->createModelFromRecord($record);
                }
            }
        }

        // More than 50 child pages are mapped by a queue job: until it has run, only Craft's structure knows them. (A
        // "Change this page" test doesn't cover its child pages, and a test's own variant entry below its page isn't
        // one of them: see CascadeService::replaceDescendants())
        $covering = array_filter(
            $byControl,
            fn(TestRecord $record) => $record->variantType !== Test::VARIANT_TYPE_DRAFT
        );
        $parentIds = $covering === [] ? [] : Entry::find()
            ->ancestorOf($test->controlEntryId)
            ->id(array_keys($covering))
            ->siteId($test->siteId)
            ->status(null)
            ->ids();
        foreach ($parentIds as $parentId) {
            $parentTest = $this->createModelFromRecord($covering[(int) $parentId]);
            $variantIds = array_map(fn(Variant $variant) => (int) $variant->entryId, $parentTest->getVariants());
            if (!in_array((int) $test->controlEntryId, $variantIds, true)) {
                return $parentTest;
            }
        }

        // Another running test's page is a child page of this one. Not for a "Change this page" test: its child
        // pages aren't in it (R14-P8), so a test below it doesn't overlap, whichever starts first (R15-P2)
        if ($test->isDraftVariant()) {
            return null;
        }
        $childIds = Entry::find()
            ->descendantOf($test->controlEntryId)
            ->id(array_keys($byControl))
            ->siteId($test->siteId)
            ->status(null)
            ->ids();
        if ($childIds !== []) {
            return $this->createModelFromRecord($byControl[(int) $childIds[0]]);
        }

        return null;
    }

    /**
     * Which of the pages that tests need right now are gone (deleted, or in the trash): the original, and the variants
     * still in a running, paused or draft test, or the winner being shown (of any other ended test only the original)
     *
     * @param Test[] $tests
     * @return array<int, string[]> Version keys by test ID, only for tests missing any
     */
    public function getMissingPages(array $tests): array
    {
        $needed = [];
        $entryIds = $draftIds = [];
        foreach ($tests as $test) {
            if ($test->isTrashed()) {
                continue;
            }
            // An ended test needs its original page too: its results go when Craft deletes that for good (R22-JT-9)
            $keys = match (true) {
                $test->isServingWinner() => [Test::VARIANT_CONTROL, (string) $test->winnerVariant],
                $test->isCompleted() => [Test::VARIANT_CONTROL],
                default => $test->getActiveVersionKeys(),
            };
            foreach ($keys as $key) {
                $variant = $test->getVariant($key);
                $draft = $key !== Test::VARIANT_CONTROL && $test->isDraftVariant();
                $id = (int) match (true) {
                    $key === Test::VARIANT_CONTROL => $test->controlEntryId,
                    $draft => $variant?->draftId,
                    default => $variant?->entryId,
                };
                // Not chosen yet, in a test that hasn't started: the form asks for it
                if ($id === 0 && $test->status === Test::STATUS_DRAFT) {
                    continue;
                }
                $needed[(int) $test->id][$key] = ($draft ? 'draft' : 'entry') . ":{$id}:{$test->siteId}";
                $draft ? $draftIds[] = $id : $entryIds[] = $id;
            }
        }
        if ($needed === []) {
            return [];
        }

        $rows = (new Query())
            ->select(['s.elementId', 's.siteId', 'e.draftId'])
            ->from(['s' => Table::ELEMENTS_SITES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[s.elementId]]')
            ->where(['e.type' => Entry::class, 'e.dateDeleted' => null])
            ->andWhere(['or', ['e.id' => array_unique($entryIds)], ['e.draftId' => array_unique($draftIds)]])
            ->all();
        $found = [];
        foreach ($rows as $row) {
            $found["entry:{$row['elementId']}:{$row['siteId']}"] = true;
            $found["draft:{$row['draftId']}:{$row['siteId']}"] = true;
        }

        return array_filter(array_map(
            fn(array $pages) => array_keys(array_filter($pages, fn(string $page) => !isset($found[$page]))),
            $needed
        ));
    }

    private function overlapMessage(Test $overlapping): string
    {
        // (Its own page may be gone: nobody sees it, but restoring it would show it again)
        if ($overlapping->isServingWinner() && $this->getMissingPages([$overlapping]) !== []) {
            return "The test \"{$overlapping->name}\" is set to show its winner on this page or a page above it, "
                . 'though one of its pages was deleted. Stop showing that winner first, on its results page.';
        }
        // The overlap can be this page, or a page above or below it (child pages follow their parent's test)
        if ($overlapping->isServingWinner()) {
            $who = $overlapping->isServingWinnerToGroup()
                ? lcfirst((string) $overlapping->getTargetingDescription())
                : 'everyone';
            return "This page or a page above it is showing the winner of the test \"{$overlapping->name}\" to {$who}. "
                . ($overlapping->isDraftVariant()
                    ? 'Publish that variant, or stop showing it, first.'
                    : 'Make that winner permanent, or stop showing it, first.');
        }

        return "This page or a page above or below it is already part of the running test \"{$overlapping->name}\". "
            . 'Pause or complete that test first: a page can only be in one running test at a time.';
    }

    /**
     * Ensure no other test, including one in the trash, uses the test's handle.
     *
     * Handles have a DB unique index that also covers trashed tests, so a
     * duplicate would otherwise surface as an IntegrityException (HTTP 500)
     * instead of a form error.
     */
    private function validateUniqueHandle(Test $test): bool
    {
        $query = (new Query())
            ->select(['dateDeleted'])
            ->from('{{%abtestcraft_tests}}')
            ->where(['handle' => $test->handle]);

        if ($test->id) {
            $query->andWhere(['not', ['id' => $test->id]]);
        }

        $existing = $query->one();

        if (!$existing) {
            return true;
        }

        $message = $existing['dateDeleted'] !== null
            ? 'This handle is used by a test in the trash. ' .
                'Choose a different handle, or restore or permanently delete that test from the Trash tab.'
            : 'This handle is already used by another test.';

        $test->addError('handle', Craft::t('abtestcraft', $message));

        return false;
    }

    /**
     * Soft delete a test (move to trash)
     */
    public function deleteTest(Test $test): bool
    {
        if (!$test->id) {
            return false;
        }

        // Read again under the test's lock: one already in the trash stays as it went there
        return (bool) $this->changeExclusively($test, fn() => !$test->isTrashed() && $this->trash($test));
    }

    /**
     * Moving to the trash itself (see deleteTest)
     */
    private function trash(Test $test): bool
    {
        $record = TestRecord::findOne($test->id);

        if (!$record) {
            return false;
        }

        // Soft delete by setting dateDeleted
        $record->dateDeleted = Db::prepareDateForDb(new DateTime());
        // A running test stops running in the trash (and comes back paused):
        // that time counts as paused
        if ($record->status === Test::STATUS_RUNNING && $record->pausedAt === null) {
            $record->pausedAt = $record->dateDeleted;
        }

        if (!$record->save()) {
            return false;
        }

        $wasServing = $test->isServingWinner();
        $wasKeptOut = SeoService::keepsVariantsOutOfSitemaps($test);
        $test->dateDeleted = self::dbDate($record->dateDeleted);
        $test->pausedAt = self::dbDate($record->pausedAt);

        // Cached pages showing its winner go back to the original
        if ($wasServing) {
            ABTestCraft::getInstance()->pageCache->clearTestPages($test);
        }

        if ($wasKeptOut) {
            ABTestCraft::getInstance()->seo->clearSitemaps($test);
        }

        Craft::info("Test '{$test->handle}' (ID: {$test->id}) moved to trash", 'abtestcraft');

        // Audit log
        ABTestCraft::getInstance()->audit->logTestTrashed($test);
        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_TRASHED);

        return true;
    }

    /**
     * Restore a soft-deleted test from trash
     */
    public function restoreTest(Test $test): bool
    {
        if (!$test->id) {
            return false;
        }

        // Read again under the test's lock: permanently deleted or restored meanwhile, there's nothing to do
        return (bool) $this->changeExclusively($test, fn() => $test->isTrashed() && $this->restore($test));
    }

    /**
     * Restoring itself (see restoreTest)
     */
    private function restore(Test $test): bool
    {
        $record = TestRecord::findOne($test->id);

        if (!$record) {
            return false;
        }

        $previousDraftIds = $test->getVariantDraftIds();
        $previouslyHeld = $test->getHeldDraftIds();
        $previousLabels = $test->getVariantDraftLabels();
        $record->dateDeleted = null;

        // A test that was running comes back paused, so restoring never
        // silently sends visitors to the variant again. Starting it again goes
        // through startTest(), which clears its pages from the page cache.
        if ($record->status === Test::STATUS_RUNNING) {
            $record->status = Test::STATUS_PAUSED;
        }

        // Likewise, a test that was showing its winner comes back without
        // showing it: another test may run on that page now, and showing it
        // again (from the results page) checks that and clears the page cache
        $record->serveWinner = false;

        // And a start time that passed in the trash isn't acted on now: the test would start by itself at
        // the next check, right after being restored. A start time still ahead stays.
        $now = new DateTime();
        $startPassed = $test->scheduledStartAt !== null && $test->scheduledStartAt <= $now;
        if ($startPassed) {
            $record->scheduledStartAt = null;
        }
        // Nor is an end time: the next check would end the test for good. (A draft keeps its own: it doesn't end by
        // itself, and starting it says that its end time has passed.)
        $endPassed = $record->status === Test::STATUS_PAUSED
            && $test->scheduledEndAt !== null
            && $test->scheduledEndAt <= $now;
        if ($endPassed) {
            $record->scheduledEndAt = null;
        }

        if (!$record->save()) {
            return false;
        }

        $test->dateDeleted = null;
        $test->status = $record->status;
        $test->serveWinner = false;
        if ($startPassed) {
            $test->scheduledStartAt = null;
        }
        if ($endPassed) {
            $test->scheduledEndAt = null;
        }

        // A winner that was shown comes back not shown: its variant draft is let go
        ABTestCraft::getInstance()->variantDrafts->syncAfterSave(
            $test,
            $previousDraftIds,
            $previouslyHeld,
            $previousLabels
        );

        if (SeoService::keepsVariantsOutOfSitemaps($test)) {
            ABTestCraft::getInstance()->seo->clearSitemaps($test);
        }

        Craft::info("Test '{$test->handle}' (ID: {$test->id}) restored from trash", 'abtestcraft');

        // Audit log
        ABTestCraft::getInstance()->audit->logTestRestored($test);
        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_RESTORED);

        return true;
    }

    /**
     * Permanently delete a test (hard delete)
     */
    public function hardDeleteTest(Test $test): bool
    {
        if (!$test->id) {
            return false;
        }

        // From the trash (the control panel's only way), checked again under the test's lock: restored
        // meanwhile, it stays
        $fromTrash = $test->isTrashed();
        return (bool) $this->changeExclusively(
            $test,
            fn() => (!$fromTrash || $test->isTrashed()) && $this->deletePermanently($test),
        );
    }

    /**
     * Permanent deletion itself (see hardDeleteTest)
     */
    private function deletePermanently(Test $test): bool
    {

        $record = TestRecord::findOne($test->id);

        if (!$record) {
            return false;
        }

        // Its variant drafts stay, as regular drafts (the stored ones too, in case this copy of the test
        // has changed since it was loaded)
        $stored = ABTestCraft::getInstance()->variants->getStoredVariants((int) $test->id);
        $draftIds = array_values(array_unique(array_filter([
            ...$test->getVariantDraftIds(),
            ...($test->isDraftVariant() ? array_map(fn(Variant $variant) => $variant->draftId, $stored) : []),
        ])));
        foreach ($draftIds as $draftId) {
            $variant = $test->getVariantByDraftId($draftId);
            ABTestCraft::getInstance()->variantDrafts->release(
                $draftId,
                (string) $record->name,
                (int) $record->id,
                $variant && $test->isMultiVariant() ? $test->getVersionLabel($variant->key) : null
            );
        }

        self::noteOnceTested($test);
        $result = (bool) $record->delete();

        if ($result) {
            Craft::info("Test '{$test->handle}' (ID: {$test->id}) permanently deleted", 'abtestcraft');

            // Audit log
            ABTestCraft::getInstance()->audit->logTestDeleted($test);
        }

        return $result;
    }

    /** A test is about to let go of its page, see ONCE_TESTED_KEY */
    private static function noteOnceTested(Test $test): void
    {
        if ($test->isDraftVariant() && $test->controlEntryId) {
            ABTestCraft::getInstance()->state->add(self::ONCE_TESTED_KEY . $test->controlEntryId, '');
        }
    }

    /**
     * @return int[] The pages (entry IDs) that are, or ever were, in a test whose variants are drafts of them. In
     *     anyone's drafts of such a page, this plugin has kept what's inside the draft's own blocks linked with the
     *     page's
     */
    public static function pagesEverTested(): array
    {
        $ids = (new Query())
            ->select(['controlEntryId'])
            ->from(TestRecord::tableName())
            ->where(['variantType' => Test::VARIANT_TYPE_DRAFT])
            ->andWhere(['not', ['controlEntryId' => null]])
            ->column();
        $keys = (new Query())
            ->select(['key'])
            ->from(StateService::TABLE)
            ->where(['like', 'key', self::ONCE_TESTED_KEY . '%', false])
            ->column();
        array_push($ids, ...str_replace(self::ONCE_TESTED_KEY, '', $keys));

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Start a test
     *
     * @return bool|string Returns true on success, or error message string on failure
     */
    public function startTest(Test $test): bool|string
    {
        $this->failedForNow = false;
        $result = $this->changeExclusively($test, function () use ($test): bool|string {
            $started = $this->exclusively(self::PAGES_LOCK, fn() => $this->start($test));
            $this->failedForNow = $this->failedForNow || $started === null;

            return $started ?? Craft::t('abtestcraft', 'Another test is starting. Try again in a moment.');
        });
        if ($result === true) {
            // A later schedule gets its own hour of retries (R20-R7)
            ABTestCraft::getInstance()->state->delete(TestRulesService::START_RETRY_STATE_KEY . $test->id);
        }

        return $result ?? (string) $test->getFirstError('status');
    }

    /**
     * Starting itself (see startTest)
     */
    private function start(Test $test): bool|string
    {
        if (!$test->canStart()) {
            return 'Test cannot be started from its current status.';
        }

        if (!$test->hasEnabledGoals()) {
            return 'At least one conversion goal must be enabled before starting the test.';
        }

        // The next check would end it, and an ended test can't be started again (R22-F-9)
        if ($test->scheduledEndAt !== null && $test->scheduledEndAt <= new DateTime()) {
            return 'The test\'s end time has already passed. Choose a later one, or clear it, on the test\'s settings '
                . 'page.';
        }

        // A guardrail that switched off every variant (and paused the test): starting again tries them all again
        $variants = $test->getVariants();
        $switchedOff = array_filter($variants, fn($variant) => $variant->isDisabled());
        if ($variants !== [] && count($switchedOff) === count($variants)) {
            foreach ($variants as $variant) {
                $variant->disabledAt = null;
                $variant->disabledReason = null;
            }
            $test->setVariants($variants);
        }

        foreach ($test->getActiveVersionKeys() as $key) {
            if ($key === Test::VARIANT_CONTROL || $test->getVariantEntry($key)) {
                continue;
            }
            $who = $test->isMultiVariant() ? $test->getVersionLabel($key) . '\'s' : 'This test\'s variant';
            return $test->isDraftVariant()
                ? ($test->isMultiVariant()
                    ? "{$who} draft is missing. Choose or create one on the test's settings page."
                    : 'This test has no variant draft. Choose or create one on the test\'s settings page.')
                : "{$who} entry is missing. Choose one on the test's settings page.";
        }

        if ($overlapping = $this->getOverlappingRunningTest($test)) {
            // One whose own end has come (someone was changing it at that moment) ends at the next check
            $this->failedForNow = $overlapping->isRunning()
                && $overlapping->scheduledEndAt !== null
                && $overlapping->scheduledEndAt <= new DateTime();

            return $this->overlapMessage($overlapping);
        }

        $now = new DateTime();
        $isResume = $test->startedAt !== null;
        $test->status = Test::STATUS_RUNNING;
        // Resuming keeps the first start, and the pause is added to the time
        // paused, so the day count, the minimum duration and the time estimate
        // count only time the test was running
        $test->startedAt ??= $now;
        $pausedFor = $test->pausedAt !== null ? Test::siteClockSeconds($test->pausedAt, $now) : null;
        $test->pausedSeconds += $pausedFor ?? 0;
        $test->pausedAt = null;
        // Starting clears a pending scheduled start, and a guardrail that
        // paused the test watches again from here
        $test->scheduledStartAt = null;
        $test->guardrailTriggeredAt = null;
        $test->guardrailMessage = null;

        if (!$this->saveTest($test)) {
            return 'Failed to save test.';
        }

        Craft::info("Test '{$test->handle}' started", 'abtestcraft');

        ABTestCraft::getInstance()->activity->record(
            $test,
            $isResume ? Activity::TYPE_RESUMED : Activity::TYPE_STARTED,
            $pausedFor !== null ? ['pausedSeconds' => $pausedFor] : [],
        );

        // Audit log
        ABTestCraft::getInstance()->audit->logTestStarted($test);

        return true;
    }

    /**
     * Pause a test
     */
    public function pauseTest(Test $test): bool
    {
        return (bool) $this->changeExclusively($test, fn() => $this->pause($test));
    }

    /**
     * Pausing itself (see pauseTest)
     */
    private function pause(Test $test): bool
    {
        if (!$test->canPause()) {
            // Say why (R13 J4: a second pause, or one sent alongside another, said only "Could not pause test.")
            $test->addError('status', $test->status === Test::STATUS_PAUSED
                ? 'This test is already paused.'
                : 'Only a running test can be paused.');
            return false;
        }

        $test->status = Test::STATUS_PAUSED;
        $test->pausedAt ??= new DateTime();

        // A start time that has already passed would restart the test at the
        // next scheduled check; a future one is a planned resume and stays
        if ($test->scheduledStartAt !== null && $test->scheduledStartAt <= new DateTime()) {
            $test->scheduledStartAt = null;
        }

        if (!$this->saveTest($test)) {
            return false;
        }

        Craft::info("Test '{$test->handle}' paused", 'abtestcraft');

        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_PAUSED, array_filter([
            'message' => $test->guardrailTriggeredAt !== null ? $test->guardrailMessage : null,
        ]));

        // Audit log
        ABTestCraft::getInstance()->audit->logTestPaused($test);

        return true;
    }

    /**
     * Complete a test with a winner. A winning variant can be shown to
     * everyone, or (for a targeted test) only to the visitors it was tested on.
     * A test that has already ended is left as it is (someone clicked End test
     * as its scheduled end came, or on a page opened before it ended), and so
     * is one whose winner can't be shown (see getServeProblem()): false, with
     * the reason on the test's status.
     */
    public function completeTest(
        Test $test,
        ?string $winner = null,
        bool $serveWinner = false,
        bool $toGroup = false,
    ): bool {
        if ($test->id === null) {
            return $this->endTest($test, $winner, $serveWinner, $toGroup);
        }

        // One change at a time, checked against the test as it's stored now
        return (bool) $this->changeExclusively($test, function () use ($test, $winner, $serveWinner, $toGroup): bool {
            $problem = match (true) {
                $test->isCompleted() => 'This test has already ended. Reload the page to see how it ended.',
                $test->isTrashed() => 'This test is in the trash. Restore it first.',
                // A test that never started has nothing to end (and no result to keep or show)
                !in_array($test->status, [Test::STATUS_RUNNING, Test::STATUS_PAUSED], true)
                    => 'Only a running or paused test can be ended.',
                default => null,
            };
            if ($problem !== null) {
                $test->addError('status', Craft::t('abtestcraft', $problem));
                return false;
            }
            if (!$serveWinner || !Variant::isVariantKey($winner)) {
                return $this->endTest($test, $winner, false, false);
            }

            // Showing its winner is checked like showing it later: a test paused for long may find another one
            // running on its page
            $ended = $this->exclusively(self::PAGES_LOCK, function () use ($test, $winner, $toGroup): bool {
                $problem = $this->getServeProblem($test, (string) $winner);
                if ($problem !== null) {
                    $test->addError('status', $problem . ' Or end this test without showing its winner.');
                    return false;
                }

                return $this->endTest($test, $winner, true, $toGroup);
            });
            if ($ended === null) {
                $test->addError('status', Craft::t('abtestcraft', 'Another test is starting. Try again in a moment.'));
            }

            return (bool) $ended;
        });
    }

    /**
     * Ending itself (see completeTest)
     */
    private function endTest(Test $test, ?string $winner, bool $serveWinner, bool $toGroup): bool
    {
        $test->status = Test::STATUS_COMPLETED;
        $test->endedAt = new DateTime();
        // Ended while paused: the pause counts as paused up to the end
        if ($test->pausedAt !== null) {
            $test->pausedSeconds += Test::siteClockSeconds($test->pausedAt, $test->endedAt);
            $test->pausedAt = null;
        }
        $test->winnerVariant = $winner;
        // Only a winning variant can be served: a winning control already is the page
        $test->serveWinner = $serveWinner && Variant::isVariantKey($winner);
        $test->serveWinnerToGroup = $test->serveWinner && $toGroup && $test->isTargeted();

        if (!$this->saveTest($test)) {
            return false;
        }

        // Its Commerce orders keep their amounts, not the link to the order
        ABTestCraft::getInstance()->commerce->forgetOrdersOfTest($test);

        if ($test->serveWinner) {
            ABTestCraft::getInstance()->pageCache->clearTestPages($test);
        }

        Craft::info("Test '{$test->handle}' completed. Winner: " . ($winner ?? 'none'), 'abtestcraft');

        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_COMPLETED, array_filter([
            'winner' => $winner,
            // With several variants, which one ("Variant B")
            'label' => $winner !== null && Variant::isVariantKey($winner) && $test->isMultiVariant()
                ? $test->getVersionLabel($winner)
                : null,
            'served' => $test->serveWinner,
            'toGroup' => $test->serveWinnerToGroup ? $test->getTargetingDescription() : null,
            'message' => $test->guardrailTriggeredAt !== null && $winner === Test::VARIANT_CONTROL
                ? $test->guardrailMessage
                : null,
        ]));

        // Audit log
        ABTestCraft::getInstance()->audit->logTestCompleted($test);

        return true;
    }

    /**
     * A date read from the database. Craft stores dates in UTC; parsing them
     * with `new DateTime()` read them as the site's local time, so tests looked
     * hours younger or older than they were (and dates showed shifted).
     */
    private static function dbDate(mixed $value): ?DateTime
    {
        if ($value instanceof DateTime) {
            return $value;
        }
        if (!$value) {
            return null;
        }

        return DateTimeHelper::toDateTime($value) ?: null;
    }

    /**
     * Show a completed test's winning variant to everyone, or for a targeted
     * test only to the visitors it was tested on (or stop). Returns true, or
     * an error message.
     */
    public function setServeWinner(Test $test, bool $serve, bool $toGroup = false): bool|string
    {
        // Showing it is checked against running tests on the page, like starting
        $result = $this->changeExclusively($test, fn() => $serve
            ? ($this->exclusively(self::PAGES_LOCK, fn() => $this->serve($test, true, $toGroup))
                ?? Craft::t('abtestcraft', 'Another test is starting. Try again in a moment.'))
            : $this->serve($test, false, false));

        return $result ?? (string) $test->getFirstError('status');
    }

    /**
     * Why a test's winning variant can't be shown in place of its page now, or null: the variant is gone, or
     * another test has its draft or runs on (or shows its winner on) the page
     */
    public function getServeProblem(Test $test, string $winner): ?string
    {
        if (!$test->getVariantEntry($winner)) {
            return $test->isDraftVariant()
                ? 'The variant draft no longer exists (it may have been published), so there\'s nothing to show.'
                : 'The variant\'s page was deleted or is in the trash. Restore it to show it.';
        }
        if ($other = $test->getOtherTestHoldingDraft($winner)) {
            return "The test \"{$other->name}\" uses this variant draft now.";
        }
        $overlapping = $this->getOverlappingRunningTest($test);

        return $overlapping ? $this->overlapMessage($overlapping) : null;
    }

    /**
     * Showing or hiding the winner itself (see setServeWinner)
     */
    private function serve(Test $test, bool $serve, bool $toGroup): bool|string
    {
        if ($test->isTrashed()) {
            return 'This test is in the trash. Restore it first.';
        }
        $toGroup = $serve && $toGroup && $test->isTargeted();

        if ($serve) {
            if (!$test->isCompleted() || !Variant::isVariantKey($test->winnerVariant)) {
                return 'Only a completed test whose variant won can show the variant to everyone.';
            }
            $problem = $this->getServeProblem($test, (string) $test->winnerVariant);
            if ($problem !== null) {
                return $problem;
            }
        }

        if ($test->serveWinner === $serve && $test->serveWinnerToGroup === $toGroup) {
            return true;
        }

        $test->serveWinner = $serve;
        $test->serveWinnerToGroup = $toGroup;
        if (!$this->saveTest($test)) {
            return 'Failed to save test.';
        }

        // Cached copies show the previous version
        ABTestCraft::getInstance()->pageCache->clearTestPages($test);

        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_WINNER_SHOWN, array_filter([
            'serve' => $serve,
            'label' => $test->isMultiVariant() && Variant::isVariantKey((string) $test->winnerVariant)
                ? $test->getVersionLabel((string) $test->winnerVariant)
                : null,
            'toGroup' => $toGroup ? $test->getTargetingDescription() : null,
        ], fn($value) => $value !== null));

        Craft::info(
            "Test '{$test->handle}': "
                . match (true) {
                    $serve && $toGroup => 'showing the variant to its group',
                    $serve => 'showing the variant to everyone',
                    default => 'stopped showing the variant',
                },
            'abtestcraft'
        );

        return true;
    }

    /**
     * The completed test whose winning variant is shown to everyone on a page
     */
    public function getServingTestByControlEntryId(int|string $entryId, int|string|null $siteId = null): ?Test
    {
        $query = TestRecord::find()
            ->where([
                'controlEntryId' => (int) $entryId,
                'status' => Test::STATUS_COMPLETED,
                'serveWinner' => true,
                'winnerVariant' => Variant::KEYS,
                'dateDeleted' => null,
            ]);
        if ($siteId) {
            $query->andWhere(['siteId' => (int) $siteId]);
        }

        /** @var TestRecord|null $record */
        $record = $query->one();

        return $record ? $this->createModelFromRecord($record) : null;
    }

    /**
     * Create model from record
     */
    /**
     * Which pages a test's variants show, to tell whether a save changed them
     *
     * @return array<string, string>
     */
    private static function variantPages(Test $test): array
    {
        $pages = [];
        foreach ($test->getVariants() as $variant) {
            $pages[$variant->key] = $variant->entryId . '/' . $variant->draftId;
        }

        return $pages;
    }

    private function createModelFromRecord(TestRecord $record): Test
    {
        $test = new Test();
        // Cast integer columns: some DB drivers return them as strings, and
        // assigning a string to an ?int property throws under strict_types
        $test->id = (int) $record->id;
        $test->siteId = $record->siteId !== null ? (int) $record->siteId : null;
        $test->name = $record->name;
        $test->handle = $record->handle;
        $test->hypothesis = $record->hypothesis;
        $test->variantDescription = $record->variantDescription;
        $test->learnings = $record->learnings;
        $test->status = $record->status;
        $test->controlEntryId = $record->controlEntryId !== null ? (int) $record->controlEntryId : null;
        $test->variantType = $record->variantType ?: Test::VARIANT_TYPE_ENTRY;
        $test->goalType = $record->goalType;
        $test->goalValue = $record->goalValue;
        $test->primaryGoalType = $record->primaryGoalType ?: null;
        $test->scheduledStartAt = self::dbDate($record->scheduledStartAt);
        $test->scheduledEndAt = self::dbDate($record->scheduledEndAt);
        $test->serveWinner = (bool) $record->serveWinner;
        $test->whenWinnerFound = $record->whenWinnerFound ?: Test::WINNER_NOTIFY;
        $guardrail = is_string($record->guardrail) ? Json::decodeIfJson($record->guardrail) : $record->guardrail;
        $test->guardrail = is_array($guardrail) ? $guardrail : null;
        $test->guardrailTriggeredAt = self::dbDate($record->guardrailTriggeredAt);
        $test->guardrailMessage = $record->guardrailMessage;
        $targeting = is_string($record->targeting) ? Json::decodeIfJson($record->targeting) : $record->targeting;
        $test->targeting = is_array($targeting) ? VisitorGroups::normalizeTargeting($targeting) : null;
        $test->goalScope = $record->goalScope ?: null;
        $test->serveWinnerToGroup = (bool) $record->serveWinnerToGroup;
        $test->startedAt = self::dbDate($record->startedAt);
        $test->endedAt = self::dbDate($record->endedAt);
        $test->pausedAt = self::dbDate($record->pausedAt);
        $test->pausedSeconds = (int) $record->pausedSeconds;
        $test->winnerVariant = $record->winnerVariant;
        // Needed by NotificationService's cooldown; without it every conversion
        // on a significant test sent another significance email
        $test->significanceNotifiedAt = self::dbDate($record->significanceNotifiedAt);
        $test->dateCreated = self::dbDate($record->dateCreated);
        $test->dateUpdated = self::dbDate($record->dateUpdated);
        $test->dateDeleted = self::dbDate($record->dateDeleted);
        $test->uid = $record->uid;
        $test->rememberStored();

        return $test;
    }
}
