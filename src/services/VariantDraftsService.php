<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\behaviors\DraftBehavior;
use craft\controllers\ElementsController;
use craft\controllers\NestedElementsController;
use craft\db\Table;
use craft\elements\actions\Delete;
use craft\elements\db\AddressQuery;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\NestedElementManager;
use craft\elements\User;
use craft\errors\InvalidElementException;
use craft\events\AuthorizationCheckEvent;
use craft\events\DeleteElementEvent;
use craft\events\DraftEvent;
use craft\events\DuplicateNestedElementsEvent;
use craft\events\ElementActionEvent;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\events\RevisionEvent;
use craft\fields\Addresses;
use craft\fields\Matrix;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Revisions;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\EntryTypeSwitch;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\NeoBlocks;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\helpers\OpenDraftForm;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\RecordedChanges;
use livehand\abtestcraft\helpers\RequiredBlocks;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;
use yii\base\ActionEvent;
use yii\base\Application;
use yii\base\Controller;
use yii\base\Event;
use yii\db\Expression;

/**
 * Variant drafts: tests whose variant is a draft of the original page
 * ("Change this page"), instead of another entry.
 *
 * - The draft is created with the test, named "A/B test variant: <test>", and
 *   shown to variant visitors in place of the page (RoutingService, via
 *   Test::getVariantEntry()).
 * - While the test holds it (Test::locksVariantDraft()), it can't be applied or
 *   deleted in the entry editor, and its name and notes are kept.
 * - Saving the original page merges its changes into the draft, so variant
 *   visitors see them too (Craft only merges when a draft is opened).
 * - Ending the test publishes the draft (applies it to the page), or leaves it
 *   as a regular draft ("Variant from A/B test … (ended)").
 *
 * @phpstan-import-type Rows from NeoBlocks
 */
class VariantDraftsService extends Component
{
    public const LOCKED_NOTES = 'Used by an A/B test. Don’t apply or delete this draft: end the test to publish it.';

    /** Then the page's ID: held while a change of a tested page is on its way into its variants, or a draft is saved */
    private const SAVED_LOCK = 'abtestcraft:saved:';

    /** How long a publish waits for another publish of the same test to finish */
    public int $publishWaitSeconds = 30;

    /** How long a publish waits for someone's save of the page to finish (as long as Craft's own "Apply draft") */
    public int $pageWaitSeconds = 15;

    /** Set while the plugin itself applies or deletes a variant draft */
    private bool $pluginChange = false;

    /**
     * @var array<int, int>|null Every draft that's a variant in a test, as keys (memoized; most saves on most sites
     *      then cost nothing)
     */
    private ?array $variantDraftIds = null;

    /** @var int[]|null See pagesEverTested() (memoized, as the drafts are) */
    private ?array $pagesEverTested = null;

    public function hasDraftTests(): bool
    {
        return $this->variantDraftIds() !== [];
    }

    /**
     * Whether a draft is a variant in a test, also in one that has ended
     */
    public function isVariantDraft(int $draftId): bool
    {
        return isset($this->variantDraftIds()[$draftId]);
    }

    /**
     * @return int[] The pages (entry IDs) with tests whose variants are drafts of them
     */
    public function pagesWithVariants(): array
    {
        return array_map('intval', (new Query())
            ->select(['t.controlEntryId'])
            ->distinct()
            ->from(['t' => TestRecord::tableName()])
            ->innerJoin(['v' => VariantsService::TABLE], '[[v.testId]] = [[t.id]]')
            ->where(['t.variantType' => Test::VARIANT_TYPE_DRAFT])
            ->andWhere(['not', ['v.draftId' => null]])
            ->andWhere(['not', ['t.controlEntryId' => null]])
            ->orderBy(['t.controlEntryId' => SORT_ASC])
            ->column());
    }

    /**
     * @return int[] See TestsService::pagesEverTested()
     */
    public function pagesEverTested(): array
    {
        if ($this->pagesEverTested === null || self::isLongRunning()) {
            $this->pagesEverTested = TestsService::pagesEverTested();
        }

        return $this->pagesEverTested;
    }

    /**
     * @return array<int, int> The drafts that are variants in tests, as keys
     */
    private function variantDraftIds(): array
    {
        if ($this->variantDraftIds !== null && !self::isLongRunning()) {
            return $this->variantDraftIds;
        }
        $ids = (new Query())->select(['draftId'])->from(VariantsService::TABLE)
            ->where(['not', ['draftId' => null]])->column();
        $ids = array_flip(array_map('intval', $ids));
        // Remembered for one web request only: console commands and queue workers run for long enough
        // that a test created meanwhile (in the control panel) must be noticed
        if (!self::isLongRunning()) {
            $this->variantDraftIds = $ids;
        }

        return $ids;
    }

    /**
     * (A queue job doesn't use what's remembered either: a browser running a long queue does all its jobs in one
     * request, R19-Q3)
     */
    private static function isLongRunning(): bool
    {
        return Craft::$app->getRequest()->getIsConsoleRequest() || VisitorRequest::inJob();
    }

    /**
     * After a test changes which draft it holds
     */
    public function forgetDraftTests(): void
    {
        $this->variantDraftIds = null;
        $this->pagesEverTested = null;
    }

    /**
     * The variants of a "Change this page" test whose draft is still just a copy of the page: nothing in it, or in a
     * block inside it, was ever changed
     *
     * @return string[] Variant keys
     */
    public function getUnchangedVariants(Test $test): array
    {
        $unchanged = [];
        foreach ($test->isDraftVariant() ? $test->getActiveVersionKeys() : [] as $key) {
            $draft = $key !== Test::VARIANT_CONTROL ? $test->getVariantEntry($key) : null;
            if ($draft === null) {
                continue;
            }
            $hasChanges = (new Query())->from(Table::CHANGEDFIELDS)->where(['elementId' => $draft->id])->exists()
                || (new Query())->from(Table::CHANGEDATTRIBUTES)->where(['elementId' => $draft->id])->exists()
                // A block of its own: one added, or the page's, copied when it was edited
                || (new Query())
                    ->from(['o' => Table::ELEMENTS_OWNERS])
                    ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                    ->leftJoin(['n' => Table::ENTRIES], '[[n.id]] = [[o.elementId]]')
                    ->where(['o.ownerId' => $draft->id, 'e.dateDeleted' => null, 'n.primaryOwnerId' => $draft->id])
                    ->exists();
            if (!$hasChanges) {
                $unchanged[] = $key;
            }
        }

        return $unchanged;
    }

    /**
     * A held draft's name: "A/B test variant: <test>", or with several
     * variants "A/B test variant B: <test>"
     */
    public function lockedName(Test $test, ?Variant $variant = null): string
    {
        $which = $variant && $test->isMultiVariant() ? lcfirst($test->getVersionLabel($variant->key)) : 'variant';

        return mb_substr('A/B test ' . $which . ': ' . $test->name, 0, 255);
    }

    public function endedName(string $testName, ?string $label = null, bool $replaced = false): string
    {
        $why = $replaced ? ' (replaced)' : ' (ended)';

        return mb_substr(($label ?? 'Variant') . ' from A/B test “' . $testName . '”' . $why, 0, 255);
    }

    // ========================================
    // Creating and choosing drafts
    // ========================================

