<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\NestedElementManager;
use craft\errors\OperationAbortedException;
use craft\events\DuplicateNestedElementsEvent;
use craft\events\ModelEvent;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;

/**
 * A page gets one more site (a language, say) during a test: its section does, or someone adds it in the page's editor
 * where a section leaves that to its entries. Its drafts get it too, each by itself, and that can be days later.
 *
 * Craft starts an element on a new site with a copy of what it has on another one. For a draft of a tested page that's
 * wrong in two ways, and publishing it took both to the page (R44-O-23):
 * - The page may have been translated there by then. The draft gets that instead, before it's saved.
 * - Where each site has blocks of its own, the draft gets copies of its own blocks, and nothing says which of them
 *   belongs to which of the page's. So the next merge added the page's, and every block was there twice. The draft
 *   shares the page's blocks there instead, as one made from now on would.
 */
final class AddedSites
{
    /** @var array<int, array<int, int[][]>> The copies of blocks Craft has made for a new site: by element and site */
    private static array $copies = [];

    /** @var array<int, array<int, int[]>> The rich text fields that are the page's on a new site: by element and site */
    private static array $texts = [];

    public static function registerEvents(): void
    {
        Event::on(Element::class, Element::EVENT_BEFORE_SAVE, function (ModelEvent $event) {
            $element = $event->sender;
            $from = $element->propagatingFrom;
            $isAdded = $from !== null && $element->siteSettingsId === null && $element->duplicateOf === null;
            if ($isAdded && self::isFromDraft($element)) {
                FailOpen::run(
                    "Giving element {$element->id} the page's translation on site {$element->siteId}",
                    fn() => self::takeTranslation($element, $from)
                );
            }
        });
        Event::on(
            NestedElementManager::class,
            NestedElementManager::EVENT_AFTER_DUPLICATE_NESTED_ELEMENTS,
            function (DuplicateNestedElementsEvent $event) {
                [$source, $target] = [$event->source, $event->target];
                $isAdded = $source->id === $target->id && in_array($target->siteId, $source->newSiteIds);
                if ($isAdded && self::isFromDraft($target)) {
                    // (each block's ID => its copy's)
                    $isCopy = fn(int|string $newId, int|string $id) => (int) $newId !== (int) $id;
                    $copyIds = array_filter($event->newElementIds, $isCopy, ARRAY_FILTER_USE_BOTH);
                    self::$copies[(int) $target->id][(int) $target->siteId][] = array_map('intval', $copyIds);
                }
            }
        );
        // (not before: once a field has its copies, Craft takes out everything else)
        Event::on(Element::class, Element::EVENT_AFTER_PROPAGATE, function (ModelEvent $event) {
            $owner = $event->sender;
            // (Craft gives a new draft or copy what belongs in it. And CKEditor saves one once more in between)
            if ($event->isNew || $owner->newSiteIds === []) {
                return;
            }
            $id = (int) $owner->id;
            [$copies, $texts] = [self::$copies[$id] ?? [], self::$texts[$id] ?? []];
            unset(self::$copies[$id], self::$texts[$id]);
            if (self::isFromDraft($owner)) {
                FailOpen::run(
                    "Sharing the page's blocks with element {$id} on a new site",
                    fn() => self::shareBlocks($owner, $copies, $texts)
                );
            }
        });
    }

    /** Whether something can be a draft, or a draft's own copy of a block */
    private static function isFromDraft(ElementInterface $element): bool
    {
        return !$element->getIsCanonical() && !$element->getIsRevision();
    }

