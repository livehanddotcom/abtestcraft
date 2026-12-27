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
        $nextType = Craft::$app->getEntries()->getEntryTypeById($nextTypeId);
        if ($layout === null || $nextType === null) {
            return;
        }
        $nextLayout = $nextType->getFieldLayout();
        $nextFields = self::fieldsInBoth($layout, $nextLayout);
        RecordedChanges::passOn((int) $entry->id, $nextFields);

        // An entry can have had its next type before. What it had changed in the fields that only that one has may be
        // gone since: most versions of Craft clean up. If it still counted as changed, they'd stay empty when the page
        // has something in them again (R48-D1)
        $otherPlaces = array_diff(
            self::placesWithContent($nextLayout),
            self::placesOf($nextFields),
            self::placesOf($layout->getCustomFields())
        );
        // (its own title is gone with this if the next type has no field for that: Craft makes one)
        $attributes = $nextType->hasTitleField ? [] : ['title'];
        $rows = (new Query())
            ->select(['id', 'siteId', 'content'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $entry->id])
            ->all();
        foreach ($rows as $row) {
            $content = (array) Json::decodeIfJson($row['content'] ?? []);
            $carried = self::carried($content, $nextFields);
            if ($carried !== $content) {
                Db::update(Table::ELEMENTS_SITES, ['content' => $carried], ['id' => $row['id']], [], false);
            }
            $gone = array_diff($otherPlaces, array_keys($content));
            RecordedChanges::forget((int) $entry->id, (int) $row['siteId'], $attributes, $gone);
        }
    }

    /**
     * @param array<string, mixed> $content What an entry has in its fields, by their places
     * @param array<string, FieldInterface> $nextFields See fieldsInBoth()
     * @return array<string, mixed> The same, with what belongs in those fields too
     */
    private static function carried(array $content, array $nextFields): array
    {
        $carried = $content;
        foreach ($nextFields as $place => $nextField) {
            // (there can be something already, from a merge that failed. What's in the present type is newer)
            if (isset($content[$place])) {
                $carried[$nextField->layoutElement->uid] = $content[$place];
            }
        }

        // (Craft 5.4 to 5.8.15 never cleans up the old places, and may read those rather than the new ones)
        $isCleanedUp = version_compare(Craft::$app->getVersion(), '5.8.16', '>=');

        return $isCleanedUp ? $carried : array_diff_key($carried, $nextFields);
    }

    /** @return string[] The places of the fields that an entry has content in. (Blocks are stored by themselves) */
    private static function placesWithContent(FieldLayout $layout): array
    {
        $hasContent = fn(FieldInterface $field) => $field::dbType() !== null;

        return self::placesOf(array_filter($layout->getCustomFields(), $hasContent));
    }

    /**
     * @param FieldInterface[] $fields
     * @return string[]
     */
    private static function placesOf(array $fields): array
    {
        return array_values(array_map(fn(FieldInterface $field) => $field->layoutElement->uid, $fields));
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
