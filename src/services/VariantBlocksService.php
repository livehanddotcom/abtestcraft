<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\ElementQuery;
use craft\elements\db\ElementQueryInterface;
use craft\elements\db\EntryQuery;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\events\PopulateElementEvent;
use craft\fields\Addresses;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\services\Drafts;
use craft\services\Elements;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\NestedElements;
use yii\base\ActionEvent;
use yii\base\Controller;
use yii\base\Event;
use yii\db\Connection;

/**
 * Blocks (nested entries) of a tested page that are opened in a slideout and saved there, as with a field shown as
 * cards: in a variant, or in someone's own draft of the page.
 *
 * Craft keeps what's typed in a slideout as a draft of the block. Saving the slideout makes that draft the variant's
 * own copy of the page's block or, if the variant has its own copy already, applies it to that copy. It goes wrong in
 * eight ways, for any draft in Craft. In a variant, visitors get to see it, so it's put right as it happens:
 *
 * - Up to Craft 5.9.12, applying a draft to the copy makes that a copy of nothing. The variant no longer got what the
 *   page changed in the block, publishing put the page's old text back, and a block the page got during the test showed
 *   twice (R44-E-1). From someone's own draft, the page got a new block instead of the one they had changed: a variant
 *   with its own copy of that showed both (R44-O-1).
 * - From Craft 5.8.16, a block inside a block the variant has its own copy of, but not of the inner one yet: the change
 *   showed on the page next to the page's own block. Up to 5.9.23, what the variant had already changed in there was
 *   written over the page's own blocks once the outer slideout was saved too (R44-S6) and, from 5.5 to 5.9.17, gone
 *   from the variant (R44-O-19). In 5.10 and 5.11, the change wasn't recorded, and the page's next one to that block
 *   replaced it (R44-O-18).
 * - Until the slideout is saved, its draft is noted as one of the page's blocks. Someone who starts editing the page
 *   meanwhile gets it in their own draft of the page, and saving that put the variant's block on the page (R44-E-3).
 * - Craft records a change to the field when it's the page's block that was opened in the variant, but not when it's a
 *   copy the variant has already, though nobody has edited that one yet: before 5.9.7, Craft made a copy of every block
 *   the page got during the test. Publishing left the change out (R44-J-E).
 * - A block the variant has its own copy of can still share the blocks inside with the page's. Where its slideout shows
 *   those as they are, not as cards, Craft wrote what was typed in them into the page's, at once (R44-O-2): in Matrix
 *   fields up to 5.9.23, in content blocks in every version.
 * - The slideout's draft has a place of its own among the blocks, which the block gets when it's saved. If the blocks
 *   were moved, removed or numbered anew before that, it ended up elsewhere (R44-O-4).
 * - What the page changes in the block meanwhile reaches the variant, but not the slideout's draft: that's as the block
 *   was when the first word was typed. Saving it put the old text, title and status back (R44-O-3). The form of a
 *   slideout that's still open has them too, see OpenDraftForm. The blocks inside were mixed up if someone else had
 *   saved the block, see updateList().
 * - Applying it to the copy, Craft also copies the entries in the block's rich texts (CKEditor) that the variant shares
 *   with the page. The text says which entries are in it, so it counted as changed by the variant, in every language,
 *   though nobody had touched it. It no longer followed the page's, and publishing put the old one back (R44-O-16).
 *   This one is only put right from Craft 5.8.16.
 *
 * A slideout can be opened from another one that isn't saved yet either: what's in there is the variant's as well.
 */
class VariantBlocksService extends Component
{
    /**
     * @var array<int, int|null> While a slideout's draft is applied to a draft's own copy of a block: that copy, and
     *     the blocks that belong to it => what each is a copy of
     */
    private array $links = [];

    /** @var array<int, string> Those that keep the date when the page was last merged into them, and that date */
    private array $mergedAt = [];

    /** Whether Craft sees those blocks as copies of nothing at the moment, see hideLinks() */
    private bool $areLinksHidden = false;

    /**
     * @var list<array{int, int, int}> Meanwhile, the slideout's draft's own copies of blocks that aren't in it, what is
     *     there instead, and in what. See hideUnchanged()
     */
    private array $hidden = [];

    /** @var array<int, int> The copies that keepEachChanged() has made blocks of their own => what they're copies of */
    private array $unlinked = [];

    /** Whether a slideout's draft is being merged, see bringUpToDate() */
    private bool $isMerging = false;

    /**
     * @var array<int, \DateTime|null> The slideouts' drafts whose lists of blocks have been updated, and those of the
     *     blocks inside them, see updateList() => when each was made, while Craft merges it
     */
    private array $listed = [];

    /**
     * @var array<int, array{NestedElementInterface, int[]}> While Craft copies a block into a variant: by the ID of
     *     what it copies from, the copy, and the entries it isn't to share. See shareEntries()
     */
    private array $copying = [];

    /** Whether shareEntries() has been called with a block that has a text */
    private bool $isSharing = false;

