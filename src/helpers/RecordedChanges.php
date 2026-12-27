<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;

/**
 * Craft's records of what was changed in an element, and when. Its merge goes by them: a draft gets what's recorded for
 * the page since the last merge, but for what's recorded for the draft too.
 *
 * Some can be missing. Craft's clean-up (`gc`) deletes them for everything that isn't a draft or a copy and that has no
 * drafts itself: all of the page's blocks, and a draft's own copy of one once it has lost its link with that.
 */
final class RecordedChanges
{
    /** What an entry in a section has besides its fields */
    private const PAGE_ATTRIBUTES = ['title', 'slug', 'typeId', 'fieldLayoutId', 'postDate', 'expiryDate', 'authorIds'];

    private const BLOCK_ATTRIBUTES = ['title', 'slug', 'enabled', 'enabledForSite', 'typeId', 'fieldLayoutId'];

    /** An address's own values: Craft keeps track of each as an attribute, not as a field */
    private const ADDRESS_ATTRIBUTES = [
        'enabled', 'title', 'fullName', 'firstName', 'lastName', 'organization', 'organizationTaxId', 'countryCode',
        'administrativeArea', 'locality', 'dependentLocality', 'postalCode', 'sortingCode', 'addressLine1',
        'addressLine2', 'addressLine3', 'latitude', 'longitude',
    ];

    /**
     * Everything in these elements counts as changed now
     *
     * @param int[] $ids
     */
    public static function addAll(array $ids): void
    {
        $elements = Craft::$app->getElements();
        foreach (array_unique($ids) as $id) {
            $type = $elements->getElementTypeById($id) ?? Entry::class;
            // (on each site)
            foreach ($elements->createElementQuery($type)->id($id)->site('*')->status(null)->all() as $element) {
                self::add($element, self::attributesOf($element), self::fieldsOf($element));
            }
        }
    }

    /**
     * Whatever is different in a copy counts as changed in it. Not its slug, nor what's in its fields for blocks: those
     * have their own records. A rich text with entries in it says by ID which they are, so it's always different
     */
    public static function addDifferences(int $copyId, int $originalId): void
    {
        $elements = Craft::$app->getElements();
        $onEachSite = function (int $id) use ($elements): array {
            $query = $elements->createElementQuery($elements->getElementTypeById($id) ?? Entry::class);

            return $query->id($id)->site('*')->status(null)->trashed(null)->indexBy('siteId')->all();
        };
        $originals = $onEachSite($originalId);
        foreach (array_intersect_key($onEachSite($copyId), $originals) as $siteId => $copy) {
            $original = $originals[$siteId];
            $attributes = array_filter(
                array_diff(self::attributesOf($copy), ['slug']),
                fn(string $attribute) => $copy->$attribute !== $original->$attribute
            );
            // (of another type, it doesn't have the same fields)
            $isOtherType = in_array('fieldLayoutId', $attributes, true);
            $fields = array_filter(
                self::fieldsOf($copy),
                fn(FieldInterface $field) => $isOtherType || self::isDifferent($field, $copy, $original)
            );
            self::add($copy, $attributes, $fields);
        }
    }

    private static function isDifferent(FieldInterface $field, ElementInterface $copy, ElementInterface $original): bool
    {
        if (!NestedElements::isText($field) && NestedElements::managerOf($field) !== null) {
            return false;
        }
        // (Craft gives a copy no value where the original has an empty one, as a dropdown with nothing selected has)
        $values = array_map(function (ElementInterface $element) use ($field): string {
            $value = $element->getFieldValue($field->handle);
            $isEmpty = $field->isValueEmpty($value, $element);

            return $isEmpty ? '' : Json::encode($field->serializeValue($value, $element));
        }, [$copy, $original]);

        return $values[0] !== $values[1] && !str_contains($values[0], 'data-entry-id');
    }

    /**
     * What's recorded as changed in one element counts as changed in another too
     */
    public static function copy(int $fromId, int $toId): void
    {
        foreach ([Table::CHANGEDATTRIBUTES, Table::CHANGEDFIELDS] as $table) {
            foreach ((new Query())->from($table)->where(['elementId' => $fromId])->all() as $row) {
                Db::upsert($table, ['elementId' => $toId] + $row, false, [], false);
            }
        }
    }

    /**
     * What's recorded as changed in fields of an entry counts as changed in those that take their places
     *
     * @param array<string, FieldInterface> $nextFields By the place of the field before it
     */
    public static function passOn(int $id, array $nextFields): void
    {
        $changes = (new Query())
            ->from(Table::CHANGEDFIELDS)
            ->where(['elementId' => $id, 'layoutElementUid' => array_keys($nextFields)])
            ->all();
        foreach ($changes as $change) {
            $field = $nextFields[$change['layoutElementUid']];
            $place = ['fieldId' => $field->id, 'layoutElementUid' => $field->layoutElement->uid];
            Db::upsert(Table::CHANGEDFIELDS, $place + $change, false, [], false);
        }
    }

    /**
     * These don't count as changed in an element any more, on a site
     *
     * @param string[] $attributes
     * @param string[] $places Of fields, in the layout of its type
     */
    public static function forget(int $id, int $siteId, array $attributes, array $places): void
    {
        $key = ['elementId' => $id, 'siteId' => $siteId];
        Db::delete(Table::CHANGEDATTRIBUTES, $key + ['attribute' => $attributes]);
        Db::delete(Table::CHANGEDFIELDS, $key + ['layoutElementUid' => $places]);
    }

    /** @return string[] */
    private static function attributesOf(ElementInterface $element): array
    {
        return match (true) {
            $element instanceof Entry && $element->sectionId !== null => self::PAGE_ATTRIBUTES,
            $element instanceof Entry => self::BLOCK_ATTRIBUTES,
            $element instanceof Address => self::ADDRESS_ATTRIBUTES,
            default => ['enabled'],
        };
    }

    /** @return FieldInterface[] */
    private static function fieldsOf(ElementInterface $element): array
    {
        return $element->getFieldLayout()?->getCustomFields() ?? [];
    }

    /**
     * These count as changed now, on the site the element is loaded for
     *
     * @param string[] $attributes
     * @param FieldInterface[] $fields
     */
    public static function add(ElementInterface $element, array $attributes, array $fields): void
    {
        $key = ['elementId' => $element->id, 'siteId' => $element->siteId];
        $values = ['dateUpdated' => Db::prepareDateForDb(new \DateTime()), 'propagated' => false];
        foreach ($attributes as $attribute) {
            Db::upsert(Table::CHANGEDATTRIBUTES, $key + ['attribute' => $attribute] + $values, $values, [], false);
        }
        foreach ($fields as $field) {
            $row = $key + ['fieldId' => $field->id, 'layoutElementUid' => $field->layoutElement->uid] + $values;
            Db::upsert(Table::CHANGEDFIELDS, $row, $values, [], false);
        }
    }
}