    /**
     * A draft, or its own copy of a block, is about to be saved on a site that's new to it. Whatever the page has in
     * another version there than on the site it comes from has been translated, and is the draft's as well
     */
    private static function takeTranslation(ElementInterface $new, ElementInterface $from): void
    {
        if (!ABTestCraft::getInstance()->variantBlocks->isInDraft((int) $new->id)) {
            return;
        }
        $elements = Craft::$app->getElements();
        [$there, $here] = array_map(
            fn(ElementInterface $on) => $elements->getElementById($new->getCanonicalId(), $new::class, $on->siteId),
            [$new, $from]
        );
        if ($there === null || $here === null) {
            return;
        }
        foreach (['title', 'slug'] as $attribute) {
            if ($there->$attribute !== $here->$attribute) {
                $new->$attribute = $there->$attribute;
            }
        }
        // (someone who adds the site to the draft themselves says whether it's enabled there)
        if ($from->getEnabledForSite($new->siteId) === null) {
            $new->setEnabledForSite($there->getEnabledForSite());
        }
        if ($there->getFieldLayout()?->id === $new->getFieldLayout()?->id) {
            $fields = $new->getFieldLayout()?->getCustomFields() ?? [];
            $isTranslated = fn(FieldInterface $field) => RecordedChanges::isDifferent($field, $there, $here);
            $texts = array_filter($fields, fn($field) => NestedElements::isText($field) && $isTranslated($field));
            $textIds = array_map(fn($field) => (int) $field->id, $texts);
            foreach ($fields as $field) {
                // (a rich text field that's in there twice: both of its texts, their entries are kept as one list)
                if (in_array((int) $field->id, $textIds, true) || $isTranslated($field)) {
                    $field->copyValue($there, $new);
                }
            }
            self::$texts[(int) $new->id][(int) $new->siteId] = $textIds;
        }
        if ($new::hasUris()) {
            try {
                $elements->setElementUri($new);
            } catch (OperationAbortedException) {
                // (it can't have one, as in Craft)
            }
        }
    }

    /**
     * @param ElementInterface $owner A draft, or its own copy of a block, that has just got new sites
     * @param array<int, int[][]> $copies See $copies: what Craft has given it there, by site
     * @param array<int, int[]> $texts See $texts: the rich text fields that are the page's there, by site
     */
    private static function shareBlocks(ElementInterface $owner, array $copies, array $texts): void
    {
        $originalId = (int) $owner->getCanonicalId();
        // (on a site the page hasn't got, all of it is the draft's)
        $newSiteIds = array_intersect($owner->newSiteIds, self::sitesOf($originalId));
        if ($newSiteIds === [] || !ABTestCraft::getInstance()->variantBlocks->isInDraft((int) $owner->id)) {
            return;
        }
        foreach ($newSiteIds as $siteId) {
            foreach ($copies[$siteId] ?? [] as $copyIds) {
                $fieldId = current(NestedElements::fieldIds($copyIds));
                if (
                    NestedElements::isText(Craft::$app->getFields()->getFieldById((int) $fieldId))
                    && !in_array($fieldId, $texts[$siteId] ?? [])
                ) {
                    // The entries in a rich text are in there by ID, so CKEditor has put the copies' into the draft's.
                    // The text then counted as changed in the draft, and a later translation didn't get there
                    $change = ['elementId' => $owner->id, 'siteId' => $owner->newSiteIds, 'fieldId' => $fieldId];
                    Db::delete(Table::CHANGEDFIELDS, $change);
                    continue;
                }
                foreach ($copyIds as $id) {
                    Craft::$app->getElements()->deleteElementById($id, hardDelete: true);
                }
            }
        }
        // What the page has only there. (Its other blocks the draft has already, or has done without)
        $isOn = fn(array $siteIds) => (new Query())
            ->from(['s' => Table::ELEMENTS_SITES])
            ->where('[[s.elementId]] = [[o.elementId]]')
            ->andWhere(['s.siteId' => $siteIds]);
        $blocks = (new Query())
            ->select(['o.elementId', 'o.sortOrder'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $originalId, 'e.draftId' => null, 'e.dateDeleted' => null])
            ->andWhere(['exists', $isOn($newSiteIds)])
            ->andWhere(['not exists', $isOn(array_diff(self::sitesOf((int) $owner->id), $owner->newSiteIds))])
            ->all();
        foreach ($blocks as $block) {
            $order = ['sortOrder' => $block['sortOrder']];
            $row = ['elementId' => $block['elementId'], 'ownerId' => $owner->id] + $order;
            Db::upsert(Table::ELEMENTS_OWNERS, $row, $order, [], false);
        }
    }

    /** @return int[] */
    private static function sitesOf(int $id): array
    {
        $query = (new Query())->select(['siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id]);

        return array_map('intval', $query->column());
    }
}