    /**
     * Create a variant's draft for a test (the first variant's without one),
     * from its original page
     */
    public function createForTest(Test $test, ?Variant $variant = null): ?Entry
    {
        $original = $test->controlEntryId
            ? Entry::find()->id($test->controlEntryId)->siteId($test->siteId)->status(null)->one()
            : null;
        if (!$original) {
            return null;
        }

        // createDraft() only copies the authors if they were loaded first (the entry editor always loads them).
        // A draft without them breaks templates that use entry.author.
        $original->getAuthorIds();

        try {
            /** @var Entry $draft */
            $draft = Craft::$app->getDrafts()->createDraft(
                $original,
                $this->currentUserId(),
                $this->lockedName($test, $variant),
                self::LOCKED_NOTES,
            );
        } catch (\Throwable $e) {
            Craft::error(
                "ABTestCraft: Couldn't create a variant draft for '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
            return null;
        }
        // (if this fails, the page's next merge does it)
        $givePlaces = fn() => NestedElements::givePlacesTo([(int) $draft->id]);
        FailOpen::run('Sharing what a variant can get back', $givePlaces, null);

        // Craft merges a nested entry (a Matrix block) added to the page into a draft only if it's newer than
        // the draft, to the second. Waiting out the second the draft was made in means a block added to the page
        // next (an import or script that creates the test, then edits the page) is newer, so it reaches the
        // variant, rather than being missing from it and removed from the page when the variant is published.
        // (The draft's own date isn't moved instead: blocks made just before it could then come back after the
        // variant removed them.)
        usleep(1_000_000 - (int) (fmod(microtime(true), 1) * 1_000_000) + 1_000);

        return $draft;
    }

    /**
     * Saved drafts of a page that can be a test's variant: not another test's
     *
     * @return array<int, array{
     *     draftId: int, name: string, creator: string, updated: \DateTime|null, cpEditUrl: string|null
     * }>
     */
    public function getDraftOptions(int $entryId, int $siteId, ?int $testId = null, ?User $user = null): array
    {
        $elements = Craft::$app->getElements();
        if ($user) {
            $page = Entry::find()->id($entryId)->siteId($siteId)->status(null)->one();
            if (!$page || !$elements->canView($page, $user)) {
                return [];
            }
        }

        $taken = [];
        foreach ($this->testsUsingDraftsOf($entryId) as $test) {
            if ($test->id !== $testId) {
                array_push($taken, ...$test->getHeldDraftIds());
            }
        }

        $options = [];
        /** @var Entry[] $drafts */
        $drafts = Entry::find()
            ->draftOf($entryId)
            ->siteId($siteId)
            ->status(null)
            ->savedDraftsOnly()
            ->orderBy(['elements.dateUpdated' => SORT_DESC])
            ->all();
        foreach ($drafts as $draft) {
            // Not another test's, and (for a user) only drafts they could edit
            $isTaken = in_array($draft->draftId, array_map('intval', $taken), true);
            if ($isTaken || ($user && !$elements->canSave($draft, $user))) {
                continue;
            }
            $behavior = self::draftBehavior($draft);
            $options[] = [
                'draftId' => (int) $draft->draftId,
                'name' => (string) $behavior?->draftName,
                'creator' => (string) $behavior?->getCreator()?->getName(),
                'updated' => $draft->dateUpdated,
                'cpEditUrl' => $draft->getCpEditUrl(),
            ];
        }

        return $options;
    }

    /**
     * The test (any status, trashed included) whose variant is this draft: the
     * one holding it, if any (an ended test's draft can be reused by another)
     */
    public function getTestUsingDraft(int $draftId, ?int $exceptTestId = null): ?Test
    {
        if (!$this->hasDraftTests()) {
            return null;
        }
        // Any of the tests' variants
        $ids = array_unique(ABTestCraft::getInstance()->variants->getTestIdsByDraftId($draftId));
        $ids = array_filter($ids, fn(int $id) => $id !== $exceptTestId);
        rsort($ids);
        $tests = array_values(array_filter(array_map(
            fn(int $id) => ABTestCraft::getInstance()->tests->getTestById($id),
            $ids
        )));
        foreach ($tests as $test) {
            if ($test->locksDraft($draftId)) {
                return $test;
            }
        }

        return $tests[0] ?? null;
    }

    /**
     * Tests whose variant is a draft of this page
     *
     * @return Test[]
     */
    private function testsUsingDraftsOf(int $entryId): array
    {
        if (!$this->hasDraftTests()) {
            return [];
        }
        $ids = TestRecord::find()->select(['id'])
            ->where(['controlEntryId' => $entryId, 'variantType' => Test::VARIANT_TYPE_DRAFT])
            ->column();

        return array_values(array_filter(array_map(
            fn($id) => ABTestCraft::getInstance()->tests->getTestById((int) $id),
            $ids
        )));
    }

    /**
     * The test holding a draft (so it can't be applied or deleted), or null
     */
    public function getLockingTest(Entry $draft): ?Test
    {
        if (!$draft->getIsDraft() || !$draft->draftId) {
            return null;
        }
        $test = $this->getTestUsingDraft((int) $draft->draftId);

        return $test?->locksDraft((int) $draft->draftId) ? $test : null;
    }

    /**
     * Whether a user may set up a test's variant draft: create a draft of the
     * page (Craft's "create drafts" permission), or use an existing draft they
     * may edit. Returns null, or why not.
     */
    public function draftChoiceProblem(Test $test, ?int $currentDraftId, ?User $user): ?string
    {
        if (!$user || !$test->isDraftVariant() || !($page = $test->getControlEntry())) {
            return null;
        }

        $elements = Craft::$app->getElements();
        $creating = $test->createVariantDraft;
        foreach ($test->getVariants() as $variant) {
            $creating = $creating || ($variant->createDraft && !$variant->draftId);
        }
        $firstDraftId = $test->getFirstVariant()->draftId;
        if (!$firstDraftId || $creating) {
            // Nothing will be created (e.g. an ended test whose draft is gone)
            if (!$creating) {
                return null;
            }
            // As in the entry editor: anyone who can view an entry can create drafts of it
            $canCreate = $elements->canView($page, $user) && (method_exists($elements, 'canCreateDrafts')
                ? $elements->canCreateDrafts($page, $user)
                : $elements->canSave($page, $user));

            return $canCreate ? null : 'You don’t have permission to create drafts of this page.';
        }

        if ($firstDraftId !== $currentDraftId) {
            $draft = $test->getVariantEntry();
            if ($draft && !$elements->canSave($draft, $user)) {
                return 'You don’t have permission to edit that draft, so it can’t be the variant.';
            }
        }

        return null;
    }

    /**
     * Craft's checks for applying a draft: saving the draft, and the page
     * (canSaveCanonical() where Craft has it)
     */
    private function canApply(Entry $draft, User $user): bool
    {
        $elements = Craft::$app->getElements();
        if (!$elements->canSave($draft, $user)) {
            return false;
        }

        return method_exists($elements, 'canSaveCanonical')
            ? $elements->canSaveCanonical($draft, $user)
            : $elements->canSave($draft->getCanonical(), $user);
    }

    // ========================================
    // Keeping the draft in step with its test
    // ========================================

    /**
     * After a test is saved: release a draft it no longer uses, and give its
     * draft the name and notes that fit (locked while the test holds it,
     * "(ended)" after)
     */
    /**
     * @param int[] $previousDraftIds The variant drafts the test had before the save
     * @param int[] $previouslyHeld The ones it held then (see Test::getHeldDraftIds())
     * @param array<int, string|null> $previousLabels Their variant names then (see Test::getVariantDraftLabels())
     */
    public function syncAfterSave(
        Test $test,
        array $previousDraftIds = [],
        array $previouslyHeld = [],
        array $previousLabels = [],
    ): void {
        $this->forgetDraftTests();
        $current = $test->getVariantDraftIds();

        foreach ($previousDraftIds as $draftId) {
            if (!in_array($draftId, $current, true)) {
                // (a test that goes on with another variant hasn't ended: R18-JF-4)
                $replaced = !$test->isCompleted();
                $this->release($draftId, $test->name, $test->id, $previousLabels[$draftId] ?? null, $replaced);
            }
        }

        foreach ($test->isDraftVariant() ? $test->getVariants() : [] as $variant) {
            if (!$variant->draftId) {
                continue;
            }
            if ($test->locksDraft($variant->draftId)) {
                $this->setDraftNameAndNotes($variant->draftId, $this->lockedName($test, $variant), self::LOCKED_NOTES);
            } elseif (in_array($variant->draftId, $previouslyHeld, true)) {
                // Only when the test lets go of it: later saves leave a rename or notes alone
                $label = $test->isMultiVariant() ? $test->getVersionLabel($variant->key) : null;
                $this->release($variant->draftId, $test->name, $test->id, $label);
            }
        }

        $this->bringHeldDraftsUpToDate($test);
    }

    /**
     * A draft the test holds that's behind its page (an existing draft chosen
     * as the variant, or an ended test's draft shown to everyone, after page
     * edits it wasn't held for) gets them now: Craft only merges a draft when
     * someone opens it, and visitors would see the page as it was
     */
    private function bringHeldDraftsUpToDate(Test $test): void
    {
        foreach ($this->draftsBehind($test) as $draft) {
            ABTestCraft::getInstance()->variantRepairs->repairPage((int) $draft->getCanonicalId());
            $this->mergePageInto($draft);
        }
    }

    /**
     * Whether a test holds a draft of this page that hasn't got the page's last changes: merging them failed
     */
    public function isAnyBehind(int $pageId): bool
    {
        foreach ($this->testsUsingDraftsOf($pageId) as $test) {
            if ($this->draftsBehind($test) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return Entry[] The drafts the test holds that are behind their page */
    private function draftsBehind(Test $test): array
    {
        $drafts = array_map(
            fn(int $draftId) => Entry::find()->draftId($draftId)->siteId($test->siteId)->status(null)->one(),
            $test->getHeldDraftIds()
        );

        return array_filter($drafts, function (?Entry $draft): bool {
            if ($draft === null || ElementHelper::isOutdated($draft)) {
                return $draft !== null;
            }
            $canonicalIds = NestedElements::copiesIn($draft);

            return self::changesMissedIn($canonicalIds) !== []
                || self::copiesLostAmong(array_keys($canonicalIds)) !== []
                || NestedElements::placesLackedBy(array_keys($canonicalIds)) !== [];
        });
    }

    /**
     * Merge the page's changes into one variant draft, on every site: Craft's merge, with what it gets wrong for
     * blocks settled before and after it. Every merge of a variant draft goes through here: one that didn't lost
     * the variant's block order (R18-V2). So does every merge of someone's own draft that Craft wouldn't do itself.
     *
     * @param bool $isInFull See mergeIntoVariantDrafts()
     * @param bool $isLast Whether the draft is about to be applied, not because the page was saved
     */
    private function mergePageInto(Entry $draft, bool $isInFull = false, bool $isLast = false): void
    {
        $this->prepareCopies($draft);
        // (before the rest: that changes when blocks were last merged, which this goes by, R22-R-2)
        $this->noteRemovedBlocks((int) $draft->id);
        $removed = $this->removedBlocks[(int) $draft->id];
        [$changedIds, $apartIds] = $this->settleRemovedBlocks($draft);
        // The merge brings the draft's own copies everything they didn't change themselves, as it should. Going by
        // what Craft still had recorded for the page's blocks, publishing put a block's old text back, and a revert
        // didn't reach the variant (R20-V3)
        RecordedChanges::addAll($changedIds);
        $this->shareChangedNestedFields((int) $draft->id);
        $before = $this->blockOrder((int) $draft->id);
        $neoBlocks = NeoBlocks::prepare($draft);
        // (a page that was reverted was merged at once, or it's still to be)
        $isOutdated = ElementHelper::isOutdated($draft);
        try {
            Craft::$app->getElements()->mergeCanonicalChanges($draft);
        } finally {
            unset($this->removedBlocks[(int) $draft->id]);
        }
        if ($apartIds !== []) {
            $this->mergeApart($apartIds);
            // (that gave them what the variant had removed from them once more, R50-K-1)
            $this->takeOut($removed);
        }
        $this->untieBlockOrder((int) $draft->id, $before);
        NeoBlocks::putBack($draft, $neoBlocks, $isOutdated || !$isLast, $isOutdated && $isInFull);
    }

    /**
     * A draft is about to be applied that may lack what the page got since: that of a test that has ended, or was
     * deleted, or someone's own (see VariantBlocksService::mergeWhatItMissed()). It's brought up to date first, as
     * publishLocked() does. If that's what applies it, it has done so
     */
    public function mergeBeforeApplying(Entry $draft): void
    {
        if ($this->pluginChange) {
            return;
        }
        if ($this->isVariantDraft((int) $draft->draftId)) {
            ABTestCraft::getInstance()->variantRepairs->repairPage((int) $draft->getCanonicalId());
        }
        $this->mergePageInto($draft, isLast: true);
    }

    /**
     * Craft's merge doesn't look inside a block that's a copy of nothing, as a group is that has lost its link with the
     * page's (R44-E-1). What's in there can still be copies of the page's blocks. Nor inside one that's newer than the
     * page's change. What someone had typed in a slideout further in is older: the group only becomes the variant's own
     * as they save it, and the block in it still had the page's old title then (R46-W2-1).
     *
     * @param int[] $copyIds
     */
    private function mergeApart(array $copyIds): void
    {
        $elements = Craft::$app->getElements();
        foreach ($copyIds as $id) {
            $copy = $elements->getElementById($id, null, '*', ['status' => null, 'unique' => true]);
            if ($copy !== null && $copy::trackChanges()) {
                $elements->mergeCanonicalChanges($copy);
            }
        }
    }

    private function prepareCopies(Entry $draft): void
    {
        $canonicalIds = NestedElements::copiesIn($draft);
        NestedElements::givePlacesTo(array_keys($canonicalIds));
        $this->bringBackCopies(array_keys($canonicalIds));
        $this->passOnDates($canonicalIds);
    }

    /**
     * Craft's merge takes a draft's copy of a block as up to date, with everything in it, unless the block was saved
     * since. But one inside it can be saved by itself, in a browser tab of its own or by a script, or be deleted by
     * itself. Before Craft 5.12, the first didn't change the date of what it's in; the second never does. So the
     * change didn't reach a variant that had its own copy of the outer block, and publishing that undid it: the old
     * text was back (R43-L-6), a new block was gone from the page (R44-O-14). Before a merge, this gives what it's in
     * the date of the change, as Craft does it itself from 5.12.
     *
     * @param array<int, int> $canonicalIds A draft and its own copies of blocks, one before those inside it => what
     *     each is a copy of
     */
    public function passOnDates(array $canonicalIds): void
    {
        foreach (self::changesMissedIn($canonicalIds) as $id => $date) {
            // (someone may be saving it at the moment)
            $isOlder = ['and', ['id' => $id], ['<', 'dateUpdated', $date]];
            Db::update(Table::ELEMENTS, ['dateUpdated' => $date], $isOlder, [], false);
        }
    }

    /**
     * @param array<int, int> $canonicalIds See passOnDates()
     * @return array<int, string> The page's blocks whose date doesn't show a change inside them that the draft may lack
     *     => when that was
     */
    private static function changesMissedIn(array $canonicalIds): array
    {
        // (not in the page itself: a merge compares what's directly in there in any case)
        $copies = array_slice($canonicalIds, 1, null, true);
        if ($copies === []) {
            return [];
        }
        $dates = (new Query())
            ->select(['id', 'dateCreated', 'dateUpdated', 'dateLastMerged'])
            ->from(Table::ELEMENTS)
            ->where(['id' => array_unique([...array_keys($copies), ...array_values($copies)])])
            ->indexBy('id')
            ->all();
        $rows = (new Query())
            ->select(['o.ownerId', 'e.id', 'e.dateUpdated'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => array_unique(array_values($copies)), 'e.draftId' => null, 'e.revisionId' => null])
            ->all();
        $inside = [];
        foreach ($rows as $row) {
            // (a deleted one's is when that was)
            $inside[(int) $row['ownerId']][(int) $row['id']] = (string) $row['dateUpdated'];
        }
        [$changedAt, $missed] = [[], []];
        // (a block comes after those in it)
        foreach (array_reverse($copies, true) as $copyId => $id) {
            $changedAt[$id] = '';
            foreach ($inside[$id] ?? [] as $insideId => $date) {
                $changedAt[$id] = max($changedAt[$id], $date, $changedAt[$insideId] ?? '');
            }
            [$copy, $block] = [$dates[$copyId] ?? null, $dates[$id] ?? null];
            if ($copy === null || $block === null) {
                continue;
            }
            $mergedAt = $copy['dateLastMerged'] ?? $copy['dateCreated'];
            if ($changedAt[$id] > $block['dateUpdated'] && $changedAt[$id] >= $mergedAt) {
                $missed[$id] = $changedAt[$id];
            }
        }

        return $missed;
    }

    /**
     * @var array<int, array<int, int[]>> By draft (element) ID, blocks to take out again after its next merge
     *                                    (blocksDraftRemoved())
     */
    private array $removedBlocks = [];

    /**
     * @var array<int, array<int, Rows>|null> By draft (element) ID, what NeoBlocks::prepare() said before Craft's own
     *     merge
     */
    private array $neoBlocks = [];

    private function noteRemovedBlocks(int $draftId): void
    {
        $this->removedBlocks[$draftId] ??= $this->blocksDraftRemoved($draftId);
    }

    /**
     * Craft's merge copies the changes it has recorded for the page onto a draft, and those of the page's blocks onto
     * the draft's own copies of them. Two of its records aren't changes at all, so they're dropped before merging:
     *
     * - `id`: a page first saved by code (an import, a script) gets a first revision that has it among its changed
     *   attributes, and reverting to that revision copies the record onto the page. The draft would take the page's ID
     *   and be saved over the page, turning it into a draft.
     * - `primaryOwnerId`, from Craft 5.5 to 5.12.5: a block edited in a slideout is saved as a draft that moves from
     *   the page to the page's draft. The variant's own copy of the block became the page's, which then showed the
     *   block twice, once as the variant has it, also after publishing (R43-1). A copy the variant's editor made in a
     *   slideout has that record itself, which spares it. One Craft made hasn't: before 5.9.7, of every block added to
     *   the page during the test.
     *
     * Plain Craft does both to any draft that's opened after such a save. So this is for everyone's drafts: this plugin
     * keeps the blocks inside a draft's own copies of the page's, where Craft before 5.10 would have cut that link,
     * also in drafts of a page that isn't tested any more (see VariantBlocksService::testedPageIds()).
     *
     * @param int $id What's about to be merged into a draft, or into its copy of a block
     */
    private static function dropFalseChanges(int $id): void
    {
        // (Looked up first, and deleted by their whole key: on MySQL, deleting what isn't there locks the gap where it
        // would be, and two pages saved at the same time could each wait for the other. Not from a draft's own copy,
        // which a slideout's draft is of: there the second one says that someone has saved it)
        $records = (new Query())
            ->select(['r.elementId', 'r.siteId', 'r.attribute'])
            ->from(['r' => Table::CHANGEDATTRIBUTES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[r.elementId]]')
            ->where(['r.elementId' => $id, 'r.attribute' => ['id', 'primaryOwnerId'], 'e.canonicalId' => null])
            ->all();
        foreach ($records as $record) {
            Db::delete(Table::CHANGEDATTRIBUTES, $record);
        }
    }

    /**
     * The page has got another entry type, and a merge is about to give it to a draft. Craft moves what's in the page's
     * fields along with that: in the language that the page was saved in, and from 5.12.8 in the others too. In a draft
     * it doesn't: only what the merge changed there was left, and publishing gave the page that (R46-W1-B, R47-Y1-2).
     * What someone had changed in the draft wasn't known as such any more, so the page's took its place (R47-Y1-1)
     *
     * @param Entry $entry The draft, or its own copy of a block
     */
    private static function moveFieldsToTypeOfPage(Entry $entry): void
    {
        $page = $entry->getCanonical();
        $getsType = $page instanceof Entry
            && $page->getTypeId() !== $entry->getTypeId()
            && $entry->isAttributeOutdated('typeId')
            && !$entry->isAttributeModified('typeId');
        if ($getsType && ABTestCraft::getInstance()->variantBlocks->isInDraft((int) $entry->id)) {
            EntryTypeSwitch::carryFieldsOver($entry, $page->getTypeId());
        }
    }

    /**
     * Every merge, also Craft's own when someone opens an ended test's draft (R22-R-3)
     */
    private function settleMerges(): void
    {
        // (Craft merges each of a draft's copies by itself, and they all come by here)
        Event::on(Elements::class, Elements::EVENT_BEFORE_MERGE_CANONICAL_CHANGES, function (ElementEvent $event) {
            $element = $event->element;
            $prepare = function () use ($element): void {
                self::dropFalseChanges((int) $element->getCanonicalId());
                $blocks = ABTestCraft::getInstance()->variantBlocks;
                if ($element->getIsDraft() && $blocks->isInDraft((int) $element->id)) {
                    $this->compareOnTheSameSite();
                    // (a slideout's too: Craft merges its block into it first if something in there was saved, R51-K-1)
                    $this->shareChangedNestedFields((int) $element->id);
                }
                if ($element instanceof Entry) {
                    self::moveFieldsToTypeOfPage($element);
                }
            };
            FailOpen::runWithoutLimit("Preparing the merge into element {$element->id}", $prepare);
        });
        $onDraft = fn(string $task, callable $do) => function (ElementEvent $event) use ($task, $do) {
            $draft = $event->element;
            if ($draft instanceof Entry && $draft->id && $draft->draftId) {
                FailOpen::run("{$task} draft {$draft->id}", fn() => $do($draft));
            }
        };
        Event::on(
            Elements::class,
            Elements::EVENT_BEFORE_MERGE_CANONICAL_CHANGES,
            $onDraft('Preparing the merge of the page into', function (Entry $draft) {
                // (mergePageInto() has done this already)
                $isPrepared = $draft->isProvisionalDraft || isset($this->removedBlocks[(int) $draft->id]);
                if (!$isPrepared && $this->getTestUsingDraft((int) $draft->draftId) !== null) {
                    $this->prepareCopies($draft);
                    $this->noteRemovedBlocks((int) $draft->id);
                    $this->shareChangedNestedFields((int) $draft->id);
                    $this->neoBlocks[(int) $draft->id] = NeoBlocks::prepare($draft);
                }
            })
        );
        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES,
            $onDraft('Keeping removed blocks out of', function (Entry $draft) {
                $removed = $this->removedBlocks[(int) $draft->id] ?? [];
                $neoBlocks = $this->neoBlocks[(int) $draft->id] ?? null;
                unset($this->removedBlocks[(int) $draft->id], $this->neoBlocks[(int) $draft->id]);
                $this->takeOut($removed);
                NeoBlocks::putBack($draft, $neoBlocks, true, true);
            })
        );
    }

    /** @param array<int, int[]> $removed See blocksDraftRemoved() */
    private function takeOut(array $removed): void
    {
        $copies = NestedElements::belongingTo(array_keys($removed), false);
        foreach ($removed as $ownerId => $ids) {
            Db::delete(Table::ELEMENTS_OWNERS, ['ownerId' => $ownerId, 'elementId' => $ids]);
            // (before Craft 5.9.7, the merge gave the draft its own copy instead, R44-D-4)
            foreach (array_keys(array_intersect($copies[$ownerId], $ids)) as $copyId) {
                Craft::$app->getElements()->deleteElementById($copyId);
            }
        }
    }

    /** Whether compareOnTheSameSite() has been called */
    private bool $isComparedOnTheSameSite = false;

    /**
     * To merge a page into a draft, Craft compares the blocks of the two on one site after the other. From 5.9.0 to
     * 5.12.5 it read the draft's on the same site each time. Where each site has blocks of its own, those the page had
     * got on another site since the draft was made always looked new. Up to 5.9.6, every merge gave the draft one more
     * copy of each. From 5.9.7 to 5.9.17 the second merge failed: the variant got nothing more of what the page
     * changed, and couldn't be published (R44-O-13). Nor could someone's own draft be applied.
     *
     * From now on, in this request, Craft reads the draft's on the site it has just read the page's on.
     */
    private function compareOnTheSameSite(): void
    {
        if ($this->isComparedOnTheSameSite) {
            return;
        }
        $this->isComparedOnTheSameSite = true;
        $page = null;
        $setSite = function (Event $event) use (&$page): void {
            $query = $event->sender;
            $owner = $query->eagerLoadSourceElement;
            // (only a merge asks for deleted ones too)
            if ($owner === null || $query->trashed !== null) {
                return;
            }
            $list = fn(?int $ownerId) => [$ownerId, $query->fieldId ?? null];
            if (!$owner->mergingCanonicalChanges) {
                $page = [$list($owner->id), $query->siteId];
            } elseif ($page !== null && $page[0] === $list($owner->getCanonicalId()) && $page[1] !== $query->siteId) {
                $draft = $owner::find()
                    ->id($owner->id)
                    ->siteId($page[1])
                    ->drafts($owner->getIsDraft())
                    ->provisionalDrafts($owner->isProvisionalDraft)
                    ->status(null)
                    ->ignorePlaceholders()
                    ->one();
                if ($draft !== null) {
                    $query->owner($draft);
                }
            }
        };
        Event::on(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE, $setSite);
    }

    /**
     * Leave a draft as a regular draft that says where it came from (unless
     * another test holds it now)
     */
    public function release(
        int $draftId,
        string $testName,
        ?int $testId = null,
        ?string $label = null,
        bool $replaced = false,
    ): void {
        if ($this->getTestUsingDraft($draftId, $testId)?->locksDraft($draftId)) {
            return;
        }
        $this->setDraftNameAndNotes($draftId, $this->endedName($testName, $label, $replaced), null);
    }

    /**
     * Straight to the drafts table: saving the draft element would count as
     * an edit (and merge, and propagate) just to rename it
     */
    private function setDraftNameAndNotes(int $draftId, string $name, ?string $notes): void
    {
        Db::update(Table::DRAFTS, ['name' => $name, 'notes' => $notes], ['id' => $draftId], [], false);
    }

    // ========================================
    // Publishing and deleting
    // ========================================

    /**
     * Whether a test's variant draft can be published: it exists, and passes
     * the validation Craft's own "Apply draft" runs (applying it from code
     * skips that). Returns null, or why not.
     */
    public function publishProblem(
        Test $test,
        ?User $user = null,
        ?string $key = null,
        ?array $warnings = null,
    ): ?string {
        $key = $this->resolveKey($test, $key);
        $draft = $test->isDraftVariant() ? $test->getVariantEntry($key) : null;
        if (!$draft) {
            return 'The variant draft no longer exists.';
        }

        if ($other = $test->getOtherTestHoldingDraft($key)) {
            return "The test \"{$other->name}\" uses this draft as its variant now.";
        }

        // The same permissions as Craft's own "Apply draft": to save the draft, and the page
        if ($user && !$this->canApply($draft, $user)) {
            return 'You don’t have permission to publish to this page.';
        }

        if ($problem = $this->missingPublishWarning($test, $draft, $warnings)) {
            return $problem;
        }
        if ($draft->enabled && $draft->getEnabledForSite()) {
            $draft->setScenario(Element::SCENARIO_LIVE);
        }
        if (!$draft->validate()) {
            // (Craft marks field names in its messages as *Name*)
            $errors = array_slice(array_values(array_unique(array_map(
                fn($error) => str_replace('*', '', (string) $error),
                $draft->getFirstErrors()
            ))), 0, 3);

            return 'The variant draft has errors, so it can’t be published: ' . implode(' ', $errors)
                . ' Fix them in the draft, then publish it.';
        }

        return null;
    }

    /** Control panel forms send the warnings shown for each draft. Direct service calls have no results page. */
    private function missingPublishWarning(Test $test, Entry $draft, ?array $warnings): ?string
    {
        if ($warnings !== null) {
            $warning = $test->getDraftPublishWarning($draft);
            if ($warning !== '' && ($warnings[$draft->id] ?? '') !== $warning) {
                return $warning . ' Review the updated results before publishing.';
            }
        }
        return null;
    }

    /**
     * Apply a test's variant draft to its page. Returns true, or a message.
     * With a user, they need Craft's permissions to apply the draft.
     */
    public function publish(Test $test, ?User $user = null, ?string $key = null, ?array $warnings = null): bool|string
    {
        // One publish of a test at a time (a double click, two people): the second waits, then finds the draft gone
        $mutex = Craft::$app->getMutex();
        $lockName = 'abtestcraft:publish:' . $test->id;
        if (!$mutex->acquire($lockName, $this->publishWaitSeconds)) {
            return 'The variant is being published in another request. Reload the page in a moment.';
        }
        try {
            // Without it, a save under way that had read the page before this put the old content back over the
            // variant's
            $unlockPage = $this->lockPage((int) $test->controlEntryId);
            if ($unlockPage === null) {
                return 'Someone is saving the page right now, so the variant isn’t published yet. '
                    . 'Try again in a moment.';
            }
            $result = null;
            try {
                return $result = $this->publishLocked($test, $user, $key, $warnings);
            } finally {
                // Craft records what this changed on the page at the end of the request, and a save goes by that record
                // to keep it: one that got its turn before then put the old content back after all. (Except in a
                // queue worker, whose request can end hours later.)
                $result === true && !self::isLongRunning()
                    ? Craft::$app->onAfterRequest($unlockPage)
                    : $unlockPage();
            }
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Wait for a save of the page that's under way, and keep others waiting until the returned function is called. Null
     * if the save takes too long.
     */
    private function lockPage(int $pageId): ?\Closure
    {
        // The lock Craft holds while it saves a page or applies a draft to it
        $unlockPage = $this->takeLock("element:{$pageId}");
        if ($unlockPage === null) {
            return null;
        }
        // Craft lets go of it a moment before that save has reached the variants (see beforeDraftApplied())
        $unlockSaved = $this->takeLock(self::SAVED_LOCK . $pageId);
        if ($unlockSaved === null) {
            $unlockPage();

            return null;
        }

        return static function () use ($unlockSaved, $unlockPage): void {
            $unlockSaved();
            $unlockPage();
        };
    }

    /**
     * Take a lock, once whoever has it lets go of it. Returns what lets go of it again, or null if that takes too long.
     */
    private function takeLock(string $name): ?\Closure
    {
        $mutex = Craft::$app->getMutex();
        if ($mutex->isAcquired($name)) {
            // This request has it already, and whatever took it lets go of it
            return static fn() => null;
        }

        return $mutex->acquire($name, $this->pageWaitSeconds) ? static fn() => self::letGoOf($name) : null;
    }

    private static function letGoOf(string $lock): void
    {
        $mutex = Craft::$app->getMutex();
        if ($mutex->isAcquired($lock)) {
            $mutex->release($lock);
        }
    }

    /**
     * A draft is about to be applied to a page, as the entry editor's Save does, and Craft holds the page's lock. On a
     * tested page, two of these at the same time, or one and a publish of its variant, each used to undo the other's
     * change, on the page or in the variants:
     *
     * - Craft read the page before it waited for the lock. A variant published since then didn't make the draft out of
     *   date, so nothing was merged into it, and the page's old content came back. So the page is read again.
     * - Craft lets go of the page once the draft is applied, but records what changed on it at the end of the request.
     *   What was applied, published or merged into the variants in between didn't have the change. So this holds a lock
     *   of its own until then, which all of those wait for.
     */
    private function beforeDraftApplied(Entry $draft): void
    {
        $pageId = (int) $draft->getCanonicalId();
        // (also one whose variant has just been published: its test has no draft any more)
        $isTested = TestRecord::find()
            ->where(['controlEntryId' => $pageId, 'variantType' => Test::VARIANT_TYPE_DRAFT])
            ->exists();
        if (!$isTested) {
            return;
        }
        $unlock = $this->takeLock(self::SAVED_LOCK . $pageId);
        if ($unlock !== null && self::isLongRunning()) {
            // (a queue worker's request can end hours later)
            $unlock();
        }
        // Craft forgets the page it had read
        $draft->setCanonicalId($pageId);
    }

    /**
     * Someone is typing in a variant, or starts typing in its page, which gives them a draft of it. Craft does both
     * without a lock, and took the result for up to date: a variant that was saved while the page was being merged into
     * it had the title, dates and authors from before that, and a draft made while the page was being saved had its old
     * content. Publishing the one, or saving the other, then undid the change on the page. So they wait for their turn,
     * before Craft reads the draft or the page. The same goes for the slideout of a block in a variant, also as it's
     * saved.
     */
    private function beforeDraftSaved(bool $isTyping): void
    {
        // (Craft hasn't checked yet whether this comes from anyone who's logged in: nobody else is waited for)
        if (!$this->hasDraftTests() || Craft::$app->getUser()->getIsGuest()) {
            return;
        }
        $request = Craft::$app->getRequest();
        $draftId = (int) $request->getBodyParam('draftId');
        $ownerId = (int) ($request->getBodyParam('newOwnerId') ?: $request->getBodyParam('ownerId'));
        $pageId = match (true) {
            $ownerId > 0 => ABTestCraft::getInstance()->variantBlocks->pageOfVariantWith($ownerId),
            // (someone's own draft that's there already is left to Craft, which merges the page into it when it's
            // applied)
            $isTyping => (int) (new Query())
                ->select(['t.controlEntryId'])
                ->from(['t' => TestRecord::tableName()])
                ->innerJoin(['v' => VariantsService::TABLE], '[[v.testId]] = [[t.id]]')
                ->where(['not', ['v.draftId' => null]])
                ->andWhere($draftId
                    ? ['v.draftId' => $draftId]
                    : ['t.controlEntryId' => (int) $request->getBodyParam('elementId')])
                ->scalar(),
            default => null,
        };
        if (!$pageId) {
            return;
        }
        $unlock = $this->takeLock(self::SAVED_LOCK . $pageId);
        if ($unlock !== null) {
            Craft::$app->onAfterRequest($unlock);
        }
        // (whoever had it may have published the variant)
        $this->forgetDraftTests();
    }

    private function publishLocked(Test $test, ?User $user, ?string $key, ?array $warnings): bool|string
    {
        // (publishProblem() looks the draft up again, so one published while this request waited is gone)
        $key = $this->resolveKey($test, $key);
        if (($problem = $this->publishProblem($test, $user, $key, $warnings)) !== null) {
            return $problem;
        }
        $draft = $test->getVariantEntry($key);
        if (!$draft) {
            // (gone since the check above: published or deleted by another request)
            return 'The variant draft no longer exists.';
        }

        $isApplied = false;
        $markApplied = static function () use (&$isApplied): void {
            $isApplied = true;
        };
        $this->pluginChange = true;
        try {
            // Craft merges an out-of-date draft as it applies it, but a released draft (an ended test's) isn't kept
            // up to date by the page's saves: a block the variant edited and the page removed would go (R14-M4), and
            // the variant's block order (R18-V2). So it's brought up to date here first, then read again.
            ABTestCraft::getInstance()->variantRepairs->repairPage((int) $draft->getCanonicalId());
            $this->mergePageInto($draft, isLast: true);
            $draft = $test->getVariantEntry($key) ?? $draft;
            if ($problem = $this->missingPublishWarning($test, $draft, $warnings)) {
                return $problem;
            }
            // Craft writes authors only when loaded. Leave an untouched byline to the page.
            if ($draft->isAttributeModified('authorIds')) {
                $draft->getAuthorIds();
            }
            // Becomes the revision note on the page
            $behavior = self::draftBehavior($draft);
            if ($behavior) {
                $behavior->draftNotes = 'Published the winning variant of A/B test “' . $test->name . '”.';
            }
            // (first in line, so it runs whatever the others do)
            Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, $markApplied, null, false);
            Craft::$app->getDrafts()->applyDraft($draft);
        } catch (\Throwable $e) {
            if ($isApplied) {
                // Published: what failed is another plugin's or module's code for when a draft has been applied. It
                // said the draft was gone, and History didn't have it (R20-P8)
                Craft::error(
                    "ABTestCraft: The variant of '{$test->handle}' was published, but code that runs after a draft is "
                        . 'applied failed: ' . $e->getMessage(),
                    __METHOD__
                );
                $this->afterDraftGone($test, Activity::TYPE_VARIANT_PUBLISHED, $key);

                return true;
            }
            Craft::error(
                "ABTestCraft: Couldn't publish the variant of '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
            // Another request applied or deleted it meanwhile (a double click, two people): say so, rather than
            // show the database error that lost the race
            $stillThere = Entry::find()->draftId((int) $draft->draftId)->siteId($draft->siteId)->status(null)->exists();
            if (!$stillThere) {
                return 'The variant draft no longer exists: it was just published or deleted, maybe in another tab.';
            }
            $restore = fn() => ABTestCraft::getInstance()->variantBlocks->afterFailedPublish();
            FailOpen::run('Leaving a variant as it was', $restore);
            if ($e instanceof \yii\db\Exception && SegmentsService::isDeadlock($e)) {
                // (most often on MariaDB 11.6 and later, while Craft updates its search index: R45-E1-3)
                return 'Couldn’t publish the variant, because something else was being saved at the same moment.'
                    . ' Nothing has changed. Try again.';
            }
            return 'Couldn’t publish the variant: ' . $e->getMessage();
        } finally {
            Event::off(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, $markApplied);
            $this->pluginChange = false;
        }

        $this->afterDraftGone($test, Activity::TYPE_VARIANT_PUBLISHED, $key);

        return true;
    }

    /**
     * Delete a test's variant draft. Returns true, or a message. With a user,
     * they need Craft's permission to delete the draft.
     */
    public function delete(Test $test, ?User $user = null, ?string $key = null): bool|string
    {
        $key = $this->resolveKey($test, $key);
        $draft = $test->isDraftVariant() ? $test->getVariantEntry($key) : null;
        if (!$draft) {
            return 'The variant draft no longer exists.';
        }
        if ($other = $test->getOtherTestHoldingDraft($key)) {
            return "The test \"{$other->name}\" uses this draft as its variant now.";
        }

        $this->pluginChange = true;
        try {
            if ($user && !Craft::$app->getElements()->canDelete($draft, $user)) {
                return 'You don’t have permission to delete this draft.';
            }
            $deleted = Craft::$app->getElements()->deleteElement($draft, true);
        } finally {
            $this->pluginChange = false;
        }
        if (!$deleted) {
            return 'Couldn’t delete the variant draft.';
        }

        $this->afterDraftGone($test, Activity::TYPE_VARIANT_DELETED, $key);

        return true;
    }

    /**
     * The variant a publish or delete is about: the one asked for, or the
     * winner, or the first
     */
    private function resolveKey(Test $test, ?string $key): string
    {
        if ($key !== null && $test->getVariant($key)) {
            return $key;
        }
        if (Variant::isVariantKey($test->winnerVariant) && $test->getVariant((string) $test->winnerVariant)) {
            return (string) $test->winnerVariant;
        }

        return $test->getVariantKeys()[0] ?? Variant::KEY_FIRST;
    }

    /**
     * The drafts row is gone, so the database set the variant's draftId to null. A
     * winner shown to everyone has nothing left to show (once published, the
     * page itself has the variant's content).
     */
    private function afterDraftGone(Test $test, string $activityType, string $key): void
    {
        $title = (string) $test->getControlEntry()?->title;
        $heldBefore = $test->getHeldDraftIds();
        // Showing this variant to everyone stops (once published, the page itself has its content)
        $wasServing = $test->isServingWinner() && $test->winnerVariant === $key;
        // The database set the variant's draftId to null; the loaded test needs to know too
        $gone = $test->getVariant($key);
        if ($gone) {
            $gone->draftId = null;
        }
        if ($wasServing || $activityType === Activity::TYPE_VARIANT_PUBLISHED) {
            $test->serveWinner = false;
            Db::update(TestRecord::tableName(), ['serveWinner' => false], ['id' => $test->id]);
        }
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
        $this->forgetDraftTests();

        // Another variant published while the winner was shown: the winner's draft isn't held any more, so it
        // stops saying it is (R13-E5)
        foreach ($heldBefore as $draftId) {
            // (the published or deleted draft itself is gone)
            $stillThere = Entry::find()->draftId((int) $draftId)->site('*')->status(null)->exists();
            if (!$test->locksDraft((int) $draftId) && $stillThere) {
                $variant = $test->getVariantByDraftId((int) $draftId);
                $label = $variant && $test->isMultiVariant() ? $test->getVersionLabel($variant->key) : null;
                $this->release((int) $draftId, $test->name, (int) $test->id, $label);
            }
        }

        ABTestCraft::getInstance()->activity->record($test, $activityType, array_filter([
            'entryId' => $test->controlEntryId,
            'title' => $title,
            // With several variants, which one ("Variant B")
            'label' => $test->isMultiVariant() ? $test->getVersionLabel($key) : null,
        ], fn($value) => $value !== null));

        if ($wasServing || $activityType === Activity::TYPE_VARIANT_PUBLISHED) {
            ABTestCraft::getInstance()->pageCache->clearTestPages($test);
        }
    }

    // ========================================
    // Events
    // ========================================

    public function registerEvents(): void
    {
        // Saving an original page: merge its changes into its variant drafts. Merging relies on
        // Craft's record of what changed. A plain save writes it before this event. When a draft or
        // revision updates the page (as the entry editor's Save does, through a provisional draft),
        // Craft writes it at the end of the request, so the merge waits until then too (it runs
        // after Craft's, which was registered first).
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function (ElementEvent $event) {
            if (!$event->element->updatingFromDerivative && self::isEdit($event->element, $event->isNew)) {
                FailOpen::run(
                    'Updating variant drafts after a save',
                    fn() => $this->handleEntrySaved($event->element, $event->isNew)
                );
            }
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, function (ElementEvent $event) {
            $block = $event->element;
            $isNested = $block instanceof NestedElementInterface && $block->getPrimaryOwnerId() !== null;
            if ($isNested && ($block instanceof Entry || !$block->getIsCanonical())) {
                FailOpen::run('Updating variant drafts after a block was deleted', function () use ($block): void {
                    $this->handleBlockChanged($block);
                    $this->noteDeletedCopy($block);
                });
            }
        });
        $this->settleMerges();
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, function (DraftEvent $event) {
            $canonical = $event->canonical;
            // (its blocks were saved with it)
            unset($this->pagesWithSavedBlocks[(int) $canonical->id]);
            Craft::$app->onAfterRequest(function () use ($canonical) {
                FailOpen::run(
                    'Updating variant drafts after applying a draft',
                    fn() => $this->handleEntrySaved($canonical, false)
                );
                self::letGoOf(self::SAVED_LOCK . $canonical->id);
            });
        });
        Event::on(Revisions::class, Revisions::EVENT_AFTER_REVERT_TO_REVISION, function (RevisionEvent $event) {
            $canonical = $event->canonical;
            Craft::$app->onAfterRequest(fn() => FailOpen::run(
                'Updating variant drafts after a revert',
                fn() => $this->handleEntrySaved($canonical, false, true)
            ));
        });

        // (before OpenDraftForm's, which compares the post with the draft)
        Event::on(ElementsController::class, Controller::EVENT_BEFORE_ACTION, function (ActionEvent $event) {
            $id = $event->action->id;
            if (in_array($id, ['save-draft', 'save', 'apply-draft', 'save-nested-element-for-derivative'], true)) {
                $wait = fn() => $this->beforeDraftSaved($id === 'save-draft');
                FailOpen::run('Waiting for a tested page to be saved', $wait);
            }
        });

        // Saving a variant draft: keep its name and notes
        Event::on(Entry::class, Element::EVENT_BEFORE_SAVE, function (ModelEvent $event) {
            $draft = $event->sender;
            if (!$this->pluginChange && $draft instanceof Entry && ($test = $this->lockingTestOrNone($draft))) {
                $behavior = self::draftBehavior($draft);
                if ($behavior) {
                    $behavior->draftName = $this->lockedName($test, $test->getVariantByDraftId((int) $draft->draftId));
                    $behavior->draftNotes = self::LOCKED_NOTES;
                }
            }
        });

        // Deleting a copy the variant kept (the draft published or deleted): the page's blocks inside it go back
        // to the page's block first, or Craft deletes them with the copy, and with them the page's revisions' (R16-N1)
        Event::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, function (DeleteElementEvent $event) {
            $element = $event->element;
            if ($element->id && $this->hasKeptBlocks((int) $element->id)) {
                FailOpen::run(
                    'Giving the page back its blocks before a variant copy is deleted',
                    fn() => $this->giveBackKeptBlocks((int) $element->id)
                );
            }
        });

        // A variant's own copy that's deleted already: Craft's merge deletes it once more, each time, if the page has
        // deleted the block. When it was deleted has to stay as it is, see bringBackCopies()
        Event::on(Element::class, Element::EVENT_BEFORE_DELETE, function (ModelEvent $event) {
            $copy = $event->sender;
            if (
                $copy->trashed && !$copy->hardDelete
                && FailOpen::run('Checking a deleted block', fn() => $this->isCopyInVariant($copy), false)
            ) {
                $event->isValid = false;
            }
        });

        // Publishing the variant copies the blocks brought back inside a copy it kept onto the page, and Craft deletes
        // them with the copy. The page's revisions from before the test were still copies of those: reverting to one
        // made the revision's own blocks the page's, and the page's next edit changed the revision too (R17-V1).
        // They become copies of the blocks now on the page instead, as if the page had kept its own.
        Event::on(
            NestedElementManager::class,
            NestedElementManager::EVENT_AFTER_DUPLICATE_NESTED_ELEMENTS,
            function (DuplicateNestedElementsEvent $event) {
                $page = self::pageOf($event->target);
                if ($page !== null) {
                    FailOpen::run(
                        "Putting the page's blocks in the order of the published variant",
                        fn() => $this->placeAsInVariant($event->newElementIds, $event->source, $event->target)
                    );
                }
                // Only for what's published onto the page: copying the kept group to another page (Save as a new
                // entry, paste) pointed this page's revisions at that page's blocks (R18-V1)
                if (!$page?->updatingFromDerivative || $this->keptBlocks() === []) {
                    return;
                }
                FailOpen::run(
                    "Pointing the page's revisions at the blocks published from the variant",
                    fn() => $this->pointCopiesAtPublishedBlocks(
                        $event->newElementIds,
                        [(int) $event->source->id, (int) $event->target->id]
                    )
                );
            }
        );

        // Deleting a block by its card's menu, or in a field that's shown as a list
        Event::on(NestedElementsController::class, Controller::EVENT_AFTER_ACTION, function (ActionEvent $event) {
            if ($event->action->id === 'delete') {
                $this->afterTakenOutOf(Craft::$app->getRequest()->getBodyParam('ownerId'));
            }
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_PERFORM_ACTION, function (ElementActionEvent $event) {
            $deleted = $event->action instanceof Delete ? $event->criteria : null;
            if ($deleted instanceof EntryQuery || $deleted instanceof AddressQuery) {
                $this->afterTakenOutOf($deleted->ownerId);
            }
        });

        // Safeguards: a variant draft can't be deleted or applied while its test holds it
        $refuse = function (AuthorizationCheckEvent $event) {
            $entry = $event->element;
            if (!$this->pluginChange && $entry instanceof Entry && $this->lockingTestOrNone($entry, true)) {
                $event->authorized = false;
                $event->handled = true;
            }
        };
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_DELETE, $refuse);
        // ("Delete for site": refused here, which hides it. Not also thrown from beforeDeleteForSite, which
        // would turn Craft's bulk actions and console commands into errors.)
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_DELETE_FOR_SITE, $refuse);
        Event::on(Entry::class, Element::EVENT_BEFORE_DELETE, function (ModelEvent $event) {
            $draft = $event->sender;
            if (!$this->pluginChange && $draft instanceof Entry && ($test = $this->lockingTestOrNone($draft))) {
                Craft::warning("ABTestCraft: Refused to delete the variant draft of '{$test->handle}'", __METHOD__);
                $event->isValid = false;
            }
        });
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, function (DraftEvent $event) {
            // Can't be cancelled, but this fires before Craft changes anything, so an exception stops it.
            // The entry editor catches this one and shows "Couldn't apply draft." with the error below.
            $draft = $event->draft;
            if (!$this->pluginChange && $draft instanceof Entry && ($test = $this->lockingTestOrNone($draft))) {
                $message = $this->applyRefusedMessage($test);
                $draft->addError('draftId', $message);
                throw new InvalidElementException($draft, $message);
            }
            // An ended test's draft can be applied here: that publishes the variant (its results said the draft was
            // deleted and everyone saw the original, R23-H3)
            if (!$this->pluginChange && $draft instanceof Entry && $draft->draftId && !$draft->isProvisionalDraft) {
                $draftId = (int) $draft->draftId;
                FailOpen::run('Noting that a variant is published', function () use ($draftId) {
                    $test = $this->getTestUsingDraft($draftId);
                    $variant = $test?->isCompleted() && !$test->isTrashed()
                        ? $test->getVariantByDraftId($draftId)
                        : null;
                    if ($test && $variant) {
                        $this->endedDraftsApplied[$draftId] = [$test, $variant->key];
                    }
                });
            }
            // (publish() has done both already. A page that's published for the first time isn't in a test yet.)
            if (!$this->pluginChange && $draft instanceof Entry && !$draft->getIsCanonical()) {
                FailOpen::run('Taking turns with a publish', fn() => $this->beforeDraftApplied($draft));
            }
        });
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, function (DraftEvent $event) {
            $draft = $event->draft;
            $draftId = $draft instanceof Entry ? (int) $draft->draftId : 0;
            [$test, $key] = $this->endedDraftsApplied[$draftId] ?? [null, null];
            unset($this->endedDraftsApplied[$draftId]);
            if ($test !== null) {
                FailOpen::run(
                    'Noting that a variant was published',
                    fn() => $this->afterDraftGone($test, Activity::TYPE_VARIANT_PUBLISHED, (string) $key)
                );
            }
        });
    }

    /** @var array<int, array{0: Test, 1: string}> Ended tests' drafts being applied: the test and its variant */
    private array $endedDraftsApplied = [];

    /**
     * The test holding a variant draft, for the safeguards on every entry save, delete and draft apply. If the plugin
     * can't tell (its tables unreadable), none: editors' work isn't stopped by the plugin failing (R10).
     *
     * Craft asks twice for every row of its lists. Those are answered without the database: published entries can't be
     * held, and drafts are looked up only when they're among the variants, read once ($isForList; deleting or applying
     * one is checked as it's stored then).
     */
    private function lockingTestOrNone(Entry $entry, bool $isForList = false): ?Test
    {
        if (!$entry->getIsDraft() || !$entry->draftId) {
            return null;
        }
        $isNoVariant = $this->variantDraftIds !== null && !isset($this->variantDraftIds[(int) $entry->draftId]);
        if ($isForList && $isNoVariant && !self::isLongRunning()) {
            return null;
        }

        return FailOpen::run('Checking whether a test holds this entry', fn() => $this->getLockingTest($entry));
    }

    public function applyRefusedMessage(Test $test): string
    {
        return "This draft is the variant in the A/B test \"{$test->name}\", so it can't be applied here. "
            . $test->getDraftReleaseAdvice();
    }

    /**
     * Whether an entry's save is an edit. Not Craft merging the original into a draft (that's this class's doing), nor
     * resaves: Craft records no changes during them (ElementHelper::shouldTrackChanges()), so there's nothing to
     * merge, and a resaved draft isn't someone editing the variant. (So, as for any Craft draft, `resave/entries
     * --set` on the original doesn't reach the variant.) Nor a new page: it can't be in a test yet.
     */
    private static function isEdit(mixed $entry, bool $isNew): bool
    {
        return $entry instanceof Entry
            && !$entry->propagating
            && !$entry->resaving
            && !$entry->mergingCanonicalChanges
            && !$entry->getIsRevision()
            && (!$isNew || $entry->getIsDraft() || $entry->getPrimaryOwnerId() !== null);
    }

    /**
     * An entry was saved. The original page of a test with a variant draft:
     * merge its changes into the draft. A variant draft: note it in the test's
     * history (variant visitors see it at once), and refresh a page showing it
     * to everyone.
     *
     * @param bool $isReverted Whether it's a page that was reverted to an earlier revision
     */
    private function handleEntrySaved(mixed $entry, bool $isNew, bool $isReverted = false): void
    {
        if (!$entry instanceof Entry || !self::isEdit($entry, $isNew)) {
            return;
        }

        try {
            if ($entry->getIsDraft()) {
                $this->handleVariantDraftSaved($entry);
            } elseif ($entry->getPrimaryOwnerId() !== null) {
                $this->handleBlockChanged($entry);
            } else {
                unset($this->pagesWithSavedBlocks[(int) $entry->id]);
                $this->mergeIntoVariantDrafts($entry, $isReverted);
                $this->refreshWinnerEntryPages($entry);
            }
        } catch (\Throwable $e) {
            // Never break saving an entry
            Craft::error('ABTestCraft: Variant draft upkeep failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    /** @var array<int, true> Pages whose blocks were saved or deleted, and the page itself not (yet) */
    private array $pagesWithSavedBlocks = [];

    /**
     * A page's block was saved or deleted. With the page, its own save follows and merges everything. By itself (in
     * the block's own editor page, or a field shown as cards) nothing did, and variant visitors kept the old block
     * until the page's next save (R18-V4): the page is merged at the end of the request.
     */
    private function handleBlockChanged(ElementInterface $block): void
    {
        if (!$block instanceof Entry || $block->getPrimaryOwnerId() === null || !$this->hasDraftTests()) {
            return;
        }
        $page = $block;
        for ($depth = 0; $depth < 10 && $page instanceof NestedElementInterface; $depth++) {
            if ($page->getIsDerivative()) {
                // A draft's or revision's own
                return;
            }
            try {
                $owner = $page->getPrimaryOwner();
            } catch (\Throwable) {
                // Deleted with its page
                return;
            }
            if ($owner === null) {
                break;
            }
            $page = $owner;
        }
        if ($page instanceof Entry && $page->getIsCanonical()) {
            $this->mergeAfterRequest((int) $page->id);
        }
    }

    /** @var array<int, true> Pages whose changes are being merged into their variants */
    private array $pagesBeingMerged = [];

    /**
     * Merge a page's changes into its variants once this request is done
     */
    public function mergeAfterRequest(int $pageId): void
    {
        // (Craft can save blocks of the page while it merges. That's not a change, and merging it went on without end)
        if (isset($this->pagesWithSavedBlocks[$pageId]) || isset($this->pagesBeingMerged[$pageId])) {
            return;
        }
        $this->pagesWithSavedBlocks[$pageId] = true;
        // Not Craft's onAfterRequest(): those run in the order they were asked for, and a block inside the saved one
        // asks before Craft asks to record what changed in the saved one. Merged before that, the change was older
        // than the merge and never reached the variant, and publishing undid it (R19-R4). Handlers of the event
        // itself run after all of those.
        $merge = fn() => FailOpen::run(
            "Updating variant drafts after a page's block was saved",
            fn() => $this->mergePagesWithSavedBlocks()
        );
        if (Craft::$app->state >= Application::STATE_AFTER_REQUEST) {
            $merge();
        } elseif (!$this->mergesAfterRequest) {
            $this->mergesAfterRequest = true;
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, $merge);
        }
    }

    /** Whether mergePagesWithSavedBlocks() runs at the end of this request */
    private bool $mergesAfterRequest = false;

    private function mergePagesWithSavedBlocks(): void
    {
        $pageIds = array_keys($this->pagesWithSavedBlocks);
        $this->pagesWithSavedBlocks = [];
        foreach ($pageIds as $pageId) {
            // (each on its own: one that fails doesn't keep the rest from their variants)
            FailOpen::run(
                "Updating page {$pageId}'s variant drafts after its block was saved",
                fn() => $this->mergePage($pageId)
            );
        }
    }

    /**
     * @param bool $isInFull See mergeIntoVariantDrafts()
     */
    private function mergePage(int $pageId, bool $isInFull = false): void
    {
        $page = Entry::find()->id($pageId)->site('*')->unique()->status(null)->one();
        if ($page) {
            $this->mergeIntoVariantDrafts($page, $isInFull);
        }
    }

    /**
     * Switched back on: while ABTestCraft was off, nothing brought what changed on the tested pages into their
     * variants, and variant visitors would see the old content until that part of the page's next edit. For every page,
     * whatever its date says: before Craft 5.12, a block saved by itself didn't change it.
     *
     * It's noticed during someone's page view or in the control panel, who shouldn't wait for it: a job for each page
     * does it. From the console it's done at once, and what fails is left to a job.
     */
    public function catchUpWithPages(): void
    {
        if (!$this->hasDraftTests()) {
            return;
        }
        $isConsole = Craft::$app->getRequest()->getIsConsoleRequest();
        if ($isConsole) {
            App::maxPowerCaptain();
        }
        foreach ($this->pagesWithVariants() as $pageId) {
            $isDone = $isConsole && FailOpen::run(
                "Updating page {$pageId}'s variants after ABTestCraft was off",
                function () use ($pageId): bool {
                    $this->catchUpWithPage($pageId);

                    return true;
                },
                false
            );
            if (!$isDone) {
                QueuedJobs::push(new UpdateVariantDraftsJob(['pageId' => $pageId]));
            }
        }
    }

    /**
     * Bring whatever changed on a page while the plugin was off into its tests' variants, once a save of it that's
     * under way is done (it may have begun before the plugin was back on)
     *
     * @throws \RuntimeException if that save takes too long
     */
    public function catchUpWithPage(int $pageId): void
    {
        $unlockPage = $this->lockPage($pageId);
        if ($unlockPage === null) {
            throw new \RuntimeException("Page {$pageId} is still being saved, so its variants weren't updated.");
        }
        try {
            // (before the page's blocks change, after which nothing tells any more)
            FailOpen::run(
                "Recording what was changed in the variants of page {$pageId}",
                fn() => ABTestCraft::getInstance()->variantRepairs->recordChangesInside($pageId),
                null
            );
            // (in full: it may have been reverted too)
            $this->mergePage($pageId, true);
        } finally {
            $unlockPage();
        }
    }

    /**
     * Merge an original page's changes into the drafts of the tests it's in,
     * so variant visitors see them too (except in the parts the draft changed)
     *
     * @param bool $isInFull Whatever Craft has recorded about when it changed, see markAllAsNewChanges()
     */
    public function mergeIntoVariantDrafts(Entry $original, bool $isInFull = false): void
    {
        $tests = $this->testsUsingDraftsOf((int) $original->id);
        if ($tests === []) {
            return;
        }

        // Not while someone else's save of the page isn't recorded yet: older than this merge once it is, it would
        // never reach the variants (see beforeDraftApplied())
        $unlock = $this->takeLock(self::SAVED_LOCK . (int) $original->id);
        $this->pagesBeingMerged[(int) $original->id] = true;
        try {
            $plugin = ABTestCraft::getInstance();
            // (before anything goes by which of the page's blocks the variants have)
            $isRepaired = $plugin->variantRepairs->repairPage((int) $original->id, $isInFull);
            if ($isRepaired) {
                $plugin->pageCache->refreshPagesShowing((int) $original->id);
            }
            if ($isInFull) {
                $this->markAllAsNewChanges($original);
            }
            // (Merging again is harmless: Craft only merges what changed since the last merge)
            foreach ($tests as $test) {
                $isMerged = $this->mergeIntoVariantDraftsOf($test, $isInFull);
                // (repaired: the page may have shown a block twice, and wasn't saved)
                if ($isRepaired || ($isMerged && $test->isServingWinner())) {
                    $plugin->pageCache->clearTestPages($test);
                }
            }
        } finally {
            unset($this->pagesBeingMerged[(int) $original->id]);
            if ($unlock !== null) {
                $unlock();
            }
        }
    }

    /**
     * @return bool Whether the test holds a draft
     */
    private function mergeIntoVariantDraftsOf(Test $test, bool $isInFull): bool
    {
        $isMerged = false;
        $heldIds = $test->getHeldDraftIds();
        foreach ($test->getVariantDraftIds() as $draftId) {
            $draft = Entry::find()->draftId($draftId)->siteId($test->siteId)->status(null)->one();
            if ($draft && !in_array($draftId, $heldIds, true)) {
                // An ended test's, a regular draft now: not merged, but what the page removed and it still uses
                // is kept for it, or Craft deletes that for good a month later, before it's published (R19-V5)
                $this->settleRemovedBlocks($draft);
            } elseif ($draft) {
                // Covers every site; Craft only does this itself when someone opens the draft
                $this->mergePageInto($draft, $isInFull);
                $isMerged = true;
            }
        }

        return $isMerged;
    }

    /**
     * A field of nested entries (Matrix, CKEditor) the variant changed on one site counts as changed on every site
     * its entries are shared with, at every level. The entries' order is one for all those sites, but Craft records
     * the change on the site it was made on only, and its merge starts with the draft's other sites: on one where
     * the field wasn't changed it copies the page's entries in the page's order, so a variant that reordered blocks
     * (on the test's site) got the page's order back at the page's next save (R17-JB-F1). Plain Craft drafts lose
     * a reorder the same way when they're opened after the page changed.
     */
    private function shareChangedNestedFields(int $elementId, int $depth = 0): void
    {
        if ($depth > 10) {
            return;
        }
        $rows = (new Query())->from(Table::CHANGEDFIELDS)->where(['elementId' => $elementId])->all();
        $fields = Craft::$app->getFields();
        foreach ($rows as $row) {
            $field = $fields->getFieldById((int) $row['fieldId']);
            $manager = $field ? NestedElements::managerOf($field) : null;
            if ($manager === null) {
                continue;
            }
            // (any element: an entry, or a content block with a Matrix field in it, R19-V3)
            $owner = Craft::$app->getElements()->getElementById($elementId, null, (int) $row['siteId'], [
                'drafts' => null,
                'provisionalDrafts' => null,
                'status' => null,
            ]);
            if ($owner === null) {
                continue;
            }
            foreach ($manager->getSupportedSiteIds($owner) as $siteId) {
                if ((int) $siteId === (int) $row['siteId']) {
                    continue;
                }
                Db::upsert(Table::CHANGEDFIELDS, array_merge($row, ['siteId' => (int) $siteId]), false, [], false);
            }
        }

        // The draft's own copies of blocks, whose fields can hold blocks too
        $copies = (new Query())
            ->select(['o.elementId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $elementId])
            ->andWhere(['not', ['e.canonicalId' => null]])
            ->column();
        foreach ($copies as $copyId) {
            $this->shareChangedNestedFields((int) $copyId, $depth + 1);
        }
    }

    /**
     * The places of the draft's blocks, and of the blocks inside its own copies of blocks (at any depth: R18-V5), per
     * field: [ownerId][fieldId][elementId] => sortOrder
     *
     * @return array<int, array<int, array<int, int>>>
     */
    private function blockOrder(int $draftId): array
    {
        $order = [];
        $owners = [$draftId];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $rows = [];
            foreach (NestedElements::tables() as $table) {
                array_push($rows, ...(new Query())
                    ->select(['o.ownerId', 'o.elementId', 'o.sortOrder', 'e.fieldId', 'e.primaryOwnerId'])
                    ->from(['o' => Table::ELEMENTS_OWNERS])
                    ->innerJoin(['e' => $table], '[[e.id]] = [[o.elementId]]')
                    ->where(['o.ownerId' => $owners])
                    ->all());
            }
            $owners = [];
            foreach ($rows as $row) {
                $ownerId = (int) $row['ownerId'];
                $id = (int) $row['elementId'];
                $order[$ownerId][(int) $row['fieldId']][$id] = (int) $row['sortOrder'];
                // (a block shared with the page has the page's order inside it)
                if ((int) $row['primaryOwnerId'] === $ownerId && !isset($order[$id])) {
                    $owners[] = $id;
                }
            }
        }

        return $order;
    }

    /**
     * Blocks the page got during the test and the variant has removed since. Craft's merge gives a draft every block of
     * the page that's newer than the draft, each time: one the variant removed came back at the page's next save, and
     * when the variant was published, as that merges too (R21-E-F4).
     *
     * Not what a variant last changed on 1.9.0 or earlier lacks: there, a block the page got while the draft was open
     * in a tab was dropped by the tab's next save, and nobody removed it (R22-JU-1). Those come back, as they did then.
     * Nor what it may never have got at all, see RequiredBlocks::wereSkipped().
     *
     * But also those that the variant has its own version of, if that has lost its link with the page's (R44-E-1). The
     * merge after the update gave them to variants that had been right until then: they showed them twice (R45-U1-2).
     *
     * @return array<int, int[]> Block IDs by the ID of the draft, or of the draft's copy of a block they were in
     */
    private function blocksDraftRemoved(int $draftId): array
    {
        $updatedAt = UpdateTime::of110();
        $removed = [];
        $owners = [$draftId];
        $mergedAt = [];
        $seen = [];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $seen += array_flip($owners);
            $rows = (new Query())
                ->select(['id', 'canonicalId', 'dateCreated', 'dateLastMerged'])
                ->from(Table::ELEMENTS)
                ->where(['id' => $owners])
                ->andWhere(['not', ['canonicalId' => null]])
                ->all();
            $next = [];
            foreach ($rows as $owner) {
                $ownerId = (int) $owner['id'];
                // (Craft forgets when the page was last merged into the draft's copy of a block once that's saved in
                // its slideout. It's merged along with what it's in, R44-O-5)
                $merged = $owner['dateLastMerged'] ?? $mergedAt[$ownerId] ?? null;
                // What the draft has, as the page's own block or as its copy of it. (Not what was typed in a block's
                // slideout and never saved: Craft keeps that when the block is taken out, R44-O-7)
                $has = [];
                $hasNewOnes = false;
                $own = (new Query())
                    ->select(['e.id', 'e.canonicalId', 'onPage' => 'page.ownerId'])
                    ->from(['o' => Table::ELEMENTS_OWNERS])
                    ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                    ->leftJoin(
                        ['page' => Table::ELEMENTS_OWNERS],
                        ['and', '[[page.elementId]] = [[o.elementId]]', ['page.ownerId' => (int) $owner['canonicalId']]]
                    )
                    ->where(['o.ownerId' => $ownerId, 'e.draftId' => null])
                    ->all();
                foreach ($own as $row) {
                    $has[(int) $row['id']] = $has[(int) ($row['canonicalId'] ?? $row['id'])] = true;
                    $hasNewOnes = $hasNewOnes || ($row['canonicalId'] === null && $row['onPage'] === null);
                    if ($row['canonicalId'] !== null && !isset($seen[(int) $row['id']])) {
                        $next[] = (int) $row['id'];
                        $mergedAt[(int) $row['id']] = $merged;
                    }
                }
                if ($merged === null) {
                    continue; // It never got any of the page's later blocks
                }
                if ($hasNewOnes) {
                    $pagesId = (int) $owner['canonicalId'];
                    $twice = VariantRepairsService::blocksWithOwnVersions($ownerId, $pagesId, $merged);
                    $missing = array_filter($twice, fn(int $id) => !isset($has[$id]));
                    $removed += $missing === [] ? [] : [$ownerId => $missing];
                }
                // When the draft last changed each field's blocks itself: one added after that isn't one it removed
                $changedAt = (new Query())
                    ->select(['fieldId', 'at' => 'MAX([[dateUpdated]])'])
                    ->from(Table::CHANGEDFIELDS)
                    ->where(['elementId' => $ownerId])
                    ->groupBy(['fieldId'])
                    ->pairs();
                $changedAt = array_filter($changedAt, fn(string $at) => $updatedAt === null || $at >= $updatedAt);
                foreach ($changedAt === [] ? [] : NestedElements::tables() as $table) {
                    $blocks = (new Query())
                        ->select(['e.id', 'n.fieldId', 'e.dateCreated'])
                        ->from(['o' => Table::ELEMENTS_OWNERS])
                        ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                        ->innerJoin(['n' => $table], '[[n.id]] = [[e.id]]')
                        ->where([
                            'o.ownerId' => (int) $owner['canonicalId'],
                            'e.draftId' => null,
                            'e.dateDeleted' => null,
                            'n.fieldId' => array_keys($changedAt),
                        ])
                        ->andWhere(['>', 'e.dateCreated', $owner['dateCreated']])
                        ->andWhere(['<=', 'e.dateCreated', $merged])
                        ->all();
                    foreach ($blocks as $block) {
                        [$id, $fieldId] = [(int) $block['id'], (int) $block['fieldId']];
                        $isMissing = !isset($has[$id]) && $changedAt[$fieldId] >= $block['dateCreated'];
                        $since = min($changedAt[$fieldId], $merged);
                        if ($isMissing && !RequiredBlocks::wereSkipped($ownerId, $fieldId, $since)) {
                            $removed[$ownerId][] = $id;
                        }
                    }
                }
            }
            $owners = $next;
        }

        return $removed;
    }

    /**
     * When the page removes a block, Craft's merge gives the draft's next block the removed one's place; a copy the
     * variant kept still has it, so the two tied and their order on the page was a toss-up (R16-N4). Ties are
     * broken by the order before the merge, and the field renumbered.
     *
     * @param array<int, array<int, array<int, int>>> $before
     */
    private function untieBlockOrder(int $draftId, array $before): void
    {
        foreach ($this->blockOrder($draftId) as $ownerId => $fields) {
            foreach ($fields as $fieldId => $places) {
                if (count(array_unique($places)) === count($places)) {
                    continue;
                }
                $previous = $before[$ownerId][$fieldId] ?? [];
                foreach (self::groupBySite(array_keys($places)) as $ids) {
                    $theirPlaces = array_intersect_key($places, array_flip($ids));
                    if (count(array_unique($theirPlaces)) === count($theirPlaces)) {
                        continue;
                    }
                    usort($ids, fn(int $a, int $b) => [$places[$a], $previous[$a] ?? PHP_INT_MAX, $a]
                        <=> [$places[$b], $previous[$b] ?? PHP_INT_MAX, $b]);
                    foreach ($ids as $i => $id) {
                        if ($places[$id] !== $i + 1) {
                            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $i + 1], [
                                'elementId' => $id,
                                'ownerId' => $ownerId,
                            ], [], false);
                        }
                    }
                }
            }
        }
    }

    /**
     * A field whose blocks aren't shared between sites has each site's own, numbered from 1 on each: two on
     * different sites with the same place aren't a tie, and renumbering them together moved blocks (R20-V2). Blocks
     * that are on a site together, or with a block they both share a site with, are one group.
     *
     * @param int[] $ids
     * @return array<int[]>
     */
    private static function groupBySite(array $ids): array
    {
        $rows = (new Query())
            ->select(['elementId', 'siteId'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $ids])
            ->all();
        $sitesOf = array_fill_keys($ids, []);
        foreach ($rows as $row) {
            $sitesOf[(int) $row['elementId']][(int) $row['siteId']] = true;
        }
        $groups = [];
        foreach ($sitesOf as $id => $sites) {
            $group = [[$id], $sites];
            foreach ($groups as $i => [$otherIds, $otherSites]) {
                if (array_intersect_key($otherSites, $sites) !== []) {
                    $group = [[...$otherIds, ...$group[0]], $group[1] + $otherSites];
                    unset($groups[$i]);
                }
            }
            $groups[] = $group;
        }

        return array_column($groups, 0);
    }

    /**
     * Blocks (nested entries) the page removed: Craft's merge removes the draft's own copy of one too, unless the
     * copy was saved more than once (its dates differ). A draft gets its own copy of a page's block when it edits
     * it, in one save, so a block the variant edited was removed from it (R13 J3). Whether the draft changed the
     * block is what Craft records against the copy, so the copy's dates are set from that: kept when the variant
     * edited it or anything in it, removed when it didn't (as the README says).
     *
     * Opening a card and saving it as it was isn't a change. Up to 1.11.0 it was, before Craft 5.12.6 (R44-O-20).
     * Someone may like that the variant still has such a block, so that's for those the page has deleted since.
     *
     * An entry in a rich text (CKEditor) that the variant edited is kept too: the text is the variant's, with what's in
     * it. When a text is edited in a slideout, Craft gives the variant its own copy of every entry in it. What the page
     * took out of its own text was deleted there too, and gone for good a month later (R44-O-15). For the entries that
     * the variant shares: see keepEntriesInText().
     *
     * @param int[] $copyIds
     * @return int[] The copies of removed blocks that are kept
     */
    public function settleDates(array $copyIds): array
    {
        $copies = $copyIds === [] ? [] : (new Query())
            ->select(['e.id', 'e.dateCreated', 'e.dateUpdated', 'blockDeleted' => 'c.dateDeleted'])
            ->from(['e' => Table::ELEMENTS])
            ->innerJoin(['c' => Table::ELEMENTS], '[[c.id]] = [[e.canonicalId]]')
            ->where(['e.id' => $copyIds, 'e.dateDeleted' => null])
            ->andWhere(['not', ['c.dateDeleted' => null]])
            ->all();
        $inText = NestedElements::amongChangedText(array_map('intval', array_column($copies, 'id')));
        $updatedAt = $copies === [] ? null : UpdateTime::of1111();
        $keptIds = [];
        foreach ($copies as $copy) {
            $id = (int) $copy['id'];
            $edited = in_array($id, $inText, true) || self::staysInVariant($id, $copy['blockDeleted'], $updatedAt);
            $created = new \DateTime((string) $copy['dateCreated'], new \DateTimeZone('UTC'));
            $updated = new \DateTime((string) $copy['dateUpdated'], new \DateTimeZone('UTC'));
            if ($edited !== ($updated != $created)) {
                $date = $edited ? (clone $created)->modify('+1 second') : $created;
                Db::update(Table::ELEMENTS, ['dateUpdated' => $date->format('Y-m-d H:i:s')], ['id' => $id], [], false);
            }
            if ($edited) {
                $keptIds[] = $id;
            }
        }

        return $keptIds;
    }

    /**
     * Whether a variant's own copy of a block stays there although the page has deleted the block, see settleDates()
     *
     * @param string $blockDeleted When the page did
     * @param string|null $updatedAt See UpdateTime::of1111()
     */
    private static function staysInVariant(int $copyId, string $blockDeleted, ?string $updatedAt): bool
    {
        return NestedElements::isChanged($copyId, $updatedAt === null || $blockDeleted < $updatedAt);
    }

    /** Whether an element is a variant's own copy of a block, or of one inside it */
    private function isCopyInVariant(ElementInterface $element): bool
    {
        return $element instanceof NestedElementInterface
            && !$element->getIsCanonical()
            && !$element->getIsDraft()
            && !$element->getIsRevision()
            && ABTestCraft::getInstance()->variantBlocks->pageOfVariantWith((int) $element->id) !== null;
    }

    /**
     * A variant's own copy of a block was deleted. If the page had deleted the block before, and nobody has changed the
     * copy in the variant, it went with the page's: that was merged into it last, after everything else. The date of
     * the copy's last merge says so from now on.
     */
    private function noteDeletedCopy(ElementInterface $copy): void
    {
        if ($copy->hardDelete || $copy->getIsCanonical() || !$this->hasDraftTests()) {
            return;
        }
        $id = (int) $copy->id;
        $blockDeleted = (new Query())
            ->select(['dateDeleted'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $copy->getCanonicalId()])
            ->scalar();
        if (
            $blockDeleted
            && !self::staysInVariant($id, $blockDeleted, UpdateTime::of1111())
            && $this->isCopyInVariant($copy)
        ) {
            $date = Db::prepareDateForDb(new \DateTime('+1 second'));
            Db::update(Table::ELEMENTS, ['dateLastMerged' => $date], ['id' => $id], [], false);
        }
    }

    /**
     * A block the page had deleted can come back: someone reverts the page, or saves their own draft of it, in which
     * they've changed the block. A variant's own copy, which had been deleted along with it, stayed deleted, as if the
     * variant had removed it. Publishing the variant deleted the block from the page again (R44-O-9).
     *
     * @param int[] $copyIds The variant's, in their order, a block before those inside it
     */
    public function bringBackCopies(array $copyIds): void
    {
        $deletedAt = self::copiesLostAmong($copyIds);
        if ($deletedAt === []) {
            return;
        }
        $ownerIds = [];
        $rows = (new Query())->from(Table::ELEMENTS_OWNERS)->where(['elementId' => array_keys($deletedAt)])->all();
        foreach ($rows as $row) {
            $ownerIds[(int) $row['elementId']][] = (int) $row['ownerId'];
        }
        // (the last one that was deleted comes first: the others were gone already when it had its place)
        $ids = array_intersect($copyIds, array_keys($deletedAt));
        usort($ids, fn(int $a, int $b) => $deletedAt[$b] <=> $deletedAt[$a]);
        $repairs = ABTestCraft::getInstance()->variantRepairs;
        foreach ($ids as $id) {
            // (one that can't be brought back doesn't keep the page's other changes from the variant)
            FailOpen::run("Bringing back block {$id}", fn() => $repairs->bringBack($id, $ownerIds[$id] ?? []));
        }
    }

    /**
     * @param int[] $copyIds
     * @return array<int, string> Those that the variant should have, but were deleted along with the page's block: that
     *     one is back, or (up to 1.11.0, see settleDates()) the variant's own text still has them. By ID, when that was
     */
    private static function copiesLostAmong(array $copyIds): array
    {
        $deleted = (new Query())
            ->select([
                'copy.id', 'copy.dateDeleted', 'copy.dateLastMerged', 'copy.deletedWithOwner',
                'blockDeleted' => 'block.dateDeleted',
            ])
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[copy.canonicalId]]')
            ->where(['copy.id' => $copyIds])
            ->andWhere(['not', ['copy.dateDeleted' => null]])
            ->indexBy('id')
            ->all();
        // (not in a block that the variant has removed)
        $byItself = array_filter($deleted, fn(array $copy) => !$copy['deletedWithOwner']);
        $inText = NestedElements::amongChangedText(array_keys($byItself));
        $lost = array_filter($deleted, fn(array $copy) => in_array((int) $copy['id'], $inText, true)
            || ($copy['blockDeleted'] === null && $copy['dateLastMerged'] > $copy['dateDeleted']));

        return array_column($lost, 'dateDeleted', 'id');
    }

