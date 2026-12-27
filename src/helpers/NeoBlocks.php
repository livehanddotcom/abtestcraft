<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;

/**
 * The blocks of Neo, another plugin's field, in a variant. Neo merges the page's into a draft itself, and gets two
 * things wrong (5.5.16):
 * - It gives the draft every block that was saved on the page since the draft was made. One that the variant's editor
 *   had removed was back once someone corrected it on the page, or ran `resave/entries`: that saves all of them.
 * - It puts the draft's own copy of a block that has changed on the page before the first one.
 *
 * Craft only merges a draft if its page was saved. This plugin also does before each publishing: visitors had seen the
 * variant without the block, and then the page had it (R45-S1-3). So after a merge, the variant has the blocks that it
 * had, in their places, and the page's new ones.
 *
 * @phpstan-type Rows array<int, array{id: int|string, structureId: int|string, elementId: int|string|null,
 *     lft: int|string, rgt: int|string, level: int|string}>
 */
final class NeoBlocks
{
    /**
     * @return Rows Where a draft's blocks are: the rows of their structures. (Neo has one for each site, or one for
     *     all that share the blocks)
     */
    public static function placesIn(Entry $draft): array
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('neo')) {
            return [];
        }
        $structureIds = (new Query())
            ->select(['structureId'])
            ->from('{{%neoblockstructures}}')
            ->where(['ownerId' => $draft->id])
            ->column();

        return $structureIds === [] ? [] : (new Query())
            ->select(['id', 'structureId', 'elementId', 'lft', 'rgt', 'level'])
            ->from(Table::STRUCTUREELEMENTS)
            ->where(['structureId' => $structureIds])
            ->orderBy(['structureId' => SORT_ASC, 'lft' => SORT_ASC])
            ->indexBy('id')
            ->all();
    }

    /**
     * @param Rows $before What placesIn() said before a merge
     * @param bool $isReverted Whether the page may have been reverted since the merge before that
     */
    public static function putBack(Entry $draft, array $before, bool $isReverted): void
    {
        $addedIds = array_column(array_diff_key(self::placesIn($draft), $before), 'elementId');
        if ($addedIds !== []) {
            foreach (self::removedAmong($addedIds, $draft, $isReverted) as $id) {
                Craft::$app->getElements()->deleteElementById($id, hardDelete: true);
            }
            // (once a block that was gone from the page is back, Neo gives the draft a copy, and leaves it the page's
            // own too: visitors saw it twice)
            $blockIds = (new Query())->select(['canonicalId'])->from(Table::ELEMENTS)->where(['id' => $addedIds]);
            Db::delete(Table::ELEMENTS_OWNERS, ['ownerId' => $draft->id, 'elementId' => $blockIds]);
        }
        $now = self::placesIn($draft);
        foreach (array_unique(array_column($before, 'structureId')) as $structureId) {
            $isInIt = fn(array $row): bool => $row['structureId'] === $structureId;
            [$were, $are] = [array_filter($before, $isInIt), array_filter($now, $isInIt)];
            if (isset($are[array_key_first($were)])) {
                self::arrange(self::inOrder(self::stillThere($were, $are), $are), $are, (int) $draft->id);
            }
        }
    }

    /**
     * Those of a draft's new copies whose block its editor had removed from it: the page had that block when the draft
     * was made, the editor has changed the field, and the draft has no place for the block any more. (A block that the
     * page got later isn't among them: a form of the draft that was open then leaves it out when it's saved, without
     * anyone having removed it. If it was the page that had lost it, the draft still has a place for it, or a copy of
     * its own that was deleted then.)
     *
     * @param array<int|string> $addedIds
     * @return int[]
     */
    private static function removedAmong(array $addedIds, Entry $draft, bool $isReverted): array
    {
        $deletedCopies = (new Query())
            ->select(['copy.canonicalId'])
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['its' => Table::ELEMENTS_OWNERS], '[[its.elementId]] = [[copy.id]]')
            ->where(['its.ownerId' => $draft->id])
            ->andWhere(['and', ['not', ['copy.dateDeleted' => null]], ['not', ['copy.canonicalId' => null]]]);

        return array_map('intval', (new Query())
            ->select(['copy.id'])
            ->distinct()
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[copy.canonicalId]]')
            ->innerJoin(['neo' => '{{%neoblocks}}'], '[[neo.id]] = [[copy.id]]')
            ->innerJoin(['changed' => Table::CHANGEDFIELDS], '[[changed.fieldId]] = [[neo.fieldId]]')
            ->leftJoin(['place' => Table::ELEMENTS_OWNERS], [
                'and', '[[place.elementId]] = [[block.id]]', ['place.ownerId' => $draft->id],
            ])
            ->where(['copy.id' => $addedIds, 'changed.elementId' => $draft->id, 'place.elementId' => null])
            ->andWhere(['<=', 'block.dateCreated', Db::prepareDateForDb($draft->dateCreated)])
            ->andWhere($isReverted ? ['not', ['block.id' => $deletedCopies]] : [])
            ->column());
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
     * @return Rows Those that are there in the order that they were in, and each new one behind the one that Neo has
     *     put it behind
     */
    private static function inOrder(array $were, array $are): array
    {
        $ids = array_keys($were);
        $levels = array_column($were, 'level', 'id') + array_column($are, 'level', 'id');
        $previousId = $ids[0]; // (the structure itself)
        foreach (array_keys($are) as $id) {
            if (!isset($were[$id])) {
                $place = (int) array_search($previousId, $ids, true) + 1;
                while (isset($ids[$place]) && $levels[$ids[$place]] > $levels[$id]) {
                    $place++; // (what's in the one before it)
                }
                array_splice($ids, $place, 0, [$id]);
            }
            $previousId = $id;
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
                Db::update(Table::STRUCTUREELEMENTS, $new, ['id' => $id], [], false);
            }
        }

        $elementIds = array_values(array_filter(array_column($rows, 'elementId')));
        $orders = (new Query())
            ->select(['elementId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['ownerId' => $draftId, 'elementId' => $elementIds])
            ->pairs();
        foreach ($elementIds as $i => $elementId) {
            if ((int) ($orders[$elementId] ?? 0) !== $i + 1) {
                $isIt = ['ownerId' => $draftId, 'elementId' => $elementId];
                Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $i + 1], $isIt, [], false);
            }
        }
    }
}
