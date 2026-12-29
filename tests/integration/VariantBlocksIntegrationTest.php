<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\Element;
use craft\db\Connection;
use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\ElementEvent;
use craft\fields\Matrix;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\services\Drafts;
use craft\services\Elements;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\migrations\Install;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\EntryForm;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\SwitchedOff;
use livehand\abtestcraft\tests\Support\TestedPages;
use yii\base\Event;
use yii\caching\TagDependency;

/**
 * Blocks of tested pages and their variants that are opened in a slideout and saved there, as with fields shown as cards
 *
 * @group variant-drafts
 */
class VariantBlocksIntegrationTest extends Unit
{
    use TestedPages;

    /**
     * R43-1: with blocks shown as cards, an editor adds one to the tested page, and corrects it later in its slideout.
     * Before Craft 5.9.7 the variant had its own copy of it by then, which became the page's: visitors saw the card
     * twice, also after the variant was published
     *
     * @group needs-slideouts
     */
    public function testABlockAddedDuringTheTestAndCorrectedInItsSlideoutIsOnThePageOnce(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        Clock::nextSecond();
        $this->addBlock($on, $page, 'New');
        $this->assertSame(['X', 'K', 'New'], $this->blockTitles($test->getVariantEntry(), $matrix));

        $this->saveInSlideout($page, 'New', $matrix, 'New, corrected');
        $this->assertSame(['X', 'K', 'New, corrected'], $this->blockTitles($page, $matrix));
        $this->assertSame(['X', 'K', 'New, corrected'], $this->blockTitles($test->getVariantEntry(), $matrix));

        // Corrected again, and taken over by the variant once more
        $this->saveInSlideout($page, 'New, corrected', $matrix, 'New, corrected twice');
        $this->assertSame(['X', 'K', 'New, corrected twice'], $this->blockTitles($page, $matrix));
        $this->publishWinner($test);
        $this->assertSame(['X', 'K', 'New, corrected twice'], $this->blockTitles($page, $matrix));
    }

    /**
     * R43-1: the same for a block the variant changed itself. On every version of Craft, as the record it left before
     * 5.12.6 is still there after an update
     *
     * @group needs-slideouts
     */
    public function testABlockTheVariantChangedStaysTheVariantsWhenThePagesIsSavedInItsSlideout(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);

