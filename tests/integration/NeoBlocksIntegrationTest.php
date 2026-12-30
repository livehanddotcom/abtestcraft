<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\events\DraftEvent;
use craft\events\ElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Structure;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Structures;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\OpenDraftForm;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\NeoBlock;
use livehand\abtestcraft\tests\Support\NeoField;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\TestedPages;
use yii\base\Event;

/**
 * Pages with a field of Neo's, another plugin. The test sites don't have it: these tests make its two tables, and do
 * what it does (5.5.16) when Craft merges a page into a draft
 *
 * @group variant-drafts
 */
class NeoBlocksIntegrationTest extends Unit
{
    use TestedPages;

    /** The variant's structure: Neo has one for each owner of blocks, or for each language of it */
    private int $structureId = 0;

    /**
     * R45-S1-3: the variant's editor had removed A, and it was corrected on the page. Neo gave the variant a copy of
     * it, and publishing did too: the page had it again. And R45-S2-1: corrected on the page, a block that the variant
     * had changed was the variant's first one from then on
     */
    public function testAVariantKeepsItsNeoBlocksInTheirOrder(): void
    {
        ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$b, $c, $d, $e] = array_map(fn(string $title) => $this->block($title, $fieldId), ['B', 'C', 'D', 'E']);
        $own = $this->block('Own', $fieldId);
        [$ownB, $ownE] = [$this->block('B (variant)', $fieldId, $b), $this->block('E (variant)', $fieldId, $e)];

