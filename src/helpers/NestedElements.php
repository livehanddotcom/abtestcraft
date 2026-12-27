<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\NestedElementManager;
use craft\helpers\Db;
use craft\helpers\Json;

/**
 * What Craft has stored about nested elements ("blocks" here: the entries in Matrix and CKEditor fields, addresses and
 * content blocks), read from its tables where no element query gives it.
 *
 * A block belongs to one element, its primary owner. Drafts share the page's blocks until they change one: then they
 * get their own copy, which has the page's block as its canonical element.
 */
final class NestedElements
{
    /** How deep blocks in blocks are followed */
    public const MAX_DEPTH = 10;

    /**
     * For a query of a draft's blocks (`e`) with what each is a copy of (`c`): not the draft of a copy. That holds what
     * someone typed in the slideout of a block that the draft has its own copy of, and Craft stores it among the
     * draft's blocks. It isn't one of them: saving the slideout applies it to the copy. Taken for one, it made
     * everything in that copy count as changed by the variant, and nothing the page changed in it reached the variant
     * any more (R44-O-7).
     */
    public const NOT_OF_A_COPY = ['or', ['e.draftId' => null], ['c.canonicalId' => null]];

    /** Craft 5.8 and later (earlier versions don't have the constant for it either) */
    public const CONTENT_BLOCKS = '{{%contentblocks}}';

    /**
     * The tables of elements that can be nested: entries, addresses and (Craft 5.8+) content blocks
     *
     * @return string[]
     */
    public static function tables(): array
    {
        $schema = Craft::$app->getDb()->getSchema();

        return array_values(array_filter(
            [Table::ENTRIES, Table::ADDRESSES, self::CONTENT_BLOCKS],
            fn(string $table) => $schema->getTableSchema($table) !== null
        ));
    }

    /**
     * Each nested element's table and primary owner
     *
     * @param int[] $ids
     * @return array<int, array{string, int|null}>
     */
    public static function primaryOwners(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach (self::tables() as $table) {
            $rows = (new Query())->select(['id', 'primaryOwnerId'])->from($table)->where(['id' => $ids])->all();
            foreach ($rows as $row) {
                $owner = $row['primaryOwnerId'];
                $found[(int) $row['id']] = [$table, $owner === null ? null : (int) $owner];
            }
        }

        return $found;
    }

    /**
     * @return array{id: int|string, canonicalId: int|string|null, draftId: int|string|null, isInDraft: bool}|null The
     *     page an element is in, or the draft of one, or that element itself. In between can be a slideout's draft that
     *     isn't saved yet: it belongs to the page until then, but what's in it is as much a draft's as what's in a
     *     draft of the page
     */
    public static function outermost(int $id): ?array
    {
        $ids = [$id];
        for ($depth = 0; $depth <= self::MAX_DEPTH; $depth++) {
            $ownerId = self::primaryOwners([$id])[$id][1] ?? null;
            if ($ownerId === null) {
                break;
            }
            $ids[] = $id = $ownerId;
        }
        $rows = (new Query())
            ->select(['id', 'canonicalId', 'draftId'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $ids])
            ->indexBy('id')
            ->all();
        if (!isset($rows[$id])) {
            return null;
        }

        return $rows[$id] + ['isInDraft' => array_filter(array_column($rows, 'draftId')) !== []];
    }

    /**
     * The blocks that belong to elements, not those they share: by element, each block's ID => what it's a copy of, if
     * anything
     *
     * @param int[] $ownerIds
     * @return array<int, array<int, int|null>>
     */
    public static function belongingTo(array $ownerIds, bool $withDeleted = true): array
    {
        $found = array_fill_keys($ownerIds, []);
        foreach ($ownerIds === [] ? [] : self::tables() as $table) {
            $query = (new Query())
                ->select(['e.id', 'e.canonicalId', 'n.primaryOwnerId'])
                ->from(['n' => $table])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[n.id]]')
                ->where(['n.primaryOwnerId' => $ownerIds, 'e.draftId' => null, 'e.revisionId' => null])
                ->orderBy(['e.id' => SORT_ASC]);
            if (!$withDeleted) {
                $query->andWhere(['e.dateDeleted' => null]);
            }
            foreach ($query->all() as $row) {
                $canonicalId = $row['canonicalId'];
                $found[(int) $row['primaryOwnerId']][(int) $row['id']] = $canonicalId === null
                    ? null
                    : (int) $canonicalId;
            }
        }

