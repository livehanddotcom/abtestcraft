<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\db\ElementQueryInterface;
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
        foreach (array_unique($ids) as $id) {
            foreach (self::onEachSite($id) as $element) {
                self::add($element, self::attributesOf($element), self::fieldsOf($element));
            }
        }
    }

    /**
     * Whatever is different in one element than in another counts as changed in it
     */
    public static function addDifferences(int $id, int $otherId): void
    {
        $others = self::onEachSite($otherId);
        foreach (array_intersect_key(self::onEachSite($id), $others) as $siteId => $element) {
            $other = $others[$siteId];
            self::add(
                $element,
                array_filter(self::attributesOf($element), fn(string $name) => $element->$name != $other->$name),
                array_filter(
                    self::fieldsOf($element),
                    fn(FieldInterface $field) => self::valueIn($element, $field) !== self::valueIn($other, $field)
                )
            );
        }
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

    /** @return array<int, ElementInterface> By site */
    private static function onEachSite(int $id): array
    {
        $elements = Craft::$app->getElements();
        $type = $elements->getElementTypeById($id) ?? Entry::class;

        return $elements->createElementQuery($type)->id($id)->site('*')->status(null)->indexBy('siteId')->all();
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

    /** Of a list of blocks, which ones are in it: what's in those is recorded for each of them */
    private static function valueIn(ElementInterface $element, FieldInterface $field): string
    {
        $value = $element->getFieldValue($field->handle);

        return Json::encode(
            $value instanceof ElementQueryInterface && NestedElements::managerOf($field) !== null
                ? (clone $value)->status(null)->ids()
                : $field->serializeValue($value, $element)
        );
    }

    /**
     * @param string[] $attributes
     * @param FieldInterface[] $fields
     */
    private static function add(ElementInterface $element, array $attributes, array $fields): void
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
