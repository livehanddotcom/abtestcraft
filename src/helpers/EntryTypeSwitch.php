<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\ElementContainerFieldInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\FieldLayout;

/**
 * An entry that gets another entry type. Craft stores what's in a field by the place that the field has in the type's
 * layout, and that it was changed too. So both have to come along to the place that the next type has the field in
 */
final class EntryTypeSwitch
{
    /**
     * Store what an entry has in its fields for its next type, in every language, and which of them it has changed
     * itself. (From 5.12.8, Craft does the first for a page: Entry::moveCarriedOverContentInOtherSites())
     */
    public static function carryFieldsOver(Entry $entry, int $nextTypeId): void
    {
        $layout = $entry->getFieldLayout();
        $nextLayout = Craft::$app->getEntries()->getEntryTypeById($nextTypeId)?->getFieldLayout();
        $nextFields = $layout && $nextLayout ? self::fieldsInBoth($layout, $nextLayout) : [];
        if ($nextFields !== []) {
            self::carryContentOver((int) $entry->id, $nextFields);
            RecordedChanges::passOn((int) $entry->id, $nextFields);
        }
    }

    /** @param array<string, FieldInterface> $nextFields See fieldsInBoth() */
    private static function carryContentOver(int $id, array $nextFields): void
    {
        $rows = (new Query())
            ->select(['id', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $id])
            ->andWhere(['not', ['content' => null]])
            ->all();
        foreach ($rows as $row) {
            $content = (array) Json::decodeIfJson($row['content']);
            $carried = $content;
            foreach ($nextFields as $place => $nextField) {
                if (isset($content[$place])) {
                    $carried += [$nextField->layoutElement->uid => $content[$place]];
                }
            }
            // (Craft before 5.8.16 never cleans up the old places, and may read those rather than the new ones)
            if (version_compare(Craft::$app->getVersion(), '5.8.16', '<')) {
                $carried = array_diff_key($carried, $nextFields);
            }
            if ($carried !== $content) {
                Db::update(Table::ELEMENTS_SITES, ['content' => $carried], ['id' => $row['id']], [], false);
            }
        }
    }

    /** @return array<string, FieldInterface> The next layout's fields that this one has too, by their place in this */
    private static function fieldsInBoth(FieldLayout $layout, FieldLayout $nextLayout): array
    {
        $fields = [];
        foreach ($layout->getCustomFields() as $field) {
            $fields[$field->handle] = $field;
        }
        $nextFields = [];
        foreach ($nextLayout->getCustomFields() as $nextField) {
            $field = $fields[$nextField->handle] ?? null;
            $isElsewhere = $field !== null && $field->layoutElement->uid !== $nextField->layoutElement->uid;
            if ($isElsewhere && self::isCarriedOver($field, $nextField)) {
                $nextFields[$field->layoutElement->uid] = $nextField;
            }
        }

        return $nextFields;
    }

    /** Whether Craft keeps what's in a field when another one takes its place. (Blocks belong to their field) */
    private static function isCarriedOver(FieldInterface $field, FieldInterface $nextField): bool
    {
        $isContainer = fn(FieldInterface $field) => $field instanceof ElementContainerFieldInterface;
        if ($field->id !== $nextField->id && ($isContainer($field) || $isContainer($nextField))) {
            return false;
        }
        $fields = Craft::$app->getFields();

        return $field::class === $nextField::class || (
            // (from Craft 5.3)
            (new \ReflectionClass($fields))->hasMethod('areFieldTypesCompatible')
            && $fields->areFieldTypesCompatible($nextField::class, $field::class)
        );
    }
}
