<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\RequiredBlocks;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use yii\db\Expression;

/**
 * Repairs what became of blocks (nested entries) of tested pages and their variants while they were edited in
 * slideouts, with Craft 5.5 to 5.12.5 and ABTestCraft 1.11.0 or earlier. It no longer happens (see
 * VariantBlocksService, and VariantDraftsService::dropFalseChanges()), but its traces stay.
 *
 * How it should be: a block of the page belongs to the page (or to the block it's in) and is a copy of nothing. The
 * variant shares it, until it changes it. Then it has its own copy instead, which belongs to the variant (or to its own
 * copy of the block it's in) and which Craft knows as a copy of the page's block. Of each block it has one.
 *
 * What there is instead:
 * - The variant's copy is the page's too, next to the block it's a copy of (R43-1). The page showed the block twice
 *   until it was edited again. Then Craft deleted the copy, and the variant lacked the block.
 * - The same, and the variant's editor has changed or deleted the copy since (R44-A). As it was the page's by then, the
 *   variant got a copy of that copy, or none.
 * - The variant's copy is a copy of nothing (R44-E-1), or of a block the page has replaced by a new one (R44-O-1): the
 *   variant no longer gets the page's changes to the block, or it got the page's block as well.
 * - A block of the page, inside another, belongs to the variant's copy of that (R44-S6): it has the variant's content,
 *   and was deleted from the page with the variant.
 *
 * @phpstan-type Block array{
 *     id: int,
 *     originalId: int|null,
 *     ownerId: int|null,
 *     place: int,
 *     created: string,
 *     merged: string|null,
 *     deleted: string|null,
 *     isDeletedWithOwner: bool
 * }
 */
class VariantRepairsService extends Component
{
    /** How long Craft may take to save the blocks of a field, see isInsteadOf() */
    private const SAVE_SECONDS = 30;

    /** State key: when variants were checked for what 1.11.0 and earlier did to them, see UpdateTime::of1111() */
    public const REPAIRED_KEY = 'variantsRepaired';

    /**
     * How long repairOnce() may look, as someone's page waits for it. It takes a few milliseconds for each page. With
     * millions of blocks it's half a second (Craft has no index on their owners on Postgres)
     */
    public float $secondsToLook = 2.0;

    /**
     * Once, in the first check after updating from 1.11.0 or earlier: a job for each page with something to repair,
     * instead of waiting for the page's next save
     */
    public function repairOnce(): void
    {
        $plugin = ABTestCraft::getInstance();
        if ($plugin->state->get(self::REPAIRED_KEY) !== null) {
            return;
        }
        $startedAt = microtime(true);
        foreach ($plugin->variantDrafts->pagesWithVariants() as $pageId) {
            // (the job looks itself. It also merges what the page changed in required fields)
            $needsJob = fn() => microtime(true) - $startedAt >= $this->secondsToLook
                || RequiredBlocks::areIn($pageId)
                || $this->nextRepair($pageId) !== null;
            if (FailOpen::run("Looking for blocks of page {$pageId} to repair", $needsJob, true)) {
                QueuedJobs::push(new UpdateVariantDraftsJob(['pageId' => $pageId]));
            }
        }
        $plugin->state->set(self::REPAIRED_KEY, (string) Db::prepareDateForDb(new \DateTime()));
    }

    /**
     * Repair the blocks of a tested page and of all its variants
     *
     * @return bool Whether there was something to repair. Maybe on the page too: copies of it in page caches are out
     *     of date
     */
    public function repairPage(int $pageId): bool
    {
        return $this->repairAll("page {$pageId}", fn(array $tried) => $this->nextRepair($pageId, $tried));
    }

    /**
     * Repair someone's own draft of a tested page, which is about to be saved to it. What they've changed in it that is
     * a copy of nothing would replace the page's block by a new one: a variant with its own copy of that showed both.
     *
     * @return bool Whether there was something to repair
     */
    public function repairDraft(Entry $draft): bool
    {
        return $this->repairAll("draft {$draft->draftId}", function (array $tried) use ($draft): ?array {
            $originalIds = NestedElements::copiesIn($draft);
            $blocks = self::blocksIn([...array_keys($originalIds), ...array_values($originalIds)]);
            foreach ($originalIds as $copyId => $originalId) {
                $repair = $this->nextLink($blocks[$originalId] ?? [], $copyId, $blocks[$copyId] ?? [], $tried);
                if ($repair !== null) {
                    return $repair;
                }
            }

            return null;
        });
    }

