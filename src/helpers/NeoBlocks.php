<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Structure;

/**
 * The blocks of Neo, another plugin's field, in a variant. Neo merges the page's into a draft itself, and gets a few
 * things wrong (5.5.16):
 * - It gives the draft every block that was saved on the page since the draft was made. One that the variant's editor
 *   had removed was back once someone corrected it on the page, or ran `resave/entries`: that saves all of them.
 * - It reads the page's blocks in an order that's mixed with its drafts'. So a new one can come too late in the draft,
 *   or be inside another block. That one's type may not have any inside, and then the variant can't be published.
 * - It puts the draft's own copy of a block that has changed on the page before the first one.
 * - It gives a new block a place in one language only, although the others have the same blocks.
 * - It can give the blocks of a field that the page got after the draft was made a place in all languages but the
 *   draft's own.
 * - It leaves the draft its copy of a block that the page has deleted.
 *
 * Craft only merges a draft if its page was saved. This plugin also does before each publishing: visitors had seen the
 * variant without the block, and then the page had it (R45-S1-3, R46-C1). So after a merge, the variant has the blocks
 * that it had, in their places. Those that the page has deleted are gone, and its new ones are where the page has them.
 *
 * (Rows: those of a structure by block, in their order. 0 is the structure's own.)
 *
 * @phpstan-type Row array{id: int|string, structureId: int|string, elementId: int|string|null, lft: int|string,
 *     rgt: int|string, level: int|string}
 * @phpstan-type Rows array<int, Row>
 */
final class NeoBlocks
{
    public const TABLE = '{{%neoblocks}}';

    private const FIELD = 'benf\\neo\\Field';

    public static function isField(FieldInterface $field): bool
    {
        return is_a($field, self::FIELD);
    }