        return $found;
    }

    /**
     * Make copies blocks of their own, with those that belong to them, at any depth
     *
     * @param int[] $ids
     * @return array<int, int> What they were copies of, by ID
     */
    public static function unlink(array $ids): array
    {
        $links = [];
        for ($depth = 0; $ids !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $isLinked = ['and', ['id' => $ids], ['not', ['canonicalId' => null]]];
            $links += (new Query())->select(['id', 'canonicalId'])->from(Table::ELEMENTS)->where($isLinked)->pairs();
            Db::update(Table::ELEMENTS, ['canonicalId' => null], ['id' => $ids], [], false);
            $ids = array_merge(...array_map('array_keys', array_values(self::belongingTo($ids))));
        }

        return array_map('intval', $links);
    }

    /**
     * What drafts have inside their own blocks is a copy of nothing from now on
     *
     * @param int[] $draftIds
     */
    public static function unlinkInsideBlocks(array $draftIds): void
    {
        $owners = $draftIds;
        for ($depth = 0; $owners !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $blocks = array_replace(...self::belongingTo($owners));
            $copyIds = array_keys(array_filter($blocks));
            if ($depth > 0 && $copyIds !== []) {
                Db::update(Table::ELEMENTS, ['canonicalId' => null], ['id' => $copyIds], [], false);
            }
            $owners = array_keys($blocks);
        }
    }

    /**
     * What the page had deleted before a draft was made, the draft's editor can't have removed. Once it's back on the
     * page, because someone has reverted that, it belongs in the draft too. From 5.12.7, Craft doesn't give a new draft
     * the places of such blocks. So a variant lacked them then, and publishing it deleted them from the page again
     * (R45-E1-2).
     *
     * @param int[] $copyIds Drafts, and their own copies of blocks
     * @return list<array{elementId: int|string, ownerId: int|string, sortOrder: int|string|null}>
     */
    public static function placesLackedBy(array $copyIds): array
    {
        return version_compare(Craft::$app->getVersion(), '5.12.7', '<') ? [] : (new Query())
            ->select(['elementId' => 'page.elementId', 'ownerId' => 'copy.id', 'sortOrder' => 'page.sortOrder'])
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['page' => Table::ELEMENTS_OWNERS], '[[page.ownerId]] = [[copy.canonicalId]]')
            ->innerJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[page.elementId]]')
            ->leftJoin(
                ['own' => Table::ELEMENTS_OWNERS],
                '[[own.elementId]] = [[page.elementId]] and [[own.ownerId]] = [[copy.id]]'
            )
            ->where(['copy.id' => $copyIds, 'block.draftId' => null, 'own.elementId' => null])
            ->andWhere('[[block.dateDeleted]] <= [[copy.dateCreated]]')
            ->all();
    }

    /** @param int[] $copyIds See placesLackedBy() */
    public static function givePlacesTo(array $copyIds): void
    {
        foreach (self::placesLackedBy($copyIds) as $place) {
            Db::upsert(Table::ELEMENTS_OWNERS, $place, false, [], false);
        }
    }

    /**
     * A draft and its own copies of the page's blocks, and of the blocks inside those, at any depth, in the order they
     * have in it, deleted ones too: each one's ID => what it's a copy of
     *
     * Also the draft of a page's block that someone has typed in, in its slideout: once that's saved, it's the draft's
     * own copy. And a copy that has lost its link (R44-E-1), if it still shares a block inside with the page's: nothing
     * else does that.
     *
     * @param array<int, int> $known Such copies, and what they're copies of: those found once stay known
     * @return array<int, int>
     */
    public static function copiesIn(Entry $draft, array &$known = []): array
    {
        $canonicalIds = [(int) $draft->id => (int) $draft->getCanonicalId()];
        $owners = [(int) $draft->id];
        for ($depth = 0; $owners !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $rows = (new Query())
                ->select(['e.id', 'e.canonicalId'])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->leftJoin(['c' => Table::ELEMENTS], '[[c.id]] = [[e.canonicalId]]')
                ->where(['o.ownerId' => $owners])
                ->andWhere(['not', ['e.canonicalId' => null]])
                ->andWhere(self::NOT_OF_A_COPY)
                ->orderBy(['o.sortOrder' => SORT_ASC])
                ->all();
            $copies = array_map('intval', array_column($rows, 'canonicalId', 'id'));
            // (it can have copies inside too, whether it's one itself or not)
            $unlinkedIds = array_merge(...array_map(
                fn(array $blocks) => array_keys($blocks, null, true),
                array_values(self::belongingTo($owners))
            ));
            $owners = array_values(array_diff([...array_keys($copies), ...$unlinkedIds], array_keys($canonicalIds)));
            $known += self::originalsByWhatsInside($unlinkedIds, $canonicalIds);
            $canonicalIds += $copies + array_intersect_key($known, array_flip($unlinkedIds));
        }

        return $canonicalIds;
    }

    /**
     * @param int[] $unlinkedIds A draft's own blocks that are copies of nothing
     * @param int[] $ownerIds The page, and its blocks that others in the draft are copies of
     * @return array<int, int> The page's block that shares one inside with each, if there's one. (Not what someone has
     *     typed in the slideout of that block: Craft keeps it as a draft, which shares them too)
     */
    private static function originalsByWhatsInside(array $unlinkedIds, array $ownerIds): array
    {
        return $unlinkedIds === [] ? [] : array_map('intval', (new Query())
            ->select(['copy.ownerId', 'original.id'])
            ->distinct()
            ->from(['copy' => Table::ELEMENTS_OWNERS])
            ->innerJoin(
                ['page' => Table::ELEMENTS_OWNERS],
                '[[page.elementId]] = [[copy.elementId]] and [[page.ownerId]] <> [[copy.ownerId]]'
            )
            ->innerJoin(['original' => Table::ENTRIES], '[[original.id]] = [[page.ownerId]]')
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[original.id]]')
            ->where(['copy.ownerId' => $unlinkedIds, 'original.primaryOwnerId' => array_values($ownerIds)])
            ->andWhere(['e.draftId' => null])
            ->pairs());
    }

    /**
     * Elements and what each is a copy of, up to the page's own, which is last: by ID, their UIDs. (A block in the
     * slideout's draft of a variant's own copy is a copy of the variant's, and that's a copy of the page's.)
     *
     * @param int[] $ids
     * @return array<int, array<int, string>>
     */
    public static function originals(array $ids): array
    {
        $found = [];
        $next = array_combine($ids, $ids);
        for ($depth = 0; $next !== [] && $depth < self::MAX_DEPTH; $depth++) {
            $rows = (new Query())
                ->select(['id', 'uid', 'canonicalId'])
                ->from(Table::ELEMENTS)
                ->where(['id' => array_values(array_unique($next))])
                ->indexBy('id')
                ->all();
            foreach ($next as $id => $originalId) {
                $found[$id][$originalId] = (string) ($rows[$originalId]['uid'] ?? '');
                $next[$id] = (int) ($rows[$originalId]['canonicalId'] ?? 0);
            }
            $next = array_filter($next);
        }

        return $found;
    }

    /**
     * Whether a draft's own copy of a block has been edited in the draft, or anything inside it. A card inside is saved
     * by itself, so Craft doesn't always record that the block it's in has changed too.
     *
     * @param bool $orSaved Whether it's enough that someone has saved it, see changedAmong()
     */
    public static function isChanged(int $copyId, bool $orSaved = false): bool
    {
        $ids = [$copyId];
        for ($depth = 0; $ids !== [] && $depth < self::MAX_DEPTH; $depth++) {
            if (self::changedAmong($ids, $orSaved) !== []) {
                return true;
            }
            $inside = array_replace(...self::belongingTo($ids));
            if (in_array(null, $inside, true)) {
                return true; // (a copy of nothing: it was added in the draft)
            }
            $ids = array_keys($inside);
        }

        return false;
    }

    /**
     * What a block shows on each site, with all that's in it: the same as the block it's a copy of, if neither was
     * changed since. What Craft has recorded can say otherwise: a text with entries in it counts as changed by being
     * copied (R44-O-16). So their IDs are left out, and so are empty values, which a copy doesn't have.
     *
     * @return array<mixed>
     */
    public static function lookOf(int $id, int $depth = 0): array
    {
        $rows = (new Query())
            ->select(['s.siteId', 's.title', 's.enabled', 's.content', 'isEnabled' => 'e.enabled', 'n.typeId'])
            ->from(['s' => Table::ELEMENTS_SITES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[s.elementId]]')
            ->leftJoin(['n' => Table::ENTRIES], '[[n.id]] = [[e.id]]')
            ->where(['s.elementId' => $id])
            ->orderBy(['s.siteId' => SORT_ASC])
            ->all();
        foreach ($rows as $key => $row) {
            $values = Json::decodeIfJson($row['content']);
            $values = array_filter(is_array($values) ? $values : [], fn($v) => !in_array($v, [null, '', []], true));
            ksort($values);
            $rows[$key]['content'] = preg_replace('/data-entry-id=\\\\*"\d+/', '', Json::encode($values));
        }
        $address = (new Query())->from(Table::ADDRESSES)->where(['id' => $id])->one() ?: [];
        $address = array_diff_key($address, array_flip(['id', 'primaryOwnerId', 'dateCreated', 'dateUpdated']));

        $inside = $depth >= self::MAX_DEPTH ? [] : (new Query())
            ->select(['e.id', 'e.canonicalId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $id, 'e.dateDeleted' => null, 'e.draftId' => null, 'e.revisionId' => null])
            ->orderBy(['o.sortOrder' => SORT_ASC, 'e.id' => SORT_ASC])
            ->pairs();
        // (one that's next to the block it's a copy of shouldn't be there, see VariantRepairsService)
        $isRight = fn(int|string|null $originalId) => !array_key_exists((int) $originalId, $inside);
        $blockIds = array_keys(array_filter($inside, $isRight));
        $fieldIds = self::fieldIds($blockIds);
        $blocks = [];
        foreach ($blockIds as $blockId) {
            $blocks[$fieldIds[$blockId] ?? 0][] = self::lookOf($blockId, $depth + 1);
        }
        ksort($blocks);

        return [$rows, $address, $blocks];
    }

    /**
     * @param int[] $copyIds
     * @param bool $orSaved Whether those count too that someone has only opened as a card and saved as they were. Up to
     *     5.12.5, Craft recorded a change there: that the block is the draft's now, not the page's
     * @return int[] Those Craft has recorded a change to: they've been edited in the draft themselves
     */
    public static function changedAmong(array $copyIds, bool $orSaved = false): array
    {
        $tables = [
            Table::CHANGEDFIELDS => [],
            Table::CHANGEDATTRIBUTES => $orSaved ? [] : ['not', ['attribute' => 'primaryOwnerId']],
        ];
        $changedIds = [];
        foreach ($copyIds === [] ? [] : $tables as $table => $isEdit) {
            $ids = (new Query())
                ->select(['elementId'])
                ->distinct()
                ->from($table)
                ->where(['elementId' => $copyIds])
                ->andWhere($isEdit)
                ->column();
            $changedIds += array_fill_keys(array_map('intval', $ids), true);
        }

        return array_keys($changedIds);
    }

    /**
     * The field each nested element is in
     *
     * @param int[] $ids
     * @return array<int, int>
     */
    public static function fieldIds(array $ids): array
    {
        $found = [];
        foreach ($ids === [] ? [] : self::tables() as $table) {
            $found += (new Query())->select(['id', 'fieldId'])->from($table)->where(['id' => $ids])->pairs();
        }

        return array_map('intval', $found);
    }

    /**
     * The entries in rich text (CKEditor) that drafts, or their own copies of blocks, have changed: it refers to them
     * by ID. (Craft replaces text that a draft hasn't changed with the page's.)
     *
     * @param int[] $copyIds
     * @return array<int, array<int, int[]>> By copy and field, IDs
     */
    public static function inChangedText(array $copyIds): array
    {
        $fieldIds = [];
        foreach (Craft::$app->getFields()->getAllFields(false) as $field) {
            $fieldId = (int) $field->id;
            if (self::isText($field)) {
                $fieldIds[] = $fieldId;
            }
        }
        $texts = $fieldIds === [] || $copyIds === [] ? [] : (new Query())
            ->select(['f.elementId', 'f.fieldId', 'f.layoutElementUid', 's.content'])
            ->from(['f' => Table::CHANGEDFIELDS])
            ->innerJoin(
                ['s' => Table::ELEMENTS_SITES],
                '[[s.elementId]] = [[f.elementId]] and [[s.siteId]] = [[f.siteId]]'
            )
            ->where(['f.elementId' => $copyIds, 'f.fieldId' => $fieldIds])
            ->all();
        $found = [];
        foreach ($texts as $text) {
            $values = Json::decodeIfJson($text['content']);
            $value = Json::encode(is_array($values) ? $values[$text['layoutElementUid']] ?? null : null);
            // (the quotes have a backslash before them in JSON)
            if (preg_match_all('/data-entry-id=\\\\*"(\d+)/', $value, $matches) > 0) {
                [$copyId, $fieldId] = [(int) $text['elementId'], (int) $text['fieldId']];
                $ids = [...$found[$copyId][$fieldId] ?? [], ...array_map('intval', $matches[1])];
                $found[$copyId][$fieldId] = array_values(array_unique($ids));
            }
        }

        return $found;
    }

    /**
     * @param int[] $copyIds
     * @return int[] See inChangedText()
     */
    public static function idsInChangedText(array $copyIds): array
    {
        $ids = [];
        foreach (self::inChangedText($copyIds) as $idsByField) {
            array_push($ids, ...array_merge(...$idsByField));
        }

        return $ids;
    }

    /**
     * @param int[] $copyIds Drafts' own copies of blocks
     * @return int[] Those that are entries in a rich text that the draft has changed, see inChangedText()
     */
    public static function amongChangedText(array $copyIds): array
    {
        $ownerIds = array_filter(array_unique(array_column(self::primaryOwners($copyIds), 1)));

        return array_values(array_intersect($copyIds, self::idsInChangedText($ownerIds)));
    }

    /** Whether a field is a rich text (CKEditor), which can have entries in it */
    public static function isText(?object $field): bool
    {
        return is_a($field, 'craft\\ckeditor\\Field');
    }

    /** What a field of nested elements (Matrix, Addresses, CKEditor, a plugin's) saves them with, if it's one */
    public static function managerOf(object $field): ?NestedElementManager
    {
        foreach ((new \ReflectionObject($field))->getMethods() as $method) {
            $type = $method->getReturnType();
            if (
                $method->getNumberOfRequiredParameters() === 0
                && $type instanceof \ReflectionNamedType
                && $type->getName() === NestedElementManager::class
            ) {
                $method->setAccessible(true);
                $manager = $method->invoke($field);

                return $manager instanceof NestedElementManager ? $manager : null;
            }
        }

        return null;
    }
}
