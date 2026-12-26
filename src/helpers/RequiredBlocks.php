<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\events\ModelEvent;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;

/**
 * Required fields of nested elements (Matrix and the like), in variants and other drafts of a tested page.
 *
 * From 5.9.0 to 5.12.1, each time Craft saves an element it saves all blocks in such a field again, and it does that
 * instead of merging them. So a variant never got what the page changed in them, and publishing it deleted the blocks
 * the page got during the test. The blocks a variant shares are the page's own: saving those merged the page into the
 * variant, which saved them again, without end (R44-O-8). Up to 5.9.22 it also gave them the variant's order on the
 * page.
 *
 * Craft 5.12.2 only does it for what it was meant for, an entry that's published for the first time. So here such a
 * field doesn't count as required while the blocks of a draft of a tested page, or of something in it, are being saved
 * or merged.
 */
final class RequiredBlocks
{
    /** Craft's versions that do this: from the first, up to before the second */
    private const VERSIONS = ['5.9.0', '5.12.2'];

    /** @var array<int, CustomField[]> By element ID, what doesn't count as required at the moment */
    private static array $optional = [];

    public static function registerEvents(): void
    {
        [$first, $fixed] = self::VERSIONS;
        $version = Craft::$app->getVersion();
        if (version_compare($version, $first, '<') || version_compare($version, $fixed, '>=')) {
            return;
        }
        // The blocks are saved after an element itself, and its versions for other sites, have been. (Those can be
        // validated, for which the field does count as required)
        Event::on(Element::class, Element::EVENT_AFTER_SAVE, function (ModelEvent $event) {
            $element = $event->sender;
            // (a copy gets its blocks from what it's a copy of, and a page itself is in no draft)
            $isCopy = $element->propagateRequired || $element->duplicateOf !== null;
            $isPage = $element->getIsCanonical() && !self::isNested($element);
            $fields = $isCopy || $isPage ? [] : self::fieldsIn($element->getFieldLayout());
            if ($fields !== []) {
                $makeOptional = fn() => self::makeOptional((int) $element->id, $fields);
                FailOpen::run('Saving the required fields of a draft', $makeOptional);
            }
        });
        Event::on(Element::class, Element::EVENT_AFTER_PROPAGATE, function (ModelEvent $event) {
            self::makeRequired([(int) $event->sender->id]);
        });
        Event::on(Element::class, Element::EVENT_BEFORE_SAVE, function (ModelEvent $event) {
            // (a page: whatever is left was left by a save that failed)
            $isNested = self::isNested($event->sender);
            self::makeRequired($isNested ? [(int) $event->sender->id] : array_keys(self::$optional));
        });
    }

    private static function isNested(ElementInterface $element): bool
    {
        return $element instanceof NestedElementInterface && $element->getPrimaryOwnerId() !== null;
    }

    /** @param FieldInterface[] $fields */
    private static function makeOptional(int $elementId, array $fields): void
    {
        if (!ABTestCraft::getInstance()->variantBlocks->isInDraft($elementId)) {
            return;
        }
        // (these belong to the entry type, not to this entry)
        foreach ($fields as $field) {
            $field->layoutElement->required = false;
            self::$optional[$elementId][] = $field->layoutElement;
        }
    }

    /** @param int[] $elementIds */
    private static function makeRequired(array $elementIds): void
    {
        foreach ($elementIds as $id) {
            foreach (self::$optional[$id] ?? [] as $layoutElement) {
                $layoutElement->required = true;
            }
            unset(self::$optional[$id]);
        }
    }

    /**
     * Whether a variant may lack blocks of the page because of this: what was changed in a required field before the
     * update to 1.11.1. Nobody can tell from what's stored which Craft version the site had at the time.
     *
     * @param int $ownerId The variant, or its copy of the block that the field is in
     * @param string $at As the database has it (UTC)
     */
    public static function wereSkipped(int $ownerId, int $fieldId, string $at): bool
    {
        if (version_compare(Craft::$app->getVersion(), self::VERSIONS[0], '<')) {
            return false;
        }
        $updatedAt = UpdateTime::of1111();

        return ($updatedAt === null || $at < $updatedAt) && in_array($fieldId, self::fieldIdsOf([$ownerId]), true);
    }

    /**
     * Whether an element, or a block in it at any depth, has such a field
     */
    public static function areIn(int $elementId): bool
    {
        $ids = version_compare(Craft::$app->getVersion(), self::VERSIONS[0], '<') ? [] : [$elementId];
        for ($depth = 0; $ids !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            if (self::fieldIdsOf($ids) !== []) {
                return true;
            }
            $ids = array_merge(...array_map('array_keys', array_values(NestedElements::belongingTo($ids, false))));
        }

        return false;
    }

    /**
     * @param int[] $elementIds
     * @return int[] The required fields of nested elements in their field layouts
     */
    private static function fieldIdsOf(array $elementIds): array
    {
        $layoutIds = (new Query())
            ->select(['fieldLayoutId'])
            ->distinct()
            ->from(Table::ELEMENTS)
            ->where(['id' => $elementIds])
            ->andWhere(['not', ['fieldLayoutId' => null]])
            ->column();
        $fieldIds = [];
        foreach ($layoutIds as $layoutId) {
            $fields = self::fieldsIn(Craft::$app->getFields()->getLayoutById((int) $layoutId));
            array_push($fieldIds, ...array_map(fn(FieldInterface $field) => (int) $field->id, $fields));
        }

        return $fieldIds;
    }

    /** @return FieldInterface[] */
    private static function fieldsIn(?FieldLayout $layout): array
    {
        return array_filter(
            $layout?->getCustomFields() ?? [],
            fn(FieldInterface $field) => $field->layoutElement->required && NestedElements::managerOf($field) !== null
        );
    }
}