    /**
     * Bring a block back that was deleted, where it was
     *
     * @param int[] $ownerIds What it's in: variants, or copies of theirs
     */
    public function bringBack(int $id, array $ownerIds): void
    {
        Craft::$app->getDb()->transaction(function () use ($id, $ownerIds): void {
            foreach (self::blocksIn($ownerIds) as $ownerId => $theirs) {
                // (or else Craft has brought it back already, with the block that it's in)
                if (isset($theirs[$id]['deleted'])) {
                    self::makeRoomFor($theirs[$id], $ownerId, $theirs);
                }
            }
            self::restore($id);
        });
    }

    /**
     * @param string $where For the log
     * @param callable(array<int, true>): (array{int, \Closure}|null) $next See nextRepair()
     */
    private function repairAll(string $where, callable $next): bool
    {
        // One at a time, looking again after each: once a block is right, those inside it can be told apart
        $isRepaired = false;
        $tried = [];
        $look = function () use ($next, &$tried): ?array {
            return $next($tried);
        };
        while (($found = FailOpen::run("Looking for blocks of {$where} to repair", $look)) !== null) {
            [$id, $repair] = $found;
            $tried[$id] = true;
            // (failing, it doesn't keep the page's changes from the variant, or the variant from being published)
            $do = function () use ($id, $repair): bool {
                Craft::$app->getDb()->transaction($repair);
                Craft::info("ABTestCraft: Block {$id} is where it belongs again", __METHOD__);

                return true;
            };
            $isRepaired = FailOpen::run("Repairing block {$id} of {$where}", $do, false) || $isRepaired;
        }
        if ($isRepaired) {
            Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
        }

        return $isRepaired;
    }