        $this->saveInSlideout($page, 'K', $matrix, 'K, corrected');
        $this->assertSame(['X', 'K, corrected'], $this->blockTitles($page, $matrix));
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($test->getVariantEntry(), $matrix));

        // Nor by Craft's own merge, of the draft of a test that has ended
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->saveInSlideout($page, 'K, corrected', $matrix, 'K, corrected twice');
        Craft::$app->getElements()->mergeCanonicalChanges($test->getVariantEntry());
        $this->assertSame(['X', 'K, corrected twice'], $this->blockTitles($page, $matrix));

        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($page, $matrix));
    }

    /**
     * R43-1: and for a block inside a block: the page's group had it twice, and publishing left an empty group. Also
     * if the variant's group has lost its link with the page's (R44-E-1)
     */
    public function testABlockInAGroupTheVariantChangedIsOnThePageOnce(): void
    {
        foreach (['X, corrected', 'X (on its own)'] as $title) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
            $this->giveTheVariantItsOwnBlock($on);
            if ($title === 'X (on its own)') {
                [$ownX] = $this->blocksOf($test->getVariantEntry(), $matrix);
                $this->saveAs($ownX, ['title' => $title]);
                Db::update('{{%elements}}', ['canonicalId' => null], ['id' => $ownX->id], updateTimestamp: false);
            }
            $x = $this->blocksOf($page, $matrix)[0];
            $ys = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
            foreach ([(int) $x->id, (int) $ys[0]] as $id) {
                $this->recordAsMoved($id, (int) $page->siteId);
            }
            $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X, corrected', [
                'sortOrder' => $ys,
                'entries' => [$ys[0] => ['enabled' => false] + $item('Y1, corrected')],
            ])]);

            $this->assertSame(['X, corrected', '- Y1, corrected (hidden)', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
            $variant = [$title, '- Y1 (variant) (hidden)', '- Y2', '- Y3', 'K'];
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on));
        }
    }

    /**
     * R52-K6: someone deletes a card from a variant that's still the page's. Up to 5.6.4, Craft's editor doesn't save
     * the draft after that, and nobody was told: what was made from the variant went on showing the card
     *
     * @dataProvider buttons
     */
    public function testEveryoneIsToldOfACardDeletedFromAVariant(string $button): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $this->testOnAPageWithAGroup();
        $plugin = ABTestCraft::getInstance();
        $pageCache = $plugin->get('pageCache');
        $plugin->set('pageCache', $recorder = new class extends PageCacheService {
            /** @var int[] */
            public array $cleared = [];

            public function clearTestPages(Test $test): void
            {
                $this->cleared[] = (int) $test->id;
            }
        });
        $this->undo[] = fn() => $plugin->set('pageCache', $pageCache);
        $draft = $test->getVariantEntry();
        $cache = Craft::$app->getCache();
        $dependency = new TagDependency(['tags' => ["element::{$draft->id}"]]);

        $cache->set('r52-k6', 'made from the variant', 60, $dependency);
        EntryForm::of($draft, $this->admin)->$button($matrix, 'K');
        $this->assertSame(['X'], $this->blockTitles($test->getVariantEntry(), $matrix));
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
        $this->assertFalse($cache->get('r52-k6'));
        $this->assertSame([], $recorder->cleared, 'Blitz keeps no copies while the test is running');

        // Shown to everyone since it won
        $won = ['status' => Test::STATUS_COMPLETED, 'serveWinner' => true, 'winnerVariant' => Test::VARIANT_VARIANT];
        Db::update('{{%abtestcraft_tests}}', $won, ['id' => $test->id]);
        EntryForm::of($draft, $this->admin)->$button($matrix, 'X');
        $this->assertSame([], $this->blockTitles($test->getVariantEntry(), $matrix));
        $this->assertSame([(int) $test->id], $recorder->cleared);
    }

    /** @return array<string, array{string}> */
    public static function buttons(): array
    {
        return ["the card's menu" => ['takeOut'], 'a field shown as a list' => ['takeOutOfList']];
    }

    /**
     * R43-1: that record is still there once Craft is updated to a version that doesn't write it. A revert of the page,
     * and switching the plugin back on, count everything that was ever recorded as new, that too.
     */
    public function testAnOldRecordOfAMovedBlockDoesntPutTheVariantsBlockOnThePage(): void
    {
        foreach (['reverted', 'switched on'] as $how) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'revision' => $revision, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
            [$x, $k] = $this->blocksOf($page, $matrix);
            $ys = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
            foreach ([(int) $x->id, (int) $k->id, (int) $ys[0]] as $id) {
                $this->recordAsMoved($id, (int) $page->siteId, '-1 month');
            }
            $this->giveTheVariantItsOwnBlock($on);
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $titles = fn(Entry $owner): array => array_map(
                fn(Entry $block) => [$block->title, $this->blockTitles($block, $inner)],
                $this->blocksOf($owner, $matrix)
            );
            $edit = fn() => $this->saveBlocks($page, $matrix, ['X', 'K'], [
                'X' => $group('X, later', ['sortOrder' => $ys, 'entries' => [$ys[1] => $item('Y2, later')]]),
            ]);
            if ($how === 'reverted') {
                $edit();
                $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
                Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
                RequestEnd::reach();
                $onPage = [['X', ['Y1', 'Y2', 'Y3']], ['K', []]];
                $inVariant = [['X', ['Y1 (variant)', 'Y2', 'Y3']], ['K (variant)', []]];
            } else {
                SwitchedOff::during($edit);
                ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
                $onPage = [['X, later', ['Y1', 'Y2, later', 'Y3']], ['K', []]];
                $inVariant = [['X, later', ['Y1 (variant)', 'Y2, later', 'Y3']], ['K (variant)', []]];
            }
            $this->assertSame($onPage, $titles($page), "The page ($how)");
            $this->assertSame($inVariant, $titles($test->getVariantEntry()), "The variant ($how)");
            Clock::nextSecond();
            $this->publishWinner($test);
            $this->assertSame($inVariant, $titles($page), "Published ($how)");
        }
    }

    /**
     * R44-E-1: the variant's own copy of a block is opened in its slideout again. Up to Craft 5.9.12 that made it a copy
     * of nothing: it didn't get what the page changed in the block, publishing undid that change, and a block the page
     * got during the test showed twice in the variant
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockCorrectedInTheVariantsSlideoutStaysACopyOfThePages(int $languages): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testWithSlideouts($languages);
        $this->addBlock($on, $page, 'New');
        $ids = $this->idsIn($page, $on);
        foreach (['', ' (variant)'] as $before) {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $form->open($matrix, "K{$before}")->type("K{$before} (variant)")->save();
            $form->open($matrix, "New{$before}")->type("New{$before} (variant)")->save();
            $form->save();
        }
        $draftId = (int) $test->getVariantEntry()->id;
        $copies = NestedElements::belongingTo([$draftId])[$draftId];
        $this->assertEqualsCanonicalizing([$ids[4], $ids[5]], array_values($copies));
        $this->saveBlocks($page, $matrix, ['X', 'K', 'New'], [
            'K' => ['enabled' => false] + $group('K', null),
            'New' => ['enabled' => false] + $group('New', null),
        ]);

        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K (hidden)', 'New (hidden)'], $this->shown($page, $on));
        $variant = [...$items, 'K (variant) (variant) (hidden)', 'New (variant) (variant) (hidden)'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-S6: a block inside a block that the variant has its own copy of. From Craft 5.8.16 the change showed on the
     * page, next to the page's own block; up to 5.9.23 the page's own blocks got the variant's text with the next one
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockChangedInsideTheVariantsOwnStaysOutOfThePage(int $languages): void
    {
        $this->needsSlideoutsInCopies();
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $ids = $this->idsIn($page, $on);
        $onPage = $this->shown($page, $on);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        foreach (['Y1', 'Y2', 'Y1 (variant)'] as $title) {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X (variant)');
            $x->open($inner, $title)->type("{$title} (variant)")->save();
            $this->assertSame($onPage, $this->shown($page, $on), "The page, while X is still open ({$title})");
            $x->save();
            $form->save();
            $this->assertSame($onPage, $this->shown($page, $on), "The page ({$title})");
        }
        $variant = ['X (variant)', '- Y1 (variant) (variant)', '- Y2 (variant)', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        // X itself again, and one inside before that's saved. Then a block taken out of it: before 5.10, Craft takes
        // every block in it for a changed one
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X (variant)')->type('X (changed)');
        $x->open($inner, 'Y2 (variant)')->type('Y2 (changed)')->save();
        $x->save();
        $form->open($matrix, 'X (changed)')->remove($inner, 'Y3')->save();
        $form->save();
        $this->assertSame($onPage, $this->shown($page, $on), 'The page, once X was changed again');
        $variant = ['X (changed)', '- Y1 (variant) (variant)', '- Y2 (changed)', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => array_map('strval', array_slice($ids, 1, 3)),
            'entries' => [(string) $ids[1] => ['enabled' => false] + $item('Y1')],
        ])]);
        $this->assertSame(['X', '- Y1 (hidden)', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
        $variant[1] .= ' (hidden)';
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        unset($ids[3]);
        $this->assertSame(array_values($ids), $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-19: a block is changed inside another one, and that one some time later. Up to Craft 5.9.17, saving the outer
     * one left the variant without the block inside, and publishing took it off the page
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockChangedInsideIsStillThereOnceTheOuterOneIsChanged(int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        [$onPage, $ids] = [$this->shown($page, $on), $this->idsIn($page, $on)];
        foreach (['X', 'X (variant)'] as $i => $title) {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, $title);
            if ($i === 0) {
                $x->open($inner, 'Y1')->type('Y1 (variant)')->save();
                $x->save();
                $x = $form->open($matrix, $title);
            }
            $x->type("{$title} (variant)")->save();
            $form->save();
            $variant = ["{$title} (variant)", '- Y1 (variant)', '- Y2', '- Y3', 'K'];
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
            $this->assertSame($onPage, $this->shown($page, $on));
        }
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-17: a plugin or a site's own module can save a block again once it has been saved, for a field that's worked
     * out from the others. Craft may not have copied the blocks inside by then
     *
     * @group needs-slideouts
     */
    public function testABlockInsideTheVariantsOwnStaysThereWhenAPluginSavesBlocksAgain(): void
    {
        $this->needsSlideoutsInCopies();
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        [$onPage, $ids] = [$this->shown($page, $on), $this->idsIn($page, $on)];
        $this->saveBlocksAgain();
        foreach (['Y1', 'Y2'] as $title) {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X');
            $x->open($inner, $title)->type("{$title} (variant)")->save();
            $x->save();
            $form->save();
            $this->assertSame($onPage, $this->shown($page, $on), "The page ({$title})");
        }
        $variant = ['X', '- Y1 (variant)', '- Y2 (variant)', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-2: where the slideout shows the blocks inside as they are, not as cards, they're sent and saved with it.
     * Before 5.10, Craft wrote what was typed there into the page's own block, at once
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testWhatIsTypedInABlockInsideTheVariantsOwnStaysOutOfThePage(int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $ids = $this->idsIn($page, $on);
        $onPage = $this->shown($page, $on);
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        // (from here on the variant has its own X, with the page's Y1 to Y3 in it)
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        foreach (['Y1', 'Y2', 'Y1 (variant)'] as $title) {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X (variant)');
            $shown = $x->blocks($inner);
            $change = fn(string $more): array => [$inner => [
                'sortOrder' => array_values($shown),
                'entries' => ["uid:{$shown[$title]}" => $item("{$title} (variant){$more}")],
            ]];
            $x->type(null, $change('?'));
            $this->assertSame($onPage, $this->shown($page, $on), "The page, not even saved yet ({$title})");
            $x->type(null, $change('!'))->save($change(''));
            $form->save();
            $this->assertSame($onPage, $this->shown($page, $on), "The page ({$title})");
        }
        $variant = ['X (variant)', '- Y1 (variant) (variant)', '- Y2 (variant)', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => array_map('strval', array_slice($ids, 1, 3)),
            'entries' => [(string) $ids[1] => ['enabled' => false] + $item('Y1')],
        ])]);
        $variant[1] .= ' (hidden)';
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-2: the variant's own block gets its own copies of the blocks inside as it's saved, in the places those have
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockAddedInsideTheVariantsOwnStaysBehindThePages(int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X');
        $x->type('X (new)')->save([$inner => [
            'sortOrder' => [...array_values($x->blocks($inner)), 'new1'],
            'entries' => ['new1' => $item('N')],
        ]]);
        // (nothing but the title: the form doesn't send the blocks then, which would put them in order. From 5.9.18 to
        // 5.9.23, Craft deleted the variant's for those the slideout had of its own)
        $strays = fn(): int => (int) (new Query())
            ->from(['e' => '{{%elements}}'])
            ->leftJoin(['entry' => '{{%entries}}'], '[[entry.id]] = [[e.id]]')
            ->where(['e.type' => Entry::class, 'entry.id' => null])
            ->count();
        $before = $strays();
        $form->open($matrix, 'X (new)')->type('X (variant)')->save();
        $form->save();
        $variant = ['X (variant)', '- Y1', '- Y2', '- Y3', '- N', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame($before, $strays(), 'What the slideout had of its own is gone');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * A block that's added in a slideout and taken out again before that's saved. It's in what Craft keeps of the
     * slideout until then, and isn't one the page got meanwhile
     *
     * @group needs-slideouts
     */
    public function testABlockAddedAndTakenOutInASlideoutIsGone(): void
    {
        $on = $this->testWithSlideouts();
        ['test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X');
        $before = array_values($x->blocks($inner));
        $x->type(null, [$inner => ['sortOrder' => [...$before, 'new1'], 'entries' => ['new1' => $item('N')]]]);
        $this->assertArrayHasKey('N', $x->blocks($inner));
        $x->type(null, [$inner => ['sortOrder' => $before, 'entries' => []]])->save();
        $form->save();
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R44-O-2: someone types in the slideout of the variant's own block, and closes it without saving. A block the page
     * gets after that is the page's own in there too, until it's typed in
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockThePageGetsWhileASlideoutIsLeftStaysThePages(int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X (variant)')->type('X (changed)');
        Clock::nextSecond();
        $this->addBlock($on, $page, 'N', true);
        $onPage = $this->shown($page, $on);

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X (variant)');
        $shown = $x->blocks($inner);
        $change = [$inner => [
            'sortOrder' => array_values($shown),
            'entries' => ["uid:{$shown['N']}" => $item('N (variant)')],
        ]];
        $x->type(null, $change);
        $this->assertSame($onPage, $this->shown($page, $on), 'Not even saved yet');
        $x->save($change);
        $form->save();
        $this->assertSame($onPage, $this->shown($page, $on));
        $variant = ['X (changed)', '- Y1', '- Y2', '- Y3', '- N (variant)', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $ids = $this->idsIn($page, $on);
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-2: the slideout has its own copies of the blocks it shows. One that nobody has typed in still goes when the
     * page removes it. One they have typed in stays, as it does in a variant
     *
     * @group needs-slideouts
     */
    public function testABlockASlideoutOnlyShowsGoesWithThePages(): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $x = EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X (variant)')->type('X (changed)');
        $shown = $x->blocks($inner);
        $x->type(null, [$inner => [
            'sortOrder' => array_values($shown),
            'entries' => ["uid:{$shown['Y3']}" => $item('Y3 (changed)')],
        ]]);
        // (Craft goes by whether a copy was saved again after the second it was made in, which says nothing)
        foreach (Entry::find()->primaryOwnerId($x->elementId)->status(null)->all() as $copy) {
            $date = $copy->dateCreated->modify($copy->title === 'Y3 (changed)' ? '+0 seconds' : '+1 second');
            $row = ['dateUpdated' => Db::prepareDateForDb($date)];
            Db::update('{{%elements}}', $row, ['id' => $copy->id], updateTimestamp: false);
        }
        Clock::nextSecond();

        $y1 = (string) $this->idsIn($page, $on)[1];
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => [$y1], 'entries' => []])]);
        $this->assertSame(['X', '- Y1', 'K'], $this->shown($page, $on));
        $this->assertSame(['X (variant)', '- Y1', 'K'], $this->shown($test->getVariantEntry(), $on));
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X (variant)');
        $this->assertSame(['Y1', 'Y3 (changed)'], $x->shown($inner));
        $x->save();
        $form->save();
        $this->assertSame(['X (changed)', '- Y1', '- Y3 (changed)', 'K'], $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1', 'K'], $this->shown($page, $on));
    }

    /** @return array<string, array{int, bool}> */
    public static function savedAsTheyWere(): array
    {
        return ['a block' => [1, false], 'a block, two languages' => [2, false], 'a block inside one' => [1, true]];
    }

    /**
     * R44-O-20: opening a card in the variant and saving it as it was isn't a change. It goes when the page deletes it,
     * and is back when that is. Up to Craft 5.12.5, the variant kept it, and publishing put it back on the page
     *
     * @dataProvider savedAsTheyWere
     * @group needs-slideouts
     */
    public function testABlockSavedAsItWasGoesWithThePages(int $languages, bool $isInside): void
    {
        $this->beforeTheUpdate();
        $this->updateAt('-1 minute');
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $slideout = $form->open($matrix, 'X');
        if ($isInside) {
            $slideout->open($inner, 'Y1')->save();
        }
        $slideout->save();
        $form->save();
        $onPage = $this->shown($page, $on);
        $this->assertSame($onPage, $this->shown($test->getVariantEntry(), $on));
        [$x, $y1, $y2, $y3] = $this->idsIn($page, $on);
        $ids = $this->idsIn($test->getVariantEntry(), $on);
        $this->assertNotContains($isInside ? $y1 : $x, $ids, "It's the variant's own by now");

        $left = $isInside ? ['X', '- Y2', '- Y3', 'K'] : ['K'];
        $delete = fn() => $isInside
            ? $this->saveBlocks($page, $matrix, ['X', 'K'], [
                'X' => $group('X', ['sortOrder' => [(string) $y2, (string) $y3], 'entries' => []]),
            ])
            : $this->saveBlocks($page, $matrix, ['K']);
        $delete();
        $this->assertSame($left, $this->shown($page, $on));
        $this->assertSame($left, $this->shown($test->getVariantEntry(), $on));

        $this->revertTo($on['revision']);
        $this->assertSame($onPage, $this->shown($page, $on));
        $this->assertSame($onPage, $this->shown($test->getVariantEntry(), $on));
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->one();
        $delete();
        $this->assertSame($left, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($left, $this->shown($page, $on));
    }

    /**
     * R44-O-20: those that a variant has kept like that since before the update stay. Someone may like them there. Also
     * one that they've typed in again and left like that: Craft merges the block into what they typed as they open it
     *
     * @group needs-slideouts
     */
    public function testABlockTheVariantKeptBeforeTheUpdateStays(): void
    {
        $this->beforeTheUpdate();
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
        // (Craft 5.12.6 and later record nothing for it)
        $isKept = version_compare(Craft::$app->getVersion(), '5.12.6', '<');
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->save();
        $form->open($matrix, 'K')->save();
        $form->save();
        // (K has no blocks inside that would say it's the variant's own)
        $openK = fn(string $title) => EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, $title);
        $openK('K')->type('Typed');
        Clock::nextSecond();
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['K' => $on['group']('K (page)', null)]);
        $variant = $this->shown($page, $on);
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->saveBlocks($page, $matrix, []);
        $variant = $isKept ? $variant : [];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        $this->updateAt('now');
        Clock::nextSecond();
        if ($isKept) {
            $openK('K (page)');
        }
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->one(), ['title' => 'Later']);
        RequestEnd::reach();
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-2: the page got a block while the slideout was left. It's in there then. Once it was changed and taken out
     * there, it stays out, also when the page's block is changed again before the slideout is saved
     *
     * @group needs-slideouts
     */
    public function testABlockTakenOutOfASlideoutThatWasLeftStaysOut(): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $openAgain = fn() => EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X (variant)');
        $openAgain()->type('X (changed)');
        Clock::nextSecond();
        $this->addBlock($on, $page, 'N', true);

        $x = $openAgain();
        $shown = $x->blocks($inner);
        $this->assertSame(['Y1', 'Y2', 'Y3', 'N'], array_keys($shown));
        $x->type(null, [$inner => ['sortOrder' => array_values($shown), 'entries' => ["uid:{$shown['N']}" => $item('N (mine)')]]]);
        $shown = $x->blocks($inner);
        unset($shown['N (mine)']);
        $x->type(null, [$inner => ['sortOrder' => array_values($shown), 'entries' => []]]);
        $this->assertSame(['Y1', 'Y2', 'Y3'], $x->shown($inner));
        Clock::nextSecond();
        $this->addBlock($on, $page, 'M', true);

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X (variant)');
        $this->assertSame(['Y1', 'Y2', 'Y3', 'M'], $x->shown($inner));
        $x->save();
        $form->save();
        $variant = ['X (changed)', '- Y1', '- Y2', '- Y3', '- M', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', '- N', '- M', 'K'], $this->shown($page, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-9: it's opened again while a block inside is gone from the page. Once someone has reverted the page, the
     * slideout has the block again as the variant has, and saving it doesn't take it out there.
     *
     * @group needs-slideouts
     */
    public function testABlockThatIsBackOnThePageIsBackInASlideoutThatWasLeft(): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $openAgain = fn() => EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X (variant)');
        $openAgain()->type('X (changed)');
        Clock::nextSecond();

        [, $y1, , $y3] = array_map('strval', $this->idsIn($page, $on));
        $this->saveBlocks($page, $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => [$y1, $y3], 'entries' => []]),
        ]);
        $this->assertSame(['Y1', 'Y3'], $openAgain()->shown($inner));
        Clock::nextSecond();
        $this->revertTo($on['revision']);

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $left = $form->open($matrix, 'X (variant)');
        $this->assertSame(['Y1', 'Y2', 'Y3'], $left->shown($inner));
        $left->save();
        $form->save();
        $this->assertSame(['X (changed)', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R45-E1-2: the variant's editor opens the group only after the page's has deleted a block in it, before the test or
     * during it. They never removed that one, so it's back in the variant with the page's, also if the slideout is still
     * open then. (From 5.12.7, Craft doesn't give a new copy the places of deleted blocks.)
     *
     * @group needs-slideouts
     */
    public function testABlockDeletedBeforeTheVariantHadItsOwnGroupIsBackInThat(): void
    {
        foreach (['before the test', 'during the test'] as $deleted) {
            foreach (['saved', 'still open'] as $slideout) {
                $isBefore = $deleted === 'before the test';
                $on = $this->testWithSlideouts(before: $isBefore ? $this->deleteBlocks(...) : null);
                ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
                if (!$isBefore) {
                    $this->deleteBlocks($on);
                }
                $form = EntryForm::of($test->getVariantEntry(), $this->admin);
                $x = $form->open($matrix, 'X')->type('X (variant)');
                if ($slideout === 'saved') {
                    $x->save();
                    $form->save();
                }
                Clock::nextSecond();
                $this->revertTo($on['revision']);
                if ($slideout === 'still open') {
                    $x->save();
                    $form->save();
                }
                $where = "Deleted {$deleted}, slideout {$slideout}";
                $variant = ['X (variant)', '- Y1', '- Y2', '- Y3', 'K'];
                $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), $where);
                $this->publishWinner($test);
                $this->assertSame($variant, $this->shown($page, $on), $where);
            }
        }
    }

    /**
     * R44-O-9: the page removes a block that someone has changed in a slideout, before they save that. It stays in the
     * variant, as the variant's version of it: once someone has reverted the page, it isn't there twice.
     *
     * @group needs-slideouts
     */
    public function testABlockChangedInASlideoutIsThereOnceWhenItsBackOnThePage(): void
    {
        // (cards that far in: Craft refuses to save them in any draft before 5.8.16)
        $views = version_compare(Craft::$app->getVersion(), '5.8.16', '<') ? ['blocks'] : ['blocks', 'cards'];
        foreach ($views as $view) {
            $on = $this->testWithSlideouts();
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
            $this->showAs($view === 'blocks' ? Matrix::VIEW_MODE_BLOCKS : Matrix::VIEW_MODE_CARDS, $inner);
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $form->open($matrix, 'X')->type('X (variant)')->save();
            $form->save();
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X (variant)')->type('X (changed)');
            if ($view === 'cards') {
                $x->open($inner, 'Y2')->type('Y2 (variant)')->save();
            } else {
                $shown = $x->blocks($inner);
                $x->type(null, [$inner => [
                    'sortOrder' => array_values($shown),
                    'entries' => ["uid:{$shown['Y2']}" => ($on['item'])('Y2 (variant)')],
                ]]);
            }
            Clock::nextSecond();

            [, $y1, , $y3] = array_map('strval', $this->idsIn($page, $on));
            $this->saveBlocks($page, $matrix, ['X', 'K'], [
                'X' => ($on['group'])('X', ['sortOrder' => [$y1, $y3], 'entries' => []]),
            ]);
            RequestEnd::reach();
            $x->save();
            $form->save();
            $variant = ['X (changed)', '- Y1', '- Y2 (variant)', '- Y3', 'K'];
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), $view);

            $this->revertTo($on['revision']);
            $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on), $view);
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), $view);
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), $view);
        }
    }

    /** @return array<string, array{string, bool, int}> */
    public static function leftSlideouts(): array
    {
        return [
            'blocks, two languages' => ['blocks', false, 2],
            'blocks, one taken out in it' => ['blocks', true, 1],
            'cards' => ['cards', false, 1],
            'cards, one taken out in it, two languages' => ['cards', true, 2],
        ];
    }

    /**
     * R44-O-2: and someone else saves the same block meanwhile: they change a block inside it, take one out and move
     * one. The page gets one, too. Once the slideout is opened again, it has all of that, each block once. Craft up to
     * 5.9.6 showed them twice then, up to 5.9.17 it couldn't open the slideout any more, and what was taken out in the
     * slideout came back.
     *
     * @dataProvider leftSlideouts
     * @group needs-slideouts
     */
    public function testASlideoutThatWasLeftHasWhatSomeoneElseSavedSince(string $view, bool $isChanged, int $languages): void
    {
        if ($view === 'cards' && version_compare(Craft::$app->getVersion(), '5.8.16', '<')) {
            $this->markTestSkipped('Craft 5.8.16 and later save a card that\'s in a draft\'s own copy of a block');
        }
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item] = $on;
        $this->showAs($view === 'blocks' ? Matrix::VIEW_MODE_BLOCKS : Matrix::VIEW_MODE_CARDS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $left = EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X (variant)')->type('X (changed)');
        if ($isChanged && $view === 'cards') {
            $left->remove($inner, 'Y3');
        } elseif ($isChanged) {
            $shown = $left->blocks($inner);
            $left->type(null, [$inner => ['sortOrder' => [$shown['Y1'], $shown['Y2']], 'entries' => []]]);
        }
        Clock::nextSecond();
        $this->addBlock($on, $page, 'N', true);

        $colleague = $this->anotherAdmin();
        $items = [];
        foreach (['Y1' => 'Y1 (theirs)', 'Y1 (theirs)' => 'Y1 (theirs, too)'] as $from => $to) {
            $theirs = EntryForm::of($test->getVariantEntry(), $colleague);
            $x = $theirs->open($matrix, 'X (variant)');
            if ($view === 'cards') {
                $x->open($inner, $from)->type($to)->save();
                if ($from === 'Y1') {
                    $x->remove($inner, 'Y2')->sort($inner, ['Y3', $to, 'N']);
                }
                $x->save();
            } else {
                $shown = $x->blocks($inner);
                $x->save([$inner => [
                    'sortOrder' => [$shown['Y3'], $shown[$from], $shown['N']],
                    'entries' => ["uid:{$shown[$from]}" => $item($to)],
                ]]);
            }
            $theirs->save();
            $this->assertSame(['X (variant)', '- Y3', "- {$to}", '- N', 'K'], $this->shown($test->getVariantEntry(), $on));

            $items = $isChanged ? [$to, 'N'] : ['Y3', $to, 'N'];
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $left = $form->open($matrix, 'X (variant)');
            $this->assertSame($items, $left->shown($inner));
            Clock::nextSecond();
        }
        $left->save();
        $form->save();
        $expected = ['X (changed)', ...array_map(fn(string $title) => "- {$title}", $items), 'K'];
        $this->assertSame($expected, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', '- N', 'K'], $this->shown($page, $on));
        $this->publishWinner($test);
        $this->assertSame($expected, $this->shown($page, $on));
    }

    /** @return array<string, array{bool, int}> */
    public static function changesAroundAContentBlock(): array
    {
        return ['changed once, in one language' => [false, 1], 'changed twice, in two languages' => [true, 2]];
    }

    /**
     * R44-O-2: and what's typed in a content block, which is always shown as it is. Craft wrote that into the page's own
     * in every version so far
     *
     * @param bool $isTwice Whether the variant has changed the block around it twice before that
     * @dataProvider changesAroundAContentBlock
     * @group needs-slideouts
     */
    public function testWhatIsTypedInAContentBlockOfTheVariantsOwnStaysOutOfThePage(bool $isTwice, int $languages): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testWithSlideouts($languages);
        [$note, $text] = $this->contentBlock($on);
        $say = fn(string $what): array => [$note => ['fields' => [$text => $what]]];
        $read = fn(Entry $owner): array => array_map(
            fn(Entry $block) => $block->title . rtrim(': ' . $block->getFieldValue($note)->getFieldValue($text), ': '),
            $this->blocksOf($owner, $matrix)
        );
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => ['fields' => $say('the page\'s')] + ($on['group'])('X', null)]);
        $noteId = $this->blocksOf($page, $matrix)[0]->getFieldValue($note)->id;
        $this->assertSame(['X: the page\'s', 'K'], $read($test->getVariantEntry()));

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        // (only the block around it: the variant still shares the content block with the page then)
        if ($isTwice) {
            $form->open($matrix, 'X')->type('X (new)')->save();
            $form->save();
        }
        $form->open($matrix, $isTwice ? 'X (new)' : 'X')->type('X (variant)')->save();
        $form->save();
        $this->assertSame(['X (variant): the page\'s', 'K'], $read($test->getVariantEntry()));
        foreach (['the variant\'s', 'the variant\'s, corrected'] as $what) {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X (variant)')->type(null, $say('?'));
            $this->assertSame(['X: the page\'s', 'K'], $read($page), "The page, not even saved yet ({$what})");
            $x->type(null, $say('!'))->save($say($what));
            $form->save();
            $this->assertSame(['X: the page\'s', 'K'], $read($page), "The page ({$what})");
            $this->assertSame(["X (variant): {$what}", 'K'], $read($test->getVariantEntry()));
        }
        // (it's still there when only the block around it is changed)
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X (variant)')->type('X (changed)')->save();
        $form->save();
        $variant = ['X (changed): the variant\'s, corrected', 'K'];
        $this->assertSame($variant, $read($test->getVariantEntry()));

        $form = EntryForm::of(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), $this->admin);
        $form->open($matrix, 'X')->type(null, $say('the page\'s, corrected'))->save();
        $form->save();
        $this->assertSame(['X: the page\'s, corrected', 'K'], $read($page));
        $this->assertSame($variant, $read($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame($variant, $read($page));
        $this->assertSame($noteId, $this->blocksOf($page, $matrix)[0]->getFieldValue($note)->id, 'Still the same one');
    }

    /**
     * R44-S6, R44-O-2: and that further in, while the slideout around it isn't saved yet. What's typed in that one
     * belongs to the page's block until then, but the blocks changed inside are the variant's already. Craft also
     * deleted what was changed in there, up to 5.9.23, once the block around it was opened again
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testWhatIsChangedInASlideoutThatIsntSavedStaysOutOfThePage(int $languages): void
    {
        $modes = [Matrix::VIEW_MODE_BLOCKS];
        // (cards that far in: Craft refuses to save them in any draft before 5.8.16)
        if (version_compare(Craft::$app->getVersion(), '5.8.16', '>=')) {
            $modes[] = Matrix::VIEW_MODE_CARDS;
        }
        foreach ($modes as $mode) {
            $on = $this->testWithSlideouts($languages);
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
            [$field, $lineType] = $this->linesIn($on);
            $lines = $field->handle;
            $line = fn(string $title): array => ['type' => $lineType, 'enabled' => true, 'title' => $title, 'fields' => []];
            $inX = fn(array $changes): array => ['X' => $group('X', [
                'sortOrder' => array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)),
                'entries' => $changes,
            ])];
            $y1 = $this->idsIn($page, $on)[1];
            $this->saveBlocks($page, $matrix, ['X', 'K'], $inX([$y1 => ['fields' => [$lines => [
                'sortOrder' => ['new1', 'new2', 'new3'],
                'entries' => ['new1' => $line('Z1'), 'new2' => $line('Z2'), 'new3' => $line('Z3')],
            ]]] + $item('Y1')]));
            $see = fn(Entry $block): string => $block->title . ($block->enabled ? '' : ' (hidden)');
            $show = fn(Entry $owner): array => array_map(
                fn(Entry $y) => $see($y) . rtrim(': ' . implode(', ', array_map($see, $this->blocksOf($y, $lines))), ': '),
                $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)
            );
            $onPage = ['Y1: Z1, Z2, Z3', 'Y2', 'Y3'];
            $this->assertSame([$onPage, $onPage], [$show($page), $show($test->getVariantEntry())]);

            $viewMode = $field->viewMode;
            $field->viewMode = $mode;
            try {
                $form = EntryForm::of($test->getVariantEntry(), $this->admin);
                $x = $form->open($matrix, 'X')->type('X (variant)');
                $x->open($inner, 'Y1')->type('Y1 (variant)')->save();
                foreach (['Z1', 'Z2', 'Z1 (variant)'] as $title) {
                    $y = $x->open($inner, 'Y1 (variant)');
                    if ($mode === Matrix::VIEW_MODE_CARDS) {
                        $y->open($lines, $title)->type("{$title} (variant)")->save();
                    } else {
                        $shown = $y->blocks($lines);
                        $y->type(null, [$lines => [
                            'sortOrder' => array_values($shown),
                            'entries' => ["uid:{$shown[$title]}" => $line("{$title} (variant)")],
                        ]]);
                    }
                    $this->assertSame($onPage, $show($page), "The page, with nothing saved yet ({$mode}, {$title})");
                    $y->save();
                }
                // (nothing but the title of what's around them)
                $x->open($inner, 'Y1 (variant)')->type('Y1 (changed)')->save();
                $x->save();
                $form->save();
            } finally {
                $field->viewMode = $viewMode;
            }
            $this->assertSame($onPage, $show($page), "The page ({$mode})");
            $variant = ['Y1 (changed): Z1 (variant) (variant), Z2 (variant), Z3', 'Y2', 'Y3'];
            $this->assertSame($variant, $show($test->getVariantEntry()), "The variant ({$mode})");

            // All of them are still copies of the page's
            $lineIds = array_map(fn(Entry $z) => (int) $z->id, $this->blocksOf($this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)[0], $lines));
            $this->saveBlocks($page, $matrix, ['X', 'K'], $inX([$y1 => ['enabled' => false, 'fields' => [$lines => [
                'sortOrder' => array_map('strval', $lineIds),
                'entries' => [$lineIds[0] => ['enabled' => false] + $line('Z1'), $lineIds[2] => ['enabled' => false] + $line('Z3')],
            ]]] + $item('Y1')]));
            $variant[0] = 'Y1 (changed) (hidden): Z1 (variant) (variant) (hidden), Z2 (variant), Z3 (hidden)';
            $this->assertSame($variant, $show($test->getVariantEntry()), "The variant, once the page was changed ({$mode})");
            $ids = $this->idsIn($page, $on);
            $this->publishWinner($test);
            $this->assertSame($variant, $show($page), "Published ({$mode})");
            $this->assertSame($ids, $this->idsIn($page, $on), "Still the same blocks ({$mode})");
        }
    }

    /**
     * R44-E-3: Craft notes what's typed in a slideout as one of the page's blocks until it's saved, and gives it to
     * every new draft of the page. The page showed the variant's block next to its own once that was saved
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testWhatIsTypedInASlideoutIsntInADraftSomeoneElseStarts(int $languages): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testWithSlideouts($languages);
        $slideout = EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'K')->type('K (variant)');
        $form = EntryForm::of($page, $this->admin)->type('Edited meanwhile');
        $slideout->save();
        $form->save();
        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K'], $this->shown($page, $on));
        $this->assertSame([...$items, 'K (variant)'], $this->shown($test->getVariantEntry(), $on));

        // Nor in the variant of a test that's made while someone has a block of the page open
        $form = EntryForm::of($page, $this->admin);
        $slideout = $form->open($matrix, 'X')->type('X, corrected');
        $later = $this->createTest($page);
        $slideout->save();
        $this->assertSame([...$items, 'K'], $this->shown($later->getVariantEntry(), $on), 'Before the page is saved');
        $form->save();
        $items[0] = 'X, corrected';
        $this->assertSame([...$items, 'K'], $this->shown($page, $on));
        $this->assertSame([...$items, 'K'], $this->shown($later->getVariantEntry(), $on));
        $this->assertSame([...$items, 'K (variant)'], $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * Addresses are nested elements too, and Craft shows them as cards. Everything that can go wrong with a block's
     * slideout (R43-1, R44-E-1, R44-E-3, R44-O-4) went wrong with theirs
     *
     * @group needs-slideouts
     */
    public function testAddressesStayInTheVersionTheyreChangedInToo(): void
    {
        ['page' => $page, 'test' => $test] = $this->testWithSlideouts();
        $offices = $this->useAddresses($page);
        $at = ['countryCode' => 'US', 'addressLine1' => '1 Main St', 'locality' => 'Springfield'];
        $address = fn(string $title) => ['title' => $title, 'administrativeArea' => 'IL', 'postalCode' => '62701'] + $at;
        $page->setFieldValue($offices, ['new1' => $address('A'), 'new2' => $address('B'), 'new3' => $address('C')]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        Clock::nextSecond();
        $colleague = $this->anotherAdmin();
        $variantsForm = fn() => EntryForm::of($test->getVariantEntry(), $this->admin);
        $pagesForm = fn() => EntryForm::of(Entry::find()->id($page->id)->siteId($page->siteId)->one(), $colleague);
        $change = function (EntryForm $form, string $title, string $newTitle) use ($offices): void {
            $form->open($offices, $title)->type($newTitle)->save();
            $form->save();
        };

        $change($pagesForm(), 'C', 'C, corrected');
        $this->assertSame(['A', 'B', 'C, corrected'], $this->blockTitles($page, $offices));
        $change($variantsForm(), 'A', 'A (variant)');
        $change($variantsForm(), 'A (variant)', 'A (variant), again');
        $variantsForm()->open($offices, 'B')->type('B (variant)');
        Clock::nextSecond();
        $change($pagesForm(), 'A', 'A, corrected');
        $change($pagesForm(), 'B', 'B, corrected');
        $corrected = ['A, corrected', 'B, corrected', 'C, corrected'];
        $this->assertSame($corrected, $this->blockTitles($page, $offices));
        $variant = ['A (variant), again', 'B, corrected', 'C, corrected'];
        $this->assertSame($variant, $this->blockTitles($test->getVariantEntry(), $offices));

        $form = $variantsForm();
        $form->open($offices, 'B, corrected')->save();
        $form->save();
        $variant[1] = 'B (variant)';
        $this->assertSame($variant, $this->blockTitles($test->getVariantEntry(), $offices));
        $this->assertSame($corrected, $this->blockTitles($page, $offices));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->blockTitles($page, $offices));
    }

    /**
     * R44-O-4: someone leaves a block's slideout in the variant, and saves it another day. What's typed in it has a
     * place of its own until then, which the block gets. If the blocks have other places by then (the plugin numbered
     * them anew when the page was saved meanwhile), it ended up behind the next one, for visitors too
     *
     * @dataProvider changesMeanwhile
     * @group needs-slideouts
     * @param string[] $expected
     */
    public function testABlockSavedInItsSlideoutLaterStaysInItsPlace(string $meanwhile, array $expected): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testWithSlideouts();
        $this->addBlock($on, $page, 'L');
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        if ($meanwhile === 'it is moved') {
            // (the variant's own copy: that's saved in another way)
            $form->open($matrix, 'K')->save();
        }
        $form->open($matrix, 'K')->type('K (variant)');
        match ($meanwhile) {
            'the page is saved' => $this->saveBlocks($page, $matrix, ['X', 'K', 'L'], ['L' => $group('L, corrected', null)]),
            'a block is removed' => $form->remove($matrix, 'X'),
            'it is moved' => $this->saveBlocks($test->getVariantEntry(), $matrix, ['K', 'X', 'L']),
        };

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'K')->save();
        $form->save();
        $variant = $test->getVariantEntry();
        $this->assertSame($expected, $this->blockTitles($variant, $matrix));
        $this->assertSame(range(1, count($expected)), $this->placesIn($variant));
        $this->publishWinner($test);
        $this->assertSame($expected, $this->blockTitles($page, $matrix));
    }

    /**
     * R44-O-4: the same after a block before it was taken out, which leaves a gap. The draft that the block becomes part
     * of (of the page, or of the block around it) has numbered its blocks anew by then
     *
     * @group needs-slideouts
     */
    public function testABlockSavedInItsSlideoutStaysInItsPlaceBehindAGap(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testWithSlideouts();
        $this->addBlock($on, $page, 'L');
        // (cards in a draft's own copy of a block: Craft refuses to save them in any draft before 5.8.16)
        if (version_compare(Craft::$app->getVersion(), '5.8.16', '>=')) {
            $this->showAs(Matrix::VIEW_MODE_CARDS, $inner);
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $form->open($matrix, 'X')->remove($inner, 'Y1')->save();
            $form->save();
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X');
            $x->open($inner, 'Y2')->type('Y2 (variant)')->save();
            $x->save();
            $form->save();
            $variant = ['X', '- Y2 (variant)', '- Y3', 'K', 'L'];
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
            $this->assertSame([1, 2], $this->placesIn($this->blocksOf($test->getVariantEntry(), $matrix)[0]));
        }

        $form = EntryForm::of($page, $this->admin);
        $form->remove($matrix, 'X')->save();
        $form = EntryForm::of(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), $this->admin);
        $form->open($matrix, 'K')->type('K, corrected')->save();
        $form->save();
        $this->assertSame(['K, corrected', 'L'], $this->blockTitles($page, $matrix));
        $this->assertSame([1, 2], $this->placesIn($page));
    }

    /**
     * Craft tells of a request to save a slideout before it has checked whether it comes from anyone who's logged in
     *
     * @group needs-slideouts
     */
    public function testARequestFromAnyoneElseMovesNothing(): void
    {
        ['test' => $test, 'matrix' => $matrix] = $this->testWithSlideouts();
        $variant = $test->getVariantEntry();
        EntryForm::of($variant, $this->admin)->open($matrix, 'K')->type('K (variant)');
        $slideout = (new Query())
            ->select(['e.id', 'e.draftId'])
            ->from(['o' => '{{%elements_owners}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[o.elementId]]')
            ->where(['o.ownerId' => $variant->id])
            ->andWhere(['not', ['e.draftId' => null]])
            ->one();
        $row = ['elementId' => $slideout['id'], 'ownerId' => $variant->id];
        Db::update('{{%elements_owners}}', ['sortOrder' => 9], $row, [], false);

        $params = ['draftId' => $slideout['draftId'], 'ownerId' => $variant->id];
        $this->startRequest('apply-draft', $params, null);
        $this->assertSame([1, 2, 9], $this->placesIn($variant));
        $this->startRequest('apply-draft', $params, $this->admin);
        $this->assertSame([1, 2, 2], $this->placesIn($variant));
    }

    /** @return array<string, array{string, string[]}> */
    public static function changesMeanwhile(): array
    {
        return array_column([
            ['the page is saved', ['X', 'K (variant)', 'L, corrected']],
            ['a block is removed', ['K (variant)', 'L']],
            ['it is moved', ['K (variant)', 'X', 'L']],
        ], null, 0);
    }

    /**
     * R44-J-E: a copy of its own that the variant has although nobody changed it (Craft made one of every block the page
     * got during the test, before 5.9.7). Craft doesn't record a change of the field when that's changed in its
     * slideout, so publishing left the change out
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testAChangedCopyOfTheVariantsOwnIsPublished(int $languages): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testWithSlideouts($languages);
        $blocks = ABTestCraft::getInstance()->variantBlocks;
        $ids = $this->idsIn($page, $on);
        $draftId = (int) $test->getVariantEntry()->id;
        $blocks->giveCopy($ids[0], $draftId);
        $blocks->giveCopy($ids[4], $draftId);

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'K')->type('K (variant)')->save();
        $x = $form->open($matrix, 'X');
        $x->open($inner, 'Y1')->type('Y1 (variant)')->save();
        $x->save();
        $form->save();
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K (variant)'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-1: someone opens a block of the page twice before they save the page. Up to Craft 5.9.12 the page got a new
     * block in its place, and a variant with its own copy of the old one showed both
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockOpenedTwiceInAnEditorsDraftStaysThePagesBlock(int $languages): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testWithSlideouts($languages);
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'K')->type('K (variant)')->save();
        $x = $form->open($matrix, 'X');
        $x->open($inner, 'Y1')->type('Y1 (variant)')->save();
        $x->save();
        $form->save();

        $ids = $this->idsIn($page, $on);
        $form = EntryForm::of($page, $this->admin);
        foreach ([['K', 'New'], ['K, corrected', 'Newer']] as [$was, $typed]) {
            $form->open($matrix, $was)->type('K, corrected')->save();
            $x = $form->open($matrix, 'X');
            $x->open($inner, 'Y1')->type(null, [$text => $typed])->save();
            $x->save();
        }
        $copies = NestedElements::belongingTo([$form->elementId])[$form->elementId];
        $copies += array_replace(...NestedElements::belongingTo(array_keys($copies)));
        // (Craft can have copied a content block in them as well)
        $elements = Craft::$app->getElements();
        $isBlock = fn(int $id): bool => $elements->getElementTypeById($id) === Entry::class;
        $blocks = array_filter($copies, $isBlock, ARRAY_FILTER_USE_KEY);
        $this->assertEqualsCanonicalizing([$ids[0], $ids[1], $ids[4]], array_values($blocks));
        $form->save();

        $this->assertSame(['X', '- Y1: Newer', '- Y2', '- Y3', 'K, corrected'], $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
        // (Craft doesn't bring a changed field into any draft's own copy of a block before 5.6.2)
        $newer = version_compare(Craft::$app->getVersion(), '5.6.2', '<') ? '' : ': Newer';
        $variant = ['X', "- Y1 (variant){$newer}", '- Y2', '- Y3', 'K (variant)'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on), 'Published');
    }

    /**
     * R44-D-4: a block the page got during the test, that the variant's editor took out. Before Craft 5.9.7, the page's
     * next save gave the variant a copy of it. In every version, the block came back if something had been typed in its
     * slideout before, which Craft keeps as a draft (R44-O-7)
     *
     * @dataProvider blocksTakenOut
     * @group needs-slideouts
     */
    public function testABlockOfThePagesTakenOutOfTheVariantDoesntComeBack(int $languages, bool $isTypedIn): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testWithSlideouts($languages);
        $this->addBlock($on, $page, 'New');
        $new = $this->blocksOf($page, $matrix)[2];
        $draft = $test->getVariantEntry();
        // (the page's own: a copy of the variant's own would be deleted, which Craft goes by)
        foreach (array_keys(NestedElements::belongingTo([$draft->id])[$draft->id], (int) $new->id, true) as $copyId) {
            Craft::$app->getElements()->deleteElementById($copyId, hardDelete: true);
        }
        Db::upsert('{{%elements_owners}}', ['elementId' => $new->id, 'ownerId' => $draft->id, 'sortOrder' => 3]);
        $this->assertSame(['X', 'K', 'New'], $this->blockTitles($draft, $matrix));

        $form = EntryForm::of($draft, $this->admin);
        if ($isTypedIn) {
            $form->open($matrix, 'New')->type('New (variant)');
        }
        $form->remove($matrix, 'New')->save();
        $this->assertSame(['X', 'K'], $this->blockTitles($draft, $matrix));
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame(['X', 'K'], $this->blockTitles($draft, $matrix));
        $this->assertSame(['X', 'K', 'New'], $this->blockTitles($page, $matrix));
        $this->publishWinner($test);
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
    }

    /**
     * R44-O-7: what's typed in a block's slideout is listed among the page's blocks, too, until it's saved. It isn't one
     * that the variant's editor took out: with that, the slideout couldn't be saved any more once the page was
     *
     * @group needs-slideouts
     */
    public function testASlideoutThatWasLeftCanBeSavedAfterThePageWas(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testWithSlideouts();
        $savePage = function (string $title) use ($page): void {
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->saveAs($page, ['title' => $title]);
            Clock::nextSecond();
        };
        EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X')->type('X (variant)');
        $savePage('Later');
        EntryForm::of($test->getVariantEntry(), $this->anotherAdmin())->remove($matrix, 'K')->save();
        $savePage('Later still');

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (changed)')->save();
        $form->save();
        $items = ['- Y1', '- Y2', '- Y3'];
        $this->assertSame(['X (changed)', ...$items], $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', ...$items, 'K'], $this->shown($page, $on));
    }

    /** @return array<string, array{int, bool}> */
    public static function blocksTakenOut(): array
    {
        return ['one language' => [1, false], 'two languages' => [2, false], 'typed in first' => [1, true]];
    }

    /**
     * R44-O-5: the same inside a block that the variant has its own copy of, taken out in the slideout of that. Craft
     * forgets when the page was last merged into the copy as that's saved, so the block was taken for a new one and came
     * back with the page's next change, or as the variant was published
     *
     * @dataProvider languages
     * @group needs-slideouts
     */
    public function testABlockInsideTheVariantsOwnTakenOutDoesntComeBack(int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $add = fn(string $title): mixed => $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => [
                ...array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)),
                'new1',
            ],
            'entries' => ['new1' => $item($title)],
        ])]);
        $add('Y4');
        $this->assertSame(['X (variant)', '- Y1', '- Y2', '- Y3', '- Y4', 'K'], $this->shown($test->getVariantEntry(), $on));

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X (variant)')->remove($inner, 'Y4')->save();
        $form->save();
        $variant = ['X (variant)', '- Y1', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), 'After the page\'s next change');
        // (another one the page gets still reaches it)
        $add('Y5');
        array_splice($variant, 4, 0, ['- Y5']);
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', '- Y4', '- Y5', 'K'], $this->shown($page, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * Rename the page's block $title in its slideout, as with blocks shown as cards, and save the page. Craft makes a
     * draft of the block, moves it into the editor's own draft of the page (its `save-nested-element-for-derivative`
     * action), and applies that.
     */
    private function saveInSlideout(Entry $page, string $title, string $matrix, string $newTitle): void
    {
        $drafts = Craft::$app->getDrafts();
        $adminId = (int) $this->admin->id;
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $block = array_values(array_filter($this->blocksOf($page, $matrix), fn(Entry $b) => $b->title === $title))[0];
        $edit = $drafts->createDraft($block, $adminId, provisional: true);
        $this->saveAs($edit, ['title' => $newTitle]);
        $own = $drafts->createDraft($page, $adminId, provisional: true);
        $this->recordAsChanged($own, $matrix);

        $edit->setSortOrder($block->getSortOrder());
        Db::delete('{{%elements_owners}}', ['or',
            ['elementId' => $edit->id, 'ownerId' => $page->id],
            ['elementId' => $block->id, 'ownerId' => $own->id],
        ]);
        $edit->setPrimaryOwner($own);
        $edit->setOwner($own);
        $this->saveAs($edit, []);
        $drafts->removeDraftData($edit);
        $this->recordAsMoved((int) $edit->id, (int) $edit->siteId);
        $this->saveEditorsDraft($own);
    }

    /**
     * R44-O-3: a slideout that's open while the page changes still has the block's old title, status and list of the
     * blocks inside, and sends them with what's typed after that. What was typed before is in a draft, and Craft doesn't
     * bring that up to date: closed without saving, a slideout can be opened again days later.
     *
     * R44-O-7: while there was such a draft of the variant's own copy, everything in that counted as changed by the
     * variant as soon as the page changed what was typed in, or anything for the second time: none of it reached the
     * variant any more
     *
     * @dataProvider slideoutsLeftOpen
     * @group needs-slideouts
     * @param string|null $own The block inside the group that the variant has changed before, if it has its own copy
     * @param string $typed When something was typed before the page changed, if at all
     */
    public function testASlideoutLeftOpenKeepsWhatThePageChanged(?string $own, string $typed, int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        // (before 5.6.2, Craft never brings the page's text into a draft's own copy of a block)
        $new = version_compare(Craft::$app->getVersion(), '5.6.2', '>=') ? 'new' : '';
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $titles = ['Y1' => 'Y1', 'Y2' => 'Y2', 'Y3' => 'Y3'];
        $change = function (array $shown, string ...$names) use (&$titles, $inner, $item): array {
            $entries = [];
            foreach ($names as $name) {
                $uid = $shown[$titles[$name]];
                $titles[$name] .= ' (variant)';
                // (with the status the form had as it opened, as Craft sends it)
                $entries["uid:{$uid}"] = $item($titles[$name]);
            }

            return [$inner => ['sortOrder' => array_values($shown), 'entries' => $entries]];
        };
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        if ($own !== null) {
            $x = $form->open($matrix, 'X');
            $x->save($change($x->blocks($inner), $own));
            $form->save();
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        }
        $x = $form->open($matrix, 'X');
        $shown = $x->blocks($inner);
        if ($typed !== '') {
            $x->type(null, $change($shown, 'Y1'));
            $shown = $x->blocks($inner);
            Clock::nextSecond();
        }

        $ids = $this->idsIn($page, $on);
        $list = array_map('strval', array_slice($ids, 1, 3));
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => $list, 'entries' => [
            $list[0] => ['enabled' => false, 'fields' => [$text => $new]] + $item('Y1'),
        ]])]);
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => ['enabled' => false] + $group('X (new)', [
            'sortOrder' => [...$list, 'new1'],
            'entries' => ['new1' => $item('N')],
        ])]);
        if ($typed === 'closed') {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X (new)');
            $last = $change($x->blocks($inner), 'Y3');
        } else {
            $last = $change($shown, 'Y1', 'Y3');
        }
        $x->type(null, $last)->save($last);
        $form->save();
        $y1 = '- ' . rtrim("{$titles['Y1']}: {$new}", ': ') . ' (hidden)';
        $variant = ['X (new) (hidden)', $y1, "- {$titles['Y2']}", "- {$titles['Y3']}", '- N', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        // (and none of what the page changed counts as the variant's now)
        $this->saveBlocks($page, $matrix, ['X (new)', 'K'], ['X (new)' => $group('X (newer)', null)]);
        $variant[0] = 'X (newer)';
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R47-C-6: a card inside a block that the form shows as it is. The variant shares that block with the page until the
     * card's slideout is saved, and has its own copy then. Craft names both, and the page's was looked at: the title
     * that the page had changed meanwhile was put back
     *
     * @group needs-slideouts
     */
    public function testASlideoutInASharedBlockKeepsWhatThePageChanged(): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $matrix);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $y1 = $form->block($matrix, 'X')->open($inner, 'Y1');
        $list = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => $list,
            'entries' => [$list[0] => $item('Y1 (new)')],
        ])]);

        $y1->type(null, [$text => 'Typed'])->save();
        $form->save();
        $variant = ['X', '- Y1 (new): Typed', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1 (new)', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /** @return array<string, array{int, bool, int}> */
    public static function slideoutsInOthers(): array
    {
        return [
            'typed in before' => [2, true, 2],
            'typed in before, further in' => [3, true, 1],
            'only opened before' => [2, false, 1],
        ];
    }

    /**
     * R46-W2-1: the slideout of a block inside a group is in that of the group, which the variant still shares with the
     * page. What was typed belongs to the group's slideout next, and to the variant once that's saved too: the group is
     * the variant's own from then on, so it's newer than the page's change. Nothing brought that to the block inside
     *
     * @param int $depth How many slideouts are open
     * @dataProvider slideoutsInOthers
     * @group needs-slideouts
     */
    public function testASlideoutInAnotherOneKeepsWhatThePageChanged(int $depth, bool $isTyped, int $languages): void
    {
        $on = $this->testWithSlideouts($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_CARDS, $inner);
        $path = [$matrix => 'X', $inner => 'Y1'];
        if ($depth === 3) {
            [$field, $lineType] = $this->linesIn($on);
            $this->showAs(Matrix::VIEW_MODE_CARDS, $field->handle);
            $path[$field->handle] = 'Z1';
            $ids = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
            $line = ['type' => $lineType, 'enabled' => true, 'title' => 'Z1', 'fields' => []];
            $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => $ids, 'entries' => [
                $ids[0] => ['fields' => [$field->handle => ['sortOrder' => ['new1'], 'entries' => ['new1' => $line]]]] + $item('Y1'),
            ]])]);
        }
        $open = function (Entry $entry, User $user) use ($path): array {
            $forms = [EntryForm::of($entry, $user)];
            foreach ($path as $handle => $title) {
                array_unshift($forms, $forms[0]->open($handle, $title));
            }

            return $forms;
        };
        $see = function (Entry $owner) use ($path): string {
            foreach (array_keys($path) as $handle) {
                [$owner] = $this->blocksOf($owner, $handle);
            }

            return $owner->title . ($owner->enabled && $owner->getEnabledForSite() ? '' : ' (hidden)');
        };

        $forms = $open($test->getVariantEntry(), $this->admin);
        if ($isTyped) {
            $forms[0]->type('Typed');
        }
        Clock::nextSecond();
        $block = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $theirs = $open($block, $this->anotherAdmin());
        foreach (array_keys($path) as $handle) {
            [$block] = $this->blocksOf($block, $handle);
        }
        $theirs[0]->hide()->save();
        array_map(fn(EntryForm $form) => $form->save(), array_slice($theirs, 1));
        $this->assertSame(end($path) . ' (hidden)', $see($page));
        $this->assertSame(end($path) . ' (hidden)', $see($test->getVariantEntry()));

        $forms[0]->type('Typed');
        array_map(fn(EntryForm $form) => $form->save(), $forms);
        $this->assertSame('Typed (hidden)', $see($test->getVariantEntry()));
        $this->assertCount(5, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame('Typed (hidden)', $see($page));
        $this->assertCount(5, $this->shown($page, $on));
    }

    /**
     * R44-O-3: and what it changed further in, in a block that was saved by itself, as in a browser tab of its own. Before
     * Craft 5.12, nothing around that says that it has changed. The same if it's the variant's, and someone else has
     * changed that
     *
     * @dataProvider whoseLines
     * @group needs-slideouts
     */
    public function testASlideoutLeftOpenKeepsWhatWasChangedFurtherIn(bool $isVariants): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        [$field, $lineType] = $this->linesIn($on);
        $lines = $field->handle;
        $line = fn(string $title): array => ['type' => $lineType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $ids = $this->idsIn($page, $on);
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => array_map('strval', array_slice($ids, 1, 3)),
            'entries' => [(string) $ids[1] => ['fields' => [$lines => [
                'sortOrder' => ['new1', 'new2'],
                'entries' => ['new1' => $line('Z1'), 'new2' => $line('Z2')],
            ]]] + $item('Y1')],
        ])]);
        $inX = function (Entry $x) use ($inner, $lines): array {
            [$y] = $this->blocksOf($x, $inner);

            return [$x, $y, ...$this->blocksOf($y, $lines)];
        };
        $see = fn(Entry $owner): array => array_map(
            fn(Entry $block): string => $block->title . ($block->enabled ? '' : ' (hidden)'),
            $inX($this->blocksOf($owner, $matrix)[0])
        );
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $lines);
        $change = function (EntryForm $slideout, string $title) use ($inX, $inner, $lines, $item, $line): array {
            $x = Entry::find()->id($slideout->elementId)->drafts(null)->provisionalDrafts(null)->status(null)->one();
            [, $y, $z1, $z2] = $inX($x);

            return [$inner => ['sortOrder' => array_values($slideout->blocks($inner)), 'entries' => ["uid:{$y->uid}" => [
                'fields' => [$lines => ['sortOrder' => [$z1->uid, $z2->uid], 'entries' => ["uid:{$z1->uid}" => $line($title)]]],
            ] + $item('Y1')]]];
        };
        // (the variant has its own of each, and then something is typed that isn't saved yet)
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X');
        $x->save($change($x, 'Z1 (variant)'));
        $form->save();
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $x = $form->open($matrix, 'X');
        $x->type(null, $change($x, 'Z1 (changed)'));
        Clock::nextSecond();

        $changed = $isVariants ? $test->getVariantEntry() : $page;
        $this->saveByItself($inX($this->blocksOf($changed, $matrix)[0])[2], ['enabled' => false]);
        Clock::nextSecond();
        $this->assertSame(['X', 'Y1', 'Z1 (variant) (hidden)', 'Z2'], $see($test->getVariantEntry()));
        $x->save();
        $form->save();
        $variant = ['X', 'Y1', 'Z1 (changed) (hidden)', 'Z2'];
        $this->assertSame($variant, $see($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame($variant, $see($page));
    }

    /** @return array<string, array{int}> */
    public static function placesToFail(): array
    {
        return ['with the block itself' => [1], 'with one inside it' => [2]];
    }

    /**
     * As a slideout is saved, what the page has changed in the block since is merged into its draft first. If that fails
     * (another plugin can stop it), it's tried once more as Craft merges it, and the blocks inside are there in any
     * case. It waits for a lock as long as Craft does, which writes the same next: with a limit of two seconds, a busy
     * database cost the variant's block everything inside it, up to Craft 5.9.17
     *
     * @dataProvider placesToFail
     * @group needs-slideouts
     */
    public function testASlideoutKeepsItsBlocksIfThePagesChangeCantBeMergedIntoIt(int $place): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $inner);
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $slideout = $form->open($matrix, 'X (variant)')->type('X (typed)');
        $y1 = $slideout->blocks($inner)['Y1'];
        $slideout->type(null, [$inner => [
            'sortOrder' => array_values($slideout->blocks($inner)),
            'entries' => ["uid:{$y1}" => $item('Y1 (typed)')],
        ]]);
        Clock::nextSecond();
        $ids = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => [...$ids, 'new1'],
            'entries' => [
                $ids[0] => ['enabled' => false] + $item('Y1'),
                $ids[1] => $item('Y2 (new)'),
                'new1' => $item('N'),
            ],
        ])]);
        Clock::nextSecond();

        $db = Craft::$app->getDb();
        $limit = fn(): string => (string) $db->createCommand(
            $db->getIsPgsql() ? 'SHOW lock_timeout' : 'SELECT @@SESSION.innodb_lock_wait_timeout'
        )->queryScalar();
        $limits = [];
        $fail = function (ElementEvent $event) use (&$limits, $limit, $place): void {
            if (count($limits) < $place && $event->element->mergingCanonicalChanges) {
                $limits[] = $limit();
                if (count($limits) === $place) {
                    throw new \RuntimeException('It fails');
                }
            }
        };
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $fail);
        try {
            $slideout->save();
        } finally {
            Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $fail);
        }
        $form->save();
        $this->assertSame(array_fill(0, $place, $limit()), $limits);
        $variant = ['X (typed)', '- Y1 (typed) (hidden)', '- Y2 (new)', '- Y3', '- N', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1 (hidden)', '- Y2 (new)', '- Y3', '- N', 'K'], $this->shown($page, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * What the plugin does before Craft saves the slideout of the variant's own block fails, as with a deadlock. Craft
     * would go on without it: up to 5.9.17, the block lost everything inside it. So it isn't saved, and its editor can
     * do that again
     *
     * @group needs-slideouts
     */
    public function testASlideoutThatCantBePreparedIsntSaved(): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
        $this->changeTwice($on, fn(): Entry => $test->getVariantEntry());
        [$onPage, $before] = [$this->shown($page, $on), $this->shown($test->getVariantEntry(), $on)];

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $slideout = $form->open($matrix, 'X (2)')->type('X (3)');
        [$isNext, $isDone] = [false, false];
        $arm = function () use (&$isNext, &$isDone): void {
            $isNext = !$isDone;
        };
        $fail = function () use (&$isNext, &$isDone): void {
            if ($isNext) {
                [$isNext, $isDone] = [false, true];
                throw new \RuntimeException('It fails');
            }
        };
        // (it comes before the plugin's own)
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $arm, append: false);
        Event::on(Connection::class, Connection::EVENT_BEGIN_TRANSACTION, $fail);
        try {
            $slideout->save();
            $this->fail('It was saved');
        } catch (\RuntimeException $e) {
            $this->assertSame('It fails', $e->getMessage());
        } finally {
            Event::off(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, $arm);
            Event::off(Connection::class, Connection::EVENT_BEGIN_TRANSACTION, $fail);
        }
        $this->assertSame($before, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame($onPage, $this->shown($page, $on));

        $slideout->save();
        $form->save();
        $this->assertSame(['X (3)', ...array_slice($before, 1)], $this->shown($test->getVariantEntry(), $on));
        $this->assertSame($onPage, $this->shown($page, $on));
    }

    /** @return array<string, array{bool, string}> */
    public static function draftsOfATestedPage(): array
    {
        return [
            'the variant, deleted' => [false, 'deleted'],
            'someone\'s own, deleted' => [true, 'deleted'],
            'someone\'s own, published' => [true, 'published'],
            'someone\'s own, of another page now' => [true, 'moved'],
        ];
    }

    /**
     * A test is deleted for good, say, but drafts of its page stay. What they have inside their own blocks is still
     * linked with the page's, thanks to the plugin. Up to Craft 5.9.17, Craft deleted it as the outer one was saved
     * again then, and up to 5.9.23 it wrote what was changed into the page's own blocks
     *
     * @dataProvider draftsOfATestedPage
     * @group needs-slideouts
     */
    public function testADraftKeepsItsBlocksOnceItsTestIsGone(bool $isSomeonesOwn, string $end): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        $onPage = $this->shown($page, $on);
        $draftId = (int) ($isSomeonesOwn
            ? Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)
            : $test->getVariantEntry())->draftId;
        $read = fn(): Entry => Entry::find()->draftId($draftId)->siteId($page->siteId)->status(null)->one();
        $this->changeTwice($on, $read);
        match ($end) {
            'deleted' => $this->deleteForGood($test),
            'published' => $this->publishWinner($test),
            'moved' => $this->giveAnotherPage($test),
        };
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $this->assertFalse($drafts->isVariantDraft($draftId));
        $this->assertNotContains((int) $page->id, $drafts->pagesWithVariants());

        $form = EntryForm::of($read(), $this->admin);
        $form->open($matrix, 'X (2)')->type('X (3)')->save();
        $form->save();
        $this->assertSame(['X (3)', ...array_slice($onPage, 1)], $this->shown($read(), $on));

        $form = EntryForm::of($read(), $this->admin);
        $x = $form->open($matrix, 'X (3)');
        $x->open($inner, 'Y2')->type('Y2 (draft)')->save();
        $x->sort($inner, ['Y3', 'Y1', 'Y2 (draft)'])->save();
        $form->save();
        $changed = ['X (3)', '- Y3', '- Y1', '- Y2 (draft)', 'K'];
        $this->assertSame($changed, $this->shown($read(), $on));
        $this->assertSame($onPage, $this->shown($page, $on));
        Craft::$app->getDrafts()->applyDraft($read());
        RequestEnd::reach();
        $this->assertSame($changed, $this->shown($page, $on));
    }

    /** @return array<string, array{bool}> */
    public static function lastTests(): array
    {
        return ['still there' => [false], 'deleted for good before' => [true]];
    }

    /**
     * The same, once the plugin is uninstalled: nobody looks after those drafts any more
     *
     * @dataProvider lastTests
     * @group needs-slideouts
     */
    public function testADraftKeepsItsBlocksOnceThePluginIsUninstalled(bool $isTestGone): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
        $onPage = $this->shown($page, $on);
        $draftId = (int) $test->getVariantEntry()->draftId;
        $read = fn(): Entry => Entry::find()->draftId($draftId)->siteId($page->siteId)->status(null)->one();
        $this->changeTwice($on, $read);
        $ids = $this->idsIn($read(), $on);
        $isLinked = fn(): array => array_map(
            fn(?int $canonicalId) => $canonicalId !== null,
            array_values(array_replace(array_flip($ids), array_map(
                fn(?string $canonicalId) => $canonicalId === null ? null : (int) $canonicalId,
                (new Query())->select(['id', 'canonicalId'])->from('{{%elements}}')->where(['id' => $ids])->pairs()
            )))
        );
        // (from 5.10 on, Craft looks after them itself)
        $isSafe = version_compare(Craft::$app->getVersion(), '5.10', '>=');
        $this->assertSame([true, true, true, true, false], $isLinked());
        if ($isTestGone) {
            $this->deleteForGood($test);
        }

        // (undone at once: the suite can run against a database with other tests)
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            (fn() => $this->releaseBlocks())->call(new Install());
            $links = $isLinked();
        } finally {
            $transaction->rollBack();
        }
        $this->assertSame($isSafe ? [true, true, true, true, false] : [true, false, false, false, false], $links);

        if (!$isSafe) {
            NestedElements::unlinkInsideBlocks([(int) $read()->id]);
        }
        $variant = fn(string $title): array => [$title, ...array_slice($onPage, 1)];
        SwitchedOff::during(function () use ($read, $matrix, $on, $variant): void {
            $form = EntryForm::of($read(), $this->admin);
            $form->open($matrix, 'X (2)')->type('X (3)')->save();
            $form->save();
            $this->assertSame($variant('X (3)'), $this->shown($read(), $on));
            Craft::$app->getDrafts()->applyDraft($read());
            RequestEnd::reach();
        });
        $this->assertSame($variant('X (3)'), $this->shown($page, $on));
    }

    private function giveAnotherPage(Test $test): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test->status = Test::STATUS_DRAFT;
        $test->controlEntryId = (int) $this->makeVersionedPage(true)[0]->id;
        $test->setVariants([new Variant([
            'key' => Test::VARIANT_VARIANT, 'sortOrder' => 0, 'createDraft' => true, 'trafficShare' => 50,
        ])]);
        $this->assertTrue($tests->saveTest($test), json_encode($test->getErrors()));
    }

    private function deleteForGood(Test $test): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->deleteTest($test));
        $this->assertTrue($tests->hardDeleteTest($tests->getTestById((int) $test->id)));
    }

    /** @return array<string, array{bool}> */
    public static function editors(): array
    {
        return ['in a draft of their own' => [false], 'on the page itself' => [true]];
    }

    private function formFor(Entry $page, bool $isOnThePage): EntryForm
    {
        $entry = $isOnThePage ? $page : Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id);

        return EntryForm::of($entry, $this->admin);
    }

    /**
     * The page gets what someone has changed in its form, or in that of their own draft
     *
     * @param array<string, mixed> $fields See EntryForm::save()
     */
    private function apply(EntryForm $form, Entry $page, array $fields = []): void
    {
        $form->save($fields);
        $draft = Entry::find()->id($form->elementId)->drafts()->siteId($page->siteId)->status(null)->one();
        if ($draft !== null) {
            Craft::$app->getDrafts()->applyDraft($draft);
            RequestEnd::reach();
        }
    }

    /**
     * Someone changes a block of the tested page, and then others inside it, while a colleague changes one in there. For
     * Craft, those inside are the editor's from the second change on, and it undoes the colleague's. The plugin keeps
     * them copies of the page's: Craft would leave the editor's changes out then, as it has only recorded them in there
     *
     * @dataProvider editors
     * @group needs-slideouts
     */
    public function testWhatAnEditorAndAColleagueChangeInsideABlockIsOnThePage(bool $isOnThePage): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $ids = $this->idsIn($page, $on);
        $form = $this->formFor($page, $isOnThePage);
        $form->open($matrix, 'X')->type('X (1)')->save();
        $form->open($matrix, 'X (1)')->type('X (2)')->save();
        $change = function (string $title) use ($form, $matrix, $inner): void {
            $x = $form->open($matrix, 'X (2)');
            $x->open($inner, $title)->type("{$title} (editor)")->save();
            $x->save();
        };
        $change('Y1');
        Clock::nextSecond();
        $ys = array_map('strval', array_slice($ids, 1, 3));
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => $ys,
            'entries' => [$ys[2] => $item('Y3 (colleague)')],
        ])]);
        Clock::nextSecond();
        $change('Y2');
        $this->apply($form, $page);

        $expected = ['X (2)', '- Y1 (editor)', '- Y2 (editor)', '- Y3 (colleague)', 'K'];
        $this->assertSame($expected, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
        $this->assertSame($expected, $this->shown($test->getVariantEntry(), $on), 'The variant, which has none of its own');
    }

    /** @return array<string, array{bool, bool}> */
    public static function otherDrafts(): array
    {
        $drafts = [];
        foreach (self::editors() as $where => [$isOnThePage]) {
            $drafts += [$where => [$isOnThePage, false], "{$where}, its test deleted" => [$isOnThePage, true]];
        }

        return $drafts;
    }

    /**
     * Someone has changed a block of the tested page, and hasn't published or saved that, as a colleague corrects a card
     * inside it. From 5.5 to 5.12.5, Craft records that the card has another owner. Merged into the first one's copy of
     * the card, that made it the page's: visitors saw the card twice as soon as the first one opened the page again
     *
     * @dataProvider otherDrafts
     * @group needs-slideouts
     */
    public function testACardAColleagueCorrectsIsOnThePageOnce(bool $isOnThePage, bool $isTestGone): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        $form = EntryForm::of(
            $isOnThePage ? $page : Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id),
            $this->admin
        );
        foreach (['X' => 'X (1)', 'X (1)' => 'X (2)'] as $from => $to) {
            $form->open($matrix, $from)->type($to)->save();
        }
        if ($isTestGone) {
            $this->deleteForGood($test);
        }
        $colleagues = EntryForm::of($page, $this->anotherAdmin());
        $x = $colleagues->open($matrix, 'X');
        $x->open($inner, 'Y2')->type('Y2 (colleague)')->save();
        $x->save();
        $colleagues->save();
        $onPage = ['X', '- Y1', '- Y2 (colleague)', '- Y3', 'K'];
        $this->assertSame($onPage, $this->shown($page, $on));

        // (as Craft does it whenever a draft is opened that's older than its page)
        $read = fn(): Entry => Entry::find()->id($form->elementId)->drafts()->provisionalDrafts(null)
            ->siteId($page->siteId)->status(null)->one();
        $this->assertTrue(ElementHelper::isOutdated($read()));
        Craft::$app->getElements()->mergeCanonicalChanges($read());
        RequestEnd::reach();
        $this->assertSame($onPage, $this->shown($page, $on));
        $changed = ['X (2)', ...array_slice($onPage, 1)];
        $this->assertSame($changed, $this->shown($read(), $on));

        Craft::$app->getDrafts()->applyDraft($read());
        RequestEnd::reach();
        $this->assertSame($changed, $this->shown($page, $on));
    }

    /** @return array<string, array{bool, string, string[], bool}> */
    public static function changesByThemselves(): array
    {
        $changes = [
            'corrected' => ['- Y2 (corrected)', '- Y3'],
            'added' => ['- Y2', '- Y3', '- Y4'],
            'deleted' => ['- Y3'],
        ];
        $all = [];
        foreach (self::editors() as $where => [$isOnThePage]) {
            foreach ($changes as $change => $cards) {
                $all["{$where}, one {$change}"] = [$isOnThePage, $change, $cards, false];
            }
            $all["{$where}, one corrected in a required field"] = [$isOnThePage, 'corrected', $changes['corrected'], true];
        }

        return $all;
    }

    /**
     * R44-O-22: someone has changed a block of the tested page and a card in it, and hasn't published or saved that, as
     * a script corrects, adds or deletes another card in there by itself. Craft doesn't see that this changes the page.
     * So the draft wasn't given it, and undid it on the page
     *
     * @param string[] $cards The others in the block then
     * @param bool $isRequired There have to be blocks on the page. Craft 5.9.0 to 5.12.1 doesn't merge them then, in any
     *     draft (see RequiredBlocks)
     * @dataProvider changesByThemselves
     * @group needs-slideouts
     */
    public function testACardChangedByItselfIsStillOnThePageOnceADraftIsApplied(
        bool $isOnThePage,
        string $change,
        array $cards,
        bool $isRequired
    ): void {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        if ($isRequired) {
            $this->makeRequired($page, $matrix);
        }
        $form = $this->formFor($page, $isOnThePage);
        $form->open($matrix, 'X')->type('X (1)')->save();
        $form->open($matrix, 'X (1)')->type('X (2)')->save();
        $slideout = $form->open($matrix, 'X (2)');
        $slideout->open($inner, 'Y1')->type('Y1 (editor)')->save();
        $slideout->save();
        Clock::nextSecond();

        $x = $this->blocksOf($page, $matrix)[0];
        $y2 = $this->blocksOf($x, $inner)[1];
        match ($change) {
            'corrected' => $this->saveByItself($y2, ['title' => 'Y2 (corrected)']),
            'added' => $this->addByItself($x, $inner, $this->nestedMatrix($matrix)[2], 'Y4'),
            'deleted' => $this->assertTrue(Craft::$app->getElements()->deleteElement($y2)),
        };
        RequestEnd::reach();
        Clock::nextSecond();
        $this->assertSame(['X', '- Y1', ...$cards, 'K'], $this->shown($page, $on));

        $this->apply($form, $page);
        $expected = ['X (2)', '- Y1 (editor)', ...$cards, 'K'];
        $this->assertSame($expected, $this->shown($page, $on));
        $this->assertSame($expected, $this->shown($test->getVariantEntry(), $on), 'The variant, which has none of its own');
    }

    /**
     * R44-O-22: the same for a block that a script adds to the page itself. Someone changes another one in the page's
     * form, which shows them as they are, not as cards, and sends all that it has when it's saved
     *
     * @dataProvider editors
     * @group needs-slideouts
     */
    public function testABlockAddedByItselfIsStillOnThePageOnceADraftIsApplied(bool $isOnThePage): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
        $this->showAs(Matrix::VIEW_MODE_BLOCKS, $matrix);
        $form = $this->formFor($page, $isOnThePage);
        $uids = $form->blocks($matrix);
        $blocks = [$matrix => [
            'sortOrder' => array_values($uids),
            'entries' => ["uid:{$uids['X']}" => $group('X (editor)', null)],
        ]];
        $form->type(null, $blocks);
        Clock::nextSecond();
        $this->addByItself($page, $matrix, $this->nestedMatrix($matrix)[0], 'K2');
        Clock::nextSecond();

        $this->apply($form, $page, $blocks);
        $expected = ['X (editor)', '- Y1', '- Y2', '- Y3', 'K', 'K2'];
        $this->assertSame($expected, $this->shown($page, $on));
        $this->assertSame($expected, $this->shown($test->getVariantEntry(), $on), 'The variant, which has none of its own');
    }

    /**
     * And one that a script deletes by itself, but someone has changed in their draft: it stays, as they've changed it
     *
     * @dataProvider editors
     * @group needs-slideouts
     */
    public function testACardDeletedByItselfStaysIfSomeoneHasChangedIt(bool $isOnThePage): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'matrix' => $matrix, 'inner' => $inner] = $on;
        $form = $this->formFor($page, $isOnThePage);
        $slideout = $form->open($matrix, 'X')->type('X (editor)');
        $slideout->open($inner, 'Y3')->type('Y3 (editor)')->save();
        $slideout->save();
        Clock::nextSecond();
        $y3 = $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)[2];
        $this->assertTrue(Craft::$app->getElements()->deleteElement($y3));
        RequestEnd::reach();
        Clock::nextSecond();

        $this->apply($form, $page);
        $this->assertSame(['X (editor)', '- Y1', '- Y2', '- Y3 (editor)', 'K'], $this->shown($page, $on));
    }

    /** @return array<string, array{bool, bool, string}> */
    public static function blocksTakenOutAgain(): array
    {
        $all = [];
        foreach (self::editors() as $where => [$isOnThePage]) {
            foreach (['next to the block' => false, 'in the block' => true] as $place => $inX) {
                $all["{$where}, {$place}"] = [$isOnThePage, $inX, ''];
                $all["{$where}, {$place}, and a card is corrected"] = [$isOnThePage, $inX, 'card'];
            }
            // (one next to it is back then, as Craft merges the page itself)
            $all["{$where}, in the block, and the page is saved"] = [$isOnThePage, true, 'page'];
        }

        return $all;
    }

    /**
     * Someone has changed a block of the tested page. A colleague adds another one there, and the first one takes that
     * out of their draft, and goes on with their block. It isn't back on the page once the draft is, also not when the
     * plugin has something to merge into the draft first (R44-O-22)
     *
     * @dataProvider blocksTakenOutAgain
     * @group needs-slideouts
     */
    public function testABlockTakenOutOfADraftIsntBackOnThePage(bool $isOnThePage, bool $inX, string $change): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
        $form = $this->formFor($page, $isOnThePage);
        $slideout = $form->open($matrix, 'X');
        $slideout->open($inner, 'Y1')->type('Y1 (editor)')->save();
        $slideout->save();
        Clock::nextSecond();
        $this->addBlock($on, $page, 'New', $inX);
        $blocks = array_values(array_filter(['X', 'K', $inX ? null : 'New']));
        $this->saveBlocks($page, $matrix, $blocks, ['X' => $group('X (colleague)', null)]);
        RequestEnd::reach();
        Clock::nextSecond();

        // Opened again, the draft has it too
        $read = fn(): Entry => Entry::find()->id($form->elementId)->drafts()->provisionalDrafts(null)
            ->siteId($page->siteId)->status(null)->one();
        Craft::$app->getElements()->mergeCanonicalChanges($read());
        RequestEnd::reach();
        Clock::nextSecond();
        $this->assertContains($inX ? '- New' : 'New', $this->shown($read(), $on));
        $form = EntryForm::of($read(), $this->admin);
        $slideout = $form->open($matrix, 'X (colleague)')->type('X (editor)');
        $inX ? $slideout->remove($inner, 'New') : $form->remove($matrix, 'New');
        $slideout->save();
        Clock::nextSecond();
        [$y2, $k] = [$change === 'card' ? 'Y2 (corrected)' : 'Y2', $change === 'page' ? 'K (colleague)' : 'K'];
        if ($change === 'card') {
            $this->saveByItself($this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)[1], ['title' => $y2]);
        } elseif ($change === 'page') {
            $colleagues = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->saveBlocks($colleagues, $matrix, ['X (colleague)', 'K'], ['K' => $group($k, null)]);
            RequestEnd::reach();
        }
        Clock::nextSecond();

        $this->apply($form, $page);
        $this->assertSame(['X (editor)', '- Y1 (editor)', "- {$y2}", '- Y3', $k], $this->shown($page, $on));
    }

    /**
     * R44-O-22: and once a test has ended, when someone applies the variant's draft in Craft's editor, instead of
     * publishing it in the test. The page's saves don't reach it any more by then
     */
    public function testWhatChangedByItselfAfterATestIsStillOnThePageOnceItsVariantIsApplied(): void
    {
        $on = $this->testWithItsOwnGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'groupIn' => $groupIn] = $on;
        [$groupType, , $itemType] = $this->nestedMatrix($matrix);
        $draft = $test->getVariantEntry();
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, null));
        Clock::nextSecond();

        [, $y2, $y3] = $this->blocksOf($groupIn($page), $inner);
        $this->saveByItself($y2, ['title' => 'Y2 (corrected)']);
        $this->assertTrue(Craft::$app->getElements()->deleteElement($y3));
        $this->addByItself($groupIn($page), $inner, $itemType, 'Y4');
        $this->addByItself($page, $matrix, $groupType, 'K2');
        Clock::nextSecond();
        $this->assertSame(['X', '- Y1', '- Y2 (corrected)', '- Y4', 'K', 'K2'], $this->shown($page, $on));

        $draft = Entry::find()->draftId($draft->draftId)->siteId($page->siteId)->status(null)->one();
        Craft::$app->getDrafts()->applyDraft($draft);
        RequestEnd::reach();
        $this->assertSame(['X', '- Y1 (variant)', '- Y2 (corrected)', '- Y4', 'K', 'K2'], $this->shown($page, $on));
    }

    /**
     * Someone changes group X in its slideout in a draft of the page, twice: "X (1)", then "X (2)"
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @param \Closure(): Entry $read The draft
     */
    private function changeTwice(array $on, \Closure $read): void
    {
        foreach (['X' => 'X (1)', 'X (1)' => 'X (2)'] as $from => $to) {
            $form = EntryForm::of($read(), $this->admin);
            $form->open($on['matrix'], $from)->type($to)->save();
            $form->save();
        }
    }

    /**
     * Someone has opened a card of the page in a browser tab before the test was made, so the plugin has put nothing
     * into that form (OpenDraftForm). They've typed something and not saved it when a colleague corrects the card, and
     * hides it. Merging this into the variant, which shares the group they're in, leaves what isn't saved as it is. The
     * form sends the old title and status too. Once the draft had the new ones, that was a change, and the card was
     * back on the page
     *
     * @group needs-slideouts
     */
    public function testWhatSomeoneHasntSavedOnThePageIsLeftAlone(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $y2 = fn(): Entry => $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)[1];
        $tab = EntryForm::of($y2(), $this->admin)->type(null, [$text => 'typed']);
        Clock::nextSecond();

        $this->saveByItself($y2(), ['title' => 'Y2 (corrected)', 'enabled' => false]);
        Clock::nextSecond();
        $tab->save([$text => 'typed']);
        $shown = ['X', '- Y1', '- Y2 (corrected): typed (hidden)', '- Y3', 'K'];
        $this->assertSame($shown, $this->shown($page, $on));
        $this->assertSame($shown, $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R44-O-15: the variant has its own text in a block, and its own copy of each entry in it (CKEditor). One that the
     * page then took out of its text was deleted in the variant's as well, and gone for good a month later: from the
     * running variant, or from the page once published
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryInTheVariantsTextInABlockStaysWhenThePageRemovesIt(): void
    {
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'typeText' => $typeText] = $this->testWithItsOwnRichText();
        $typeText($page, 'Text', false);
        $this->assertSame('Text: C1', $this->textOf($groupIn($page), $field));
        $this->assertSame('Variant: C1, C2', $this->textOf($groupIn($test->getVariantEntry()), $field));
        $this->publishWinner($test);
        $this->assertSame('Variant: C1, C2', $this->textOf($groupIn($page), $field));
    }

    /**
     * R44-O-16: an editor changes the title of a block in its slideout, twice. The block also has a text with entries in
     * it (CKEditor). The second time, Craft copied those too, and had the text refer to the copies. That counted as a
     * change of the variant's, in every language: the text no longer followed the page's, and publishing the variant
     * put the old one back
     *
     * @dataProvider languages
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testATextInABlockFollowsThePageUntilTheVariantChangesIt(int $languages): void
    {
        $this->needsSlideoutsInCopies();
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle, 'typeText' => $typeText] = $this->testWithARichText($languages);
        $onEachSite = fn(Entry $owner): array => Entry::find()->id($owner->id)->siteId('*')->status(null)->drafts(null)->all();
        $texts = fn(Entry $owner): array => array_map(fn(Entry $there) => $this->textOf($groupIn($there), $field), $onEachSite($owner));
        $retitle($test->getVariantEntry(), 'X (draft)');
        $retitle($test->getVariantEntry(), 'X (variant)');

        $pages = $onEachSite($page);
        foreach ($pages as $there) {
            $typeText($there, 'Later');
        }
        $later = array_fill(0, count($pages), 'Later: C1, C2');
        $this->assertSame($later, $texts($page));
        $this->assertSame($later, $texts($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame('X (variant)', $groupIn($page)->title);
        $this->assertSame($later, $texts($page));
    }

    /**
     * R44-O-16, before Craft 5.9.7, which gave a variant its own copy of every block that the page got during the test:
     * the same without anyone opening that block in the variant
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testATextInABlockThePageGetsDuringTheTestFollowsThePage(): void
    {
        $this->needsSlideoutsInCopies();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group, 'field' => $field, 'groupIn' => $groupIn] = $this->testWithARichText();
        $newText = fn(Entry $owner): string => $this->textOf($this->blocksOf($owner, $matrix)[2], $field);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        // (as someone duplicates a block)
        Craft::$app->getElements()->duplicateElement($groupIn($page), ['title' => 'N', 'sortOrder' => 3]);
        $this->saveAs($page, ['title' => 'With N']);
        RequestEnd::reach();
        $this->assertSame(['X', 'K (variant)', 'N'], $this->blockTitles($test->getVariantEntry(), $matrix));
        $this->assertSame('Text: C1, C2', $newText($test->getVariantEntry()));

        Clock::nextSecond();
        $n = $this->blocksOf($page, $matrix)[2];
        $html = str_replace('Text', 'Later', $n->getFieldValue($field->handle)->getRawContent());
        $this->saveAs($n, ['fieldValues' => [$field->handle => $html]]);
        RequestEnd::reach();
        $this->assertSame('Later: C1, C2', $newText($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame('Later: C1, C2', $newText($page));
    }

    /**
     * What's new in a text that was changed in the slideout is the variant's own, with what's new in the block: Craft
     * deletes the slideout's draft once it's saved, and all that belongs to it
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testEntriesThatAreNewInTheVariantsTextsStayThere(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'field' => $field, 'groupIn' => $groupIn, 'typeText' => $typeText] = $this->testWithARichText();
        $itemType = $this->nestedMatrix($matrix)[2];
        $this->giveText($itemType);
        $typeText($test->getVariantEntry(), 'Variant');

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $slideout = $form->open($matrix, 'X')->type(null);
        $draft = Entry::find()->id($slideout->elementId)->provisionalDrafts()->status(null)->one();
        $html = $draft->getFieldValue($field->handle)->getRawContent() . $this->newInText($draft, $field, 'C3');
        $this->addByItself($draft, $inner, $itemType, 'Y4');
        $y4 = $this->blocksOf($draft, $inner)[3];
        $itsHtml = '<p>Text</p>' . $this->newInText($y4, $field, 'D');
        $this->saveAs($this->blocksOf($draft, $inner)[3], ['fieldValues' => [$field->handle => $itsHtml]]);
        $slideout->type(null, [$field->handle => $html, $inner => '*'])->save([$field->handle => $html]);
        $form->save();
        $texts = fn(Entry $owner): array => [
            $this->textOf($groupIn($owner), $field),
            $this->textOf($this->blocksOf($groupIn($owner), $inner)[3], $field),
        ];
        $this->assertSame(['Variant: C1, C2, C3', 'Text: D'], $texts($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame(['Variant: C1, C2, C3', 'Text: D'], $texts($page));
    }

    /** @return array<string, array{bool}> */
    public static function waysToEnd(): array
    {
        return ['it fails' => [true], 'there is more to do in the same transaction' => [false]];
    }

    /**
     * While Craft copies a block for the variant, the entries in its text are passed off as the copy's (R44-O-16). Not
     * any longer than that: one that's taken out of the page's text is deleted, as it's the page's
     *
     * @dataProvider waysToEnd
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testThePagesEntriesAreItsOwnOnceABlockHasBeenCopied(bool $isFailing): void
    {
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn] = $this->testWithARichText();
        $copy = fn() => ABTestCraft::getInstance()->variantBlocks
            ->giveCopy((int) $groupIn($page)->id, (int) $test->getVariantEntry()->id);
        $html = $groupIn($page)->getFieldValue($field->handle)->getRawContent();
        preg_match_all('/data-entry-id="(\d+)"/', $html, $ids);
        $takeOutC2 = fn() => $this->saveAs($groupIn($page), ['fieldValues' => [
            $field->handle => strstr($html, '</craft-entry>', true) . '</craft-entry>',
        ]]);
        if ($isFailing) {
            $fail = fn() => throw new \RuntimeException('It fails');
            Event::on(Element::class, Element::EVENT_AFTER_PROPAGATE, $fail);
            try {
                $copy();
                $this->fail('It has been copied');
            } catch (\RuntimeException $e) {
                $this->assertSame('It fails', $e->getMessage());
            } finally {
                Event::off(Element::class, Element::EVENT_AFTER_PROPAGATE, $fail);
            }
            $takeOutC2();
        } else {
            Craft::$app->getDb()->transaction(function () use ($copy, $takeOutC2): void {
                $copy();
                $takeOutC2();
            });
        }
        $this->assertSame('Text: C1', $this->textOf($groupIn($page), $field));
        $this->assertTrue(Entry::find()->id((int) $ids[1][1])->status(null)->trashed()->exists());
    }

    /**
     * An editor has changed a text in the variant, but not saved the slideout yet when the page takes an entry out of
     * its own. Once the slideout is saved, the variant has that entry, not one that's deleted
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryInATextThatIsntSavedYetStaysWhenThePageRemovesIt(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle, 'typeText' => $typeText] = $this->testWithARichText();
        $retitle($test->getVariantEntry(), 'X (variant)');
        $typeText($test->getVariantEntry(), 'Variant', isSaved: false);
        $typeText($page, 'Text', false);
        $this->assertSame('Text: C1', $this->textOf($groupIn($test->getVariantEntry()), $field));

        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X (variant)')->save();
        $form->save();
        $this->assertSame('Variant: C1, C2', $this->textOf($groupIn($test->getVariantEntry()), $field));
        $this->publishWinner($test);
        $this->assertSame('Variant: C1, C2', $this->textOf($groupIn($page), $field));
    }

    /**
     * Two variants have changed the same text, and saved the block more than once: each has its own copy of the entries
     * in it. What's changed in one of them later is in that variant only, whatever becomes of the page's
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryInTheVariantsOwnTextIsItsOwn(): void
    {
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle, 'typeText' => $typeText, 'retitleEntry' => $retitleEntry] = $this->testWithARichText(1, 2);
        $this->saveAs($page, ['title' => 'With a text']);
        RequestEnd::reach();
        Clock::nextSecond();
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
        $keys = array_map(fn($variant) => $variant->key, $test->getVariants());
        foreach ($keys as $key) {
            $typeText($test->getVariantEntry($key), $key);
            $retitle($test->getVariantEntry($key), "X ({$key})");
        }
        $typeText($page, 'Text', false);
        $retitleEntry($test->getVariantEntry($keys[0]), 'C2', 'C2 (changed)');
        $texts = fn(): array => array_map(
            fn(Entry $owner) => $this->textOf($groupIn($owner), $field),
            [$page, $test->getVariantEntry($keys[0]), $test->getVariantEntry($keys[1])]
        );
        $theirs = ["{$keys[0]}: C1, C2 (changed)", "{$keys[1]}: C1, C2"];
        $this->assertSame(['Text: C1', ...$theirs], $texts());
        $this->revertTo($revision);
        $this->assertSame(['Text: C1, C2', ...$theirs], $texts());
    }

    /**
     * The page deletes a block that two variants have changed. Both keep it, and at first they share the entries in its
     * text. Once the block has been saved in both again, what's changed in one of them isn't in the other
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testEachVariantHasItsOwnEntriesInABlockThePageHasDeleted(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle, 'retitleEntry' => $retitleEntry] = $this->testWithARichText(1, 2);
        $keys = array_map(fn($variant) => $variant->key, $test->getVariants());
        foreach (['draft', 'variant'] as $title) {
            foreach ($keys as $key) {
                $retitle($test->getVariantEntry($key), "X ({$title} {$key})");
            }
            if ($title === 'draft') {
                $this->saveBlocks($page, $matrix, ['K']);
            }
        }
        $texts = fn(): array => array_map(
            fn(string $key) => $this->textOf($groupIn($test->getVariantEntry($key)), $field),
            $keys
        );
        $retitleEntry($test->getVariantEntry($keys[0]), 'C1', 'C1 (changed)');
        $this->assertSame(['Text: C1 (changed), C2', 'Text: C1, C2'], $texts());
        $retitleEntry($test->getVariantEntry($keys[1]), 'C2', 'C2 (changed)');
        $this->assertSame(['Text: C1 (changed), C2', 'Text: C1, C2 (changed)'], $texts());
    }

    /**
     * An entry in a text that nobody has changed in the variant can be changed there, after the block has been saved
     * more than once. (Up to Craft 5.8.15, only if the variant has its own copy of it)
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryInATextCanBeChangedInTheVariant(): void
    {
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle, 'retitleEntry' => $retitleEntry] = $this->testWithARichText();
        $retitle($test->getVariantEntry(), 'X (draft)');
        $retitle($test->getVariantEntry(), 'X (variant)');
        $retitleEntry($test->getVariantEntry(), 'C2', 'C2 (variant)');
        $this->assertSame('Text: C1, C2', $this->textOf($groupIn($page), $field));
        $this->assertSame('Text: C1, C2 (variant)', $this->textOf($groupIn($test->getVariantEntry()), $field));
        $this->publishWinner($test);
        $this->assertSame('Text: C1, C2 (variant)', $this->textOf($groupIn($page), $field));
    }

    /**
     * A card in the group X has a text with entries in it. The variant has changed X's title, twice: from the second
     * time on, it has its own copy of the card, which nobody has changed. When X is deleted from the page, the variant
     * keeps its own with all that's in it
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testATextFurtherInKeepsItsEntriesWhenThePageDeletesTheBlock(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'groupIn' => $groupIn, 'retitle' => $retitle] = $this->testWithARichText();
        $field = $this->giveText($this->nestedMatrix($matrix)[2]);
        $card = fn(Entry $owner): Entry => $this->blocksOf($groupIn($owner), $inner)[0];
        $html = '<p>Card</p>' . $this->newInText($card($page), $field, 'D1') . $this->newInText($card($page), $field, 'D2');
        $this->saveByItself($card($page), ['fieldValues' => [$field->handle => $html]]);
        $retitle($test->getVariantEntry(), 'X (draft)');
        $retitle($test->getVariantEntry(), 'X (variant)');
        $this->saveBlocks($page, $matrix, ['K']);

        $texts = fn(Entry $owner): array => array_map(
            fn(Entry $block) => $this->textOf($block, $field),
            [$groupIn($owner), $card($owner)]
        );
        $this->assertSame(['Text: C1, C2', 'Card: D1, D2'], $texts($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame(['Text: C1, C2', 'Card: D1, D2'], $texts($page));
    }

    /**
     * R44-O-17: each language has its own text in the block X, with entries in it. The variant has changed an entry in
     * one of them, and changes one in the other. While Craft saves the block, CKEditor saves it again. From then on,
     * before 5.10, Craft took the variant's own entry for a change to the page's: that got its content, and belonged to
     * the variant
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testEntriesInTheTextOfEachLanguageStayInTheVariant(): void
    {
        $this->needsSlideoutsInCopies();
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'retitleEntry' => $retitleEntry] = $this->testWithARichText(2);
        $onEachSite = fn(Entry $owner): array => Entry::find()->id($owner->id)->siteId('*')->status(null)->drafts(null)->all();
        $texts = fn(Entry $owner): array => array_map(fn(Entry $there) => $this->textOf($groupIn($there), $field), $onEachSite($owner));
        foreach (['C1', 'C2'] as $title) {
            foreach ($onEachSite($test->getVariantEntry()) as $there) {
                $retitleEntry($there, $title, "{$title} (variant)");
            }
        }
        $this->assertSame(array_fill(0, 2, 'Text: C1, C2'), $texts($page));
        $variant = array_fill(0, 2, 'Text: C1 (variant), C2 (variant)');
        $this->assertSame($variant, $texts($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame($variant, $texts($page));
    }

    /**
     * R44-O-23: a language is added during a test. CKEditor starts a block's text there with copies of its entries, in
     * the page and in the variant, and as it puts them into the text, Craft records that as changed. So the variant,
     * which has only changed the block's title, kept the text as it was, and publishing it undid the page's translation
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     * @dataProvider whenItIsTranslated
     */
    public function testATextInALanguageAddedDuringATestFollowsThePage(bool $isBeforeTheVariant): void
    {
        $on = $this->testWithARichText();
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle, 'typeText' => $typeText] = $on;
        $retitle($test->getVariantEntry(), 'X (variant)');
        $translate = function (Entry $other) use ($page, $typeText): void {
            $typeText($other, 'Translated');
            RequestEnd::reach();
            Clock::nextSecond();
            $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Edited']);
            RequestEnd::reach();
        };
        $other = $this->addLanguage($page, $isBeforeTheVariant ? $translate : null);
        $isBeforeTheVariant || $translate($other);
        $translated = $this->textOf($groupIn($other), $field);
        $this->assertStringStartsWith('Translated: ', $translated);
        $variant = Entry::find()->id($test->getVariantEntry()->id)->drafts()->siteId($other->siteId)->status(null)->one();
        $this->assertSame($translated, $this->textOf($groupIn($variant), $field));
        $entryIds = fn(Entry $owner): array => Entry::find()->ownerId($groupIn($owner)->id)->fieldId($field->id)
            ->siteId($other->siteId)->status(null)->orderBy('elements.id')->ids();
        $this->assertSame($entryIds($other), $entryIds($variant));

        $this->publishWinner($test);
        $this->assertSame('X (variant)', $groupIn($page)->title);
        $this->assertSame('Text: C1, C2', $this->textOf($groupIn($page), $field));
        $this->assertSame($translated, $this->textOf($groupIn($other), $field));
    }

    /**
     * The same if the variant has changed the text, and put an entry in it
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testATextTheVariantHasChangedFollowsThePageInALanguageAddedLater(): void
    {
        $on = $this->testWithARichText();
        ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'retitle' => $retitle] = $on;
        $this->saveAs($groupIn($page), ['fieldValues' => [$field->handle => '<p>Text</p>']]);
        RequestEnd::reach();
        Clock::nextSecond();
        $retitle($test->getVariantEntry(), 'X (variant)');
        $x = $groupIn($test->getVariantEntry());
        $this->saveAs($x, ['fieldValues' => [$field->handle => '<p>Variant</p>' . $this->newInText($x, $field, 'V1')]]);
        RequestEnd::reach();
        Clock::nextSecond();
        $variantId = (int) $test->getVariantEntry()->id;

        $other = $this->addLanguage($page);
        $textIn = fn(int $id): string => $this->textOf(
            $groupIn(Entry::find()->id($id)->drafts(null)->siteId($other->siteId)->status(null)->one()),
            $field
        );
        $this->assertSame(['Text: ', 'Text: '], [$textIn((int) $page->id), $textIn($variantId)]);
        $on['typeText']($other, 'Translated');
        RequestEnd::reach();
        $this->assertSame('Translated: ', $textIn($variantId));

        $this->publishWinner($test);
        $this->assertSame('Variant: V1', $this->textOf($groupIn($page), $field));
        $this->assertSame('Translated: ', $textIn((int) $page->id));
    }

    /** @return array<string, array{bool}> */
    public static function whenItIsTranslated(): array
    {
        return ['once all have the language' => [false], 'before the variant has it' => [true]];
    }

    /**
     * Someone has changed a block in their own draft of the page, twice, and a colleague deletes it from the page. Once
     * the draft is saved, the block is back, with the entries in its text: nobody but Craft looks after those, and it
     * does if the draft has its own copies
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testATextInSomeonesOwnDraftKeepsItsEntries(): void
    {
        ['page' => $page, 'matrix' => $matrix, 'field' => $field, 'groupIn' => $groupIn] = $this->testWithARichText();
        $form = EntryForm::of($page, $this->anotherAdmin());
        $form->open($matrix, 'X')->type('X (draft)')->save();
        $form->open($matrix, 'X (draft)')->type('X (changed)')->save();
        $this->saveBlocks($page, $matrix, ['K']);
        RequestEnd::reach();
        $form->save();
        $this->assertSame('X (changed)', $groupIn($page)->title);
        $this->assertSame('Text: C1, C2', $this->textOf($groupIn($page), $field));
    }

    /** @return array<string, array{bool}> */
    public static function whoseLines(): array
    {
        return ['the page\'s' => [false], 'the variant\'s own' => [true]];
    }

    /** @return array<string, array{string|null, string, int}> */
    public static function slideoutsLeftOpen(): array
    {
        return [
            'the page\'s block, one language' => [null, '', 1],
            'the page\'s block, two languages' => [null, '', 2],
            'the page\'s block, typed in before' => [null, 'open', 1],
            'the variant\'s own, one language' => ['Y1', '', 1],
            'the variant\'s own, two languages' => ['Y1', '', 2],
            'the variant\'s own, typed in before' => ['Y1', 'open', 1],
            'the variant\'s own, typed in the page\'s before' => ['Y2', 'open', 1],
            'the variant\'s own, closed without saving' => ['Y1', 'closed', 2],
            'the variant\'s own, the page\'s typed in and closed' => ['Y2', 'closed', 1],
        ];
    }
}