    public function registerEvents(): void
    {
        // (before Craft reads the slideout's draft)
        Event::on(ElementsController::class, Controller::EVENT_BEFORE_ACTION, function (ActionEvent $event) {
            if (in_array($event->action->id, ['apply-draft', 'save-nested-element-for-derivative'], true)) {
                FailOpen::runWithoutLimit('Keeping a block in its place', fn() => $this->keepInPlace());
            }
        });
        Event::on(Drafts::class, Drafts::EVENT_AFTER_CREATE_DRAFT, function (DraftEvent $event) {
            [$canonical, $draft] = [$event->canonical, $event->draft];
            $keepApart = function () use ($canonical, $draft): void {
                if ($draft !== null && ($this->testedPageOf((int) $canonical->id)['isInDraft'] ?? false)) {
                    $this->giveWhatItShows([(int) $draft->id => (int) $canonical->id], (int) $draft->siteId);
                }
            };
            FailOpen::runWithoutLimit('Keeping a slideout and the page apart', $keepApart);
            // (as a variant's editor changes a block, in a slideout or not, Craft makes a draft of it)
            $givePlaces = function () use ($draft): void {
                $places = NestedElements::placesLackedBy([(int) $draft?->id]);
                if ($places !== [] && $this->pageOfVariantWith((int) $draft->id) !== null) {
                    NestedElements::givePlacesTo([(int) $draft->id]);
                }
            };
            FailOpen::runWithoutLimit('Sharing what a variant can get back', $givePlaces);
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function (ElementEvent $event) {
            $block = $event->element;
            if ($block instanceof NestedElementInterface && $block->getIsDraft() && !$block->getIsCanonical()) {
                $keep = fn() => $this->keepInDraft($block);
                FailOpen::runWithoutLimit('Keeping a draft\'s block out of the page', $keep);
            }
        });

        // (as a slideout that was closed without saving is opened again)
        Event::on(Elements::class, Elements::EVENT_BEFORE_MERGE_CANONICAL_CHANGES, function (ElementEvent $event) {
            $draft = $event->element;
            if (!$this->isMerging && $draft instanceof NestedElementInterface && $draft->getIsDraft()) {
                $update = fn() => $this->bringUpToDate($draft, true);
                FailOpen::runWithoutLimit('Bringing a slideout up to date', $update);
            }
        });
        // While Craft merges one of $listed, it isn't older than anything, so Craft doesn't add any blocks to it
        Event::on(Element::class, Element::EVENT_AFTER_SAVE, function (ModelEvent $event) {
            [$element, $id] = [$event->sender, (int) $event->sender->id];
            if ($element->mergingCanonicalChanges && array_key_exists($id, $this->listed)) {
                $this->listed[$id] ??= $element->dateCreated;
                $element->dateCreated = new \DateTime();
            }
        });
        Event::on(Element::class, Element::EVENT_AFTER_PROPAGATE, function (ModelEvent $event) {
            $element = $event->sender;
            $element->dateCreated = $this->listed[(int) $element->id] ?? $element->dateCreated;
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES, function (ElementEvent $event) {
            if (!$this->isMerging) {
                unset($this->listed[(int) $event->element->id]);
            }
        });

        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, function (DraftEvent $event) {
            [$this->links, $this->mergedAt, $this->areLinksHidden] = [[], [], false];
            [$this->hidden, $this->unlinked] = [[], []];
            [$canonical, $draft] = [$event->canonical, $event->draft];
            if ($draft !== null && $canonical !== $draft) {
                $this->links = $this->beforeApply($canonical, $draft);
            }
        });
        // Before Craft stores it, as Craft itself does from 5.9.13 (and from 5.10 for the blocks inside)
        Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, function (ElementEvent $event) {
            $element = $event->element;
            $id = (int) $element->id;
            if ($this->links !== [] && $element->updatingFromDerivative && array_key_exists($id, $this->links)) {
                $element->setCanonicalId($this->links[$id]);
                $mergedAt = $this->mergedAt[$id] ?? null;
                $element->dateLastMerged = $mergedAt === null
                    ? null
                    : new \DateTime($mergedAt, new \DateTimeZone('UTC'));
                // (Craft forgets what it's copying from while a plugin saves the copy again)
                if ($element->duplicateOf !== null) {
                    $this->hideLinks($element->duplicateOf);
                }
            }
        });
        // Once the blocks inside have been saved too, and before Craft's transaction ends. Not when a plugin has saved
        // the copy again before that. CKEditor does, once the entries in a text have been copied: Craft may not have
        // got to the next field then, or to the other languages (R44-O-17)
        Event::on(Element::class, Element::EVENT_AFTER_PROPAGATE, function (ModelEvent $event) {
            $copy = $event->sender;
            if (
                $this->areLinksHidden
                && $copy->duplicateOf !== null && (int) $copy->id === array_key_first($this->links)
            ) {
                $this->showLinks();
            }
        });
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, function () {
            [$this->links, $this->mergedAt, $this->areLinksHidden, $this->unlinked] = [[], [], false, []];
        });