    /** What a block belongs to. Null for anything else */
    public static function ownerOf(int $id): ?int
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('neo')) {
            return null;
        }
        $ownerId = (new Query())->select(['primaryOwnerId'])->from(self::TABLE)->where(['id' => $id])->scalar();

        return $ownerId ? (int) $ownerId : null;
    }

    /**
     * A field as a form posted it, with the blocks that the draft got from the page after the form was opened (see
     * OpenDraftForm). Once a block is added, removed or moved, the whole list is posted, and Neo takes those that
     * aren't in it from the draft. Its editor didn't see them, so nobody meant that: publishing would take them for
     * removed, and the page would lose them.
     *
     * @param mixed $value `sortOrder`: the list, by UID (or ID). `blocks`: those that were changed. '' without any
     * @param array<int, mixed> $known The blocks that the form had when it opened, by the ID of the page's
     */
    public static function withNewOnes(mixed $value, array $known, ElementInterface $owner, int $fieldId): mixed
    {
        $list = is_array($value) ? $value['sortOrder'] ?? null : ($value === '' ? [] : null);
        $structureId = !is_array($list) ? null : (new Query())
            ->select(['structureId'])
            ->from('{{%neoblockstructures}}')
            ->where(['ownerId' => $owner->id, 'fieldId' => $fieldId, 'siteId' => $owner->siteId])
            ->scalar();
        $rows = $structureId ? self::blocksIn([(int) $structureId])[(int) $structureId] : [];
        $ids = array_values(array_diff(array_keys($rows), [0]));
        $places = $ids === [] ? [] : self::placesOf($ids, (int) $owner->getCanonicalId());
        // (another that the form didn't have is the draft's own: it was added and removed in the form)
        $isNew = fn(array $place, int $id): bool => $place[0] !== $id && !isset($known[$place[0]]);
        $new = array_filter($places, $isNew, ARRAY_FILTER_USE_BOTH);
        if ($new === []) {
            return $value;
        }

        $value = is_array($value) ? $value : [];
        $uids = NestedElements::originals($ids);
        [$were, $keys] = [[0 => $rows[0]], []];
        foreach (array_values($list) as $i => $key) {
            // (a copy that the draft has made since is still called by what it's one of. A new one has no ID yet)
            $isIt = fn(array $its): bool => isset($its[$key]) || in_array($key, $its, true);
            $id = array_key_first(array_filter($uids, $isIt)) ?? -1 - $i;
            $posted = $value['blocks']["uid:$key"] ?? $value['blocks'][$key] ?? [];
            $were[$id] = ['level' => (int) ($posted['level'] ?? $rows[$id]['level'] ?? 1)] + ($rows[$id] ?? $rows[0]);
            $keys[$id] = $key;
        }
        $new = array_diff_key($new, $were);
        // (nor one in a block that was removed in the form)
        $outside = self::outsideTheirs(array_keys($new), array_intersect_key($places, $were + $new));
        $new = array_intersect_key($rows, array_diff_key($new, array_flip($outside)));

        $usesIds = $keys !== [] && !array_filter($keys, fn($key): bool => StringHelper::isUUID((string) $key));
        $value['sortOrder'] = [];
        foreach (array_diff_key(self::inOrder($were, $were + $new, $places), [0 => true]) as $id => $row) {
            $key = $keys[$id] ?? ($usesIds ? (string) $id : $uids[$id][$id]);
            $value['sortOrder'][] = $key;
            // (what it's in was moved into another)
            if (isset($new[$id]) && (int) $new[$id]['level'] !== $row['level']) {
                $value['blocks'][$usesIds ? $key : "uid:$key"]['level'] = $row['level'];
            }
        }

        return $value;
    }

    /**
     * To be called before a merge
     *
     * @return array<int, Rows>|null The draft's blocks by structure, for putBack(). Null without Neo
     */
    public static function prepare(Entry $draft): ?array
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('neo')) {
            return null;
        }
        self::shareStructures($draft);

        return self::blocksOf((int) $draft->id);
    }

    /**
     * Neo gives a new draft a structure for each language, and puts the page's new blocks into one of them. In the
     * others they had no place, so they came first, and if the test was in one of those, they did on the page too once
     * the variant was published (R46-C-B2). Now the languages that share a structure on the page do in the draft as
     * well, as Neo does it itself once someone has changed the field there.
     *
     * A field that the page got after the draft was made has no structure there. Neo makes them as it merges the page's
     * first blocks, but leaves out the draft's own language if it has begun with another. The variant showed none of
     * these blocks, and publishing it took them from the page (R54-P1-2).
     */
    private static function shareStructures(Entry $draft): void
    {
        $draftId = (int) $draft->id;
        $rows = (new Query())
            ->select(['id', 'ownerId', 'structureId', 'fieldId', 'siteId'])
            ->from('{{%neoblockstructures}}')
            ->where(['ownerId' => [$draftId, (int) $draft->getCanonicalId()]])
            ->andWhere(['not', ['siteId' => null]])
            ->all();
        $onPage = $groups = [];
        foreach ($rows as $row) {
            if ((int) $row['ownerId'] !== $draftId) {
                $onPage[$row['fieldId']][$row['siteId']] = (int) $row['structureId'];
            }
        }
        $missing = $onPage;
        foreach ($rows as $row) {
            $pagesId = $onPage[$row['fieldId']][$row['siteId']] ?? null;
            if ((int) $row['ownerId'] === $draftId && $pagesId !== null) {
                $groups[$pagesId][(int) $row['id']] = (int) $row['structureId'];
                unset($missing[$row['fieldId']][$row['siteId']]);
            }
        }

        $sharedIds = [];
        foreach ($groups as $pagesId => $structureIds) {
            if (count(array_unique($structureIds)) === 1) {
                $sharedIds[$pagesId] = current($structureIds);
                continue;
            }
            // (the one that has the new blocks so far)
            $blocks = self::blocksIn($structureIds);
            $sizes = array_map('count', $blocks);
            $sharedIds[$pagesId] = $sharedId = (int) array_search(max($sizes), $sizes, true);
            foreach (array_diff($structureIds, [$sharedId]) as $id => $structureId) {
                if (array_diff_key($blocks[$structureId], $blocks[$sharedId]) === []) {
                    Db::update('{{%neoblockstructures}}', ['structureId' => $sharedId], ['id' => $id], [], false);
                    Craft::$app->getStructures()->deleteStructureById($structureId);
                }
            }
        }

        foreach ($missing as $fieldId => $pagesIds) {
            foreach ($pagesIds as $siteId => $pagesId) {
                $sharedIds[$pagesId] ??= self::emptyStructureLike($pagesId);
                Db::insert('{{%neoblockstructures}}', [
                    'structureId' => $sharedIds[$pagesId],
                    'ownerId' => $draftId,
                    'fieldId' => $fieldId,
                    'siteId' => $siteId,
                ]);
            }
        }
    }

    /** @return int Its ID */
    private static function emptyStructureLike(int $structureId): int
    {
        $structures = Craft::$app->getStructures();
        $structure = new Structure(['maxLevels' => $structures->getStructureById($structureId)?->maxLevels]);
        $structures->saveStructure($structure);

        return (int) $structure->id;
    }

    /** @return array<int, Rows> By structure: for each field, there's one for all languages that share its blocks */
    private static function blocksOf(int $entryId): array
    {
        return self::blocksIn((new Query())
            ->select(['structureId'])
            ->from('{{%neoblockstructures}}')
            ->where(['ownerId' => $entryId])
            ->column());
    }

    /**
     * @param array<int|string> $structureIds
     * @return array<int, Rows>
     */
    private static function blocksIn(array $structureIds): array
    {
        $rows = $structureIds === [] ? [] : (new Query())
            ->select(['id', 'structureId', 'elementId', 'lft', 'rgt', 'level'])
            ->from(Table::STRUCTUREELEMENTS)
            ->where(['structureId' => $structureIds])
            ->orderBy(['lft' => SORT_ASC])
            ->all();
        $blocks = array_fill_keys($structureIds, []);
        foreach ($rows as $row) {
            $blocks[(int) $row['structureId']][(int) $row['elementId']] = $row;
        }

        return $blocks;
    }

    /**
     * @param array<int, Rows>|null $before What prepare() said
     * @param bool $isSaved Whether the page may have been saved since the merge before this one
     * @param bool $isReverted Whether it may have been reverted since
     */
    public static function putBack(Entry $draft, ?array $before, bool $isSaved, bool $isReverted): void
    {
        $structureIds = array_keys($before ?? []);
        $now = self::blocksIn($structureIds);
        $idsIn = fn(array $blocks): array => array_merge([], ...array_map('array_keys', array_values($blocks)));
        $addedIds = array_diff($idsIn($now), $idsIn($before ?? []), [0]);
        [$draftId, $pageId] = [(int) $draft->id, (int) $draft->getCanonicalId()];
        $goneIds = self::deletedOnPage($now, $pageId);
        self::keepPlaces($goneIds, $draftId);
        $places = [];
        if ($addedIds !== []) {
            $places = self::placesOf($idsIn($now), $pageId);
            $removedIds = self::removedAmong($addedIds, $draft, $isSaved, $isReverted);
            $theirs = array_diff_key($places, array_flip($removedIds));
            array_push($goneIds, ...$removedIds, ...self::outsideTheirs($addedIds, $theirs));
            // (once a block that was gone from the page is back, Neo gives the draft a copy, and leaves it the page's
            // own too: visitors saw it twice)
            $blockIds = (new Query())->select(['canonicalId'])->from(Table::ELEMENTS)->where(['id' => $addedIds]);
            Db::delete(Table::ELEMENTS_OWNERS, ['ownerId' => $draftId, 'elementId' => $blockIds]);
        }
        foreach ($goneIds as $id) {
            Craft::$app->getElements()->deleteElementById($id, hardDelete: true);
        }
        $now = $goneIds === [] ? $now : self::blocksIn($structureIds);
        foreach ($before ?? [] as $structureId => $were) {
            $are = $now[$structureId];
            if (isset($are[0])) {
                $were = $were === [] ? [0 => $are[0]] : self::stillThere($were, $are);
                self::arrange(self::inOrder($were, $are, $places), $are, $draftId);
            }
        }
    }

    /**
     * The draft's copies of blocks that the page has deleted, as long as nobody has changed them there. What the page
     * got and lost again during the test stayed in the variant, and was back on the page with it (R46-C-R1): Neo means
     * to delete these too, but looks for the page's among those that have a place, and Craft takes that from a deleted
     * one. Those that the draft's editor has changed stay, with the groups that they're in, or that have new ones of
     * the draft's in them.
     *
     * @param array<int, Rows> $blocks The draft's
     * @return int[]
     */
    private static function deletedOnPage(array $blocks, int $pageId): array
    {
        $isOnPage = ['and', '[[page.elementId]] = [[own.id]]', ['page.ownerId' => $pageId]];
        $own = (new Query())
            ->select(['own.id', 'own.canonicalId', 'own.enabled', 'wasEnabled' => 'block.enabled'])
            ->from(['own' => Table::ELEMENTS])
            ->leftJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[own.canonicalId]]')
            ->leftJoin(['page' => Table::ELEMENTS_OWNERS], $isOnPage)
            ->where(['own.id' => array_merge([], ...array_map('array_keys', array_values($blocks)))])
            ->andWhere([
                'or',
                ['not', ['block.dateDeleted' => null]],
                ['own.canonicalId' => null, 'page.elementId' => null],
            ])
            ->indexBy('id')
            ->all();
        // (Craft doesn't record that a block was hidden or shown)
        $isDeleted = fn(array $block): bool => $block['canonicalId'] !== null
            && $block['enabled'] == $block['wasEnabled'] && !NestedElements::isChanged((int) $block['id']);
        $deleted = array_filter($own, $isDeleted);
        foreach ($deleted === [] ? [] : $blocks as $rows) {
            foreach (array_diff_key(array_intersect_key($rows, $own), $deleted) as $staying) {
                $isAround = fn(array $row): bool => $row['lft'] < $staying['lft'] && $row['rgt'] > $staying['rgt'];
                $deleted = array_diff_key($deleted, array_filter($rows, $isAround));
            }
        }

        return array_keys($deleted);
    }

    /**
     * A block that the page has deleted may come back to it. If a draft shares it, Craft keeps the draft's place for it
     * among its owner's. Without one for a copy that goes, the block would count as removed by the draft's editor (see
     * removedAmong()), and publishing would take it from the page (R47-C-1)
     *
     * @param int[] $copyIds
     */
    private static function keepPlaces(array $copyIds, int $draftId): void
    {
        $places = $copyIds === [] ? [] : (new Query())
            ->select(['copy.canonicalId', 'its.sortOrder'])
            ->from(['its' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['copy' => Table::ELEMENTS], '[[copy.id]] = [[its.elementId]]')
            ->where(['its.ownerId' => $draftId, 'copy.id' => $copyIds])
            ->pairs();
        foreach ($places as $blockId => $sortOrder) {
            $place = ['elementId' => $blockId, 'ownerId' => $draftId, 'sortOrder' => $sortOrder];
            Db::upsert(Table::ELEMENTS_OWNERS, $place, false);
        }
    }

    /**
     * Those of a draft's new copies whose block its editor had removed from it: the page had that block when the draft
     * was made, the editor has changed the field, and the draft has no place for the block any more. If the page hasn't
     * been saved since the last merge, that goes for one that the page got later too: the draft got it then. (Otherwise
     * not: a form of the draft that was open when the page got it leaves it out when it's saved, without anyone having
     * removed it. If it was the page that had lost it, the draft still has a place for it, or a copy of its own that
     * was deleted then.)
     *
     * @param int[] $addedIds
     * @return int[]
     */
    private static function removedAmong(array $addedIds, Entry $draft, bool $isSaved, bool $isReverted): array
    {
        $deletedCopies = (new Query())
            ->select(['copy.canonicalId'])
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['its' => self::TABLE], '[[its.id]] = [[copy.id]]')
            ->where(['its.primaryOwnerId' => $draft->id])
            ->andWhere(['and', ['not', ['copy.dateDeleted' => null]], ['not', ['copy.canonicalId' => null]]])
            ->column();
        // (Neo's part of Craft's clean-up forgets where a deleted block was, also in drafts. A revert then puts the
        // revision's own block on the page: it can be older than the draft, but the page didn't have it then, R48-D5)
        $created = Db::prepareDateForDb($draft->dateCreated);
        $isEarlierCopy = [
            'and', '[[past.canonicalId]] = [[its.elementId]]', ['not', ['past.revisionId' => null]],
            ['<=', 'past.dateCreated', $created],
        ];
        $backSince = (new Query())
            ->select(['its.elementId'])
            ->from(['its' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['revision' => Table::ELEMENTS], '[[revision.id]] = [[its.ownerId]]')
            ->innerJoin(['copy' => Table::ELEMENTS], '[[copy.canonicalId]] = [[its.elementId]]')
            ->leftJoin(['past' => Table::ELEMENTS], $isEarlierCopy)
            ->where(['copy.id' => $addedIds, 'past.id' => null])
            ->andWhere(['not', ['revision.revisionId' => null]]);
        $wasOnPage = ['and', ['<=', 'block.dateCreated', $created], [
            'or', ['not', ['block.id' => $backSince]], ['block.id' => $deletedCopies],
        ]];

        return array_map('intval', (new Query())
            ->select(['copy.id'])
            ->distinct()
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[copy.canonicalId]]')
            ->innerJoin(['neo' => self::TABLE], '[[neo.id]] = [[copy.id]]')
            ->innerJoin(['changed' => Table::CHANGEDFIELDS], '[[changed.fieldId]] = [[neo.fieldId]]')
            ->leftJoin(['place' => Table::ELEMENTS_OWNERS], [
                'and', '[[place.elementId]] = [[block.id]]', ['place.ownerId' => $draft->id],
            ])
            ->where(['copy.id' => $addedIds, 'changed.elementId' => $draft->id, 'place.elementId' => null])
            ->andWhere($isSaved ? $wasOnPage : [])
            ->andWhere($isReverted ? ['not', ['block.id' => $deletedCopies]] : [])
            ->column());
    }

    /**
     * Those of a draft's new copies whose block is in one that the draft doesn't have: its editor had removed that.
     * (Only the nearest counts. That editor may have moved it out of another before they removed the other, R47-C-2)
     *
     * @param int[] $addedIds
     * @param array<int, array{int, int[], int[]}> $places See placesOf(): what the draft has
     * @return int[]
     */
    private static function outsideTheirs(array $addedIds, array $places): array
    {
        $added = array_flip($addedIds);
        $theirs = array_column(array_diff_key($places, $added), 0, 0);
        $outside = [];
        // (in the page's order, each comes after what it's in)
        foreach (array_intersect_key($places, $added) as $id => [$blockId, $outer]) {
            if ($outer === [] || isset($theirs[$outer[count($outer) - 1]])) {
                $theirs[$blockId] = $blockId;
            } else {
                $outside[] = $id;
            }
        }

        return $outside;
    }

    /**
     * Where the page has the blocks that a draft has, or has copies of
     *
     * @param int[] $ids The draft's
     * @return array<int, array{int, int[], int[]}> By the draft's block, in the page's order: the page's, those that
     *     it's in (the outermost first), and those before it in the same one (the nearest first)
     */
    private static function placesOf(array $ids, int $pageId): array
    {
        $onPage = [];
        foreach (self::blocksOf($pageId) as $rows) {
            $outer = $previous = [];
            foreach (array_diff_key($rows, [0 => true]) as $id => $row) {
                array_splice($outer, (int) $row['level'] - 1);
                $in = $outer === [] ? 0 : $outer[count($outer) - 1];
                $onPage[$id] ??= [$outer, $previous[$in] ?? []];
                $previous[$in] = [$id, ...$previous[$in] ?? []];
                $outer[] = $id;
            }
        }
        $copies = (new Query())->select(['id', 'canonicalId'])->from(Table::ELEMENTS)->where(['id' => $ids])->pairs();
        $places = [];
        foreach ($copies as $id => $blockId) {
            $blockId = (int) ($blockId ?? $id);
            $places[(int) $id] = [$blockId, ...$onPage[$blockId] ?? [[], []]];
        }
        $order = array_flip(array_keys($onPage));
        uasort($places, fn(array $a, array $b): int => ($order[$a[0]] ?? -1) <=> ($order[$b[0]] ?? -1));

        return $places;
    }

    /**
     * @param Rows $were
     * @param Rows $are
     * @return Rows Without those that the page has removed. What's left of what was in one of them has moved up
     */
    private static function stillThere(array $were, array $are): array
    {
        foreach (array_diff_key($were, $are) as $gone) {
            foreach ($were as $id => $row) {
                $isInIt = $row['lft'] > $gone['lft'] && $row['rgt'] < $gone['rgt'];
                $were[$id]['level'] = (int) $row['level'] - ($isInIt ? 1 : 0);
            }
        }

        return array_intersect_key($were, $are);
    }

    /**
     * @param Rows $were
     * @param Rows $are
     * @param array<int, array{int, int[], int[]}> $places See placesOf()
     * @return Rows Those that are there in the order that they were in, and each new one where the page has it: in the
     *     same block, behind the nearest one before it that the draft has there
     */
    private static function inOrder(array $were, array $are, array $places): array
    {
        $ids = array_keys($were);
        $levels = array_map(fn(array $row): int => (int) $row['level'], $were);
        $theirs = array_flip(array_map(fn(array $place): int => $place[0], array_intersect_key($places, $were)));
        foreach (array_intersect_key($places, array_diff_key($are, $were)) as $id => [$blockId, $outer, $previous]) {
            $outerId = $outer === [] ? 0 : $theirs[$outer[count($outer) - 1]] ?? 0;
            $level = $levels[$outerId] + 1;
            // Behind each of the blocks in the same one, and what's in that
            [$first, $behind, $last] = [(int) array_search($outerId, $ids, true) + 1, [], 0];
            for ($place = $first; isset($ids[$place]) && $levels[$ids[$place]] >= $level; $place++) {
                $last = $levels[$ids[$place]] === $level ? $ids[$place] : $last;
                $behind[$last] = $place + 1;
            }
            $isInIt = fn(int $block): bool => isset($theirs[$block], $behind[$theirs[$block]]);
            $nearest = array_filter($previous, $isInIt);
            $place = $nearest === [] ? $first : $behind[$theirs[reset($nearest)]];
            array_splice($ids, $place, 0, [$id]);
            [$levels[$id], $theirs[$blockId]] = [$level, $id];
        }

        return array_map(fn(int $id): array => ['level' => $levels[$id]] + $are[$id], array_combine($ids, $ids));
    }

    /**
     * @param Rows $rows The structure's rows in the order they're to have
     * @param Rows $are As they're stored
     */
    private static function arrange(array $rows, array $are, int $draftId): void
    {
        [$place, $open] = [0, []];
        foreach ([...array_keys($rows), null] as $id) {
            $level = $id === null ? 0 : (int) $rows[$id]['level'];
            while ($open !== [] && (int) $rows[end($open)]['level'] >= $level) {
                $rows[array_pop($open)]['rgt'] = ++$place;
            }
            if ($id !== null) {
                $rows[$id]['lft'] = ++$place;
                $open[] = $id;
            }
        }

        foreach ($rows as $id => $row) {
            // (compared as they are: numbers or texts, by database)
            if ($row != $are[$id]) {
                $new = array_intersect_key($row, ['lft' => 1, 'rgt' => 1, 'level' => 1]);
                Db::update(Table::STRUCTUREELEMENTS, $new, ['id' => $row['id']], [], false);
            }
        }

        $ids = array_values(array_diff(array_keys($rows), [0]));
        $orders = (new Query())
            ->select(['elementId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['ownerId' => $draftId, 'elementId' => $ids])
            ->pairs();
        foreach ($ids as $i => $id) {
            if ((int) ($orders[$id] ?? 0) !== $i + 1) {
                $isIt = ['ownerId' => $draftId, 'elementId' => $id];
                Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $i + 1], $isIt, [], false);
            }
        }
    }
}
