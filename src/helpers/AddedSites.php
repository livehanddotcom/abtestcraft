<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\NestedElementManager;
use craft\events\DuplicateNestedElementsEvent;
use craft\events\ModelEvent;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;

/**
 * A page gets one more site (a language, say) during a test: its section does, or someone adds it in the page's editor
 * where a section leaves that to its entries. Its drafts get it too, each by itself, and that can be days later.
 *
 * Craft starts an element on a new site with a copy of what it has on another one. A draft of a tested page starts
 * there as if it had always had that site: with what the page has there. Its own changes are there too where a field is
 * the same on both sites, and count as such. With Craft's copy, publishing the draft gave the page (R44-O-23):
 * - the draft's words instead of what had been translated on the page by then;
 * - where each site has blocks of its own, every block twice. Craft had given the draft copies of its own blocks, and
 *   nothing says which of the page's they belong to, so the next merge added the page's. It shares the page's now;
 * - its old content in what the draft had changed: as that wasn't recorded for the new site, a merge undid it there.
 */
final class AddedSites
{
    /** @var array<int, array<int, int[][]>> The copies of blocks Craft has made for a new site: by element and site */
    private static array $copies = [];

    /** @var array<int, array<int, int[]>> The fields that are as on the page on a new site: by element and site, IDs */
    private static array $fields = [];

    public static function registerEvents(): void
    {
        Event::on(Element::class, Element::EVENT_BEFORE_SAVE, function (ModelEvent $event) {
            $element = $event->sender;
            $from = $element->propagatingFrom;
            $isAdded = $from !== null && $element->siteSettingsId === null && $element->duplicateOf === null;
            if ($isAdded && self::isFromDraft($element)) {
                FailOpen::run(
                    "Giving element {$element->id} what its page has on site {$element->siteId}",
                    fn() => self::startAsOnPage($element, $from)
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
            [$copies, $fields] = [self::$copies[$id] ?? [], self::$fields[$id] ?? []];
            unset(self::$copies[$id], self::$fields[$id]);
            if (self::isFromDraft($owner)) {
                FailOpen::run(
                    "Sharing the page's blocks with element {$id} on a new site",
                    fn() => self::shareBlocks($owner, $copies, $fields)
                );
            }
        });
    }

    /** Whether something can be a draft, or a draft's own copy of a block */
    private static function isFromDraft(ElementInterface $element): bool
    {
        return !$element->getIsCanonical() && !$element->getIsRevision();
    }

    /** A draft, or its own copy of a block, is about to be saved on a site that's new to it */
    private static function startAsOnPage(ElementInterface $new, ElementInterface $from): void
    {
        if (!ABTestCraft::getInstance()->variantBlocks->isInDraft((int) $new->id)) {
            return;
        }
        // (without one, the draft has the site before its page, and keeps what Craft gives it)
        $page = Craft::$app->getElements()->getElementById($new->getCanonicalId(), $new::class, $new->siteId);

        // (what changes in this very save isn't recorded yet. Saving it all again, Craft takes everything as changed)
        $isSavedAgain = $from->resaving;
        $changed = array_diff(
            [...$from->getModifiedAttributes(), ...($isSavedAgain ? [] : $from->getDirtyAttributes())],
            ['enabledForSite']
        );
        $changedFields = [...$from->getModifiedFields(), ...($isSavedAgain ? [] : $from->getDirtyFields())];

        $isSlugSameThere = $new->getSlugTranslationKey() === $from->getSlugTranslationKey();
        $attributes = [
            'title' => $new->getTitleTranslationKey() === $from->getTitleTranslationKey(),
            'slug' => $isSlugSameThere,
            'uri' => $isSlugSameThere,
        ];
        foreach ($attributes as $attribute => $isSameThere) {
            if (!$isSameThere || !in_array($attribute, $changed, true)) {
                $changed = array_diff($changed, [$attribute]);
                $new->$attribute = $page !== null ? $page->$attribute : $new->$attribute;
            }
        }
        $own = [];
        // (of another type, it can have fields that the page hasn't)
        $layout = $page?->getFieldLayout();
        $isOfSameType = $layout?->id === $new->getFieldLayout()?->id;
        foreach ($new->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $hasValue = NestedElements::isText($field) || NestedElements::managerOf($field) === null;
            $isChanged = in_array($field->handle, $changedFields, true);
            $isSameThere = !$field->getIsTranslatable($new)
                || $field->getTranslationKey($new) === $field->getTranslationKey($from);
            if ($hasValue && $isSameThere && ($isChanged || !$isOfSameType)) {
                array_push($own, ...($isChanged ? [$field] : []));
                continue;
            }
            if ($layout?->getFieldByHandle($field->handle)?->id !== $field->id) {
                continue;
            }
            if ($hasValue) {
                // (where the page has nothing, Craft would show the field's default, as in anything new)
                $field->setIsFresh(false);
                $field->copyValue($page, $new);
                $new->getFieldValue($field->handle);
                $field->setIsFresh();
            }
            self::$fields[(int) $new->id][(int) $new->siteId][] = (int) $field->id;
        }
        RecordedChanges::add($new, array_unique($changed), $own);
        if ($page === null) {
            return;
        }

        // (someone who adds the site to the draft themselves says whether it's enabled there)
        if ($from->getEnabledForSite($new->siteId) === null) {
            $new->setEnabledForSite($page->getEnabledForSite());
        }
        if ($new instanceof Entry) {
            // (without a title field, it has its title from the others)
            $new->updateTitle();
        }
    }

    /**
     * @param ElementInterface $owner A draft, or its own copy of a block, that has just got new sites
     * @param array<int, int[][]> $copies See $copies: what Craft has given it there, by site
     * @param array<int, int[]> $fields See $fields: those that are as on the page there, by site
     */
    private static function shareBlocks(ElementInterface $owner, array $copies, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        foreach ($fields as $siteId => $fieldIds) {
            foreach ($copies[$siteId] ?? [] as $copyIds) {
                $isAsOnPage = array_intersect(NestedElements::fieldIds($copyIds), $fieldIds) !== [];
                foreach ($isAsOnPage ? $copyIds : [] as $id) {
                    Craft::$app->getElements()->deleteElementById($id, hardDelete: true);
                }
            }
        }
        // What the page has only there. (Its other blocks the draft has already, or has done without. Addresses aren't
        // kept per site: Craft has them all on its primary one)
        $isOn = fn(array $siteIds) => (new Query())
            ->from(['s' => Table::ELEMENTS_SITES])
            ->where('[[s.elementId]] = [[o.elementId]]')
            ->andWhere(['s.siteId' => $siteIds]);
        $sites = (new Query())->select(['siteId'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $owner->id]);
        $blocks = (new Query())
            ->select(['o.elementId', 'o.sortOrder'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $owner->getCanonicalId(), 'e.type' => Entry::class])
            ->andWhere(['e.draftId' => null, 'e.dateDeleted' => null])
            ->andWhere(['exists', $isOn(array_keys($fields))])
            ->andWhere(['not exists', $isOn(array_diff($sites->column(), $owner->newSiteIds))])
            ->pairs();
        foreach (array_intersect(NestedElements::fieldIds(array_keys($blocks)), array_merge(...$fields)) as $id => $_) {
            $order = ['sortOrder' => $blocks[$id]];
            $row = ['elementId' => $id, 'ownerId' => $owner->id] + $order;
            Db::upsert(Table::ELEMENTS_OWNERS, $row, $order, [], false);
        }
    }
}