        // (Craft copies what's in it next. For the other sites, it saves the same copy again. Up to 5.8.15, it refuses
        // to save what someone types in an entry that such a block shares)
        if (version_compare(Craft::$app->getVersion(), '5.8.16', '>=')) {
            Event::on(Element::class, Element::EVENT_AFTER_SAVE, function (ModelEvent $event) {
                $copy = $event->sender;
                if ($copy->duplicateOf !== null && !$copy->propagating && self::isCopyWithText($copy)) {
                    FailOpen::runWithoutLimit('Sharing the entries in a text', fn() => $this->shareEntries($copy));
                }
            });
        }
    }

    /**
     * A slideout is being saved: its draft gets the place that its block has now, in the draft that it's about to
     * become part of. If a block before it was taken out, that draft has numbered its blocks anew already
     */
    private function keepInPlace(): void
    {
        $request = Craft::$app->getRequest();
        [$draftId, $ownerId] = [(int) $request->getBodyParam('draftId'), (int) $request->getBodyParam('ownerId')];
        // (Craft hasn't checked yet whether this comes from anyone who's logged in)
        $isGuest = Craft::$app->getUser()->getIsGuest();
        if (!$draftId || $isGuest || $this->testedPageOf($ownerId) === null) {
            return;
        }
        $newOwnerId = (int) $request->getBodyParam('newOwnerId');
        $places = (new Query())
            ->select(['block.ownerId', 'e.id', 'block.sortOrder'])
            ->from(['e' => Table::ELEMENTS])
            ->innerJoin(['block' => Table::ELEMENTS_OWNERS], '[[block.elementId]] = [[e.canonicalId]]')
            ->where(['e.draftId' => $draftId, 'block.ownerId' => [$newOwnerId, $ownerId]])
            ->indexBy('ownerId')
            ->all();
        $draft = $places[$newOwnerId] ?? $places[$ownerId] ?? null;
        if ($draft !== null) {
            $row = ['elementId' => $draft['id'], 'ownerId' => $ownerId];
            Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $draft['sortOrder']], $row, [], false);
        }
    }

    /**
     * Someone starts typing in the slideout of a block that the page's draft has its own copy of. The slideout's draft
     * gets its own copies of the blocks in there that the copy still shares with the page's, as Craft does it where it
     * notices that: when they're typed in, from 5.10, and only in Matrix fields. Also of those the page got before the
     * slideout is opened again, and of other sites' blocks: it can be opened there next.
     *
     * @param array<int, int|null> $copies The slideout's draft, or its own copies of blocks inside => what each is a
     *     draft or a copy of
     * @param int $siteId The slideout's
     */
    private function giveWhatItShows(array $copies, int $siteId): void
    {
        $shared = [];
        $rows = (new Query())
            ->select(['o.elementId', 'o.ownerId'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => array_keys($copies)])
            ->andWhere(['e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
            ->all();
        $ids = array_map('intval', array_column($rows, 'elementId'));
        $primaryOwners = NestedElements::primaryOwners($ids);
        $fieldIds = NestedElements::fieldIds($ids);
        foreach ($rows as $row) {
            [$id, $ownerId] = [(int) $row['elementId'], (int) $row['ownerId']];
            $isShared = !in_array($primaryOwners[$id][1] ?? null, [null, $ownerId, $copies[$ownerId]], true);
            if ($isShared && self::isShownInside($fieldIds[$id] ?? 0)) {
                $shared[] = [$id, $ownerId];
            }
        }
        if ($shared === []) {
            return;
        }

        $drafts = Craft::$app->getDrafts();
        $elements = Craft::$app->getElements();
        Craft::$app->getDb()->transaction(function () use ($shared, $siteId, $drafts, $elements): void {
            $criteria = ['status' => null, 'unique' => true, 'preferSites' => [$siteId]];
            foreach ($shared as [$id, $ownerId]) {
                $block = $elements->getElementById($id, null, '*', ['ownerId' => $ownerId] + $criteria);
                $owner = $block === null
                    ? null
                    : $elements->getElementById($ownerId, null, $block->siteId, ['status' => null]);
                if ($block === null || $owner === null) {
                    continue;
                }
                // (as a draft first: that's how Craft's form hears of it, for cards inside the block)
                $own = $drafts->createDraft($block, null, null, null, [
                    'canonicalId' => $id,
                    'primaryOwnerId' => $ownerId,
                    'owner' => $owner,
                    'siteId' => $block->siteId,
                    'propagating' => false,
                    'markAsSaved' => false,
                ]);
                $drafts->removeDraftData($own);
                Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => $ownerId]);
            }
        });
    }

    /** Whether a form shows a field's blocks as they are, and Craft doesn't tell whose they are */
    private static function isShownInside(int $fieldId): bool
    {
        $field = Craft::$app->getFields()->getFieldById($fieldId);

        return $field instanceof ContentBlock || (
            $field instanceof Matrix
            && $field->viewMode === Matrix::VIEW_MODE_BLOCKS
            && version_compare(Craft::$app->getVersion(), '5.10', '<')
        );
    }

    /**
     * A slideout's draft that has become the variant's, or that of someone's own draft: it isn't in the page any more,
     * or in anyone else's draft of the page
     */
    private function keepInDraft(NestedElementInterface $block): void
    {
        if ($this->testedPageIds() === []) {
            return;
        }
        [$ownerId, $canonicalId] = [(int) $block->getPrimaryOwnerId(), (int) $block->getCanonicalId()];
        // (until then it still belongs to what the block itself does: the page, or the draft's own copy of another)
        $isMoved = $ownerId !== (NestedElements::primaryOwners([$canonicalId])[$canonicalId][1] ?? null);
        $page = $isMoved ? $this->testedPageOf($ownerId) : null;
        if (!($page['isInDraft'] ?? false)) {
            return;
        }
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        if ($page['draftId'] !== null && $drafts->isVariantDraft((int) $page['draftId'])) {
            // It's as the page was when it was opened. The page's changes since are in the variant already, so it would
            // be taken to have them too: a block it lacks for one that was removed (R44-O-3)
            $block->dateLastMerged ??= $block->dateCreated;
            if ($this->isBehind((int) $block->id)) {
                $drafts->mergeAfterRequest((int) $page['canonicalId']);
            }
        }
        // (looked up first: on MySQL, deleting what isn't there locks the gap where it would be)
        $otherIds = (new Query())
            ->select(['ownerId'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['elementId' => $block->id])
            ->andWhere(['not', ['ownerId' => $ownerId]])
            ->column();
        foreach ($otherIds as $otherId) {
            Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $block->id, 'ownerId' => (int) $otherId]);
        }
    }

    /** Whether what a draft is of, or a block inside that, has changed since the draft was made or last merged */
    private function isBehind(int $draftId): bool
    {
        return (new Query())
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['original' => Table::ELEMENTS], '[[original.id]] = [[copy.canonicalId]]')
            ->where(['copy.id' => array_keys($this->linksOf($draftId))])
            ->andWhere(['or',
                '[[original.dateUpdated]] >= COALESCE([[copy.dateLastMerged]], [[copy.dateCreated]])',
                ['not', ['original.dateDeleted' => null]],
            ])
            ->exists();
    }

    /**
     * Someone typed in the slideout of a block that the page's draft has its own copy of, and the page changed that
     * block before it was saved. The change was merged into the copy, but isn't recorded there: it's not one of the
     * draft's own. So Craft's merge left it out of the slideout's draft, and saving that put the old text and title
     * back, on the page too once the variant was published (R44-O-3). While it's merged, what the page has recorded
     * counts as recorded there.
     *
     * @param ElementInterface $draft The slideout's
     * @param bool $isOpened Whether the slideout is being opened again, not saved
     */
    private function bringUpToDate(ElementInterface $draft, bool $isOpened = false): void
    {
        [$draftId, $copyId] = [(int) $draft->id, (int) $draft->getCanonicalId()];
        if (!($this->testedPageOf($copyId)['isInDraft'] ?? false)) {
            return;
        }
        [$this->isMerging, $this->listed] = [true, []];
        $dates = [$draft->dateCreated, $draft->dateLastMerged];
        try {
            Craft::$app->getDb()->transaction(function () use ($draft, $draftId, $copyId, $isOpened): void {
                $drafts = ABTestCraft::getInstance()->variantDrafts;
                $drafts->bringBackCopies(array_keys($this->linksOf($draftId)));
                // (someone else may have saved the same block meanwhile. Then the copy has its own of those inside)
                $this->linkToCopies($draftId, $copyId, false);
                $drafts->settleDates(array_slice(array_keys($this->linksOf($draftId)), 1));
                $drafts->passOnDates(array_filter($this->linksOf($draftId)));
                $lent = self::lendRecords(array_keys($this->linksOf($copyId)));
                Craft::$app->getElements()->mergeCanonicalChanges($draft);
                self::takeBackRecords($lent);
                if ($isOpened) {
                    $this->giveWhatItShows($this->linksOf($draftId), (int) $draft->siteId);
                }
            });
        } catch (\Throwable $e) {
            $this->listed = [];
            // (Craft goes on with this object)
            $draft->mergingCanonicalChanges = false;
            [$draft->dateCreated, $draft->dateLastMerged] = $dates;
            throw $e;
        } finally {
            $this->isMerging = false;
        }
    }

    /**
     * @param int[] $copyIds
     * @return array<string, list<array<string, mixed>>> By table, the keys of the records of changes the copies got,
     *     from what each is a copy of
     */
    private static function lendRecords(array $copyIds): array
    {
        $originals = NestedElements::originals($copyIds);
        $ids = array_keys(array_replace(...array_values($originals)));
        $now = Db::prepareDateForDb(new \DateTime());
        $lent = [];
        $keysOf = [
            Table::CHANGEDATTRIBUTES => ['siteId', 'attribute'],
            Table::CHANGEDFIELDS => ['siteId', 'fieldId', 'layoutElementUid'],
        ];
        foreach ($keysOf as $table => $columns) {
            $records = [];
            $rows = (new Query())
                ->select(['elementId', ...$columns])
                ->from($table)
                ->where(['elementId' => $ids])
                ->all();
            foreach ($rows as $row) {
                $records[(int) $row['elementId']][implode(' ', array_slice($row, 1))] = $row;
            }
            foreach ($originals as $copyId => $uids) {
                $own = $records[$copyId] ?? [];
                foreach (array_keys($uids) as $originalId) {
                    $own += $records[$originalId] ?? [];
                }
                foreach (array_diff_key($own, $records[$copyId] ?? []) as $row) {
                    // (these two aren't changes, see VariantDraftsService::dropFalseChanges())
                    if (!in_array($row['attribute'] ?? null, ['id', 'primaryOwnerId'], true)) {
                        $row['elementId'] = $copyId;
                        Db::insert($table, $row + ['dateUpdated' => $now, 'propagated' => false]);
                        $lent[$table][] = $row;
                    }
                }
            }
        }

        return $lent;
    }

    /** @param array<string, list<array<string, mixed>>> $lent See lendRecords() */
    private static function takeBackRecords(array $lent): void
    {
        foreach ($lent as $table => $rows) {
            foreach ($rows as $row) {
                Db::delete($table, $row);
            }
        }
    }

    /**
     * A draft is about to be applied. If it's of a page, see recordChangedFields(). If it's a slideout's, to a copy in
     * a draft of the page, the blocks inside are to be applied to that draft's own copies too, and all of them stay
     * copies of the page's.
     *
     * If this fails, nothing is applied: whoever saves it gets the error and can do it again. Craft would go on without
     * it, and could lose what's inside the draft's own blocks.
     *
     * @return array<int, int|null> See $links
     */
    private function beforeApply(ElementInterface $canonical, ElementInterface $draft): array
    {
        $find = fn() => $this->testedPageOf((int) $canonical->id);
        $page = FailOpen::runWithoutLimit('Looking for the page of a draft', $find);
        if ($page === null) {
            return [];
        }
        if ($draft instanceof Entry && !self::isBlock($canonical)) {
            $this->mergeWhatItMissed($draft);
            $this->recordChangedFields($draft);
            if (ABTestCraft::getInstance()->variantDrafts->isVariantDraft((int) $draft->draftId)) {
                $this->keepEachChanged($draft);
            }
            return [];
        }
        if ($canonical instanceof NestedElementInterface && $draft instanceof NestedElementInterface) {
            // (the slideout's draft says what it belonged to as it was opened. That can have changed since, see
            // VariantRepairsService)
            $draft->setPrimaryOwnerId($canonical->getPrimaryOwnerId());
        }
        if (!$page['isInDraft']) {
            return []; // The page's own block
        }
        [$draftId, $copyId] = [(int) $draft->id, (int) $canonical->id];
        $update = function () use ($draft): bool {
            $this->bringUpToDate($draft);

            return true;
        };
        // (failing, it doesn't keep the blocks inside from being applied to the right ones)
        $isUpToDate = !$this->isBehind($draftId)
            || FailOpen::runWithoutLimit('Bringing a slideout up to date', $update, false);
        Craft::$app->getDb()->transaction(fn() => $this->linkToCopies($draftId, $copyId));
        self::readBlocksAgain($draft);

        $links = $this->linksOf($copyId);
        if ($isUpToDate && !ABTestCraft::getInstance()->variantDrafts->isVariantDraft((int) $page['draftId'])) {
            $this->mergedAt = self::mergeDates(array_keys($links));
        }

        return $links;
    }

    /**
     * When the page was last merged into someone's own copies of its blocks. Craft forgets it as their slideouts are
     * saved, and then everything that the page has changed since they were made looks new, see mergeWhatItMissed().
     * (Variants go by what the copy is in, see VariantDraftsService::blocksDraftRemoved())
     *
     * @param int[] $copyIds
     * @return array<int, string>
     */
    private static function mergeDates(array $copyIds): array
    {
        return (new Query())
            ->select(['id', 'dateLastMerged'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $copyIds])
            ->andWhere(['not', ['dateLastMerged' => null]])
            ->pairs();
    }

    /** (every entry can be nested, pages too) */
    private static function isBlock(ElementInterface $element): bool
    {
        return $element instanceof NestedElementInterface && $element->getPrimaryOwnerId() !== null;
    }

    /**
     * Blocks changed in a slideout, inside a block the page's draft has its own copy of, that are still copies of the
     * page's: they become copies of the draft's own, which it gets if it doesn't have them yet. Craft applies them to
     * those.
     *
     * @param int $draftId The slideout's draft
     * @param int $copyId The page draft's copy, which that's applied to
     * @param bool $isApplied Or else it isn't yet: no copies are made, and the slideout's draft gets the copy's list of
     *     blocks
     */
    private function linkToCopies(int $draftId, int $copyId, bool $isApplied = true): void
    {
        $targets = [$draftId => $copyId];
        for ($depth = 0; $targets !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            $changed = array_map('array_filter', NestedElements::belongingTo(array_keys($targets), false));
            $blockIds = array_merge(...array_map('array_values', array_values($changed)));
            $primaryOwners = NestedElements::primaryOwners($blockIds);
            $own = NestedElements::belongingTo(array_values($targets));
            $inside = [];
            foreach ($targets as $changedId => $ownerId) {
                self::shareInstead($changedId, array_flip(array_filter($own[$ownerId])));
            }
            foreach ($changed as $changedId => $blocks) {
                $ownerId = $targets[$changedId];
                foreach ($blocks as $id => $blockId) {
                    if (($primaryOwners[$blockId][1] ?? null) !== $ownerId) {
                        $ownId = array_search($blockId, $own[$ownerId], true);
                        if ($ownId === false && !$isApplied) {
                            $inside[$id] = $blockId;
                            continue;
                        }
                        $blockId = $ownId !== false ? $ownId : $this->giveCopy($blockId, $ownerId);
                        Db::update(Table::ELEMENTS, ['canonicalId' => $blockId], ['id' => $id], [], false);
                    }
                    if ($blockId !== null) {
                        $inside[$id] = $blockId;
                    }
                }
            }
            foreach ($isApplied ? [] : $targets as $changedId => $ownerId) {
                $this->updateList($changedId, $ownerId);
            }
            $targets = $inside;
        }
    }

    /**
     * A slideout that was left is opened again, or saved after someone else saved the same block: the slideout's draft
     * gets the blocks the copy has got since, and loses those that were taken out of it. If nobody has changed this
     * list in the slideout, it's in the copy's order too.
     *
     * Craft's merge only adds blocks. It finds those that are there already by what each is a copy of, which for the
     * copy's own copies is the page's block. So it took them for new ones: the slideout had each of them twice up to
     * Craft 5.9.6, it couldn't be opened any more up to 5.9.17, and cards that were taken out in it came back.
     *
     * @param int $changedId The slideout's draft, or its copy of a block inside
     * @param int $ownerId The page draft's copy, or the block that one's a copy of
     */
    private function updateList(int $changedId, int $ownerId): void
    {
        $madeAt = (new Query())
            ->select(['id', 'dateCreated'])
            ->from(Table::ELEMENTS)
            ->where(['id' => [$changedId, $ownerId], 'dateDeleted' => null])
            ->pairs();
        if (count($madeAt) < 2) {
            return; // (what was changed in a block that's gone is kept as it is)
        }
        $this->listed[$changedId] = null;
        $blocks = [$changedId => [], $ownerId => []];
        $rows = (new Query())
            ->select(['o.ownerId', 'e.id', 'o.sortOrder', 'e.dateCreated', 'originalDate' => 'c.dateCreated'])
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[o.elementId]]')
            ->leftJoin(['c' => Table::ELEMENTS], '[[c.id]] = [[e.canonicalId]]')
            ->where(['o.ownerId' => [$changedId, $ownerId]])
            ->andWhere(['e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
            ->all();
        foreach ($rows as $row) {
            $blocks[(int) $row['ownerId']][(int) $row['id']] = $row;
        }
        [$shown, $now] = [$blocks[$changedId], $blocks[$ownerId]];
        // (deleted ones too: those were taken out in the slideout)
        $own = NestedElements::belongingTo([$changedId])[$changedId];
        $ownIds = array_flip(array_filter(array_intersect_key($own, $shown))) + array_flip(array_filter($own));
        $fieldIds = NestedElements::fieldIds(array_keys($shown + $now));
        $changedFieldIds = self::changedFieldIds([$changedId])[$changedId];

        foreach ($now as $id => $block) {
            [$fieldId, $shownId] = [$fieldIds[$id] ?? 0, $ownIds[$id] ?? $id];
            [$isList, $isChanged] = [self::isList($fieldId), isset($changedFieldIds[$fieldId])];
            $date = $isList ? $block['originalDate'] ?? $block['dateCreated'] : $block['dateCreated'];
            $row = ['elementId' => $shownId, 'ownerId' => $changedId];
            if (isset($shown[$shownId])) {
                if ($isList && !$isChanged && $shown[$shownId]['sortOrder'] !== $block['sortOrder']) {
                    Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => $block['sortOrder']], $row, [], false);
                }
            } elseif ($shownId === $id && (($isList && !$isChanged) || $date > $madeAt[$changedId])) {
                Db::insert(Table::ELEMENTS_OWNERS, $row + ['sortOrder' => $block['sortOrder']]);
            }
        }
        foreach (array_keys($shown) as $id) {
            $originalId = array_key_exists($id, $own) ? $own[$id] : $id;
            // (made in the slideout, or still there. And what's in a text is up to that text)
            if ($originalId === null || isset($now[$originalId]) || !self::isList($fieldIds[$id] ?? 0)) {
                continue;
            }
            if ($originalId === $id) {
                Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $id, 'ownerId' => $changedId]);
            } elseif (!NestedElements::isChanged($id)) {
                Craft::$app->getElements()->deleteElementById($id);
            }
        }
    }

    /** Whether a field is a list of blocks, not a text with blocks in it */
    private static function isList(int $fieldId): bool
    {
        $field = Craft::$app->getFields()->getFieldById($fieldId);

        return $field instanceof Matrix || $field instanceof Addresses || $field instanceof ContentBlock;
    }

    /**
     * Where a slideout's draft has a block of the page that the page draft's copy had too when it was made, but has its
     * own copy of by now, it gets that one
     *
     * @param int $changedId The slideout's draft, or its copy of a block inside
     * @param array<int, int> $copyIds By the page's block, what the page draft has instead
     */
    private static function shareInstead(int $changedId, array $copyIds): void
    {
        $places = $copyIds === [] ? [] : (new Query())
            ->select(['elementId', 'sortOrder'])
            ->from(Table::ELEMENTS_OWNERS)
            ->where(['ownerId' => $changedId, 'elementId' => array_keys($copyIds)])
            ->pairs();
        $fieldIds = NestedElements::fieldIds(array_keys($places));
        foreach ($places as $blockId => $place) {
            if (!self::isList($fieldIds[$blockId] ?? 0)) {
                continue; // (the text says which)
            }
            Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $blockId, 'ownerId' => $changedId]);
            $row = ['elementId' => $copyIds[$blockId], 'ownerId' => $changedId, 'sortOrder' => $place];
            Db::upsert(Table::ELEMENTS_OWNERS, $row, false, [], false);
        }
    }

    /**
     * Give a variant (or another draft of the page) its own copy of a block it shares with the page, as Craft does.
     * Also if the page has removed the block since. Then the copy counts as removed too, until Craft applies to it what
     * was changed in the block
     *
     * @param int $ownerId The variant, or its copy of the block that one is in
     * @return int|null The copy, or null if there's no such block any more
     */
    public function giveCopy(int $blockId, int $ownerId): ?int
    {
        $elements = Craft::$app->getElements();
        $criteria = ['status' => null, 'trashed' => null, 'unique' => true];
        // (as it is in the variant's: that has its place there)
        $block = $elements->getElementById($blockId, null, '*', $criteria + ['ownerId' => $ownerId])
            ?? $elements->getElementById($blockId, null, '*', $criteria);
        $owner = $block === null ? null : $elements->getElementById($ownerId, null, $block->siteId, ['status' => null]);
        if ($block === null || $owner === null) {
            return null;
        }
        $copy = $elements->duplicateElement($block, [
            'canonicalId' => $blockId,
            'primaryOwner' => $owner,
            'owner' => $owner,
            'siteId' => $block->siteId,
            'propagating' => false,
            // (Craft saves the copy for each other language too, and would put it last there)
            'sortOrder' => $block->getSortOrder(),
        ]);
        Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $blockId, 'ownerId' => $ownerId]);

        return (int) $copy->id;
    }

    /**
     * Whether what Craft has just copied is a block with a rich text, now a draft's own copy of it. (Asks nothing of
     * the database: Craft copies every block of a page for its revisions)
     */
    private static function isCopyWithText(ElementInterface $copy): bool
    {
        if (
            !$copy instanceof NestedElementInterface
            || $copy->getIsCanonical() || $copy->getIsDraft() || $copy->getIsRevision()
        ) {
            return false;
        }

        $fields = $copy->getFieldLayout()?->getCustomFields() ?? [];

        return array_filter($fields, static fn(object $field) => NestedElements::isText($field)) !== [];
    }

    /**
     * Craft copies a block into a variant: what was typed in a slideout, onto the copy that the variant has already; a
     * block inside that one; or, before 5.9.7, one that the page got during the test. With it, it copies the entries in
     * the block's rich texts, and has the texts refer to the copies. That's recorded as a change of the variant's, so
     * the texts no longer followed the page's (R44-O-16).
     *
     * The variant can share those entries with the page, as it does in a block that it has just got its own copy of.
     * While Craft copies the block, they're passed off as belonging to the copy already: then Craft only notes that
     * it has them too, and the text stays as it is. A text that was changed in the variant doesn't follow the page's
     * anyway, and gets its own copies: whatever happens to the page's, they're the variant's.
     */
    private function shareEntries(NestedElementInterface $copy): void
    {
        $source = $copy->duplicateOf;
        // (Not what's new in the slideout: for Craft, the draft's is a copy of that. It's deleted with the slideout's
        // draft, and so is what belongs to it. Nor in someone's own draft of the page: nobody looks after that one)
        if (
            ($this->testedPageOf((int) $copy->getCanonicalId())['isInDraft'] ?? true)
            || $this->pageOfVariantWith((int) $copy->getPrimaryOwnerId()) === null
        ) {
            return;
        }
        // (what's recorded for the page's own block are the page's changes)
        $changedIn = $source->getIsCanonical() ? [$copy->id] : [$copy->id, $source->id];
        $this->copying[(int) $source->id] = [$copy, NestedElements::idsInChangedText($changedIn)];
        if ($this->isSharing) {
            return;
        }

        // From here on in this request, not in every one: it's called for each entry that Craft reads
        $this->isSharing = true;
        $share = function (PopulateElementEvent $event): void {
            /** @var Entry $entry */
            [$entry, $source] = [$event->element, $event->sender->eagerLoadSourceElement];
            [$copy, $ownIds] = $this->copying[(int) $source?->id] ?? [null, []];
            if (
                // (Craft forgets what it's a copy of once that has been copied)
                $copy?->duplicateOf !== null
                && $entry->getPrimaryOwnerId() === $copy->getCanonicalId()
                && !in_array((int) $entry->id, $ownIds, true)
                && NestedElements::isText(Craft::$app->getFields()->getFieldById((int) $entry->fieldId))
            ) {
                $entry->setPrimaryOwnerId($copy->id);
            }
        };
        Event::on(EntryQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, $share);
        // (Craft doesn't forget it if that fails)
        foreach ([Connection::EVENT_COMMIT_TRANSACTION, Connection::EVENT_ROLLBACK_TRANSACTION] as $end) {
            Event::on(Connection::class, $end, function (): void {
                $this->copying = [];
            });
        }
    }

    /**
     * In a slideout's draft of a copy are the copies of the blocks inside, too. Before 5.10, Craft takes each for a
     * change made in the slideout and applies it to what it's a copy of, so the page's own block got the variant's
     * content and belonged to the variant from then on. It leaves a copy of nothing where it is.
     *
     * This is done within the transaction in which Craft applies the draft: if that fails, nothing has changed.
     *
     * @param ElementInterface $draft The slideout's. Craft has read its content blocks already, with their links
     */
    private function hideLinks(ElementInterface $draft): void
    {
        $ids = array_slice(array_keys($this->links), 1);
        $version = Craft::$app->getVersion();
        if ($ids !== [] && !$this->areLinksHidden && version_compare($version, '5.10', '<')) {
            $this->areLinksHidden = true;
            Db::update(Table::ELEMENTS, ['canonicalId' => null], ['id' => $ids], [], false);
            if (version_compare($version, '5.9.18', '>=')) {
                $this->hideUnchanged((int) $draft->id);
            }
            self::readBlocksAgain($draft);
        }
    }

    /**
     * A slideout's draft can have its own copies of blocks that nobody has changed in it, see giveWhatItShows(). If
     * nothing in their list has been, Craft leaves the copy's own as they are, but from 5.9.18 to 5.9.23 it deleted
     * them: it took the slideout's for those that the copy has from then on. So it finds the copy's own in there.
     */
    private function hideUnchanged(int $draftId): void
    {
        $owners = [$draftId];
        for ($depth = 0; $owners !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            $changedFieldIds = self::changedFieldIds($owners);
            $copies = array_map('array_filter', NestedElements::belongingTo($owners, false));
            $fieldIds = NestedElements::fieldIds(array_merge(...array_map('array_keys', array_values($copies))));
            $owners = [];
            foreach ($copies as $ownerId => $blocks) {
                foreach ($blocks as $id => $copyId) {
                    if (isset($changedFieldIds[$ownerId][$fieldIds[$id] ?? 0])) {
                        $owners[] = $id;
                    } else {
                        $this->hidden[] = [$id, $copyId, $ownerId];
                        self::replaceIn($ownerId, $id, $copyId);
                    }
                }
            }
        }
    }

    private function showLinks(): void
    {
        $this->areLinksHidden = false;
        foreach (array_slice($this->links, 1, null, true) as $id => $canonicalId) {
            Db::update(Table::ELEMENTS, ['canonicalId' => $canonicalId], ['id' => $id], [], false);
        }
        // (Craft deletes the slideout's draft next, with what it finds in there)
        foreach ($this->hidden as [$id, $copyId, $ownerId]) {
            self::replaceIn($ownerId, $copyId, $id);
        }
        $this->hidden = [];
    }

    /** One of an element's blocks gives its place in there to another */
    private static function replaceIn(int $ownerId, int $blockId, int $newId): void
    {
        $row = ['elementId' => $blockId, 'ownerId' => $ownerId];
        Db::update(Table::ELEMENTS_OWNERS, ['elementId' => $newId], $row, [], false);
    }

    /**
     * @param int[] $ids
     * @return array<int, array<int, true>> By element, the fields that Craft has recorded a change to, in any language
     */
    private static function changedFieldIds(array $ids): array
    {
        $rows = (new Query())
            ->select(['elementId', 'fieldId'])
            ->distinct()
            ->from(Table::CHANGEDFIELDS)
            ->where(['elementId' => $ids])
            ->all();
        $found = array_fill_keys($ids, []);
        foreach ($rows as $row) {
            $found[(int) $row['elementId']][(int) $row['fieldId']] = true;
        }

        return $found;
    }

    /**
     * @return array<int, int|null> A block and those that belong to it, at any depth => what each is a copy of
     */
    private function linksOf(int $copyId): array
    {
        $canonicalId = (new Query())
            ->select(['canonicalId'])
            ->from(Table::ELEMENTS)
            ->where(['id' => $copyId])
            ->scalar();
        $links = [$copyId => $canonicalId ? (int) $canonicalId : null];
        $owners = [$copyId];
        for ($depth = 0; $owners !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            $inside = array_diff_key(array_replace(...NestedElements::belongingTo($owners)), $links);
            $links += $inside;
            $owners = array_keys($inside);
        }

        return $links;
    }

    /**
     * Someone's own draft, or what they hadn't saved yet, is about to become the page. If a block was saved, added or
     * deleted by itself on the page meanwhile, Craft takes the draft as up to date (see
     * VariantDraftsService::passOnDates()), and applying it undid that (R44-O-22). So it's merged first, as a variant
     * is: Craft's merge alone would give it back the blocks that someone has removed from it, and nobody would see that
     * before the page has them.
     *
     * Variants get such a change as soon as it's made, until their test ends.
     */
    private function mergeWhatItMissed(Entry $draft): void
    {
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $draftId = (int) $draft->id;
        if (!$drafts->isVariantDraft((int) $draft->draftId)) {
            $links = $this->linksOf($draftId);
            $drafts->passOnDates(array_filter($links));
            // (outdated for Craft too, it's merged next anyway)
            if (ElementHelper::isOutdated($draft) || (!$this->isBehind($draftId) && !self::lacksNew($draft))) {
                return;
            }
            if (self::hadBlocksBeforePage($draft, array_keys($links, null, true))) {
                return; // (it would show the blocks there twice, so it stays as Craft has it)
            }
        }
        $drafts->mergeBeforeApplying($draft);
    }

    /** Whether the page has got a block since a draft of it was made or last merged */
    private static function lacksNew(ElementInterface $draft): bool
    {
        return (new Query())
            ->from(['o' => Table::ELEMENTS_OWNERS])
            ->innerJoin(['block' => Table::ELEMENTS], '[[block.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $draft->getCanonicalId(), 'block.draftId' => null, 'block.dateDeleted' => null])
            ->andWhere(['>=', 'block.dateCreated', Db::prepareDateForDb($draft->dateLastMerged ?? $draft->dateCreated)])
            ->exists();
    }

    /**
     * Whether a draft has blocks of its own on a site that it got before its page did: someone saved it once their
     * section had that, and Craft's job hadn't come to the page yet. Where each site has its own blocks, nothing says
     * which of the page's they belong to (see AddedSites). So a merge puts the page's next to them
     *
     * @param int[] $ownIds The draft's blocks that are copies of nothing
     */
    private static function hadBlocksBeforePage(ElementInterface $draft, array $ownIds): bool
    {
        $siteIds = (new Query())
            ->select(['drafts.siteId'])
            ->from(['drafts' => Table::ELEMENTS_SITES])
            ->innerJoin(['pages' => Table::ELEMENTS_SITES], '[[pages.siteId]] = [[drafts.siteId]]')
            ->where(['drafts.elementId' => $draft->id, 'pages.elementId' => $draft->getCanonicalId()])
            ->andWhere('[[pages.dateCreated]] > [[drafts.dateCreated]]')
            ->column();
        $blocks = $siteIds === [] ? [] : (new Query())
            ->select(['elementId', 'siteId'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $ownIds])
            ->all();
        $elsewhere = array_filter($blocks, fn(array $block) => !in_array($block['siteId'], $siteIds));

        return array_diff(array_column($blocks, 'elementId'), array_column($elsewhere, 'elementId')) !== [];
    }

    /**
     * A variant is about to be published, or someone's own draft is applied. Craft takes over a draft's own copies of
     * the page's blocks where it has recorded a change to the field they're in, in the draft or in the copy that
     * they're inside of. So that's recorded wherever one of them was changed, or is the only one left: the page has
     * deleted its own since, with the group they're in, which the draft had changed (R44-O-12).
     */
    private function recordChangedFields(ElementInterface $draft): void
    {
        $ownerOf = [];
        $owners = [(int) $draft->id];
        for ($depth = 0; $owners !== [] && $depth < NestedElements::MAX_DEPTH; $depth++) {
            $inside = NestedElements::belongingTo($owners, false);
            $owners = [];
            foreach ($inside as $ownerId => $blocks) {
                foreach (array_keys(array_filter($blocks)) as $id) {
                    $ownerOf[$id] = $ownerId;
                    $owners[] = $id;
                }
            }
        }
        $onlyOnes = (new Query())
            ->select(['copy.id'])
            ->from(['copy' => Table::ELEMENTS])
            ->innerJoin(['original' => Table::ELEMENTS], '[[original.id]] = [[copy.canonicalId]]')
            ->where(['copy.id' => array_keys($ownerOf)])
            ->andWhere(['not', ['original.dateDeleted' => null]])
            ->column();
        $isChanged = [];
        foreach ([...NestedElements::changedAmong(array_keys($ownerOf)), ...$onlyOnes] as $id) {
            for (; isset($ownerOf[$id]) && !isset($isChanged[$id]); $id = $ownerOf[$id]) {
                $isChanged[$id] = true;
            }
        }
        $fieldIds = [];
        foreach (NestedElements::fieldIds(array_keys($isChanged)) as $id => $fieldId) {
            $fieldIds[$ownerOf[$id]][$fieldId] = true;
        }

        $elements = Craft::$app->getElements();
        $now = Db::prepareDateForDb(new \DateTime());
        foreach ($fieldIds as $ownerId => $changed) {
            $owner = $ownerId === (int) $draft->id
                ? $draft
                : $elements->getElementById($ownerId, null, '*', ['status' => null, 'unique' => true]);
            foreach ($owner?->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                if (isset($changed[(int) $field->id])) {
                    // (what Craft has recorded itself stays as it is)
                    Db::upsert(Table::CHANGEDFIELDS, [
                        'elementId' => $ownerId,
                        'siteId' => $owner->siteId,
                        'fieldId' => $field->id,
                        'layoutElementUid' => $field->layoutElement->uid,
                        'dateUpdated' => $now,
                        'propagated' => false,
                    ], false, [], false);
                }
            }
        }
    }

    /**
     * A variant can show several copies of one block of the page: up to 5.9.6, each merge gave it one more, see
     * VariantDraftsService::compareOnTheSameSite(), and which of them to delete is up to its editor. Craft puts all of
     * them onto that block, one after the other, so what someone had changed in one was lost if another came after it
     * (R45-U2-1). Now only the first that they changed goes there, and the others are blocks of their own: the page
     * gets what the variant shows. (Or the block once, if they haven't changed any, or all in the same way.)
     */
    private function keepEachChanged(Entry $draft): void
    {
        $ownerIds = array_keys(NestedElements::copiesIn($draft));
        $shownIds = (new Query())->select(['elementId'])->from(Table::ELEMENTS_OWNERS)->where(['ownerId' => $ownerIds])
            ->indexBy('elementId')->column();
        $ownIds = [];
        foreach (NestedElements::belongingTo($ownerIds, withDeleted: false) as $theirs) {
            $copies = array_filter(array_intersect_key($theirs, $shownIds));
            foreach (array_keys(array_diff(array_count_values($copies), [1])) as $blockId) {
                $copyIds = array_keys($copies, $blockId, true);
                $changedIds = array_values(array_filter($copyIds, fn(int $id) => NestedElements::isChanged($id)));
                $looks = $changedIds === [] ? [] : array_map(fn(int $id) => NestedElements::lookOf($id), $copyIds);
                if (array_filter($looks, fn(array $look) => $look !== $looks[0]) !== []) {
                    $ownIds = [...$ownIds, ...array_diff($copyIds, [$changedIds[0]])];
                }
            }
        }
        if ($ownIds !== []) {
            $this->unlinked = NestedElements::unlink($ownIds);
            self::readBlocksAgain($draft);
        }
    }

    /** Publishing has failed, so the variant goes on: its copies follow the page's blocks again */
    public function afterFailedPublish(): void
    {
        foreach ($this->unlinked as $id => $blockId) {
            Db::update(Table::ELEMENTS, ['canonicalId' => $blockId], ['id' => $id], [], false);
        }
        $this->unlinked = [];
    }

    /** Craft has read the draft's blocks already, as they were, if they came with the request that applies it */
    private static function readBlocksAgain(ElementInterface $draft): void
    {
        $dirtyFields = $draft->getDirtyFields();
        foreach ($draft->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $value = $draft->getFieldValue($field->handle);
            $hasBlocks = $value instanceof ElementQueryInterface
                || $value instanceof ElementCollection
                || $value instanceof ElementInterface;
            // (the entries in a CKEditor field aren't kept with its text)
            if ($hasBlocks && NestedElements::managerOf($field) !== null) {
                $draft->setFieldValue($field->handle, null);
            }
        }
        $draft->setDirtyFields($dirtyFields, false);
    }

    /**
     * The tested page, if what's opened in a slideout is in a variant of it.
     *
     * @param int $ownerId What it's opened from: the variant, or another block in it. That can be the page's own, which
     *     the variant shares, or a slideout's draft that isn't saved yet and belongs to the page until then
     */
    public function pageOfVariantWith(int $ownerId): ?int
    {
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $ids = $drafts->hasDraftTests() ? [$ownerId] : [];
        for ($depth = 0; $ids !== [] && $depth <= NestedElements::MAX_DEPTH; $depth++) {
            $pages = (new Query())
                ->select(['draftId', 'canonicalId'])
                ->from(Table::ELEMENTS)
                ->where(['id' => $ids])
                ->andWhere(['not', ['draftId' => null]])
                ->pairs();
            foreach ($pages as $draftId => $pageId) {
                if ($drafts->isVariantDraft((int) $draftId)) {
                    return (int) $pageId;
                }
            }
            $ids = (new Query())
                ->select(['ownerId'])
                ->distinct()
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['elementId' => $ids])
                ->column();
        }

        return null;
    }

    /** Whether something is in a variant, if only shared with it, or in anyone's draft of a tested page */
    public function isInDraft(int $id): bool
    {
        return $this->pageOfVariantWith($id) !== null || ($this->testedPageOf($id)['isInDraft'] ?? false);
    }

    /**
     * @return array{id: int|string, canonicalId: int|string|null, draftId: int|string|null, isInDraft: bool}|null The
     *     tested page that an element is, or is in, at any depth, or that page's draft. See NestedElements::outermost()
     */
    private function testedPageOf(int $id): ?array
    {
        $pageIds = $this->testedPageIds();
        $page = $pageIds === [] ? null : NestedElements::outermost($id);

        return in_array((int) ($page['canonicalId'] ?? $page['id'] ?? 0), $pageIds, true) ? $page : null;
    }

    /**
     * The pages whose drafts this looks after: those with variants.
     *
     * Before Craft 5.10, also those that had some once. This plugin keeps what's inside a draft's own blocks linked
     * with the page's, in variants and in anyone's own draft of a tested page, and they can be there for longer than
     * the test. As Craft saves the slideout of such a block, it deletes all that's in there, or writes it into the
     * page's own, see hideLinks(). (It makes such links itself, of cards that are changed one by one, in drafts of any
     * page. What it does with those of a page that was never tested is up to Craft.)
     *
     * @return int[]
     */
    private function testedPageIds(): array
    {
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        if (version_compare(Craft::$app->getVersion(), '5.10', '<')) {
            return $drafts->pagesEverTested();
        }

        return $drafts->hasDraftTests() ? $drafts->pagesWithVariants() : [];
    }
}