    /**
     * Before a merge, for every block of the draft's: see settleDates(). Also lets a copy merged in the same second as
     * the page's block was saved get that save.
     *
     * @return array{0: int[], 1: int[]} The page's blocks that changed since they were merged into the draft's copies,
     *     and the blocks they're in; and those of the copies that Craft's merge won't get to, see mergeApart()
     */
    private function settleRemovedBlocks(Entry $draft): array
    {
        if (!$draft->id) {
            return [[], []];
        }
        // The draft's own blocks, and the blocks inside those, at any depth (R14-M1: a block inside a block the
        // variant edited is the copy's, not the draft's)
        $canonicalIds = [(int) $draft->id => (int) $draft->getCanonicalId()];
        $owners = [(int) $draft->id];
        $seen = [];
        $ownerOf = [];
        $changed = [];
        [$apart, $merged] = [[], [(int) $draft->id => true]];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $rows = (new Query())
                ->select([
                    'e.id', 'o.ownerId', 'e.dateCreated', 'e.dateLastMerged',
                    'canonicalDeleted' => 'c.dateDeleted', 'hasCanonical' => 'c.id',
                    'canonicalUpdated' => 'c.dateUpdated', 'e.canonicalId',
                ])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->leftJoin(['c' => Table::ELEMENTS], '[[c.id]] = [[e.canonicalId]]')
                ->where(['o.ownerId' => $owners, 'e.dateDeleted' => null])
                ->andWhere(NestedElements::NOT_OF_A_COPY)
                ->all();
            $owners = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $owners[] = $id;
                if ($row['hasCanonical'] !== null) {
                    $canonicalIds[$id] = (int) $row['canonicalId'];
                    $ownerOf[$id] = $ownerId = (int) $row['ownerId'];
                    if ($row['canonicalUpdated'] >= ($row['dateLastMerged'] ?? $row['dateCreated'])) {
                        $changed[] = $id;
                        if ($row['canonicalDeleted'] === null && !isset($merged[$ownerId])) {
                            $apart[$id] = $ownerId;
                        }
                        $merged[$id] = true;
                    }
                }
                if (
                    $row['hasCanonical'] !== null && $row['canonicalDeleted'] === null
                    && $row['dateLastMerged'] !== null && $row['dateLastMerged'] === $row['canonicalUpdated']
                ) {
                    // Merged in the same second as the page's block was last saved: Craft takes it as up to date,
                    // and a second save of the page in that second never reached the copy (R15-M2). Merging again
                    // is harmless: Craft only copies what the copy didn't change itself.
                    $earlier = (new \DateTime((string) $row['dateLastMerged'], new \DateTimeZone('UTC')))
                        ->modify('-1 second');
                    Db::update(
                        Table::ELEMENTS,
                        ['dateLastMerged' => $earlier->format('Y-m-d H:i:s')],
                        ['id' => $id],
                        [],
                        false
                    );
                }
            }
        }
        $lostIds = $this->emptiedGroups(array_keys(array_diff_key($seen, $ownerOf)));
        $isKept = array_fill_keys([...$this->settleDates(array_keys($ownerOf)), ...$lostIds], true);
        // (with the copies inside, whether anyone has changed those or not: they can share entries in a text, R44-O-16)
        foreach ($ownerOf as $id => $ownerId) {
            $isKept += isset($isKept[$ownerId]) ? [$id => true] : [];
        }
        foreach (array_keys($isKept) as $id) {
            $this->keepBlocksInsideCopy($id);
        }
        $this->keepEntriesInText($canonicalIds);

        $changedCanonicalIds = [];
        foreach ($changed as $id) {
            for ($depth = 0; isset($ownerOf[$id]) && $depth < 10; $depth++) {
                $changedCanonicalIds[$canonicalIds[$id]] = true;
                $id = $ownerOf[$id];
            }
        }

        // (Not those in a block of the page's that the draft shares: that's what someone has typed there and not saved.
        // Their form still has the rest as it was. Sending that after a merge counted as changing it back, and a block
        // that a colleague had hidden showed on the page again)
        $isDrafts = fn(int $ownerId) => NestedElements::outermost($ownerId)['isInDraft'] ?? false;

        return [array_keys($changedCanonicalIds), array_keys(array_filter($apart, $isDrafts))];
    }

    /**
     * A variant's own group can have lost its link with the page's (R44-E-1), and still share the blocks inside that
     * the variant hasn't changed. Craft deletes those with the page's group, but the variant keeps its own
     *
     * @param int[] $ids Blocks in a draft that are copies of nothing: its own, and those it shares with the page
     * @return int[] The draft's own that lack blocks because of that
     */
    private function emptiedGroups(array $ids): array
    {
        $emptied = $ids === [] ? [] : (new Query())
            ->select(['o.ownerId'])
            ->distinct()
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $ids, 'e.deletedWithOwner' => true])
            ->andWhere(['not', ['e.dateDeleted' => null]])
            ->column();

        return array_values(array_filter(
            array_map('intval', $emptied),
            fn(int $id) => NestedElements::outermost($id)['isInDraft'] ?? false
        ));
    }

    /**
     * An entry in a rich text (CKEditor) field that the page removed and the variant's own text still has: the text
     * stays the variant's, but Craft deleted the entry for good a month later, and it was gone from the running
     * variant, or from the page once published (R19-V2). It's brought back as the variant's own, and goes back to
     * the page (deleted, as it was) when the variant is published or deleted.
     *
     * @param array<int, int> $canonicalIds The draft and its own copies of blocks => what each is a copy of
     */
    private function keepEntriesInText(array $canonicalIds): void
    {
        foreach (NestedElements::inChangedText(array_keys($canonicalIds)) as $ownerId => $idsByField) {
            foreach ($idsByField as $fieldId => $idsInText) {
                $ids = (new Query())
                    ->select(['e.id'])
                    ->from(['e' => Table::ENTRIES])
                    ->innerJoin(['el' => Table::ELEMENTS], '[[el.id]] = [[e.id]]')
                    ->where([
                        'e.id' => $idsInText,
                        'e.fieldId' => $fieldId,
                        'e.primaryOwnerId' => $canonicalIds[$ownerId],
                    ])
                    ->andWhere(['not', ['el.dateDeleted' => null]])
                    ->column();
                foreach ($ids as $id) {
                    $this->keepEntryInText((int) $id, $ownerId, $canonicalIds[$ownerId]);
                }
            }
        }
    }

    private function keepEntryInText(int $id, int $ownerId, int $canonicalId): void
    {
        // With the blocks inside it, which Craft deleted with it
        $restored = [$id];
        $owners = [$id];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $inside = [];
            foreach (NestedElements::tables() as $table) {
                array_push($inside, ...(new Query())
                    ->select(['n.id'])
                    ->from(['n' => $table])
                    ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[n.id]]')
                    ->where(['n.primaryOwnerId' => $owners, 'e.deletedWithOwner' => true, 'e.revisionId' => null])
                    ->andWhere(['not', ['e.dateDeleted' => null]])
                    ->column());
            }
            $owners = array_map('intval', $inside);
            array_push($restored, ...$owners);
        }

        $place = (new Query())
            ->select(['sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $id, 'ownerId' => $canonicalId])
            ->scalar();
        Db::update(Table::ENTRIES, ['primaryOwnerId' => $ownerId], ['id' => $id], [], false);
        $row = ['elementId' => $id, 'ownerId' => $ownerId, 'sortOrder' => (int) ($place ?: 1)];
        Db::upsert(Table::ELEMENTS_OWNERS, $row, false, [], false);
        Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => $canonicalId]);
        Db::update(
            Table::ELEMENTS,
            ['dateDeleted' => null, 'deletedWithOwner' => null],
            ['id' => $restored],
            [],
            false
        );
        $this->recordKept($ownerId, [(string) $id => $canonicalId], $restored);
        Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
    }

    /**
     * Record what was brought back for a copy (or draft) the variant keeps, and the owner each had
     *
     * @param array<int|string, int> $previousOwners
     * @param int[] $restoredIds
     */
    private function recordKept(int $copyId, array $previousOwners, array $restoredIds): void
    {
        $this->updateKeptBlocks(function (array $kept) use ($copyId, $previousOwners, $restoredIds) {
            $entry = $kept[(string) $copyId] ?? ['owners' => [], 'restored' => []];
            $entry['owners'] = $previousOwners + $entry['owners'];
            $entry['restored'] = array_values(array_unique(array_merge($entry['restored'], $restoredIds)));
            $kept[(string) $copyId] = $entry;

            return $kept;
        });
    }

    /**
     * State key: the blocks brought back inside each copy the variant kept, with the owner each had (R16-N1)
     */
    public const KEPT_BLOCKS_KEY = 'keptBlocks';

    /** @var array<int|string, array{owners: array<int|string, int>, restored: int[]}>|null */
    private ?array $keptBlocks = null;

    private float $keptBlocksReadAt = 0.0;

    /**
     * A copy the variant keeps shares the blocks inside it that the variant didn't edit with the page's block, and
     * Craft deleted those with the page's block: they're brought back, owned by the copy, at any depth. Otherwise
     * the variant kept an empty or partial group, and publishing put it on the page (R15-M1). Craft does the same
     * for a revision's blocks when their owner is deleted. Entries, addresses and content blocks alike (R16-N2).
     * Not those deleted before the copy was made: it never had them, only a place for them.
     *
     * What each had as its owner is recorded: when the copy is deleted (the draft published or deleted), they go
     * back to the page's block, as Craft left them, so the page's revisions keep them (R16-N1).
     */
    private function keepBlocksInsideCopy(int $copyId): void
    {
        $createdAt = (new Query())->select(['dateCreated'])->from(Table::ELEMENTS)->where(['id' => $copyId])->scalar();
        $owners = [$copyId];
        $previousOwners = [];
        $restoredIds = [];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $rows = (new Query())
                ->select(['o.elementId', 'o.ownerId'])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->where(['o.ownerId' => $owners, 'e.deletedWithOwner' => true])
                ->andWhere(['>=', 'e.dateDeleted', $createdAt])
                ->all();
            $owners = [];
            if ($rows === []) {
                break;
            }
            $ownerOf = array_column($rows, 'ownerId', 'elementId');
            $found = NestedElements::primaryOwners(array_map('intval', array_keys($ownerOf)));
            foreach ($found as $id => [$table, $primaryOwnerId]) {
                // Its owner was the page's deleted block: the copy (or a block brought back inside it) owns it now
                $primaryDeleted = $primaryOwnerId === null || (new Query())
                    ->from(Table::ELEMENTS)
                    ->where(['id' => $primaryOwnerId])
                    ->andWhere(['not', ['dateDeleted' => null]])
                    ->exists();
                if ($primaryDeleted && $primaryOwnerId !== (int) $ownerOf[$id]) {
                    if ($primaryOwnerId !== null) {
                        $previousOwners[(string) $id] = $primaryOwnerId;
                    }
                    Db::update($table, ['primaryOwnerId' => (int) $ownerOf[$id]], ['id' => $id], [], false);
                }
                $owners[] = $id;
            }
            if ($owners !== []) {
                $restored = ['dateDeleted' => null, 'deletedWithOwner' => null];
                Db::update(Table::ELEMENTS, $restored, ['id' => $owners], [], false);
                array_push($restoredIds, ...$owners);
            }
        }
        if ($restoredIds === []) {
            // Nothing brought back: no need to clear every entry cache on the site (R16-N5)
            return;
        }

        $this->recordKept($copyId, $previousOwners, $restoredIds);
        Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
    }

    /**
     * A copy the variant kept is being deleted (the draft published or deleted, or the variant removed it): the
     * blocks brought back inside it go back to the page's block, and are deleted with it again if it still is.
     * Otherwise Craft deleted them with the copy for good, and with them their place in the page's revisions: a
     * revision from before the test came back with an empty group (R16-N1).
     */
    private function giveBackKeptBlocks(int $copyId): void
    {
        $entry = null;
        $this->updateKeptBlocks(function (array $kept) use ($copyId, &$entry) {
            $entry = $kept[(string) $copyId] ?? null;
            unset($kept[(string) $copyId]);

            return $kept;
        });
        if ($entry === null) {
            return;
        }

        $owners = array_map('intval', $entry['owners']);
        $existing = array_map('intval', (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['id' => array_values($owners)])
            ->column());
        foreach (NestedElements::primaryOwners(array_map('intval', array_keys($owners))) as $id => [$table]) {
            if (in_array($owners[(string) $id], $existing, true)) {
                Db::update($table, ['primaryOwnerId' => $owners[(string) $id]], ['id' => $id], [], false);
            }
        }
        // In the order they were brought back, so a block's owner is settled before the blocks inside it
        $now = Db::prepareDateForDb(new \DateTime());
        $othersCopies = [];
        $handedOver = [];
        foreach (array_map('intval', $entry['restored']) as $id) {
            $primary = NestedElements::primaryOwners([$id])[$id][1] ?? null;
            if ($primary === null) {
                continue;
            }
            if (isset($handedOver[$primary])) {
                // Inside one another variant has now: recorded as that one's too
                $handedOver[$id] = $handedOver[$primary];
                $this->recordKept($handedOver[$id], [], [$id]);
                continue;
            }
            $ownerDeleted = (new Query())
                ->from(Table::ELEMENTS)
                ->where(['id' => $primary])
                ->andWhere(['not', ['dateDeleted' => null]])
                ->exists();
            $listed = $ownerDeleted || $primary === $copyId || (new Query())
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['elementId' => $id, 'ownerId' => $primary])
                ->exists();
            if (!$listed) {
                // The page (or its block, back on the page as the variant was published) has others in its place:
                // the old one is another variant's if one has it, or it's deleted, as a block the page removed is.
                // Left as it was, in no page, Craft's clean-up deleted it at once, and with it the copies in the
                // page's revisions (R19-V1)
                $otherId = $this->otherCopiesWith($id, $copyId)[0] ?? null;
                if ($otherId !== null) {
                    $this->handOver($id, $otherId, $primary);
                    $handedOver[$id] = $otherId;
                } else {
                    $row = ['elementId' => $id, 'ownerId' => $primary, 'sortOrder' => 1];
                    Db::upsert(Table::ELEMENTS_OWNERS, $row, false, [], false);
                    $deleted = ['dateDeleted' => $now, 'deletedWithOwner' => null];
                    Db::update(Table::ELEMENTS, $deleted, ['id' => $id], [], false);
                }
                continue;
            }
            if ($ownerDeleted) {
                $deleted = ['dateDeleted' => $now, 'deletedWithOwner' => true];
                Db::update(Table::ELEMENTS, $deleted, ['id' => (int) $id], [], false);
            }
            if ($ownerDeleted || $primary === $copyId) {
                // Another variant that kept its copy of the same group has these blocks too
                foreach ($this->otherCopiesWith((int) $id, $copyId) as $otherId) {
                    $othersCopies[$otherId] = true;
                    if ($primary === $copyId) {
                        // The page's block is gone for good, so there's nothing to give it back to: it's the other's
                        $this->handOver((int) $id, $otherId);
                        break;
                    }
                }
            }
        }
        // They're brought back for that one, as they were for this one: its group was emptied (R18-V3)
        foreach (array_keys($othersCopies) as $otherId) {
            $this->keepBlocksInsideCopy($otherId);
        }
        Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
    }

    /**
     * The other blocks a block is in (variants' own copies of its owner), not revisions'
     *
     * @return int[]
     */
    private function otherCopiesWith(int $blockId, int $copyId): array
    {
        return array_map('intval', (new Query())
            ->select(['o.ownerId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.ownerId]]')
            ->where(['o.elementId' => $blockId, 'e.dateDeleted' => null, 'e.revisionId' => null])
            ->andWhere(['not', ['o.ownerId' => $copyId]])
            ->orderBy(['o.ownerId' => SORT_ASC])
            ->column());
    }

    /**
     * Make a brought back block another kept copy's, and record it as that one's (with the owner to give it back to)
     */
    private function handOver(int $blockId, int $copyId, ?int $previousOwner = null): void
    {
        $table = NestedElements::primaryOwners([$blockId])[$blockId][0] ?? null;
        if ($table === null) {
            return;
        }
        Db::update($table, ['primaryOwnerId' => $copyId], ['id' => $blockId], [], false);
        $this->recordKept($copyId, $previousOwner === null ? [] : [(string) $blockId => $previousOwner], [$blockId]);
    }

    /**
     * The page that an element is in, or that it is itself. Null if that's a draft or a copy, or in one
     */
    private static function pageOf(ElementInterface $element): ?ElementInterface
    {
        for ($depth = 0; $depth < 10 && !$element->getIsDerivative(); $depth++) {
            $owner = $element instanceof NestedElementInterface ? $element->getOwner() : null;
            if ($owner === null) {
                return $element;
            }
            $element = $owner;
        }

        return null;
    }

    /**
     * Publishing gives the page's blocks the places they have in the variant. Craft leaves out those the variant has
     * its own copies of, unless it has recorded a change to the field in the variant: before 5.9.7, that's every block
     * the page got during the test. If the page's editor had moved one of them since, the page ended up in an order
     * that neither it nor the variant had shown (R44-O-11).
     *
     * @param array<int|string, int|string> $newElementIds Each of the variant's blocks => the page's
     * @param ElementInterface $source The variant, or the block in it that these are inside of
     * @param ElementInterface $target The same on the page
     */
    private function placeAsInVariant(array $newElementIds, ElementInterface $source, ElementInterface $target): void
    {
        $page = $source;
        while ($page instanceof NestedElementInterface && ($owner = $page->getOwner()) !== null) {
            $page = $owner;
        }
        if (!$this->isVariantDraft((int) $page->draftId)) {
            return;
        }
        $blocks = (new Query())
            ->select(['o.elementId', 'o.sortOrder', 'e.canonicalId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $source->id, 'o.elementId' => array_keys($newElementIds)])
            ->all();
        $copies = array_filter(
            $blocks,
            fn(array $block) => (int) $block['canonicalId'] === (int) $newElementIds[$block['elementId']]
        );
        // (if it has left out all of them, they're in the page's order)
        foreach (count($copies) < count($blocks) ? $copies : [] as $copy) {
            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $copy['sortOrder']], [
                'elementId' => $copy['canonicalId'],
                'ownerId' => $target->id,
            ], [], false);
        }
    }

    /**
     * The revisions' (and drafts') copies of blocks brought back inside a copy the variant kept become copies of
     * the blocks published in their place (R17-V1), and another variant's copy of the group has the published ones
     * instead of the old ones: with both, publishing that variant too doubled the blocks (R19-V4)
     *
     * @param array<int|string, int|string> $newElementIds Each block's ID => its published copy's
     * @param int[] $publishing The variant's copy of the group, and the page's
     */
    private function pointCopiesAtPublishedBlocks(array $newElementIds, array $publishing): void
    {
        $restored = [];
        foreach ($this->keptBlocks() as $entry) {
            foreach ($entry['restored'] as $id) {
                $restored[(int) $id] = true;
            }
        }
        foreach ($newElementIds as $oldId => $newId) {
            if ((int) $oldId !== (int) $newId && isset($restored[(int) $oldId])) {
                $copy = ['canonicalId' => (int) $newId];
                Db::update(Table::ELEMENTS, $copy, ['canonicalId' => (int) $oldId], [], false);
                $this->replaceInOtherCopies((int) $oldId, (int) $newId, $publishing);
            }
        }
    }

    /**
     * @param int[] $publishing
     */
    private function replaceInOtherCopies(int $oldId, int $newId, array $publishing): void
    {
        // An entry in a rich text field is in the text by its ID, so the other variant keeps the old one
        $fieldId = (new Query())->select(['fieldId'])->from(Table::ENTRIES)->where(['id' => $oldId])->scalar();
        $field = $fieldId ? Craft::$app->getFields()->getFieldById((int) $fieldId) : null;
        if (is_a($field, 'craft\\ckeditor\\Field')) {
            return;
        }
        // As old as the block it replaces: Craft adds a page's newer blocks to a draft, also those it had removed
        $created = (new Query())->select(['dateCreated'])->from(Table::ELEMENTS)->where(['id' => $oldId])->scalar();
        Db::update(Table::ELEMENTS, ['dateCreated' => $created], ['id' => $newId], [], false);
        $others = array_diff($this->otherCopiesWith($oldId, $publishing[0]), $publishing);
        if ($others !== []) {
            $owners = ['elementId' => $oldId, 'ownerId' => array_values($others)];
            Db::update(Table::ELEMENTS_OWNERS, ['elementId' => $newId], $owners, [], false);
        }
    }

    /**
     * Whether a copy the variant kept has blocks brought back inside it (cheap: read once per request)
     */
    public function hasKeptBlocks(int $copyId): bool
    {
        return isset($this->keptBlocks()[(string) $copyId]);
    }

    /**
     * @return int[] The blocks brought back inside a copy the variant kept, at any depth
     */
    public function keptBlocksIn(int $copyId): array
    {
        return array_map('intval', $this->keptBlocks()[(string) $copyId]['restored'] ?? []);
    }

    /**
     * Read at most once a second (a delete asks about every element deleted), so a long-running process (a queue
     * worker) sees what other requests recorded since (R17-V3)
     *
     * @return array<int|string, array{owners: array<int|string, int>, restored: int[]}>
     */
    private function keptBlocks(): array
    {
        if ($this->keptBlocks === null || microtime(true) - $this->keptBlocksReadAt > 1) {
            $this->keptBlocks = $this->readKeptBlocks();
            $this->keptBlocksReadAt = microtime(true);
        }

        return $this->keptBlocks;
    }

    /**
     * @return array<int|string, array{owners: array<int|string, int>, restored: int[]}>
     */
    private function readKeptBlocks(): array
    {
        $value = json_decode((string) ABTestCraft::getInstance()->state->get(self::KEPT_BLOCKS_KEY), true);

        return is_array($value) ? $value : [];
    }

    /**
     * Change the record of kept blocks as it is now, one request at a time: each wrote back the whole record it had
     * read earlier, so a record saved by another request in between was lost, and with it that page's blocks at
     * publish or delete (R17-V3)
     *
     * @param callable(array): array $change
     */
    private function updateKeptBlocks(callable $change): void
    {
        $mutex = Craft::$app->getMutex();
        $lock = 'abtestcraft-kept-blocks';
        $locked = $mutex->acquire($lock, 15);
        try {
            $kept = $change($this->readKeptBlocks());
            ABTestCraft::getInstance()->state->set(self::KEPT_BLOCKS_KEY, (string) json_encode($kept));
            $this->keptBlocks = $kept;
            $this->keptBlocksReadAt = microtime(true);
        } finally {
            if ($locked) {
                $mutex->release($lock);
            }
        }
    }

    /**
     * After a page is reverted, or may have been. Craft doesn't record a revert's changes as new (it keeps the times
     * of the edits that were undone), so Craft's merge, which copies only what changed since a draft's last merge, can
     * leave a variant draft with the content the page was reverted away from. Every change the page has recorded is
     * marked as made now: the merge then brings the variant draft the page's current content, except where the draft
     * has its own edits.
     */
    private function markAllAsNewChanges(Entry $page): void
    {
        // The page's blocks too, at any depth: Craft's revert records only what each block's revision recorded, so a
        // block's text changed after the revision kept its old time, and the merge skipped it for a variant that has
        // its own copy of the block (R14-M2). Every Craft version.
        $ids = [(int) $page->id];
        $owners = $ids;
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $owners = array_values(array_diff(array_map('intval', (new Query())
                ->select(['o.elementId'])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->where(['o.ownerId' => $owners, 'e.dateDeleted' => null, 'e.draftId' => null, 'e.revisionId' => null])
                ->column()), $ids));
            $ids = array_merge($ids, $owners);
        }
        $now = Db::prepareDateForDb(new \DateTime());
        foreach (array_chunk($ids, 500) as $chunk) {
            Db::update(Table::CHANGEDATTRIBUTES, ['dateUpdated' => $now], ['elementId' => $chunk], [], false);
            Db::update(Table::CHANGEDFIELDS, ['dateUpdated' => $now], ['elementId' => $chunk], [], false);
        }

        // Craft's clean-up (`gc`) deletes a page's records while it has no drafts. Changes from before the test that
        // the revert undoes had none left to mark: the variant kept them, and publishing put them back (R21-E-F2).
        RecordedChanges::addAll([(int) $page->id]);

        // The revert's own save of the page already merged into the drafts' copies of its blocks, so Craft sees them
        // as up to date and skips them: they're marked as not merged since they were made
        $draftIds = [];
        foreach ($this->testsUsingDraftsOf((int) $page->id) as $test) {
            array_push($draftIds, ...$test->getHeldDraftIds());
        }
        $draftElementIds = $draftIds === [] ? [] : array_map('intval', (new Query())
            ->select(['id'])->from(Table::ELEMENTS)->where(['draftId' => $draftIds])->column());
        $owners = $draftElementIds;
        $copies = [];
        for ($depth = 0; $owners !== [] && $depth < 10; $depth++) {
            $rows = (new Query())
                ->select(['e.id', 'e.canonicalId'])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->where(['o.ownerId' => $owners, 'e.dateDeleted' => null])
                ->all();
            $owners = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if (isset($copies[$id])) {
                    continue;
                }
                $owners[] = $id;
                if ($row['canonicalId'] !== null) {
                    $copies[$id] = true;
                }
            }
        }
        // (after which nothing tells which of the page's blocks they had and removed)
        foreach ($draftElementIds as $draftId) {
            $this->noteRemovedBlocks($draftId);
        }
        foreach (array_chunk(array_keys($copies), 500) as $chunk) {
            Db::update(
                Table::ELEMENTS,
                ['dateLastMerged' => new Expression('[[dateCreated]]')],
                ['id' => $chunk],
                [],
                false
            );
        }
    }

    /**
     * A variant entry shown to everyone as the winner was edited. Blitz
     * doesn't refresh pages for a disabled entry (the usual variant), and the
     * original page's address shows this one (R13-B1).
     */
    private function refreshWinnerEntryPages(Entry $entry): void
    {
        if (!$entry->id || !$entry->getIsCanonical()) {
            return;
        }
        $testIds = (new Query())
            ->select(['testId'])
            ->distinct()
            ->from(VariantsService::TABLE)
            ->where(['entryId' => $entry->id])
            ->column();
        foreach ($testIds as $testId) {
            $test = ABTestCraft::getInstance()->tests->getTestById((int) $testId);
            if ($test && !$test->isDraftVariant() && $test->isServingWinner() && !$test->isTrashed()) {
                ABTestCraft::getInstance()->pageCache->clearTestPages($test);
            }
        }
    }

    private function handleVariantDraftSaved(Entry $draft): void
    {
        $test = $this->getLockingTest($draft);
        if (!$test) {
            return;
        }

        // Saved on another of the page's sites: its visitors see it only through fields that site shares with the
        // test's site (R17-JB-F2)
        $seen = (int) $draft->siteId === (int) $test->siteId
            || $this->sharedFieldNames($draft, (int) $test->siteId, true) !== [];
        $live = in_array($test->status, [Test::STATUS_RUNNING, Test::STATUS_PAUSED], true) && !$test->isTrashed();
        if ($seen && $live) {
            ABTestCraft::getInstance()->activity->recordVariantDraftEdit($test, $draft);
        }

        // Blitz doesn't refresh pages when a draft is saved
        if ($test->isServingWinner()) {
            ABTestCraft::getInstance()->pageCache->clearTestPages($test);
        }
    }

    /**
     * Blocks were deleted by their own button. If they're still the page's, a draft just doesn't have them any more:
     * Craft tells nobody of that. Its editor saves the draft right after, but only from 5.6.5 on. Before that, what
     * was made from a variant (`{% cache %}` blocks, pages kept ready, Blitz's) went on showing them.
     *
     * @param mixed $ownerIds What they were in: the draft, or a block in it
     */
    private function afterTakenOutOf(mixed $ownerIds): void
    {
        FailOpen::run('Telling that a draft has fewer blocks', function () use ($ownerIds): void {
            $elements = Craft::$app->getElements();
            foreach (array_filter((array) $ownerIds, 'is_numeric') as $id) {
                $owner = $elements->getElementById((int) $id, null, '*');
                if ($owner === null) {
                    continue;
                }
                $elements->invalidateCachesForElement($owner);
                $draft = ElementHelper::rootElement($owner);
                $test = $draft instanceof Entry ? $this->getLockingTest($draft) : null;
                if ($test?->isServingWinner()) {
                    ABTestCraft::getInstance()->pageCache->clearTestPages($test);
                }
            }
        });
    }

    /**
     * The fields of an entry (on its site) that it shares with another of its sites, as Craft propagates them: the
     * title and plain fields with the same translation key there (not translated per site), and fields of nested
     * entries (Matrix, CKEditor, Addresses) whose entries are also saved to that site. Saving it changes those on
     * $siteId too. With $changedOnly, only fields this save changed (before Craft marks them saved).
     *
     * @return string[] Their names
     */
    public function sharedFieldNames(Entry $entry, int $siteId, bool $changedOnly = false): array
    {
        if ((int) $entry->siteId === $siteId) {
            return [];
        }
        $there = clone $entry;
        $there->siteId = $siteId;
        $names = [];
        try {
            $type = $entry->getType();
            $titleKey = fn(Entry $on) => ElementHelper::translationKey(
                $on,
                $type->titleTranslationMethod,
                $type->titleTranslationKeyFormat,
            );
            if (
                $type->hasTitleField
                && (!$changedOnly || $entry->isAttributeDirty('title'))
                && $titleKey($entry) === $titleKey($there)
            ) {
                $names[] = Craft::t('app', 'Title');
            }
        } catch (\Throwable) {
        }
        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($changedOnly && !$entry->isFieldDirty($field->handle)) {
                continue;
            }
            try {
                $manager = NestedElements::managerOf($field);
                $shared = $manager !== null
                    ? in_array($siteId, $manager->getSupportedSiteIds($entry), true)
                    : $field->getTranslationKey($entry) === $field->getTranslationKey($there);
                if ($shared) {
                    $names[] = (string) ($field->layoutElement?->label() ?? $field->name);
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return array_values(array_unique($names));
    }

    // ========================================
    // Entry editor
    // ========================================

    /**
     * Fields where editing an existing item can change the original page at once: Matrix or Addresses as an element
     * index, as cards before Craft 5.5.1, and entries in CKEditor text before 5.5.0. Also where they're inside other
     * entries, with the entry types they're in: "Logos (Columns, Tabs)".
     *
     * Each entry type is looked at once. Following every way they can be nested takes minutes when a dozen can hold
     * each other (one Matrix field used on the page and in its own blocks), and names a field once for each.
     *
     * @return string[]
     */
    private function liveBlockFieldNames(Entry $draft): array
    {
        $version = Craft::$app->getVersion();
        $views = [Matrix::VIEW_MODE_INDEX];
        if (version_compare($version, '5.5.1', '<')) {
            $views[] = Matrix::VIEW_MODE_CARDS;
        }
        $isOldText = version_compare($version, '5.5.0', '<');

        $found = [];
        $seen = [];
        $labels = [];
        // Fields to look at, and the entry type ID they're in ('' for the page's own)
        $queue = [[$draft->getFieldLayout()?->getCustomFields() ?? [], '']];
        while ($queue !== []) {
            [$fields, $in] = array_shift($queue);
            foreach ($fields as $field) {
                if ($field instanceof \craft\fields\ContentBlock) {
                    $key = "block {$field->id} in $in";
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $queue[] = [$field->getFieldLayout()->getCustomFields(), $in];
                    }
                    continue;
                }
                $name = Craft::t('site', (string) $field->name);
                if ($field instanceof Addresses) {
                    if (in_array($field->viewMode, $views, true)) {
                        $found[$name][$in] = $in;
                    }
                    // All addresses share one layout. It can lead back to these same fields.
                    $labels['address'][$name] = $name;
                    if (!isset($seen['address'])) {
                        $seen['address'] = true;
                        $queue[] = [Craft::$app->getAddresses()->getFieldLayout()->getCustomFields(), 'address'];
                    }
                    continue;
                }
                $isMatrix = $field instanceof Matrix;
                if (!$isMatrix && !(is_a($field, 'craft\ckeditor\Field') && method_exists($field, 'getEntryTypes'))) {
                    continue;
                }
                $types = $field->getEntryTypes();
                if ($isMatrix ? in_array($field->viewMode, $views, true) : $isOldText && $types !== []) {
                    $found[$name][$in] = $in;
                }
                foreach ($types as $type) {
                    // The same type can have a different label in each field that allows it.
                    $label = Craft::t('site', (string) $type->name);
                    $labels[$type->id][$label] = $label;
                    if (!isset($seen[$type->id])) {
                        $seen[$type->id] = true;
                        $queue[] = [$type->getFieldLayout()->getCustomFields(), $type->id];
                    }
                }
            }
        }

        $names = [];
        foreach ($found as $name => $types) {
            // On the page itself: its name says enough
            if (isset($types[''])) {
                $names[] = (string) $name;
                continue;
            }
            $in = [];
            foreach ($types as $id) {
                $in += $labels[$id];
            }
            $names[] = $name . ' (' . implode(', ', $in) . ')';
        }

        return $names;
    }

    /**
     * What the entry editor says about tests: on a variant draft, on the
     * original page of a running or paused test, and on other drafts of it
     *
     * @return array{kind: string, test: Test}|null
     */
    public function getEditorContext(Entry $entry): ?array
    {
        // Not revisions, nor entries nested in a page (e.g. Matrix entries)
        if ($entry->getIsRevision() || $entry->fieldId !== null) {
            return null;
        }

        if ($entry->getIsDraft() && !$entry->isProvisionalDraft) {
            $test = $entry->draftId ? $this->getTestUsingDraft((int) $entry->draftId) : null;
            if ($test && $test->locksDraft((int) $entry->draftId)) {
                $variant = $test->getVariantByDraftId((int) $entry->draftId);

                // Opened on another of the page's sites: its visitors aren't in this test, but publishing the
                // variant publishes this site's version too (R16-J3-F1)
                $otherSite = (int) $entry->siteId !== (int) $test->siteId
                    ? Craft::$app->getSites()->getSiteById((int) $entry->siteId)
                    : null;

                return [
                    'kind' => 'variantDraft',
                    'test' => $test,
                    'openedWith' => OpenDraftForm::opened($entry),
                    'liveBlockFields' => $this->liveBlockFieldNames($entry),
                    'variantLabel' => $variant ? $test->getVersionLabel($variant->key) : 'Variant',
                    'otherSiteName' => $otherSite?->getName(),
                    // What saving here changes on the test's site too (R17-JB-F2)
                    'sharedFields' => $otherSite ? $this->sharedFieldNames($entry, (int) $test->siteId) : [],
                    'testSiteName' => $otherSite
                        ? Craft::$app->getSites()->getSiteById((int) $test->siteId)?->getName()
                        : null,
                ];
            }
        }

        $test = $this->getActiveTestForPage((int) $entry->getCanonicalId(), (int) $entry->siteId);
        if (!$test && (!$entry->getIsDraft() || $entry->isProvisionalDraft)) {
            // An ended test shows its winner here: what's saved on the page may not be what visitors see (R21-S3)
            $serving = ABTestCraft::getInstance()->tests
                ->getServingTestByControlEntryId((int) $entry->getCanonicalId(), (int) $entry->siteId);
            if ($serving !== null) {
                return ['kind' => 'servedOriginal', 'test' => $serving];
            }
        }
        if (!$test) {
            // Another entry used as a variant ("Use a different entry"), while visitors can see it
            if (!$entry->getIsDraft() || $entry->isProvisionalDraft) {
                $found = $this->getActiveTestForVariantEntry((int) $entry->getCanonicalId(), (int) $entry->siteId);
                if ($found !== null) {
                    return ['kind' => 'variantEntry', 'test' => $found[0], 'variantLabel' => $found[1]];
                }
            }
            return null;
        }

        $isOtherDraft = $entry->getIsDraft() && !$entry->isProvisionalDraft;

        return ['kind' => $isOtherDraft ? 'otherDraft' : 'original', 'test' => $test];
    }

    /**
     * A running or paused test on this page
     */
    public function getActiveTestForPage(int $entryId, int $siteId): ?Test
    {
        $id = TestRecord::find()
            ->select(['id'])
            ->where([
                'controlEntryId' => $entryId,
                'siteId' => $siteId,
                'status' => [Test::STATUS_RUNNING, Test::STATUS_PAUSED],
                'dateDeleted' => null,
            ])
            ->orderBy(['status' => SORT_DESC])
            ->scalar();

        return $id ? ABTestCraft::getInstance()->tests->getTestById((int) $id) : null;
    }

    /**
     * A running or paused test (or an ended one showing it to everyone) that
     * uses this entry as one of its variants, and that variant's name
     *
     * @return array{0: Test, 1: string}|null
     */
    public function getActiveTestForVariantEntry(int $entryId, int $siteId): ?array
    {
        $ids = array_unique(ABTestCraft::getInstance()->variants->getTestIdsByEntryId($entryId));
        foreach ($ids as $id) {
            $test = ABTestCraft::getInstance()->tests->getTestById((int) $id);
            if (!$test || $test->isDraftVariant() || (int) $test->siteId !== $siteId) {
                continue;
            }
            foreach ($test->getVariants() as $variant) {
                if ((int) $variant->entryId !== $entryId) {
                    continue;
                }
                $visible = in_array($test->status, [Test::STATUS_RUNNING, Test::STATUS_PAUSED], true)
                    || ($test->isServingWinner() && $test->winnerVariant === $variant->key);
                if ($visible) {
                    return [$test, $test->getVersionLabel($variant->key)];
                }
            }
        }

        return null;
    }

    /**
     * Craft adds a draft's name, notes and creator through this behavior
     */
    public static function draftBehavior(Entry $draft): ?DraftBehavior
    {
        $behavior = $draft->getBehavior('draft');

        return $behavior instanceof DraftBehavior ? $behavior : null;
    }

    private function currentUserId(): ?int
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return null;
        }
        $id = Craft::$app->getUser()->getId();

        return $id !== null ? (int) $id : null;
    }
}