    /**
     * @param array<int, true> $tried Blocks not to look at again
     * @return array{int, \Closure}|null A block, and what puts it right
     */
    private function nextRepair(int $pageId, array $tried = []): ?array
    {
        $places = $this->placesOf($pageId);
        $blocks = self::blocksIn(array_merge(array_keys($places), ...array_values($places)));
        $isThere = (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['id' => array_keys($places), 'dateDeleted' => null])
            ->indexBy('id')
            ->column();
        foreach ($places as $ownerId => $copyIds) {
            if (!isset($isThere[$ownerId])) {
                continue; // The page removed it: what the variant keeps of it is the variant's
            }
            $onPage = $blocks[$ownerId] ?? [];
            $inVariants = [];
            foreach ($copyIds as $copyId) {
                $inVariants[$copyId] = $blocks[$copyId] ?? [];
            }
            foreach (array_diff_key($onPage, $tried) as $id => $block) {
                $repair = $this->repairOfCopyOnPage($block, $ownerId, $onPage, $inVariants)
                    ?? $this->repairOfTakenBlock($block, $ownerId, $inVariants);
                if ($repair !== null) {
                    return [$id, $repair];
                }
            }
            foreach ($inVariants as $copyId => $theirs) {
                $repair = $this->nextLink($onPage, $copyId, $theirs, $tried);
                if ($repair !== null) {
                    return $repair;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, Block> $onPage
     * @param int $copyId The draft, or its copy of the block these are in
     * @param array<int, Block> $theirs
     * @param array<int, true> $tried
     * @return array{int, \Closure}|null
     */
    private function nextLink(array $onPage, int $copyId, array $theirs, array $tried): ?array
    {
        foreach ($this->unlinkedCopies($onPage, $copyId, $theirs) as $id => $originalId) {
            if (!isset($tried[$id])) {
                return [$id, fn() => $this->linkAgain($id, $originalId, $copyId, $theirs)];
            }
        }

        return null;
    }

    /**
     * A copy on the page, next to the block it's a copy of. Nothing else does that
     *
     * @param Block $block
     * @param int $ownerId The page, or the block of it that this one is in
     * @param array<int, Block> $onPage
     * @param array<int, array<int, Block>> $inVariants By variant, or its copy of the block these are in
     */
    private function repairOfCopyOnPage(array $block, int $ownerId, array $onPage, array $inVariants): ?\Closure
    {
        [$id, $originalId] = [$block['id'], $block['originalId']];
        // (the block itself deleted: whoever did that meant both)
        if ($originalId === null || !isset($onPage[$originalId]) || $onPage[$originalId]['deleted'] !== null) {
            return null;
        }
        if ($block['ownerId'] !== $ownerId) {
            // It never became the page's: the page only lists it
            return $block['deleted'] !== null
                ? null
                : fn() => $this->takeOffPage($id, $originalId, $ownerId, array_keys($inVariants));
        }
        if ($block['deleted'] === null && self::isChangedSinceMerge($block)) {
            // Someone has corrected this one of the two on the page since. It stays there, as a block of the page's
            // own (which is what Craft made it itself before 5.9.13): which of the two is right, only they know
            return fn() => self::unlink([$id]);
        }
        $kept = $this->versionsToKeep($block, $inVariants);
        $isNeeded = array_filter(
            $kept,
            fn(?array $version) => $version !== null && in_array($id, [$version['id'], $version['originalId']], true)
        ) !== [];

        // (deleted, it's no longer in the way on the page)
        return $block['deleted'] === null || $isNeeded
            ? fn() => $this->takeApart($block, $ownerId, $inVariants, $kept)
            : null;
    }

    /**
     * Whether a copy on the page was changed after it became the page's: it did when the page's own was last merged
     * into it. What the variant's editor has changed in it is older
     *
     * @param Block $block
     */
    private static function isChangedSinceMerge(array $block): bool
    {
        foreach ($block['merged'] === null ? [] : [Table::CHANGEDFIELDS, Table::CHANGEDATTRIBUTES] as $table) {
            $isChanged = (new Query())
                ->from($table)
                ->where(['elementId' => $block['id']])
                ->andWhere(['>', 'dateUpdated', $block['merged']])
                ->exists();
            if ($isChanged) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which one each variant keeps of a block on the page and a copy of it that's there too
     *
     * @param Block $block The copy that's on the page
     * @param array<int, array<int, Block>> $inVariants
     * @return array<int, Block|null>
     */
    private function versionsToKeep(array $block, array $inVariants): array
    {
        $kept = [];
        foreach ($inVariants as $copyId => $theirs) {
            $kept[$copyId] = self::versionToKeep($block, $copyId, $theirs);
        }

        // A variant whose editor had removed the page's own got the copy with the page's other blocks. It looks like
        // the variant the copy was taken from, until its editor changes these blocks again
        $changedAt = (new Query())
            ->select(['elementId', 'at' => 'MAX([[dateUpdated]])'])
            ->from(Table::CHANGEDFIELDS)
            ->where(['elementId' => array_keys($kept), 'fieldId' => NestedElements::fieldIds([$block['id']])])
            ->groupBy(['elementId'])
            ->pairs();
        $isUnclear = fn(?array $version, int $copyId) => $version !== null
            && in_array($block['id'], [$version['id'], $version['originalId']], true)
            && isset($changedAt[$copyId]) && $changedAt[$copyId] < $block['merged']
            && ($version['id'] === $block['id'] || !NestedElements::isChanged($version['id']));
        $unclearIds = array_keys(array_filter($kept, $isUnclear, ARRAY_FILTER_USE_BOTH));
        // (the copy was made when that one's editor changed the block)
        usort($unclearIds, fn(int $a, int $b) => [$changedAt[$a] < $block['created'], $a]
            <=> [$changedAt[$b] < $block['created'], $b]);

        return array_fill_keys(array_slice($unclearIds, 1), null) + $kept;
    }

    /**
     * What a variant's editor has changed. Or else the page's own block, or the variant's copy of that. Or else the
     * copy that's on the page, or the variant's copy of that
     *
     * @param Block $block The copy that's on the page
     * @param int $copyId The variant, or its copy of the block these are in
     * @param array<int, Block> $theirs
     * @return Block|null
     */
    private static function versionToKeep(array $block, int $copyId, array $theirs): ?array
    {
        [$id, $originalId] = [$block['id'], $block['originalId']];
        $live = array_filter($theirs, fn(array $other) => $other['deleted'] === null && $other['id'] !== $id);
        $ofOriginal = array_filter(
            $live,
            fn(array $other) => in_array($originalId, [$other['id'], $other['originalId']], true)
        );
        $ofCopy = array_filter(
            $live,
            fn(array $other) => $other['originalId'] === $id && $other['ownerId'] === $copyId
        );
        $isChanged = fn(array $other) => $other['ownerId'] === $copyId && NestedElements::isChanged($other['id']);
        $hasCopy = isset($theirs[$id])
            && ($block['deleted'] === null || !self::hasNewSince($block, $copyId, $theirs));
        // (then what its editor has made of a copy of it since is another block)
        $isCopyChanged = $hasCopy && $block['deleted'] === null && $ofOriginal === [] && NestedElements::isChanged($id);

        return array_values(array_filter($ofOriginal, $isChanged))[0]
            ?? ($isCopyChanged ? $block : null)
            ?? array_values(array_filter($ofCopy, $isChanged))[0]
            ?? array_values($ofOriginal)[0]
            ?? ($hasCopy ? $block : null)
            ?? array_values($ofCopy)[0]
            ?? null;
    }

    /**
     * A block of the page that belongs to a variant's copy of the block it's in
     *
     * @param Block $block
     * @param int $ownerId The block of the page that this one is in
     * @param array<int, array<int, Block>> $inVariants
     */
    private function repairOfTakenBlock(array $block, int $ownerId, array $inVariants): ?\Closure
    {
        $copyId = $block['ownerId'];
        if (
            $block['originalId'] !== null
            || $copyId === null
            || !isset($inVariants[$copyId])
            || ($block['deleted'] !== null && !$block['isDeletedWithOwner'])
            // (nor one the variant kept when the page removed that block, which the page then got back)
            || ABTestCraft::getInstance()->variantDrafts->hasKeptBlocks($copyId)
        ) {
            return null;
        }

        return function () use ($block, $copyId, $ownerId, $inVariants): void {
            self::setPrimaryOwner($block['id'], $ownerId);
            if ($block['deleted'] !== null) {
                self::restore($block['id']);
            } elseif (isset($inVariants[$copyId][$block['id']])) {
                // It has what the variant's editor wrote. The page may get its own text back; the variant keeps this
                $ownId = ABTestCraft::getInstance()->variantBlocks->giveCopy($block['id'], $copyId);
                if ($ownId !== null) {
                    self::takeOverChanges($block['id'], $ownId);
                }
            }
        };
    }

    /**
     * Blocks in a draft that are copies of nothing, or of a block the page no longer has, although the page has the one
     * they were made from: that was published in the same minute with the same slug, which copies keep. The draft has
     * nothing else in its place, but for what a merge gave it since.
     *
     * @param array<int, Block> $onPage
     * @param int $copyId The draft, or its copy of the block these are in
     * @param array<int, Block> $theirs
     * @return array<int, int> Each one's ID => the page's block
     */
    private function unlinkedCopies(array $onPage, int $copyId, array $theirs): array
    {
        // (nor what the variant kept when the page removed it)
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $onPage = array_filter($onPage, fn(array $block) => $block['deleted'] === null);
        $unlinked = array_filter(
            $theirs,
            fn(array $block) => $block['ownerId'] === $copyId && $block['deleted'] === null
                && !isset($onPage[$block['originalId'] ?? 0]) && !$drafts->hasKeptBlocks($block['id'])
        );
        if ($unlinked === [] || $onPage === [] || $drafts->hasKeptBlocks($copyId)) {
            return [];
        }

        $found = [];
        $origins = self::originsOf([...array_keys($unlinked), ...array_keys($onPage)]);
        $draftCreated = (string) (new Query())
            ->select(['dateCreated'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $copyId])
            ->scalar();
        foreach ($unlinked as $id => $block) {
            $sameIds = isset($origins[$id])
                ? array_keys(array_intersect_key($origins, $onPage), $origins[$id], true)
                : [];
            if (count($sameIds) !== 1 || !self::isInsteadOf($onPage[$sameIds[0]], $block['originalId'])) {
                continue;
            }
            $originalId = $sameIds[0];
            $others = array_filter(
                $theirs,
                fn(array $other) => in_array($originalId, [$other['id'], $other['originalId']], true)
            );
            $isNew = $onPage[$originalId]['created'] > $draftCreated;
            $isLeft = fn(array $other) => $other['deleted'] === null
                && !($isNew && self::isGivenSince($other, $block, $copyId));
            if (array_filter($others, $isLeft) === []) {
                $found[$id] = $originalId;
            }
        }

        return $found;
    }

    /**
     * Whether a block of the page is there instead of one that's gone: made in the same save. Or else someone may have
     * duplicated that one, had both on the page for a while, and then deleted it
     *
     * @param Block $block
     */
    private static function isInsteadOf(array $block, ?int $goneId): bool
    {
        $deleted = $goneId === null ? null : (new Query())
            ->select(['dateDeleted'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $goneId])
            ->scalar();
        if (!is_string($deleted)) {
            return true;
        }
        $seconds = strtotime("{$deleted} UTC") - strtotime("{$block['created']} UTC");

        return $seconds >= 0 && $seconds <= self::SAVE_SECONDS;
    }

    /**
     * Whether a merge gave a draft the page's block, or a copy of it before Craft 5.9.7, because it took the draft's
     * own copy for something else
     *
     * @param Block $other
     * @param Block $block The draft's own
     */
    private static function isGivenSince(array $other, array $block, int $copyId): bool
    {
        if ($other['ownerId'] === $copyId) {
            return $other['created'] > $block['created'] && !NestedElements::isChanged($other['id']);
        }
        if ($block['originalId'] !== null) {
            return $other['created'] > $block['created'];
        }

        // Or else the draft's editor may have duplicated the page's block. Of one that was changed in a slideout, Craft
        // recorded before 5.12.6 that it moved from the page to the draft
        return (new Query())
            ->from(Table::CHANGEDATTRIBUTES)
            ->where(['elementId' => $block['id'], 'attribute' => 'primaryOwnerId'])
            ->exists();
    }

    /**
     * What a block and its copies have in common. An entry's post date and slug are set as it's made
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    private static function originsOf(array $ids): array
    {
        $rows = (new Query())
            ->select(['n.id', 'n.fieldId', 'n.typeId', 'n.postDate', 's.siteId', 's.slug'])
            ->from(['n' => Table::ENTRIES])
            ->innerJoin(['s' => Table::ELEMENTS_SITES], '[[s.elementId]] = [[n.id]]')
            ->where(['n.id' => $ids])
            ->andWhere(['not', ['s.slug' => [null, '']]])
            ->orderBy(['s.siteId' => SORT_ASC])
            ->all();
        $origins = [];
        foreach ($rows as $row) {
            $origins[(int) $row['id']] ??= implode(' ', [
                $row['fieldId'], $row['typeId'], $row['postDate'], $row['siteId'], $row['slug'],
            ]);
        }

        return $origins;
    }

    /**
     * @param int $copyId The draft, or its copy of the block these are in
     * @param array<int, Block> $theirs
     */
    private function linkAgain(int $id, int $originalId, int $copyId, array $theirs): void
    {
        $this->removeVersions($originalId, $copyId, $theirs);
        // (and it gets what the page changed meanwhile: everything since it was made that it hasn't changed itself)
        $link = ['canonicalId' => $originalId, 'dateLastMerged' => null];
        Db::update(Table::ELEMENTS, $link, ['id' => $id], [], false);

        // Another variant, or someone's own draft of the page, may have it from when it was the page's (R44-S6)
        $places = (new Query())
            ->select(['ownerId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $id])
            ->andWhere(['not', ['ownerId' => $copyId]])
            ->pairs();
        if ($places !== []) {
            self::giveInstead($originalId, [$id], $places);
            Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => array_keys($places)]);
        }
    }

    /**
     * The copy goes from the page: to the variant that has nothing else in its place, or for good. It's brought back
     * if it was deleted
     *
     * @param Block $block
     * @param int $ownerId The page, or its own block
     * @param array<int, array<int, Block>> $inVariants
     * @param array<int, Block|null> $kept What each variant keeps, see versionToKeep()
     */
    private function takeApart(array $block, int $ownerId, array $inVariants, array $kept): void
    {
        [$id, $originalId] = [$block['id'], (int) $block['originalId']];
        $isDeleted = $block['deleted'] !== null;

        $takerIds = array_keys(array_filter($kept, fn(?array $version) => ($version['id'] ?? null) === $id));
        if ($takerIds !== [] && $isDeleted) {
            $this->bringBack($id, $takerIds);
        }
        // (a variant made while the page showed both can have only this one too)
        foreach (array_slice($takerIds, 1) as $takerId) {
            $ownId = ABTestCraft::getInstance()->variantBlocks->giveCopy($id, $takerId);
            if ($ownId !== null) {
                self::linkPast($ownId, $id);
            }
        }
        foreach ($kept as $copyId => $version) {
            if ($version !== null && $version['originalId'] === $id) {
                self::linkPast($version['id'], $id);
                $this->removeVersions($originalId, $copyId, $inVariants[$copyId]);
            }
        }

        // The copies of it that are left: saved without a change while it had both, the page gave its drafts one too
        $copyIds = self::copiesOf($id);
        $changedIds = array_filter($copyIds, NestedElements::isChanged(...));
        $unchangedIds = array_values(array_diff($copyIds, $changedIds));
        $goneIds = $isDeleted ? $unchangedIds : [$id, ...$unchangedIds];
        $this->keepInEditorsDrafts($originalId, $goneIds, $ownerId, array_keys($inVariants));
        $newOwnerId = $takerIds[0] ?? $ownerId;
        Db::delete(Table::ELEMENTS_OWNERS, ['and', ['elementId' => $id], ['not', ['ownerId' => $newOwnerId]]]);
        self::setPrimaryOwner($id, $newOwnerId);
        // Someone's own change of it, maybe not saved yet: a block of its own, or saving it would change the variant's
        self::unlink($changedIds);
        foreach ($takerIds === [] && !$isDeleted ? [...$unchangedIds, $id] : $unchangedIds as $goneId) {
            Craft::$app->getElements()->deleteElementById($goneId);
        }
    }

    /**
     * Take a block of the page, and a variant's copies of it, out of the variant, which has another in its place
     *
     * @param array<int, Block> $theirs
     */
    private function removeVersions(int $originalId, int $copyId, array $theirs): void
    {
        foreach ($theirs as $id => $block) {
            if ($block['originalId'] === $originalId && $block['ownerId'] === $copyId) {
                // (for good, also if it's deleted already: Craft's merge would go by that one)
                $elements = Craft::$app->getElements();
                $criteria = ['status' => null, 'trashed' => null, 'unique' => true];
                $version = $elements->getElementById($id, null, '*', $criteria);
                if ($version !== null) {
                    $elements->deleteElement($version, true);
                }
            } elseif (in_array($originalId, [$id, $block['originalId']], true)) {
                Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => $copyId]);
            }
        }
    }

    /**
     * Take a copy that belongs to a variant, or to someone's unsaved change of one, off the page's list
     *
     * @param int[] $variantIds
     */
    private function takeOffPage(int $id, int $originalId, int $ownerId, array $variantIds): void
    {
        $this->keepInEditorsDrafts($originalId, [$id], $ownerId, $variantIds);
        Db::delete(Table::ELEMENTS_OWNERS, [
            'elementId' => $id,
            'ownerId' => [$ownerId, ...self::editorsDraftsOf($ownerId, $variantIds)],
        ]);
    }

    /**
     * An editor who saw the block twice may have deleted the page's own in the entry form, and not have saved the page
     * yet. That draft of the page has only the copy, which is about to go: saving it would take the block off the page.
     * The page's own takes its place there.
     *
     * @param int $originalId The page's own
     * @param int[] $copyIds The copy, and unchanged copies of that
     * @param int $ownerId The page, or the block of it that they're in
     * @param int[] $variantIds (a variant without the block never had it, or its editor removed it)
     */
    private function keepInEditorsDrafts(int $originalId, array $copyIds, int $ownerId, array $variantIds): void
    {
        $places = (new Query())
            ->select(['ownerId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $copyIds, 'ownerId' => self::editorsDraftsOf($ownerId, $variantIds)])
            ->pairs();
        if ($places !== []) {
            self::giveInstead($originalId, $copyIds, $places);
        }
    }

    /**
     * Give drafts the page's own block where they have others that are about to go, unless they have it already, or
     * their own copy of it
     *
     * @param int[] $goneIds
     * @param array<int, int> $places By draft, or its copy of the block they're in
     */
    private static function giveInstead(int $originalId, array $goneIds, array $places): void
    {
        $have = (new Query())
            ->select(['o.ownerId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => array_keys($places), 'e.dateDeleted' => null])
            ->andWhere(['or', ['e.id' => $originalId], ['e.canonicalId' => $originalId]])
            ->andWhere(['not', ['e.id' => $goneIds]])
            ->column();
        foreach (array_diff_key($places, array_flip($have)) as $draftId => $place) {
            Db::insert(Table::ELEMENTS_OWNERS, [
                'elementId' => $originalId,
                'ownerId' => $draftId,
                'sortOrder' => $place,
            ]);
        }
    }

    /**
     * @param int $ownerId The page, or a block of it
     * @param int[] $variantIds
     * @return int[] Its drafts, or those drafts' copies of the block, that aren't variants'
     */
    private static function editorsDraftsOf(int $ownerId, array $variantIds): array
    {
        return array_map('intval', (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['canonicalId' => $ownerId, 'revisionId' => null])
            ->andWhere(['not', ['id' => $variantIds]])
            ->column());
    }

    /**
     * A copy of a copy becomes a copy of what that is a copy of. It has all that was changed in both; so do the blocks
     * inside, and those only the older one has are the newer one's now.
     */
    private static function linkPast(int $id, int $olderId, int $depth = 0): void
    {
        $belonging = NestedElements::belongingTo([$id, $olderId]);
        foreach ($depth < NestedElements::MAX_DEPTH ? array_keys($belonging[$olderId]) : [] as $innerId) {
            $newerIds = array_keys($belonging[$id], $innerId, true);
            foreach ($newerIds as $newerId) {
                self::linkPast($newerId, $innerId, $depth + 1);
            }
            $isShared = $newerIds === [] && (new Query())
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['elementId' => $innerId, 'ownerId' => $id])
                ->exists();
            if ($isShared) {
                self::setPrimaryOwner($innerId, $id);
                Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $innerId, 'ownerId' => $olderId]);
                self::restore($innerId);
            }
        }

        $older = (new Query())
            ->select(['canonicalId', 'dateLastMerged', 'dateCreated'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $olderId])
            ->one();
        Db::update(Table::ELEMENTS, [
            'canonicalId' => $older['canonicalId'],
            // (what the page has changed since then didn't reach it)
            'dateLastMerged' => $older['dateLastMerged'] ?? $older['dateCreated'],
        ], ['id' => $id], [], false);
        self::takeOverChanges($olderId, $id);
    }

    /**
     * Make copies blocks of their own, with those that belong to them, at any depth
     *
     * @param int[] $ids
     */
    private static function unlink(array $ids): void
    {
        for ($depth = 0; $ids !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            Db::update(Table::ELEMENTS, ['canonicalId' => null], ['id' => $ids], [], false);
            $ids = array_merge(...array_map('array_keys', array_values(NestedElements::belongingTo($ids))));
        }
    }

    /** What Craft has recorded as changed in a block is changed in a copy of it too */
    private static function takeOverChanges(int $fromId, int $toId): void
    {
        foreach ([Table::CHANGEDATTRIBUTES, Table::CHANGEDFIELDS] as $table) {
            foreach ((new Query())->from($table)->where(['elementId' => $fromId])->all() as $row) {
                Db::upsert($table, ['elementId' => $toId] + $row, false, [], false);
            }
        }
    }

    private static function setPrimaryOwner(int $id, int $ownerId): void
    {
        foreach (NestedElements::primaryOwners([$id]) as [$table]) {
            Db::update($table, ['primaryOwnerId' => $ownerId], ['id' => $id], [], false);
        }
    }

    private static function restore(int $id): void
    {
        $elements = Craft::$app->getElements();
        $block = $elements->getElementById($id, null, '*', ['status' => null, 'trashed' => null, 'unique' => true]);
        if ($block === null || ($block->trashed && !$elements->restoreElement($block))) {
            throw new \RuntimeException("Block {$id} couldn't be restored.");
        }
    }

    /**
     * A copy that's brought back goes where it was, and one that has its place since comes after it again. Once an
     * editor has changed the list, all blocks in it were numbered anew: then it goes behind the block it follows on the
     * page.
     *
     * @param Block $block
     * @param array<int, Block> $theirs
     */
    private static function makeRoomFor(array $block, int $ownerId, array $theirs): void
    {
        $id = $block['id'];
        $fieldIds = NestedElements::fieldIds(array_keys($theirs));
        $others = array_filter(
            $theirs,
            fn(array $other) => $other['id'] !== $id && ($fieldIds[$other['id']] ?? null) === ($fieldIds[$id] ?? null)
        );
        $shown = array_filter($others, fn(array $other) => $other['deleted'] === null);
        $isNumberedAnew = (new Query())
            ->from(Table::CHANGEDFIELDS)
            ->where(['elementId' => $ownerId, 'fieldId' => $fieldIds[$id] ?? null])
            ->andWhere(['>=', 'dateUpdated', $block['deleted']])
            ->exists();
        $place = $isNumberedAnew ? self::placeAsOnPage((int) $block['originalId'], $shown) : $block['place'];
        if (in_array($place, array_column($shown, 'place'), true)) {
            // (also those that are deleted: one of them may be the next to be brought back)
            $after = array_filter($others, fn(array $other) => $other['place'] >= $place);
            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => new Expression('[[sortOrder]] + 1')], [
                'ownerId' => $ownerId,
                'elementId' => array_column($after, 'id'),
            ], [], false);
        }
        $key = ['elementId' => $id, 'ownerId' => $ownerId];
        Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $place], $key, [], false);
    }

    /**
     * @param int $originalId The page's block
     * @param array<int, Block> $theirs What a variant shows in that field, without its copy of this one
     * @return int The place behind the block it follows on the page, of those the variant has too
     */
    private static function placeAsOnPage(int $originalId, array $theirs): int
    {
        $places = [];
        foreach ($theirs as $id => $block) {
            $places[$block['originalId'] ?? $id] = $block['place'];
        }
        $place = 1;
        $ownerId = (int) (NestedElements::primaryOwners([$originalId])[$originalId][1] ?? 0);
        foreach (array_keys(self::blocksIn([$ownerId])[$ownerId] ?? []) as $id) {
            if ($id === $originalId) {
                break;
            }
            $place = isset($places[$id]) ? $places[$id] + 1 : $place;
        }

        return $place;
    }

    /**
     * Whether a variant (or a block in it) was given a block of its own after it lost one, of the same type and with
     * the same name: that's there instead
     *
     * @param Block $lost
     * @param array<int, Block> $theirs
     */
    private static function hasNewSince(array $lost, int $copyId, array $theirs): bool
    {
        // (not one the page was given, which its drafts share)
        $newIds = array_keys(array_filter(
            $theirs,
            fn(array $block) => $block['originalId'] === null && $block['ownerId'] === $copyId
                && $block['deleted'] === null && $block['created'] >= $lost['deleted']
        ));
        if ($newIds === []) {
            return false;
        }
        $lostIds = [$lost['id'], (int) $lost['originalId']];
        $names = self::namesOf([...$lostIds, ...$newIds]);
        $lostNames = array_merge(...array_map(fn(int $id) => $names[$id] ?? [], $lostIds));

        return array_filter($newIds, fn(int $id) => array_intersect($names[$id] ?? [], $lostNames) !== []) !== [];
    }

    /**
     * What an editor knows blocks by, on any site: their type, and their title if they have one, or the one they were
     * made with
     *
     * @param int[] $ids
     * @return array<int, string[]>
     */
    private static function namesOf(array $ids): array
    {
        $rows = (new Query())
            ->select(['s.elementId', 's.title', 's.slug', 'n.typeId'])
            ->from(['s' => Table::ELEMENTS_SITES])
            ->leftJoin(['n' => Table::ENTRIES], '[[n.id]] = [[s.elementId]]')
            ->where(['s.elementId' => $ids])
            ->all();
        $names = [];
        foreach ($rows as $row) {
            $title = mb_strtolower(trim((string) $row['title']));
            foreach ($title === '' ? [''] : [$title, (string) $row['slug']] as $name) {
                $names[(int) $row['elementId']][] = "{$row['typeId']} {$name}";
            }
        }

        return $names;
    }

    /**
     * @return int[] The copies there are of a block, in any draft
     */
    private static function copiesOf(int $id): array
    {
        return array_map('intval', (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['canonicalId' => $id, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null])
            ->column());
    }

    /**
     * Where the page's blocks and the variants' stand side by side
     *
     * @return array<int, int[]> The page, then its blocks that variants have their own copies of => the variants, or
     *     those copies
     */
    private function placesOf(int $pageId): array
    {
        $places = [];
        $variants = Entry::find()->draftOf($pageId)->site('*')->unique()->status(null)
            ->orderBy(['elements.id' => SORT_ASC])->all();
        foreach ($variants as $draft) {
            if (ABTestCraft::getInstance()->variantDrafts->isVariantDraft((int) $draft->draftId)) {
                foreach (NestedElements::copiesIn($draft) as $copyId => $originalId) {
                    $places[$originalId][$copyId] = $copyId;
                }
            }
        }

        return $places;
    }

    /**
     * @param int[] $ownerIds
     * @return array<int, array<int, Block>> By what they're in, then by ID, in their order. Deleted ones too
     */
    private static function blocksIn(array $ownerIds): array
    {
        $rows = $ownerIds === [] ? [] : (new Query())
            ->select([
                'o.ownerId', 'o.sortOrder',
                'e.id', 'e.canonicalId', 'e.dateCreated', 'e.dateLastMerged', 'e.dateDeleted', 'e.deletedWithOwner',
            ])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $ownerIds, 'e.draftId' => null, 'e.revisionId' => null])
            ->orderBy(['o.sortOrder' => SORT_ASC, 'e.id' => SORT_ASC])
            ->all();
        $primaryOwners = NestedElements::primaryOwners(array_values(array_unique(
            array_map('intval', array_column($rows, 'id'))
        )));
        $blocks = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $blocks[(int) $row['ownerId']][$id] = [
                'id' => $id,
                'originalId' => $row['canonicalId'] === null ? null : (int) $row['canonicalId'],
                'ownerId' => $primaryOwners[$id][1] ?? null,
                'place' => (int) $row['sortOrder'],
                'created' => (string) $row['dateCreated'],
                'merged' => $row['dateLastMerged'] === null ? null : (string) $row['dateLastMerged'],
                'deleted' => $row['dateDeleted'] === null ? null : (string) $row['dateDeleted'],
                'isDeletedWithOwner' => (bool) $row['deletedWithOwner'],
            ];
        }

        return $blocks;
    }
}