        Clock::nextSecond();
        $new = array_map(fn(string $title) => $this->block($title, $fieldId), ['New in B', 'New in that', 'First in D', 'New', 'Last']);
        $this->place($page, [
            [$a, 1], [$b, 1], [$c, 2], [$new[0], 2], [$new[1], 3], [$new[3], 1], [$d, 1], [$new[2], 2], [$e, 2], [$new[4], 1],
        ]);
        $this->place($draft, [[$own, 1], [$ownB, 1], [$c, 2], [$d, 1], [$ownE, 2]]);
        $this->assertSame(['Own', 'B (variant)', '- C', 'D', '- E (variant)'], $this->placed($draft));
        $copies = [];
        $this->whenMerged($draft, function (Structures $structures) use ($a, $c, $d, $ownB, $ownE, $new, $fieldId, &$copies): void {
            $copyOfA = $this->block('A', $fieldId, $a);
            $structures->prependToRoot($this->structureId, $copyOfA, Structures::MODE_INSERT);
            foreach ([$ownB, $ownE] as $changed) {
                $structures->moveBefore($this->structureId, $changed, $copyOfA, Structures::MODE_AUTO);
            }
            if ($copies === []) {
                // (one is where the page has it, one too late, and the rest inside or outside the wrong ones)
                $copies = array_map(fn(NeoBlock $block) => $this->block((string) $block->title, $fieldId, $block), array_reverse($new, true));
                $structures->moveAfter($this->structureId, $copies[0], $c, Structures::MODE_INSERT);
                $structures->moveAfter($this->structureId, $copies[1], $copies[0], Structures::MODE_INSERT);
                $structures->moveAfter($this->structureId, $copies[2], $d, Structures::MODE_INSERT);
                $structures->prepend($this->structureId, $copies[3], $copies[0], Structures::MODE_INSERT);
                $structures->prependToRoot($this->structureId, $copies[4], Structures::MODE_INSERT);
            }
        });
        $expected = ['Own', 'B (variant)', '- C', '- New in B', '- - New in that', 'New', 'D', '- First in D', '- E (variant)', 'Last'];
        foreach (['corrected', 'corrected again'] as $title) {
            $this->saveAs($page, ['title' => $title]);
            RequestEnd::reach();
            $this->assertSame($expected, $this->placed($draft));
            $this->assertSame($expected, $this->placed($draft, true));
        }
    }

    /**
     * R45-S2-1, if the same save of the page also removed a block. What the variant had changed in that stays, and
     * moves up
     */
    public function testAVariantKeepsTheOrderOfItsNeoBlocksWhenThePageLosesOne(): void
    {
        ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$b, $group, $c, $d] = array_map(fn(string $title) => $this->block($title, $fieldId), ['B', 'Group', 'C', 'D']);
        [$ownB, $ownC] = [$this->block('B (variant)', $fieldId, $b), $this->block('C (variant)', $fieldId, $c)];
        $this->place($draft, [[$d, 1], [$group, 1], [$ownC, 2], [$ownB, 1]]);
        $this->assertSame(['D', 'Group', '- C (variant)', 'B (variant)'], $this->placed($draft));
        $this->whenMerged($draft, function (Structures $structures) use ($group, $d, $ownB): void {
            Craft::$app->getElements()->deleteElement($group);
            $structures->moveBefore($this->structureId, $ownB, $d, Structures::MODE_AUTO);
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame(['D', 'C (variant)', 'B (variant)'], $this->placed($draft));
        $this->assertSame(['D', 'C (variant)', 'B (variant)'], $this->placed($draft, true));
    }

    /**
     * R45-S1-3, for a variant without any: Neo has no place that they could be put back to then
     */
    public function testAVariantWithoutNeoBlocksStaysWithoutThem(): void
    {
        ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
        $this->place($draft, []);
        $this->whenMerged($draft, function (Structures $structures) use ($a, $fieldId): void {
            $structures->prependToRoot($this->structureId, $this->block('A', $fieldId, $a), Structures::MODE_INSERT);
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame([], $this->placed($draft));
    }

    /**
     * What Neo brings stays, unless the variant's editor removed it. A was gone from the page, and is back: by a
     * revert, or as someone saved a form that they had opened before. The variant still has a place for it then, or
     * its own copy was deleted with it. Once Neo has cleaned up, there's no place any more, and a revert puts the
     * revision's own block on the page (R48-D5). Or that editor changed another field only
     */
    public function testANeoBlockThatsBackOnThePageIsInTheVariantOnce(): void
    {
        $cases = [
            'reverted' => ['A', 'Own'],
            'reverted, it had its own' => ['A', 'Own'],
            'reverted, its editor removed it' => ['Own'],
            'reverted twice' => ['A', 'Own'],
            'saved again' => ['A', 'Own'],
            'corrected, its editor removed its own' => ['Own'],
            'reverted after a clean-up' => ['A', 'Own'],
            'corrected after a clean-up' => ['A', 'Own'],
            'corrected after a clean-up, its editor removed its own' => ['Own'],
            'corrected after a clean-up before the test, its editor removed it' => ['Own'],
            'another field' => ['A', 'Own'],
        ];
        foreach ($cases as $case => $expected) {
            ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId, 'revision' => $revision] = $this->testWithoutA($case === 'another field');
            $own = $this->block('Own', $fieldId);
            $this->place($draft, [[$own, 1]]);
            if (str_contains($case, 'after a clean-up')) {
                Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $a->id, 'ownerId' => $revision->id, 'sortOrder' => 1]);
                // (the page's next revision has a copy of it)
                $date = Db::prepareDateForDb(new \DateTime(str_contains($case, 'before the test') ? '-30 minutes' : 'now'));
                $ofRevision = ['revisionId' => $revision->revisionId, 'dateCreated' => $date];
                Db::update(Table::ELEMENTS, $ofRevision, ['id' => $this->block('A', $fieldId, $a)->id], updateTimestamp: false);
            }
            if (in_array($case, ['reverted', 'saved again'], true)) {
                Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $a->id, 'ownerId' => $draft->id, 'sortOrder' => 1]);
            } elseif (str_ends_with($case, 'its own')) {
                Craft::$app->getElements()->deleteElement($this->ownBlock($draft, $a));
            } elseif ($case === 'reverted twice') {
                // (it has its own copy since the first time, and the page has deleted the block again)
                $this->place($draft, [[$this->block('A', $fieldId, $a), 1], [$own, 1]]);
                Craft::$app->getElements()->deleteElement($a);
                $this->saveAs($page, ['title' => 'without A']);
                RequestEnd::reach();
                $this->assertSame(['Own'], $this->placed($draft));
                Db::update(Table::ELEMENTS, ['dateDeleted' => null], ['id' => $a->id], updateTimestamp: false);
                Clock::nextSecond();
            }
            $isDone = false;
            $this->whenMerged($draft, function (Structures $structures) use ($a, $fieldId, &$isDone): void {
                if (!$isDone) {
                    $structures->prependToRoot($this->structureId, $this->block('A', $fieldId, $a), Structures::MODE_INSERT);
                    $isDone = true;
                }
            });
            str_starts_with($case, 'reverted') ? $this->revertTo($revision) : $this->saveAs($page, ['title' => 'corrected']);
            RequestEnd::reach();
            $this->assertTrue($isDone);
            $this->assertSame($expected, $this->placed($draft), $case);
            $this->assertFalse($this->isIn($draft, $a), $case);
        }
    }

    /**
     * R46-C1: the page got B during the test, and the variant's editor removed it. Publishing merges once more, and Neo
     * put it back: visitors had seen the variant without it, and then the page had it. Not if the page has been saved
     * since: nobody knows then whether that editor's form had B at all. And only what the variant had a place for: the
     * page's blocks in a language that it got later are new to it
     */
    public function testPublishingPutsNoNeoBlocksBack(): void
    {
        $cases = ['removed' => ['Own'], 'removed, back by a revert' => ['Own'], 'saved' => ['B', 'Own'], 'new language' => ['Own']];
        foreach ($cases as $case => $expected) {
            ['page' => $page, 'test' => $test, 'draft' => $draft, 'fieldId' => $fieldId, 'revision' => $revision] = $this->testWithoutA();
            $this->place($draft, [[$this->block('Own', $fieldId), 1]]);
            $b = $this->block('B', $fieldId);
            if ($case === 'removed, back by a revert') {
                Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $b->id, 'ownerId' => $revision->id, 'sortOrder' => 1]);
            }
            $this->saveAs($page, ['title' => 'with B']);
            RequestEnd::reach();
            Clock::nextSecond();
            if ($case === 'saved') {
                $date = Db::prepareDateForDb(new \DateTime());
                Db::update(Table::ELEMENTS, ['dateUpdated' => $date], ['id' => $page->id], updateTimestamp: false);
            }
            [$copy, $added] = [null, 0];
            $this->whenMerged($draft, function (Structures $structures) use ($draft, $b, $case, $fieldId, &$copy, &$added): void {
                $copy = $this->block('B', $fieldId, $b);
                if ($case === 'new language') {
                    $own = $this->structureId;
                    $this->place($draft, [[$copy, 1]], [2]);
                    [$added, $this->structureId] = [$this->structureId, $own];
                } else {
                    $structures->prependToRoot($this->structureId, $copy, Structures::MODE_INSERT);
                }
            });
            $placed = [];
            $look = function (DraftEvent $event) use ($draft, &$placed): void {
                $placed = (int) $event->draft?->id === (int) $draft->id ? $this->placed($draft) : $placed;
            };
            Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $look);
            try {
                $this->publishWinner($test);
            } finally {
                Event::off(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $look);
            }
            $this->assertNotNull($copy);
            $this->assertSame($expected, $placed, $case);
            $hasCopy = (new Query())->from(Table::ELEMENTS)->where(['id' => $copy->id])->exists();
            $this->assertSame(!str_starts_with($case, 'removed'), $hasCopy, $case);
            $this->assertSame($case === 'new language', $added !== 0);
        }
    }

    /**
     * R46-C-N4: Craft merges a draft itself when someone opens it, as they do with an ended test's
     */
    public function testARemovedNeoBlockStaysOutOfADraftThatCraftMerges(): void
    {
        foreach ([true, false] as $isRemoved) {
            ['page' => $page, 'test' => $test, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
            $this->place($draft, [[$this->block('Own', $fieldId), 1]]);
            if (!$isRemoved) {
                // (the page had lost it, and the variant its own copy with it)
                Craft::$app->getElements()->deleteElement($this->ownBlock($draft, $a));
            }
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, 'variant'));
            RequestEnd::reach();
            $this->saveAs($page, ['title' => 'corrected']);
            RequestEnd::reach();
            $this->whenMerged($draft, function (Structures $structures) use ($a, $fieldId): void {
                $structures->prependToRoot($this->structureId, $this->block('A', $fieldId, $a), Structures::MODE_INSERT);
            });
            Craft::$app->getElements()->mergeCanonicalChanges($test->getVariantEntry());
            $this->assertSame($isRemoved ? ['Own'] : ['A', 'Own'], $this->placed($draft));
        }
    }

    /**
     * R46-C-A1: the variant's editor had removed a group, and the page got a block in it. Neo put that into another
     * block of the variant, and it couldn't be published if that one's type may not have any
     */
    public function testWhatThePageGetsInARemovedNeoBlockStaysOut(): void
    {
        ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$group, $c, $d] = array_map(fn(string $title) => $this->block($title, $fieldId), ['Group', 'C', 'D']);
        [$inA, $deep, $inGroup] = array_map(fn(string $title) => $this->block($title, $fieldId), ['In A', 'Deep in A', 'In group']);
        $this->place($page, [[$c, 1], [$a, 1], [$inA, 2], [$deep, 3], [$group, 1], [$inGroup, 2], [$d, 1]]);
        $this->place($draft, [[$c, 1], [$this->block('Group (variant)', $fieldId, $group), 1], [$d, 1]]);
        Clock::nextSecond();
        $copies = [];
        $this->whenMerged($draft, function (Structures $structures) use ($inA, $deep, $inGroup, $c, $d, $fieldId, &$copies): void {
            $copies = [$this->block('In A', $fieldId, $inA), $this->block('Deep in A', $fieldId, $deep), $this->block('In group', $fieldId, $inGroup)];
            $structures->prepend($this->structureId, $copies[0], $c, Structures::MODE_INSERT);
            $structures->prepend($this->structureId, $copies[1], $copies[0], Structures::MODE_INSERT);
            $structures->moveBefore($this->structureId, $copies[2], $d, Structures::MODE_INSERT);
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame(['C', 'Group (variant)', '- In group', 'D'], $this->placed($draft));
        $this->assertCount(3, $copies);
        foreach ([$inA, $deep, $inGroup] as $block) {
            $this->assertTrue((new Query())->from(Table::ELEMENTS)->where(['id' => $block->id, 'dateDeleted' => null])->exists());
        }
    }

    /**
     * R47-C-2: the variant's editor had taken a group out of the one that it was in, and removed that. Then the page got
     * a block in the inner group. The variant didn't, and publishing took it from the page
     */
    public function testAVariantGetsWhatThePageGetsInAGroupThatItHasMoved(): void
    {
        ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$outer, $inner, $x, $c, $new, $deep] = array_map(
            fn(string $title) => $this->block($title, $fieldId),
            ['Outer', 'Inner', 'X', 'C', 'New group', 'Deep'],
        );
        $this->place($page, [[$outer, 1], [$inner, 2], [$x, 3], [$new, 3], [$deep, 4], [$c, 1]]);
        $this->place($draft, [[$c, 1], [$this->block('Inner (variant)', $fieldId, $inner), 1], [$x, 2]]);
        Clock::nextSecond();
        $this->whenMerged($draft, function (Structures $structures) use ($new, $deep, $fieldId): void {
            $structures->prependToRoot($this->structureId, $this->block('New group', $fieldId, $new), Structures::MODE_INSERT);
            $structures->prependToRoot($this->structureId, $this->block('Deep', $fieldId, $deep), Structures::MODE_INSERT);
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame(['C', 'Inner (variant)', '- X', '- New group', '- - Deep'], $this->placed($draft));
    }

    /**
     * R46-C-R1: the page got a block during the test and lost it again. The variant kept its copy, and the page had
     * the block back when that was published. Not what the variant's editor has changed, and the groups that this is in
     */
    public function testWhatThePageDeletesGoesFromTheVariantToo(): void
    {
        ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
        $titles = ['Group 1', 'In 1', 'In 1, changed', 'Group 2', 'In 2', 'Group 3', 'In 3', 'Hidden', 'Shown', 'Changed', 'Unlinked'];
        $blocks = array_combine($titles, array_map(fn(string $title) => $this->block($title, $fieldId), $titles));
        $copies = array_map(fn(NeoBlock $block) => $this->block((string) $block->title, $fieldId, $block), $blocks);
        [$onPage, $own, $left] = array_map(fn(string $title) => $this->block($title, $fieldId), ['On the page', 'Own', 'Left']);
        $copyOfLeft = $this->block('Left', $fieldId, $left);
        $this->place($page, [
            [$onPage, 1], [$left, 1], [$blocks['Group 1'], 1], [$blocks['In 1'], 2], [$blocks['In 1, changed'], 2],
            [$blocks['Group 2'], 1], [$blocks['In 2'], 2], [$blocks['Group 3'], 1], [$blocks['In 3'], 2],
            [$blocks['Hidden'], 1], [$blocks['Shown'], 1], [$blocks['Changed'], 1], [$blocks['Unlinked'], 1],
        ]);
        // (the variant's editor has put one of their own into the second group. The page's two were in the third then)
        $this->place($draft, [
            [$copies['Group 1'], 1], [$copies['In 1'], 2], [$copies['In 1, changed'], 2],
            [$copies['Group 2'], 1], [$copies['In 2'], 2], [$own, 2],
            [$copies['Group 3'], 1], [$copies['In 3'], 2], [$onPage, 2], [$copyOfLeft, 2],
            [$copies['Hidden'], 1], [$copies['Shown'], 1], [$copies['Changed'], 1], [$copies['Unlinked'], 1],
        ]);
        foreach (['In 1, changed', 'Changed'] as $title) {
            $record = ['elementId' => $copies[$title]->id, 'siteId' => 1, 'attribute' => 'title', 'propagated' => false];
            Db::insert(Table::CHANGEDATTRIBUTES, $record + ['dateUpdated' => Db::prepareDateForDb(new \DateTime())]);
        }
        foreach ([$copies['Hidden'], $blocks['Shown'], $own] as $block) {
            Db::update(Table::ELEMENTS, ['enabled' => false], ['id' => $block->id], updateTimestamp: false);
        }
        // (a month after a block was deleted, nothing says any more what the copy is one of)
        Db::update(Table::ELEMENTS, ['canonicalId' => null], ['id' => $copies['Unlinked']->id], updateTimestamp: false);
        $isDone = false;
        $this->whenMerged($draft, function () use (&$isDone): void {
            $isDone = true;
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertTrue($isDone);
        $this->assertCount(14, $this->placed($draft), 'Nothing is deleted yet');

        foreach ($blocks as $block) {
            $this->assertTrue(Craft::$app->getElements()->deleteElement($block));
        }
        $this->saveAs($page, ['title' => 'corrected again']);
        RequestEnd::reach();
        $expected = ['Group 1', '- In 1, changed', 'Group 2', '- Own', 'On the page', 'Left', 'Hidden', 'Shown', 'Changed', 'Unlinked'];
        $this->assertSame($expected, $this->placed($draft));
        $this->assertSame($expected, $this->placed($draft, true));
    }

    /**
     * R46-C1: a form that was open as the page got a block doesn't have it, so Neo took it from the variant as that was
     * saved. Its next merge put it back up to 1.11.0. Now publishing would take it for removed by the variant's editor
     */
    public function testAnOpenFormLeavesTheVariantThePagesNewNeoBlocks(): void
    {
        ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$b, $group, $c, $d, $new, $inGroup, $deep] = array_map(
            fn(string $title) => $this->block($title, $fieldId),
            ['B', 'Group', 'C', 'D', 'New', 'In group', 'Deep']
        );
        $this->place($draft, [[$b, 1], [$group, 1], [$c, 2], [$d, 1]]);
        $opened = json_decode(OpenDraftForm::opened($draft), true);
        $this->place($page, [[$b, 1], [$new, 1], [$group, 1], [$c, 2], [$inGroup, 2], [$deep, 3], [$d, 1]]);
        Craft::$app->getDb()->createCommand()->delete('{{%neoblockstructures}}', ['ownerId' => $draft->id])->execute();
        // (someone else has changed B in the variant by now, and added one of their own)
        [$ownB, $own] = [$this->block('B (variant)', $fieldId, $b), $this->block('Own', $fieldId)];
        [$newCopy, $inGroupCopy, $deepCopy] = array_map(fn(NeoBlock $block) => $this->block((string) $block->title, $fieldId, $block), [$new, $inGroup, $deep]);
        $this->place($draft, [
            [$ownB, 1], [$newCopy, 1], [$group, 1], [$c, 2], [$inGroupCopy, 2], [$deepCopy, 3], [$d, 1], [$own, 1],
        ]);

        $form = $this->withNeoField($draft, $fieldId);
        $saved = fn(mixed $neo, ?array $had = null) => OpenDraftForm::withNewBlocks(['fields' => ['neo' => $neo]], $had ?? $opened, $form)['fields']['neo'];
        $uids = fn(NeoBlock|string ...$blocks) => array_map(fn(NeoBlock|string $block) => is_string($block) ? $block : $block->uid, $blocks);
        // One was added in the form
        $added = StringHelper::UUID();
        $post = ['blocks' => ["uid:$added" => ['type' => 'text', 'level' => '01']], 'sortOrder' => $uids($added, $b, $group, $c, $d)];
        $this->assertSame(
            ['sortOrder' => $uids($added, $b, $newCopy, $group, $c, $inGroupCopy, $deepCopy, $d)] + $post,
            ['sortOrder' => $saved($post)['sortOrder']] + $saved($post)
        );
        // The group was moved into D, and C out of it
        $levels = fn(array $levels) => array_combine(array_map(fn(string $uid) => "uid:$uid", array_keys($levels)), array_map(fn($level) => ['level' => $level], $levels));
        $moved = $saved(['sortOrder' => $uids($c, $b, $d, $group), 'blocks' => $levels([$c->uid => '01', $group->uid => '02'])]);
        $this->assertSame($uids($c, $b, $newCopy, $d, $group, $inGroupCopy, $deepCopy), $moved['sortOrder']);
        $this->assertEquals($levels([$c->uid => '01', $group->uid => '02', $inGroupCopy->uid => 3, $deepCopy->uid => 4]), $moved['blocks']);
        // Removed: the group, everything, New by someone who had it
        $this->assertSame(['sortOrder' => $uids($b, $newCopy, $d)], $saved(['sortOrder' => $uids($b, $d)]));
        $this->assertSame(['sortOrder' => $uids($newCopy)], $saved(''));
        $had = json_decode(OpenDraftForm::opened($draft), true);
        $this->assertSame(['sortOrder' => $uids($b, $d)], $saved(['sortOrder' => $uids($b, $d)], $had));
        // By ID, with one that was added in B. And only a text was changed
        $byId = ['sortOrder' => [(string) $d->id, (string) $b->id, 'new1'], 'blocks' => ['new1' => ['type' => 'text', 'level' => '02']]];
        $this->assertSame([...$byId['sortOrder'], (string) $newCopy->id], $saved($byId)['sortOrder']);
        $text = ['blocks' => ["uid:$b->uid" => ['type' => 'text', 'level' => '01', 'fields' => ['text' => 'new']]]];
        $this->assertSame($text, $saved($text));
    }

    /**
     * R47-C-3: the same for the cards in a Neo block. The page got one while the variant's form was open, and there its
     * editor removed another. The new one was gone from the variant, and from the page once that was published
     */
    public function testAnOpenFormLeavesTheVariantThePagesNewCardsInANeoBlock(): void
    {
        ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId, 'matrix' => $matrix, 'inner' => $inner] = $this->testWithoutA();
        $group = $this->blocksOf($page, $matrix)[0];
        [$y1, $y2, $y3] = $this->blocksOf($group, $inner);
        [$b, $c] = [$this->block('B', $fieldId), $this->block('C', $fieldId)];
        $ownB = $this->block('B (variant)', $fieldId, $b);
        // (with a group's field for its cards, and with these in it)
        Db::update(Table::ELEMENTS, ['fieldLayoutId' => $group->getType()->fieldLayoutId], ['id' => [$b->id, $ownB->id]]);
        $put = function (Entry $card, NeoBlock $block, int $place): void {
            Db::update(Table::ENTRIES, ['primaryOwnerId' => $block->canonicalId ?? $block->id], ['id' => $card->id]);
            Db::upsert(Table::ELEMENTS_OWNERS, ['elementId' => $card->id, 'ownerId' => $block->id, 'sortOrder' => $place], false);
        };
        $put($y1, $b, 1);
        $put($y2, $b, 2);
        $this->place($page, [[$b, 1], [$c, 1]]);

        // While the variant shares the block with the page, and once it has its own copy of it
        foreach ([$b, $ownB] as $inVariant) {
            Db::delete(Table::ELEMENTS_OWNERS, ['elementId' => $y3->id]);
            Db::update(Table::ELEMENTS_SITES, ['title' => 'Y2'], ['elementId' => $y2->id]);
            Craft::$app->getDb()->createCommand()->delete('{{%neoblockstructures}}', ['ownerId' => $draft->id])->execute();
            Db::delete(Table::ELEMENTS_OWNERS, ['ownerId' => $draft->id, 'elementId' => $b->id]);
            $this->place($draft, [[$inVariant, 1], [$c, 1]]);
            $put($y1, $inVariant, 1);
            $put($y2, $inVariant, 2);
            $opened = json_decode(OpenDraftForm::opened($draft), true);
            $put($y3, $inVariant, 3);
            Db::update(Table::ELEMENTS_SITES, ['title' => 'Y2, corrected'], ['elementId' => $y2->id]);

            $form = $this->withNeoField($draft, $fieldId);
            $post = fn(mixed $cards, array $data = []) => ['blocks' => ["uid:$b->uid" => ['type' => 'text', 'level' => '01', 'fields' => [$inner => $cards]] + $data]];
            $saved = fn(array $neo, ?array $had = null) => OpenDraftForm::withNewBlocks(['fields' => ['neo' => $neo]], $had ?? $opened, $form)['fields']['neo'];
            $this->assertSame($post(['sortOrder' => [$y1->uid, $y3->uid]]), $saved($post(['sortOrder' => [$y1->uid]])));
            $this->assertSame($post(['sortOrder' => [$y3->uid]]), $saved($post('')));
            $had = json_decode(OpenDraftForm::opened($draft), true);
            $this->assertSame($post(['sortOrder' => [$y1->uid]]), $saved($post(['sortOrder' => [$y1->uid]]), $had));
            // One of the cards still has its old title in the form
            $card = fn(string $title) => ['entries' => ["uid:$y2->uid" => ['type' => 'item', 'title' => $title]]];
            $this->assertSame($post($card('Y2, corrected')), $saved($post($card('Y2'))));
            $this->assertSame($post($card('Changed')), $saved($post($card('Changed'))));
            // Hidden in this form, and shown again: nothing says that it was the variant's editor who had hidden it
            Db::update(Table::ELEMENTS, ['enabled' => false], ['id' => $inVariant->id]);
            $shown = $post(['sortOrder' => [$y1->uid, $y2->uid, $y3->uid]], ['enabled' => '1']);
            $this->assertSame($shown, $saved($shown));
            Db::update(Table::ELEMENTS, ['enabled' => true], ['id' => $inVariant->id]);
        }
    }

    /**
     * R46-C-B2: Neo makes a structure for each language as Craft makes a draft, and puts what the page gets later into
     * one of them. In the others it had no place, and came first
     */
    public function testLanguagesThatShareNeoBlocksDoSoInAVariantToo(): void
    {
        $cases = [
            'shared' => [1, 1],
            'each its own on the page' => [1, 2],
            'each its own in the variant' => [1, 2],
            'the second has the new one' => [2, 2],
        ];
        foreach ($cases as $case => $expected) {
            ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
            [$b, $c, $new] = array_map(fn(string $title) => $this->block($title, $fieldId), ['B', 'C', 'New']);
            foreach ($case === 'each its own on the page' ? [[1], [2]] : [[1, 2]] as $siteIds) {
                $this->place($page, [[$b, 1], [$new, 1], [$c, 1]], $siteIds);
            }
            $places = [1 => [[$b, 1], [$c, 1]], 2 => [[$b, 1], [$c, 1]]];
            if ($case === 'each its own in the variant') {
                $places = [1 => [[$b, 1], [$c, 1]], 2 => [[$this->block('Own', $fieldId), 1]]];
            } elseif ($case === 'the second has the new one') {
                $places[2] = [[$b, 1], [$this->block('Newer', $fieldId), 1], [$c, 1]];
            }
            $structureIds = [];
            foreach ($places as $siteId => $blocks) {
                $this->place($draft, $blocks, [$siteId]);
                $structureIds[$siteId] = $this->structureId;
            }
            $isDone = false;
            $this->whenMerged($draft, function (Structures $structures) use ($draft, $b, $new, $fieldId, &$isDone): void {
                $this->structureId = $this->structureIn($draft, 1);
                if (!$isDone) {
                    $structures->moveAfter($this->structureId, $this->block('New', $fieldId, $new), $b, Structures::MODE_INSERT);
                    $isDone = true;
                }
            });
            foreach (['corrected', 'corrected again'] as $title) {
                $this->saveAs($page, ['title' => $title]);
                RequestEnd::reach();
                $this->assertTrue($isDone);
                $this->assertSame(['B', 'New', ...($expected === [2, 2] ? ['Newer'] : []), 'C'], $this->placed($draft), $case);
                $found = array_map(fn(int $siteId) => array_search($this->structureIn($draft, $siteId), $structureIds, true), [1, 2]);
                $this->assertSame($expected, $found, $case);
            }
        }
    }

    /**
     * R54-P1-2: a field that the page got after its variant was made has no structure there. Neo makes one as it merges
     * the page's first blocks: for all languages but the draft's own, if it happens to begin with another. The variant
     * showed none of them, and publishing it took them from the page. If that's what a variant is like already, it's
     * put right too.
     */
    public function testAVariantGetsWhatsInANeoFieldThatItsPageGotLater(): void
    {
        foreach (['at first', 'afterwards'] as $case) {
            ['page' => $page, 'draft' => $draft, 'fieldId' => $fieldId] = $this->testWithoutA();
            [$one, $two] = array_map(fn(string $title) => $this->block($title, $fieldId), ['One', 'Two']);
            $copy = fn(NeoBlock $block): NeoBlock => $this->block((string) $block->title, $fieldId, $block);
            if ($case === 'afterwards') {
                $this->place($draft, [[$copy($one), 1]], [2]);
            }
            $new = $case === 'afterwards' ? [$two] : [$one];
            $this->whenMerged($draft, function (Structures $structures) use ($draft, $copy, &$new): void {
                $this->structureId = $this->structureIn($draft, 2);
                foreach (array_splice($new, 0) as $block) {
                    if ($this->structureId === 0) {
                        $this->place($draft, [[$copy($block), 1]], [2]);
                    } else {
                        $structures->prependToRoot($this->structureId, $copy($block), Structures::MODE_INSERT);
                    }
                }
            });

            if ($case === 'at first') {
                $this->place($page, [[$one, 1]], [1, 2]);
                $this->saveAs($page, ['title' => 'with one']);
                RequestEnd::reach();
                $this->assertSame([], $new);
                $this->assertSame(['One'], $this->placed($draft));
                $this->assertSame($this->structureId, $this->structureIn($draft, 1));
                $new = [$two];
                Clock::nextSecond();
                Craft::$app->getDb()->createCommand()->delete('{{%neoblockstructures}}', ['ownerId' => $page->id])->execute();
            }
            $this->place($page, [[$one, 1], [$two, 1]], [1, 2]);
            $this->saveAs($page, ['title' => 'with two']);
            RequestEnd::reach();
            $this->assertSame([], $new, $case);
            $this->assertSame(['One', 'Two'], $this->placed($draft), $case);
            $this->assertSame($this->structureId, $this->structureIn($draft, 1), $case);
            $this->assertNotSame($this->structureId, $this->structureIn($page, 1), $case);
        }
    }

    /**
     * Neo makes a variant's structure anew when it saves the field. Its own blocks aren't new ones then
     */
    public function testAVariantKeepsItsOwnNeoBlocksIfNeoPlacesThemAnew(): void
    {
        ['page' => $page, 'draft' => $draft, 'a' => $a, 'fieldId' => $fieldId] = $this->testWithoutA();
        [$ownA, $own] = [$this->block('A (variant)', $fieldId, $a), $this->block('Own', $fieldId)];
        $this->place($draft, [[$ownA, 1], [$own, 1]]);
        $this->whenMerged($draft, function (Structures $structures) use ($ownA, $own): void {
            foreach ([$ownA, $own] as $block) {
                $structures->remove($this->structureId, $block);
                $structures->appendToRoot($this->structureId, $block, Structures::MODE_INSERT);
            }
        });
        $this->saveAs($page, ['title' => 'corrected']);
        RequestEnd::reach();
        $this->assertSame(['A (variant)', 'Own'], $this->placed($draft));
    }

    /**
     * A running test on a page that has had a block A since before the test. The variant doesn't have it
     *
     * @param bool $inAnotherField Whether A is in another field than the one that the variant's editor changed
     * @return array{page: Entry, test: Test, draft: Entry, a: NeoBlock, fieldId: int, revision: Entry, matrix: string, inner: string}
     */
    private function testWithoutA(bool $inAnotherField = false): array
    {
        $this->useNeo();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'revision' => $revision] = $this->testOnAPageWithAGroup();
        // (any field that's recorded as changed in the variant will do)
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['K']);
        $fieldId = (int) Craft::$app->getFields()->getFieldByHandle($inAnotherField ? $inner : $matrix)->id;
        $a = $this->block('A', $fieldId);
        Db::update(Table::ELEMENTS, ['dateCreated' => Db::prepareDateForDb(new \DateTime('-1 hour'))], ['id' => $a->id], updateTimestamp: false);

        return compact('page', 'test', 'a', 'fieldId', 'revision', 'matrix', 'inner') + ['draft' => $test->getVariantEntry()];
    }

    /** As if Neo was installed, until the end of the test: what the plugin reads of it */
    private function useNeo(): void
    {
        $plugins = Craft::$app->getPlugins();
        if ($plugins->isPluginEnabled('neo')) {
            return;
        }
        $db = Craft::$app->getDb();
        // (temporary ones: others would end the test's transaction on MySQL)
        $db->createCommand('CREATE TEMPORARY TABLE {{%neoblocks}} ([[id]] int, [[fieldId]] int, [[primaryOwnerId]] int)')->execute();
        $db->createCommand('CREATE TEMPORARY TABLE {{%neoblockstructures}} ([[id]] int, [[structureId]] int, [[ownerId]] int, [[fieldId]] int, [[siteId]] int)')->execute();
        $property = new \ReflectionProperty($plugins, '_storedPluginInfo');
        $info = $property->getValue($plugins);
        $property->setValue($plugins, ['neo' => ['enabled' => true]] + $info);
        $this->undo[] = function () use ($plugins, $property, $info, $db): void {
            $property->setValue($plugins, $info);
            foreach (['neoblocks', 'neoblockstructures'] as $table) {
                $db->createCommand('DROP ' . ($db->getIsMysql() ? 'TEMPORARY ' : '') . "TABLE {{%$table}}")->execute();
            }
        };
    }

    /** The draft, as if its entry type had a field of Neo's, `neo` */
    private function withNeoField(Entry $draft, int $fieldId): Entry
    {
        $class = 'benf\\neo\\Field';
        if (!class_exists($class)) {
            class_alias(NeoField::class, $class);
        }
        $layout = new FieldLayout(['type' => Entry::class]);
        $element = new CustomField(new $class(['id' => $fieldId, 'uid' => StringHelper::UUID(), 'name' => 'Neo', 'handle' => 'neo']));
        $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [$element]])]);
        $entry = new class (['id' => $draft->id, 'siteId' => $draft->siteId]) extends Entry {
            public ?FieldLayout $layout = null;

            public function getFieldLayout(): ?FieldLayout
            {
                return $this->layout;
            }
        };
        $entry->layout = $layout;
        $entry->setCanonicalId($draft->getCanonicalId());

        return $entry;
    }

    private function block(string $title, int $fieldId, ?NeoBlock $copyOf = null): NeoBlock
    {
        $block = new NeoBlock();
        $block->title = $title;
        if ($copyOf !== null) {
            $block->setCanonicalId($copyOf->id);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($block), json_encode($block->getErrors()));
        Craft::$app->getDb()->createCommand('INSERT INTO {{%neoblocks}} VALUES (:id, :fieldId, NULL)', ['id' => $block->id, 'fieldId' => $fieldId])->execute();
        $this->undo[] = fn() => Craft::$app->getElements()->deleteElementById((int) $block->id, hardDelete: true);

        return $block;
    }

    /** The variant's own copy of a block, without a place */
    private function ownBlock(Entry $draft, NeoBlock $of): NeoBlock
    {
        $copy = $this->block((string) $of->title, $this->fieldOf($of), $of);
        Db::update('{{%neoblocks}}', ['primaryOwnerId' => $draft->id], ['id' => $copy->id], updateTimestamp: false);

        return $copy;
    }

    /**
     * Give the variant, or the page, its blocks
     *
     * @param array{NeoBlock, int}[] $blocks With their levels
     * @param int[] $siteIds The languages that share them
     */
    private function place(Entry $owner, array $blocks, array $siteIds = [1]): void
    {
        $structures = Craft::$app->getStructures();
        $structure = new Structure();
        $this->assertTrue($structures->saveStructure($structure));
        $this->structureId = (int) $structure->id;
        $this->undo[] = fn() => $structures->deleteStructureById((int) $structure->id);
        foreach ($siteIds as $siteId) {
            $row = ['id' => $structure->id * 10 + $siteId, 'structureId' => $structure->id, 'ownerId' => $owner->id];
            $row += ['fieldId' => $this->fieldOf($blocks[0][0] ?? null), 'siteId' => $siteId];
            Craft::$app->getDb()->createCommand('INSERT INTO {{%neoblockstructures}} VALUES (:id, :structureId, :ownerId, :fieldId, :siteId)', $row)->execute();
        }
        $parents = [];
        foreach ($blocks as $i => [$block, $level]) {
            if ($level === 1) {
                $structures->appendToRoot($this->structureId, $block, Structures::MODE_INSERT);
            } else {
                $structures->append($this->structureId, $block, $parents[$level - 1], Structures::MODE_INSERT);
            }
            $parents[$level] = $block;
            // (what the page has belongs to it, also what the variant shares with it)
            $isNew = $owner->getIsCanonical() ? [] : ['primaryOwnerId' => null];
            Craft::$app->getDb()->createCommand()->update('{{%neoblocks}}', ['primaryOwnerId' => $owner->id], ['id' => $block->id] + $isNew, [], false)->execute();
            Db::upsert(Table::ELEMENTS_OWNERS, ['elementId' => $block->id, 'ownerId' => $owner->id, 'sortOrder' => $i + 1], false);
        }
    }

    private function fieldOf(?NeoBlock $block): int
    {
        return $block === null ? 0 : (int) (new Query())->select(['fieldId'])->from('{{%neoblocks}}')->where(['id' => $block->id])->scalar();
    }

    private function structureIn(Entry $owner, int $siteId): int
    {
        return (int) (new Query())->select(['structureId'])->from('{{%neoblockstructures}}')->where(['ownerId' => $owner->id, 'siteId' => $siteId])->scalar();
    }

    /**
     * What Neo does when a page is merged into the variant
     *
     * @param \Closure(Structures): void $do
     */
    private function whenMerged(Entry $draft, \Closure $do): void
    {
        $handler = function (ElementEvent $event) use ($draft, $do): void {
            if ((int) $event->element->id === (int) $draft->id) {
                $do(Craft::$app->getStructures());
                // (each block has a place among its owner's too, in no order that Neo goes by)
                $blocks = NeoBlock::find()->innerJoin(['place' => Table::STRUCTUREELEMENTS], '[[place.elementId]] = [[elements.id]]')
                    ->where(['place.structureId' => $this->structureId])->all();
                foreach ($blocks as $block) {
                    if (!$this->isIn($draft, $block)) {
                        Db::insert(Table::ELEMENTS_OWNERS, ['elementId' => $block->id, 'ownerId' => $draft->id, 'sortOrder' => 1]);
                    }
                }
            }
        };
        // (before the plugin's own: Neo does it during the merge)
        Event::on(Elements::class, Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES, $handler, null, false);
        $this->undo[] = fn() => Event::off(Elements::class, Elements::EVENT_AFTER_MERGE_CANONICAL_CHANGES, $handler);
    }

    private function isIn(Entry $draft, NeoBlock $block): bool
    {
        return (new Query())->from(Table::ELEMENTS_OWNERS)->where(['elementId' => $block->id, 'ownerId' => $draft->id])->exists();
    }

    /**
     * @param bool $byOwner In the order that Craft has for an owner's blocks, not in the structure's
     * @return string[] The variant's blocks in their order: "- " before those in another
     */
    private function placed(Entry $draft, bool $byOwner = false): array
    {
        $rows = (new Query())
            ->select(['title' => 'site.title', 'level' => 'place.level', 'lft' => 'place.lft', 'rgt' => 'place.rgt'])
            ->from(['place' => Table::STRUCTUREELEMENTS])
            ->innerJoin(['site' => Table::ELEMENTS_SITES], '[[site.elementId]] = [[place.elementId]]')
            ->innerJoin(['owner' => Table::ELEMENTS_OWNERS], '[[owner.elementId]] = [[place.elementId]]')
            ->where(['place.structureId' => $this->structureId, 'owner.ownerId' => $draft->id])
            ->orderBy([$byOwner ? 'owner.sortOrder' : 'place.lft' => SORT_ASC])
            ->all();
        // (every number from 1 on is there once)
        $numbers = [...array_column($rows, 'lft'), ...array_column($rows, 'rgt')];
        sort($numbers);
        if ($rows !== []) {
            $this->assertSame(range(2, count($rows) * 2 + 1), array_map('intval', $numbers));
        }

        return array_map(fn(array $row) => str_repeat('- ', (int) $row['level'] - 1) . $row['title'], $rows);
    }
}
