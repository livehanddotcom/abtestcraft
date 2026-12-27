<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\RecordedChanges;
use livehand\abtestcraft\helpers\RequiredBlocks;
use livehand\abtestcraft\helpers\UpdateTime;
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
 * - A block of the page, inside another, belongs to the variant's copy of that (R44-S6), and so does an entry in its
 *   rich text (R44-O-17): it has the variant's content, and was deleted from the page with the variant, or when the
 *   variant's editor removed it.
 *
 * Only Craft leaves these behind. What's left as it is, since an editor can have made it just so:
 * - A block of the variant's that is a copy of nothing (R44-E-1): one that has lost its link with the page's, or a
 *   duplicate, or a new one? It no longer gets the page's changes, and publishing it undoes them.
 * - A block that the page has replaced by a new one (R44-O-1): the variant, which had changed the old one, shows both.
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
    /** State key: when variants were checked for what 1.11.0 and earlier did to them, see UpdateTime::of1111() */
    public const REPAIRED_KEY = 'variantsRepaired';

    /**
     * How long repairOnce() may look, as someone's page waits for it. It takes a few milliseconds for each page. With
     * millions of blocks it's half a second (Craft has no index on their owners on Postgres)
     */
    public float $secondsToLook = 2.0;

    /**
     * Once, in the first check after updating from 1.11.0 or earlier: a job for each page with something to repair, or
     * with a variant that lacks its last changes, instead of waiting for the page's next save. Also for each with a
     * variant's own copy of a block inside another: the job looks what was changed in there
     */
    public function repairOnce(): void
    {
        $plugin = ABTestCraft::getInstance();
        if ($plugin->state->get(self::REPAIRED_KEY) !== null) {
            return;
        }
        $startedAt = microtime(true);
        foreach ($plugin->variantDrafts->pagesWithVariants() as $pageId) {
            // (the job looks itself. It also merges what the page changed: in required fields it never reached the
            // variants, and nothing did once merging had failed, see VariantDraftsService::compareOnTheSameSite())
            $needsJob = fn() => microtime(true) - $startedAt >= $this->secondsToLook
                || RequiredBlocks::areIn($pageId)
                || $plugin->variantDrafts->isAnyBehind($pageId)
                || $this->copiesInside($pageId) !== []
                || $this->nextRepair($this->placesOf($pageId, isInFull: true)) !== null;
            if (FailOpen::run("Looking for blocks of page {$pageId} to repair", $needsJob, true)) {
                QueuedJobs::push(new UpdateVariantDraftsJob(['pageId' => $pageId]));
            }
        }
        $plugin->state->set(self::REPAIRED_KEY, (string) Db::prepareDateForDb(new \DateTime()));
    }

    /**
     * Repair the blocks of a tested page and of all its variants
     *
     * @param bool $isInFull Whether to look in all of the page's blocks, see placesOf()
     * @return bool Whether there was something to repair. Maybe on the page too: copies of it in page caches are out
     *     of date
     */
    public function repairPage(int $pageId, bool $isInFull = false): bool
    {
        // One at a time, looking again after each: once a block is right, those inside it can be told apart. (But a
        // variant's group that has lost its link is only known by the blocks that it shares with the page's, until
        // they're the page's again. What else was wrong in there wasn't repaired, R45-U1-1.)
        $isRepaired = false;
        [$tried, $known] = [[], []];
        $look = function () use ($pageId, $isInFull, &$tried, &$known): ?array {
            return $this->nextRepair($this->placesOf($pageId, $isInFull, $known), $tried);
        };
        while (($found = FailOpen::run("Looking for blocks of page {$pageId} to repair", $look)) !== null) {
            [$id, $repair] = $found;
            $tried[$id] = true;
            // (failing, it doesn't keep the page's changes from the variant, or the variant from being published)
            $do = function () use ($id, $repair): bool {
                Craft::$app->getDb()->transaction($repair);
                Craft::info("ABTestCraft: Block {$id} is where it belongs again", __METHOD__);

                return true;
            };
            $isRepaired = FailOpen::run("Repairing block {$id} of page {$pageId}", $do, false) || $isRepaired;
        }
        if ($isRepaired) {
            Craft::$app->getElements()->invalidateCachesForElementType(Entry::class);
        }

        return $isRepaired;
    }

    /**
     * What was changed in a block inside the variant's copy of another, with Craft 5.10 and 5.11: they don't record it,
     * so the page's next change to that block replaced it (R44-O-18). It counts as changed from now on. Only what's
     * certain: if the page's hasn't been saved since the variant's copy was made, what's different was changed there.
     */
    public function recordChangesInside(int $pageId): void
    {
        foreach ($this->copiesInside($pageId) as $copyId => $originalId) {
            RecordedChanges::addDifferences($copyId, $originalId);
        }
    }

    /**
     * @return array<int, int> Variants' own copies of blocks inside others, from before the update, if the page's
     *     haven't been saved since: each one's ID => the page's block
     */
    private function copiesInside(int $pageId): array
    {
        $places = $this->placesOf($pageId);
        $copyIds = array_replace([], ...array_values($places));
        $copies = (new Query())
            ->select(['copy.id', 'copy.canonicalId'])
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[copy.canonicalId]]')
            ->where(['copy.id' => $copyIds, 'copy.draftId' => null, 'copy.dateDeleted' => null])
            ->andWhere('[[block.dateUpdated]] <= [[copy.dateCreated]]')
            ->andFilterWhere(['<', 'copy.dateCreated', UpdateTime::of1111()])
            ->pairs();
        $owners = NestedElements::primaryOwners(array_keys($copies));
        // (Craft has recorded what was changed in those that are right in a variant. The page's own can be there too,
        // see repairOfCopyOnPage())
        $isInside = fn(int $id) => isset($copyIds[$owners[$id][1] ?? 0]) && !isset($places[$pageId][$owners[$id][1]]);

        return array_map('intval', array_filter($copies, $isInside, ARRAY_FILTER_USE_KEY));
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
     * @param array<int, int[]> $places See placesOf()
     * @param array<int, true> $tried Blocks not to look at again
     * @return array{int, \Closure}|null A block, and what puts it right
     */
    private function nextRepair(array $places, array $tried = []): ?array
    {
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
            return $block['deleted'] !== null || $inVariants === []
                ? null
                : fn() => $this->takeOffPage($id, $originalId, $ownerId, array_keys($inVariants));
        }
        if ($block['deleted'] === null && self::isChangedSinceMerge($block)) {
            // Someone has corrected this one of the two on the page since. It stays there, as a block of the page's
            // own (which is what Craft made it itself before 5.9.13): which of the two is right, only they know
            return fn() => NestedElements::unlink([$id]);
        }
        if ($inVariants === []) {
            if (NestedElements::isChanged($id, orSaved: true) || self::copiesOf($id, []) !== []) {
                return null; // Someone has made something of it, and nothing says whose it is
            }
            if (NestedElements::lookOf($id) !== NestedElements::lookOf($originalId)) {
                // Or something else of the page's own, as there were two of it: then the page is to have both
                return fn() => NestedElements::unlink([$id]);
            }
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
            && ($version['id'] === $block['id'] || !NestedElements::isChanged($version['id'], orSaved: true));
        $unclearIds = array_keys(array_filter($kept, $isUnclear, ARRAY_FILTER_USE_BOTH));
        // (the copy was made when that one's editor changed the block)
        usort($unclearIds, fn(int $a, int $b) => [$changedAt[$a] < $block['created'], $a]
            <=> [$changedAt[$b] < $block['created'], $b]);

        return array_fill_keys(array_slice($unclearIds, 1), null) + $kept;
    }

    /**
     * What a variant's editor has changed, or saved as it was. Or else the page's own block, or the variant's copy of
     * that. Or else the copy that's on the page, or the variant's copy of that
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
        $isChanged = fn(array $other) => $other['ownerId'] === $copyId
            && NestedElements::isChanged($other['id'], orSaved: true);
        // (what was deleted before the variant was made is an earlier test's: this one only has a place for it)
        $hasCopy = isset($theirs[$id]) && ($block['deleted'] === null
            || ($block['deleted'] >= self::createdAt($copyId) && !self::hasAnother($block, $copyId, $theirs)));
        // (then what its editor has made of a copy of it since is another block)
        $isCopyChanged = $hasCopy && $block['deleted'] === null && $ofOriginal === []
            && NestedElements::isChanged($id, orSaved: true);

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
            || (
                $block['deleted'] !== null && !$block['isDeletedWithOwner']
                // (if the page's text still says that it's there, it was taken out of the variant's, not of the page's)
                && !self::isInText($block['id'], $ownerId)
            )
            // (nor one the variant kept when the page removed the block it's in, which the page then got back)
            || in_array($block['id'], ABTestCraft::getInstance()->variantDrafts->keptBlocksIn($copyId), true)
        ) {
            return null;
        }

        return function () use ($block, $copyId, $ownerId, $inVariants): void {
            $id = $block['id'];
            self::setPrimaryOwner($id, $ownerId);
            if ($block['deleted'] !== null) {
                self::restore($id);
                if (!$block['isDeletedWithOwner'] && !self::isInText($id, $copyId)) {
                    Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => $copyId]);
                }
            } elseif (isset($inVariants[$copyId][$id])) {
                self::keepAsTheirs($id, self::giveCopy($id, $copyId), self::createdAt($copyId));
            }
        };
    }

    /**
     * A block of the page has what the variant's editor wrote. The page may get its own text back; the variant's copy
     * keeps this. (All of it: Craft may no longer have what they changed.) The same goes for the blocks inside that
     * have been saved since the variant has its own copy of the outer block. They're the page's too, but it was in the
     * variant that they were changed.
     *
     * @param int|null $ownId The variant's copy
     * @param string $since When the variant got its copy of the outer block
     */
    private static function keepAsTheirs(int $id, ?int $ownId, string $since, int $depth = 0): void
    {
        if ($ownId === null || $depth > NestedElements::MAX_DEPTH) {
            return;
        }
        RecordedChanges::addAll([$ownId]);
        $inside = NestedElements::belongingTo([$id, $ownId], withDeleted: false);
        $savedIds = (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['id' => array_keys($inside[$id])])
            ->andWhere(['>', 'dateUpdated', $since])
            ->orderBy(['id' => SORT_ASC])
            ->column();
        foreach (array_map('intval', $savedIds) as $savedId) {
            // (up to Craft 5.9, copying a block copies those inside)
            $innerId = array_search($savedId, $inside[$ownId], true) ?: self::giveCopy($savedId, $ownId);
            self::keepAsTheirs($savedId, $innerId, $since, $depth + 1);
        }
    }

    private static function giveCopy(int $id, int $copyId): ?int
    {
        $ownId = ABTestCraft::getInstance()->variantBlocks->giveCopy($id, $copyId);
        if ($ownId !== null) {
            self::replaceInTexts($copyId, $id, $ownId);
        }

        return $ownId;
    }

    private static function createdAt(int $id): string
    {
        return (string) (new Query())->select(['dateCreated'])->from(Table::ELEMENTS)->where(['id' => $id])->scalar();
    }

    /** Whether an entry is in a rich text (CKEditor) of a block, in any language: the text says by ID which are */
    private static function isInText(int $entryId, int $ownerId): bool
    {
        $contents = (new Query())
            ->select(['content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $ownerId])
            ->column();
        foreach ($contents as $content) {
            $values = Json::decodeIfJson($content);
            $texts = is_array($values) ? array_filter($values, 'is_string') : [];
            if (preg_grep("/<craft-entry\\b[^>]*\\bdata-entry-id=\"{$entryId}\"/", $texts) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * A rich text (CKEditor) says by ID which entries are in it. The variant's now has its own copy of one: in its copy
     * of the block that the text is in, and in what someone has typed in that one's slideout and not saved yet
     */
    private static function replaceInTexts(int $copyId, int $entryId, int $ownId): void
    {
        $slideoutIds = self::draftsOf($copyId);
        $rows = (new Query())
            ->select(['id', 'elementId', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => [$copyId, ...$slideoutIds]])
            ->all();
        $before = "/(<craft-entry\\b[^>]*\\bdata-entry-id=\"){$entryId}(?=\")/";
        foreach ($rows as $row) {
            $values = Json::decodeIfJson($row['content']);
            $texts = is_array($values) ? array_filter($values, 'is_string') : [];
            $replaced = preg_replace($before, "\${1}{$ownId}", $texts);
            if ($replaced === $texts) {
                continue;
            }
            $content = array_replace($values, $replaced);
            Db::update(Table::ELEMENTS_SITES, ['content' => $content], ['id' => $row['id']], [], false);
            if (in_array((int) $row['elementId'], $slideoutIds, true)) {
                $place = ['elementId' => $entryId, 'ownerId' => $row['elementId']];
                Db::update(Table::ELEMENTS_OWNERS, ['elementId' => $ownId], $place, [], false);
            }
        }
    }

    /**
     * Whether a block can be a copy of another: it has the same post date and slug, which an entry gets as it's made.
     * One from Craft 4, or made by a script, has no slug. Then its copy gets one as that's saved in a slideout
     *
     * @param array<int, array{string, string, string|null}> $marks See marksOf()
     */
    private static function isAlike(array $marks, int $copyId, int $originalId): bool
    {
        [$copy, $original] = [$marks[$copyId] ?? null, $marks[$originalId] ?? null];

        return $copy !== null && $original !== null && $copy[0] === $original[0]
            && ($copy[1] === $original[1] || $original[1] === '');
    }

    /**
     * The page's blocks that a variant has its own version of, whose link with them is lost (R44-E-1). It has no other
     * block that this can be a version of, nor had the page one: a duplicate looks the same as what it was made from.
     * And it was made after the minute of its post date, which is the page's block's. What someone adds to the variant
     * has its own, and can look just like what someone else has added to the page in the same minute.
     *
     * @param int $copyId The variant, or its own copy of a block
     * @param int $ownerId The page, or that block
     * @return int[]
     */
    public static function blocksWithOwnVersions(int $copyId, int $ownerId): array
    {
        $blocks = self::blocksIn([$copyId, $ownerId]);
        $own = array_filter(
            $blocks[$copyId] ?? [],
            fn(array $block) => $block['deleted'] === null && $block['originalId'] === null
                && $block['ownerId'] === $copyId
        );
        $onPage = $own === [] ? [] : $blocks[$ownerId] ?? [];
        $marks = $onPage === [] ? [] : self::marksOf([...array_keys($own), ...array_keys($onPage)]);
        $found = [];
        foreach ($own as $id => $block) {
            $isOriginal = fn(array $other) => $other['created'] <= $block['created']
                && self::isAlike($marks, $id, $other['id']);
            $originals = array_filter($onPage, $isOriginal);
            // (a hidden one has no post date, from Craft 5.10 on)
            $postDate = $marks[$id][2] ?? null;
            $isMadeLater = $postDate !== null && substr($postDate, 0, 16) < substr($block['created'], 0, 16);
            if ($isMadeLater && count($originals) === 1) {
                $found[] = array_key_first($originals);
            }
        }

        return $found;
    }

    /**
     * What to tell by which block another is a copy of: its type and post date, and its slug. A content block has none
     * of these, but is the only one in its field.
     *
     * @param int[] $ids
     * @return array<int, array{string, string, string|null}> The post date by itself comes last. None of addresses
     */
    private static function marksOf(array $ids): array
    {
        $rows = (new Query())
            ->select(['n.id', 'n.fieldId', 'n.typeId', 'n.postDate', 's.siteId', 's.slug'])
            ->from(['n' => Table::ENTRIES])
            ->innerJoin(['s' => Table::ELEMENTS_SITES], '[[s.elementId]] = [[n.id]]')
            ->where(['n.id' => $ids])
            // (its slug on its first site)
            ->orderBy(['s.siteId' => SORT_DESC])
            ->indexBy('id')
            ->all();

        $contentBlocks = !in_array(NestedElements::CONTENT_BLOCKS, NestedElements::tables(), true) ? [] : (new Query())
            ->select(['n.id', 'n.fieldId', 'siteId' => 'MIN([[s.siteId]])'])
            ->from(['n' => NestedElements::CONTENT_BLOCKS])
            ->innerJoin(['s' => Table::ELEMENTS_SITES], '[[s.elementId]] = [[n.id]]')
            ->where(['n.id' => $ids])
            ->groupBy(['n.id', 'n.fieldId'])
            ->indexBy('id')
            ->all();

        return array_map(fn(array $row) => [
            "{$row['fieldId']} {$row['typeId']} {$row['postDate']} {$row['siteId']}",
            (string) $row['slug'],
            $row['postDate'],
        ], $rows) + array_map(fn(array $row) => ["{$row['fieldId']} {$row['siteId']}", '', ''], $contentBlocks);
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
        $versionIds = array_map(fn(array $version) => $version['id'], array_filter($kept));
        // (a variant made while the page showed both can have only this one too)
        foreach (array_slice($takerIds, 1) as $takerId) {
            $ownId = ABTestCraft::getInstance()->variantBlocks->giveCopy($id, $takerId);
            if ($ownId !== null) {
                self::linkPast($ownId, $id);
                $versionIds[$takerId] = $ownId;
            }
        }
        foreach ($kept as $copyId => $version) {
            if ($version !== null && $version['originalId'] === $id) {
                self::linkPast($version['id'], $id);
                $this->removeVersions($originalId, $copyId, $inVariants[$copyId]);
            }
        }

        $newOwnerId = $takerIds[0] ?? $ownerId;
        // (what someone hasn't saved yet in the slideout of what it's in: it stays there as well)
        $slideoutIds = $takerIds === [] ? [] : self::draftsOf($newOwnerId);
        // The copies of it that are left: saved without a change while it had both, the page gave its drafts one too
        $copyIds = self::copiesOf($id, $slideoutIds);
        $changedIds = array_filter($copyIds, fn(int $copyId) => NestedElements::isChanged($copyId, orSaved: true));
        $unchangedIds = array_values(array_diff($copyIds, $changedIds));
        $goneIds = $isDeleted ? $unchangedIds : [$id, ...$unchangedIds];
        $this->keepInDrafts($originalId, $goneIds, self::draftsOf($ownerId, array_keys($inVariants)));
        unset($versionIds[$newOwnerId]);
        foreach ($versionIds as $copyId => $versionId) {
            $this->keepInDrafts($versionId, [$id, ...$unchangedIds], self::draftsOf($copyId));
        }
        Db::delete(Table::ELEMENTS_OWNERS, [
            'and', ['elementId' => $id], ['not', ['ownerId' => [$newOwnerId, ...$slideoutIds]]],
        ]);
        self::setPrimaryOwner($id, $newOwnerId);
        // Someone's own change of it, maybe not saved yet: a block of its own, or saving it would change the variant's
        NestedElements::unlink($changedIds);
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
        $draftIds = self::draftsOf($ownerId, $variantIds);
        $this->keepInDrafts($originalId, [$id], $draftIds);
        Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => [$ownerId, ...$draftIds]]);
    }

    /**
     * An editor who saw the block twice may have deleted the page's own in the entry form, and not have saved the page
     * yet. That draft of the page has only the copy, which is about to go: saving it would take the block off the page.
     * The page's own takes its place there. In a slideout of the variant's, it's the one the variant has.
     *
     * @param int $keptId The page's own, or the variant's
     * @param int[] $goneIds The copy, and unchanged copies of that
     * @param int[] $draftIds
     */
    private function keepInDrafts(int $keptId, array $goneIds, array $draftIds): void
    {
        $places = (new Query())
            ->select(['ownerId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $goneIds, 'ownerId' => $draftIds])
            ->pairs();
        if ($places !== []) {
            self::giveInstead($keptId, $goneIds, $places);
        }
    }

    /**
     * Give drafts a block where they have others that are about to go, unless they have it already, or their own copy
     * of it
     *
     * @param int[] $goneIds
     * @param array<int, int> $places By draft, or its copy of the block they're in
     */
    private static function giveInstead(int $keptId, array $goneIds, array $places): void
    {
        $have = (new Query())
            ->select(['o.ownerId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => array_keys($places), 'e.dateDeleted' => null])
            ->andWhere(['or', ['e.id' => $keptId], ['e.canonicalId' => $keptId]])
            ->andWhere(['not', ['e.id' => $goneIds]])
            ->column();
        foreach (array_diff_key($places, array_flip($have)) as $draftId => $place) {
            Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $keptId, 'ownerId' => $draftId, 'sortOrder' => $place]);
        }
    }

    /**
     * @param int $ownerId The page, a block of it, or a variant's copy of that
     * @param int[] $variantIds
     * @return int[] Its drafts (a block has one from when someone types in its slideout until that's saved), or those
     *     drafts' copies of the block, that aren't variants'
     */
    private static function draftsOf(int $ownerId, array $variantIds = []): array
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
        // What Craft has recorded as changed in a block is changed in a copy of it too
        RecordedChanges::copy($olderId, $id);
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
     * Whether a variant (or a block in it) has a block of its own instead of one it has lost: of the same type and with
     * the same name, made since. Or one made from the same block of the page, whose link with that is lost (R44-E-1)
     *
     * @param Block $lost
     * @param array<int, Block> $theirs
     */
    private static function hasAnother(array $lost, int $copyId, array $theirs): bool
    {
        // (not one the page was given, which its drafts share)
        $own = array_filter(
            $theirs,
            fn(array $other) => $other['deleted'] === null && $other['originalId'] === null
                && $other['ownerId'] === $copyId
        );
        $lostIds = [$lost['id'], (int) $lost['originalId']];
        $ids = $own === [] ? [] : [...$lostIds, ...array_keys($own)];
        [$names, $marks] = [self::namesOf($ids), self::marksOf($ids)];
        foreach ($own as $id => $block) {
            foreach ($lostIds as $lostId) {
                $isNew = $block['created'] >= $lost['deleted']
                    && array_intersect($names[$id] ?? [], $names[$lostId] ?? []) !== [];
                if ($isNew || self::isAlike($marks, $id, $lostId)) {
                    return true;
                }
            }
        }

        return false;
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
     * @param int[] $exceptIn
     * @return int[] The copies there are of a block, in any draft but these
     */
    private static function copiesOf(int $id, array $exceptIn): array
    {
        $copyIds = array_map('intval', (new Query())
            ->select(['id'])
            ->from(Table::ELEMENTS)
            ->where(['canonicalId' => $id, 'draftId' => null, 'revisionId' => null, 'dateDeleted' => null])
            ->column());
        $primaryOwners = NestedElements::primaryOwners($copyIds);

        return array_filter(
            $copyIds,
            fn(int $copyId) => !in_array($primaryOwners[$copyId][1] ?? null, $exceptIn, true)
        );
    }

    /**
     * Where the page's blocks and the variants' stand side by side
     *
     * @param bool $isInFull Also the page's blocks with a copy inside that's next to the block it's a copy of. The
     *     variant's group that it was made for can have lost its link, and share nothing with the page's any more: then
     *     nothing is known to stand beside this one
     * @param array<int, int> $known See NestedElements::copiesIn()
     * @return array<int, int[]> The page, then its blocks that variants have their own copies of => the variants, or
     *     those copies
     */
    private function placesOf(int $pageId, bool $isInFull = false, array &$known = []): array
    {
        $places = [];
        $variants = Entry::find()->draftOf($pageId)->site('*')->unique()->status(null)
            ->orderBy(['elements.id' => SORT_ASC])->all();
        foreach ($variants as $draft) {
            if (ABTestCraft::getInstance()->variantDrafts->isVariantDraft((int) $draft->draftId)) {
                foreach (NestedElements::copiesIn($draft, $known) as $copyId => $originalId) {
                    $places[$originalId][$copyId] = $copyId;
                }
            }
        }
        $owners = $isInFull && $places !== [] ? [$pageId] : [];
        for ($depth = 0; $owners !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            $blocks = NestedElements::belongingTo($owners, withDeleted: false);
            foreach ($blocks as $ownerId => $theirs) {
                if (array_intersect_key(array_flip(array_filter($theirs)), $theirs) !== []) {
                    $places[$ownerId] ??= [];
                }
            }
            $owners = array_merge(...array_map('array_keys', array_values($blocks)));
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
