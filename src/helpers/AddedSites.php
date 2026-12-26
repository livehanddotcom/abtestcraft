<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\NestedElementManager;
use craft\events\DuplicateNestedElementsEvent;
use craft\events\ModelEvent;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;

/**
 * A page gets one more site (a language, say) during a test: its section does, or someone adds it in the page's editor
 * where a section leaves that to its entries.
 *
 * Where each site has blocks of its own, Craft starts the new one with copies of another site's. It does that for the
 * page, and for each of its drafts by itself, and nothing says which of the draft's belongs to which of the page's. So
 * the next merge gave the variant the page's on top of its own, and once it was published, every block was on the page
 * twice there (R44-O-23).
 *
 * A draft of a tested page shares the page's blocks there instead, as one made from now on would.
 */
final class AddedSites
{
    /**
     * @var array<int, array<int, int[][]>> What Craft is giving a draft, or its own copy of a block, on sites that are
     *                                      new to it: by element and site, the blocks in each field
     */
    private static array $copies = [];

    public static function registerEvents(): void
    {
        Event::on(
            NestedElementManager::class,
            NestedElementManager::EVENT_AFTER_DUPLICATE_NESTED_ELEMENTS,
            function (DuplicateNestedElementsEvent $event) {
                [$source, $target] = [$event->source, $event->target];
                $isAdded = $source->id === $target->id && in_array($target->siteId, $source->newSiteIds);
                if ($isAdded && !$target->getIsCanonical() && !$target->getIsRevision()) {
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
            if ($owner->newSiteIds === []) {
                return; // (CKEditor saves it once more in between)
            }
            $copies = self::$copies[(int) $owner->id] ?? [];
            unset(self::$copies[(int) $owner->id]);
            // (there may be others, of a save that failed)
            foreach (array_intersect_key($copies, array_flip($owner->newSiteIds)) as $siteId => $fields) {
                foreach ($fields as $copyIds) {
                    FailOpen::run(
                        "Sharing the page's blocks with element {$owner->id} on site {$siteId}",
                        fn() => self::shareInstead($owner, $siteId, $copyIds)
                    );
                }
            }
        });
    }

    /**
     * @param ElementInterface $owner A draft, or its own copy of a block
     * @param int $siteId The site that's new to it
     * @param int[] $copyIds The blocks Craft has just given it there, in one of its fields
     */
    private static function shareInstead(ElementInterface $owner, int $siteId, array $copyIds): void
    {
        $originalId = (int) $owner->getCanonicalId();
        $onSite = ['elementId' => $originalId, 'siteId' => $siteId];
        $fieldId = current(NestedElements::fieldIds($copyIds));
        if (
            $fieldId === false
            // (a site the page hasn't got: what's there is the draft's)
            || !(new Query())->from(Table::ELEMENTS_SITES)->where($onSite)->exists()
            || !ABTestCraft::getInstance()->variantBlocks->isInDraft((int) $owner->id)
        ) {
            return;
        }
        if (NestedElements::isText(Craft::$app->getFields()->getFieldById($fieldId))) {
            // The entries in a rich text are in there by ID, so CKEditor has put the copies' into the draft's. The text
            // then counted as changed in the draft, and a translation of the page's never got there
            $change = ['elementId' => $owner->id, 'siteId' => $owner->newSiteIds, 'fieldId' => $fieldId];
            Db::delete(Table::CHANGEDFIELDS, $change);

            return;
        }
        foreach ($copyIds as $id) {
            Craft::$app->getElements()->deleteElementById($id, hardDelete: true);
        }
        foreach (NestedElements::tables() as $table) {
            $blocks = (new Query())
                ->select(['o.elementId', 'o.sortOrder'])
                ->from(['o' => Table::ELEMENTS_OWNERS])
                ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->innerJoin(['n' => $table], '[[n.id]] = [[e.id]]')
                ->innerJoin(['s' => Table::ELEMENTS_SITES], '[[s.elementId]] = [[e.id]]')
                ->where(['o.ownerId' => $originalId, 's.siteId' => $siteId, 'n.fieldId' => $fieldId])
                ->andWhere(['e.draftId' => null, 'e.dateDeleted' => null])
                ->all();
            foreach ($blocks as $block) {
                $order = ['sortOrder' => $block['sortOrder']];
                $row = ['elementId' => $block['elementId'], 'ownerId' => $owner->id] + $order;
                Db::upsert(Table::ELEMENTS_OWNERS, $row, $order, [], false);
            }
        }
    }
}
