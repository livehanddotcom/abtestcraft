<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\ContentBlock;
use craft\elements\Entry;
use craft\events\ModelEvent;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\TestRulesService;
use livehand\abtestcraft\services\VariantDraftsService;
use livehand\abtestcraft\services\VariantRepairsService;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\EntryForm;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\SwitchedOff;
use livehand\abtestcraft\tests\Support\TestedPages;
use yii\base\Event;
use yii\db\Expression;
use yii\queue\PushEvent;
use yii\queue\Queue;

/**
 * What Craft 5.5 to 5.12.5 and ABTestCraft 1.11.0 and earlier did to blocks of tested pages and their variants, and
 * its repair
 *
 * @group variant-drafts
 */
class VariantRepairsIntegrationTest extends Unit
{
    use TestedPages {
        _before as private setUpTestedPages;
    }

    protected function _before(): void
    {
        $this->setUpTestedPages();
        // (on a site with many tests, looking at the others' pages would leave these to jobs)
        $repairs = ABTestCraft::getInstance()->variantRepairs;
        $before = $repairs->secondsToLook;
        $repairs->secondsToLook = 600.0;
        $this->undo[] = fn() => $repairs->secondsToLook = $before;
        $this->beforeTheUpdate();
    }

    /**
     * R43-1: what 1.11.0 and earlier left behind is repaired: a block on the page twice, or (from the page's next save
     * on) gone from the variant, and from the page once that was published
     */
    public function testWhatOlderVersionsDidToAVariantsBlockIsRepaired(): void
    {
        $plugin = ABTestCraft::getInstance();
        $cases = [['twice', 'check'], ['twice', 'check, ended'], ['twice', 'publish'], ['gone', 'save'], ['gone', 'publish']];
        $pageCache = $plugin->get('pageCache');
        try {
            foreach ($cases as [$state, $when]) {
                $clears = new class extends PageCacheService {
                    public array $cleared = [];

                    public array $refreshed = [];

                    public function clearTestPages(Test $test): void
                    {
                        $this->cleared[] = (int) $test->id;
                    }

                    public function refreshPagesShowing(int $entryId): void
                    {
                        $this->refreshed[] = $entryId;
                    }
                };
                ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
                $this->giveTheVariantItsOwnBlock($on);
                if ($when === 'check, ended') {
                    $this->assertTrue($plugin->tests->completeTest($test, Test::VARIANT_CONTROL));
                }
                $titles = fn(Entry $owner): array => array_map(
                    fn(Entry $block) => [$block->title, $this->blockTitles($block, $inner)],
                    $this->blocksOf($owner, $matrix)
                );
                $onPage = [['X', ['Y1', 'Y2', 'Y3']], ['K', []]];
                $inVariant = [['X', ['Y1 (variant)', 'Y2', 'Y3']], ['K', []]];
                $x = $this->blocksOf($page, $matrix)[0];
                $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[0];
                if ($state === 'twice') {
                    $this->putOnPageAsOlderVersionsDid($copy, $page);
                    $this->putOnPageAsOlderVersionsDid($this->blocksOf($copy, $inner)[0], $x);
                    $this->assertContains(['X', ['Y1', 'Y1 (variant)', 'Y2', 'Y3']], $titles($page));
                    $this->assertCount(3, $titles($page));
                } else {
                    $this->putOnPageAsOlderVersionsDid($copy, $page);
                    $this->assertTrue(Craft::$app->getElements()->deleteElement($copy));
                    $this->assertSame([['K', []]], $titles($test->getVariantEntry()));
                }

                if ($when === 'save') {
                    $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->one(), ['title' => 'Later']);
                } elseif ($when !== 'publish') {
                    // (this page's variant only, and only once)
                    $other = $this->testOnAPageWithAGroup();
                    $this->giveTheVariantItsOwnBlock($other);
                    $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
                    // (nor just switched back on: then the check itself does it, from the console at once)
                    $plugin->state->set(PageCacheService::SWITCHED_OFF_KEY, '');
                    $jobs = $this->jobsOf(fn() => $plugin->rules->tick());
                    $this->assertArrayHasKey((int) $page->id, $jobs);
                    $this->assertArrayNotHasKey((int) $other['page']->id, $jobs);
                    $plugin->set('pageCache', $clears);
                    $jobs[(int) $page->id]->execute(Craft::$app->getQueue());
                    $plugin->set('pageCache', $pageCache);
                    // (the page showed it twice, and it wasn't saved, which is what a page cache goes by; other pages
                    // may show it too, R44-J-B)
                    $this->assertContains((int) $test->id, $clears->cleared);
                    $this->assertSame([(int) $page->id], $clears->refreshed);
                    $this->assertSame($onPage, $titles($page));
                    $this->putOnPageAsOlderVersionsDid($this->blocksOf($test->getVariantEntry(), $matrix)[0], $page);
                    $this->assertSame([], $this->jobsOf(fn() => $plugin->rules->tick()), 'Not looked for again');
                    $plugin->variantDrafts->catchUpWithPage((int) $page->id);
                }
                if ($when !== 'publish') {
                    $this->assertSame($onPage, $titles($page), "The page ($state, $when)");
                    $this->assertSame($inVariant, $titles($test->getVariantEntry()), "The variant ($state, $when)");
                }
                Clock::nextSecond();
                if ($when === 'check, ended') {
                    $this->assertTrue($plugin->variantDrafts->publish($test));
                    RequestEnd::reach();
                } else {
                    $this->publishWinner($test);
                }
                $this->assertSame($inVariant, $titles($page), "Published ($state, $when)");
            }
        } finally {
            $plugin->set('pageCache', $pageCache);
        }
    }

    /**
     * R43-1: not once someone has given the variant the block again: it would have it twice. Nor a block the page's
     * editor removed since. Another block is no reason, though (R44-D-x17)
     */
    public function testABlockOlderVersionsTookFromTheVariantStaysAwayWhenItWasReplaced(): void
    {
        foreach (['added to the variant', 'another added', 'removed from the page'] as $since) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
            $this->putOnPageAsOlderVersionsDid($copy, $page);
            $this->assertTrue(Craft::$app->getElements()->deleteElement($copy));
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            if ($since !== 'removed from the page') {
                [$title, $expected] = $since === 'another added'
                    ? ['Another', ['X', 'K (variant)', 'Another']]
                    : ['K (Variant)', ['X', 'K (Variant)']];
                $this->addBlock($on, $test->getVariantEntry(), $title);
                $this->saveAs($page, ['title' => 'Later']);
                $this->assertSame($expected, $this->blockTitles($test->getVariantEntry(), $matrix));
                $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
            } else {
                $this->saveBlocks($page, $matrix, ['X']);
                $this->assertSame(['X'], $this->blockTitles($test->getVariantEntry(), $matrix));
                $this->assertSame(['X'], $this->blockTitles($page, $matrix));
            }
        }
    }

    /**
     * R43-1: a page saved without a change while it had the block twice gave the variant both. The variant has it once
     * again too, unless someone has made something else of the second one since.
     */
    public function testABlockOlderVersionsGaveTheVariantTwiceIsInItOnce(): void
    {
        foreach (['twice', 'edited since', 'edited since, other gone'] as $case) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup();
            Clock::nextSecond();
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
            $this->putOnPageAsOlderVersionsDid($copy, $page);
            $this->giveCopyAsCraftDid($copy, $test->getVariantEntry());
            $this->assertSame(['X', 'K', 'K (variant)'], $this->blockTitles($page, $matrix));
            $this->assertSame(['X', 'K (variant)', 'K (variant)'], $this->blockTitles($test->getVariantEntry(), $matrix));
            Clock::nextSecond();
            if ($case !== 'twice') {
                $second = array_values(array_filter(
                    $this->blocksOf($test->getVariantEntry(), $matrix),
                    fn(Entry $block) => $block->getCanonicalId() === $copy->id
                ))[0];
                $this->saveAs($second, ['title' => 'Something else']);
            }
            if ($case === 'edited since, other gone') {
                $this->assertTrue(Craft::$app->getElements()->deleteElement($copy));
            }

            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->saveAs($page, ['title' => 'Later']);
            $expected = match ($case) {
                'twice' => ['X', 'K (variant)'],
                'edited since' => ['X', 'K (variant)', 'Something else'],
                default => ['X', 'Something else'],
            };
            $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix), $case);
            $this->assertSame($expected, $this->blockTitles($test->getVariantEntry(), $matrix), $case);
            Clock::nextSecond();
            $this->publishWinner($test);
            $this->assertSame($expected, $this->blockTitles($page, $matrix), "Published: $case");
        }
    }

    /**
     * R43-1: with several variants, the others got that copy too, with the page's blocks. It goes back to the variant
     * it was taken from, whichever is looked at first
     */
    public function testABlockOlderVersionsTookGoesBackToItsOwnVariant(): void
    {
        foreach ([0, 1] as $whose) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup(2);
            $variants = fn(): array => array_map(
                fn(string $key) => ABTestCraft::getInstance()->tests->getTestById((int) $test->id)->getVariantEntry($key),
                ['variant', 'variant2']
            );
            $this->saveBlocks($variants()[$whose], $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $copy = $this->blocksOf($variants()[$whose], $matrix)[1];
            foreach ([$page, $variants()[1 - $whose]] as $alsoIn) {
                $this->putOnPageAsOlderVersionsDid($copy, $alsoIn);
            }
            Db::update('{{%entries}}', ['primaryOwnerId' => $page->id], ['id' => $copy->id], updateTimestamp: false);
            $this->assertCount(3, $this->blocksOf($variants()[1 - $whose], $matrix));

            $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->one(), ['title' => 'Later']);
            $titles = [['X', 'K'], ['X', 'K']];
            $titles[$whose] = ['X', 'K (variant)'];
            $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
            $this->assertSame($titles, array_map(fn(Entry $draft) => $this->blockTitles($draft, $matrix), $variants()));
        }
    }

    /**
     * R43-1: an editor saw the block twice, and has deleted one of the two, or corrected it, but not saved that yet when
     * it's repaired. Saving it afterwards does what it would have done to a page that had it once.
     */
    public function testWhatAnEditorHadntSavedDoesntTakeARepairedBlockOffThePage(): void
    {
        $cases = [
            'title only' => ['X', 'K'],
            "the page's deleted" => ['X', 'K'],
            "the page's deleted, a copy left" => ['X', 'K'],
            "the variant's deleted" => ['X', 'K'],
            "the page's corrected" => ['X', 'K, corrected'],
            // (nobody can tell which of the two they meant)
            "the variant's corrected" => ['X', 'K', 'K, corrected'],
            "a card added in the variant's" => ['X', 'K', 'K (variant)'],
        ];
        foreach ($cases as $edit => $expected) {
            $on = $this->testOnAPageWithAGroup(2);
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
            $variant = fn(string $key): Entry => ABTestCraft::getInstance()->tests->getTestById((int) $test->id)->getVariantEntry($key);
            $this->saveBlocks($variant('variant'), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $this->saveBlocks($variant('variant2'), $matrix, ['X']);
            $copy = $this->blocksOf($variant('variant'), $matrix)[1];
            foreach ([$variant('variant2'), $page] as $alsoIn) {
                $this->putOnPageAsOlderVersionsDid($copy, $alsoIn);
            }
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $block = $this->blocksOf($page, $matrix)[1];

            $own = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, provisional: true);
            $this->assertSame(['X', 'K', 'K (variant)'], $this->blockTitles($own, $matrix));
            // (a card that's deleted in an editor's own draft is only taken out of that)
            $takeOut = fn(Entry $deleted) => Db::delete('{{%elements_owners}}', [
                'elementId' => $deleted->id,
                'ownerId' => $own->id,
            ]);
            if ($edit === 'title only') {
                $this->saveAs($own, ['title' => 'Later']);
            } elseif ($edit === "the variant's deleted") {
                $takeOut($copy);
                $this->recordAsChanged($own, $matrix);
            } elseif ($edit === "the page's corrected") {
                $this->saveBlocks($own, $matrix, ['X', 'K', 'K (variant)'], ['K' => $group('K, corrected', null)]);
            } elseif ($edit === "the variant's corrected") {
                $corrected = ['K (variant)' => $group('K, corrected', null)];
                $this->saveBlocks($own, $matrix, ['X', 'K', 'K (variant)'], $corrected);
            } elseif ($edit === "a card added in the variant's") {
                // (up to Craft 5.9.6, only the card itself tells that this one was changed)
                $ownCopy = $this->giveCopyAsCraftDid($this->blocksOf($own, $matrix)[2], $own);
                $takeOut($copy);
                $itemOnPage = $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)[0];
                $card = new Entry([
                    'fieldId' => $itemOnPage->fieldId,
                    'typeId' => $itemOnPage->typeId,
                    'siteId' => $page->siteId,
                ]);
                $card->setOwner($ownCopy);
                $this->saveAs($card, ['title' => 'Added']);
                $this->recordAsChanged($own, $matrix);
                Db::delete('{{%changedfields}}', ['elementId' => $ownCopy->id]);
            } else {
                $takeOut($block);
                $this->recordAsChanged($own, $matrix);
                if ($edit === "the page's deleted, a copy left") {
                    $takeOut($copy);
                    $this->giveCopyAsCraftDid($copy, $own);
                }
                $this->assertSame(['X', 'K (variant)'], $this->blockTitles($own, $matrix));
            }

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix), "Repaired ($edit)");
            $this->assertSame($expected, $this->blockTitles($own, $matrix), "Not saved yet ($edit)");
            $this->saveEditorsDraft($own);
            $this->assertSame($expected, $this->blockTitles($page, $matrix), "Saved ($edit)");
            $new = array_slice($expected, 2);
            $this->assertSame(['X', 'K (variant)', ...$new], $this->blockTitles($variant('variant'), $matrix), $edit);
            $this->assertSame(['X', ...$new], $this->blockTitles($variant('variant2'), $matrix), "Without it ($edit)");
            if ($edit === "a card added in the variant's") {
                $this->assertSame(['Added'], $this->blockTitles($this->blocksOf($page, $matrix)[2], $inner));
                $this->assertSame([], $this->blockTitles($this->blocksOf($variant('variant'), $matrix)[1], $inner));
            }
        }
    }

    /**
     * R43-1: a block added to the page since isn't one given to the variant
     */
    public function testABlockOlderVersionsTookFromTheVariantIsBackAlthoughThePageGotAnother(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
        $this->putOnPageAsOlderVersionsDid($copy, $page);
        $this->assertTrue(Craft::$app->getElements()->deleteElement($copy));
        Clock::nextSecond();
        SwitchedOff::during(fn() => $this->addBlock(
            $on,
            Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(),
            'New'
        ));
        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame(['X', 'K (variant)', 'New'], $this->blockTitles($test->getVariantEntry(), $matrix));
        $this->assertSame(['X', 'K', 'New'], $this->blockTitles($page, $matrix));
    }

    /**
     * R43-1: they're back where they would be if nothing had happened to them, whatever was saved without them since
     */
    public function testBlocksOlderVersionsTookAreBackInTheirPlaces(): void
    {
        $elements = Craft::$app->getElements();
        // What the page is saved with; and whether the variant is saved after that, as it is: its blocks are numbered
        // anew then, without the lost ones
        $cases = [
            'removed from the page' => [['K', 'L', 'M'], false],
            'added to the page' => [['new', 'X', 'K', 'L', 'M'], false],
            'moved in the variant before' => [['new', 'X', 'K', 'L', 'M'], false],
            'saved in the variant' => [null, true],
            // (as Craft 5.0 leaves one when it gives the variant its copy of a new block)
            'both, after a gap' => [['X', 'K', 'L', 'M', 'new'], true],
        ];
        foreach ($cases as $since => [$titles, $isVariantSaved]) {
            $expected = [];
            foreach (['healthy', 'damaged'] as $state) {
                $on = $this->testOnAPageWithAGroup();
                ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
                $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
                $this->addBlock($on, $fresh(), 'L');
                $this->addBlock($on, $fresh(), 'M');
                $order = $since === 'moved in the variant before' ? ['K', 'X', 'M', 'L'] : ['X', 'K', 'L', 'M'];
                $this->saveBlocks($test->getVariantEntry(), $matrix, $order, [
                    'K' => $group('K (variant)', null),
                    'L' => $group('L (variant)', null),
                ]);
                $draft = $test->getVariantEntry();
                $theirs = array_combine($order, $this->blocksOf($draft, $matrix));
                [$k, $l] = [$theirs['K'], $theirs['L']];
                foreach ($since === 'both, after a gap' ? ['L' => 4, 'M' => 5] : [] as $title => $place) {
                    $key = ['elementId' => $theirs[$title]->id, 'ownerId' => $draft->id];
                    Db::update('{{%elements_owners}}', ['sortOrder' => $place], $key, updateTimestamp: false);
                }
                if ($state === 'damaged') {
                    foreach ([$l, $k] as $copy) {
                        $this->putOnPageAsOlderVersionsDid($copy, $page);
                        $this->assertTrue($elements->deleteElement($copy));
                    }
                    $this->assertSame(['X', 'M'], $this->blockTitles($draft, $matrix));
                }
                Clock::nextSecond();
                // (switched off, so nothing's repaired yet)
                SwitchedOff::during(function () use ($titles, $isVariantSaved, $fresh, $draft, $matrix, $group, $elements) {
                    if ($titles !== null) {
                        $ids = ['new' => 'new1'];
                        foreach ($this->blocksOf($fresh(), $matrix) as $block) {
                            $ids[$block->title] = (string) $block->id;
                        }
                        $entry = $fresh();
                        $entry->setFieldValue($matrix, [
                            'sortOrder' => array_map(fn(string $title) => $ids[$title], $titles),
                            'entries' => in_array('new', $titles, true) ? ['new1' => $group('new', null)] : [],
                        ]);
                        $this->saveAs($entry, []);
                        Clock::nextSecond();
                        $elements->mergeCanonicalChanges($draft);
                    }
                    if ($isVariantSaved) {
                        // (after the gap two have the same place, and Postgres gives those in any order: the older
                        // one first, as the plugin does)
                        $blocks = $this->blocksOf($draft, $matrix);
                        usort($blocks, fn(Entry $a, Entry $b) => [$a->getSortOrder(), $a->id]
                            <=> [$b->getSortOrder(), $b->id]);
                        $draft->setFieldValue($matrix, ['entries' => [], 'sortOrder' => array_map(
                            fn(Entry $block) => (string) $block->id,
                            $blocks
                        )]);
                        $this->saveAs($draft, []);
                    }
                });

                ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
                $this->saveAs($fresh(), ['title' => 'Later']);
                if ($state === 'healthy') {
                    $expected = $this->blockTitles($draft, $matrix);
                    $this->assertContains('K (variant)', $expected);
                }
                $this->assertSame($expected, $this->blockTitles($draft, $matrix), $since);
                Clock::nextSecond();
                $this->publishWinner($test);
                $this->assertSame($expected, $this->blockTitles($page, $matrix), "Published ($since, $state)");
            }
        }
    }

    /**
     * R44-A: the variant's editor saw the block twice too, and has changed or deleted it since. It was the page's by
     * then, so the variant got a copy of that copy, or none
     *
     * @group needs-slideouts
     */
    public function testWhatTheVariantsEditorDidToABlockThatWasThereTwiceStays(): void
    {
        $cases = [
            'removed' => null,
            'changed' => 'K, later',
            // (saved without a change while it had both, the page gave the variant a copy of the copy)
            'twice, the first removed' => 'K (variant)',
            'twice, the first changed' => 'K, later',
            'twice, the second removed' => 'K (variant)',
        ];
        foreach ($cases as $did => $kept) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'copy' => $copy, 'ids' => $ids] = $on = $this->pageWithABlockTwice();
            SwitchedOff::during(function () use ($did, $test, $matrix, $copy): void {
                $draft = $test->getVariantEntry();
                $second = str_starts_with($did, 'twice') ? $this->giveCopyAsCraftDid($copy, $draft) : null;
                // (behind it: in the same place, any of the two can be the first)
                $place = ['elementId' => $second?->id, 'ownerId' => $draft->id];
                Db::update('{{%elements_owners}}', ['sortOrder' => 3], $place, updateTimestamp: false);
                $form = EntryForm::of($draft, $this->admin);
                match (true) {
                    str_ends_with($did, 'second removed') => Craft::$app->getElements()->deleteElement($second),
                    str_ends_with($did, 'removed') => $form->remove($matrix, 'K (variant)'),
                    default => $form->open($matrix, 'K (variant)')->type('K, later')->save(),
                };
                $form->save();
            });
            $items = ['X', '- Y1', '- Y2', '- Y3'];
            $this->assertSame([...$items, 'K', 'K (variant)'], $this->shown($page, $on), $did);

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame([...$items, 'K'], $this->shown($page, $on), $did);
            $variant = array_values(array_filter([...$items, $kept]));
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), $did);

            $this->assertItsACopyOfThePages($on, $kept, $ids);
        }
    }

    /**
     * R44-D-2: a second test on the page while that showed the block twice. Its variant's editor took the first of the
     * two out, and kept the second
     *
     * @group needs-slideouts
     */
    public function testAVariantMadeWhileABlockWasThereTwiceKeepsTheOneItHas(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'ids' => $ids] = $on = $this->pageWithABlockTwice();
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_CONTROL));
        $later = SwitchedOff::during(function () use ($page, $matrix): Test {
            $later = $this->createTest($page, Test::STATUS_RUNNING);
            EntryForm::of($later->getVariantEntry(), $this->admin)->remove($matrix, 'K')->save();

            return $later;
        });
        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K (variant)'], $this->shown($later->getVariantEntry(), $on));

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame([...$items, 'K'], $this->shown($page, $on));
        foreach ([$test, $later] as $each) {
            $this->assertSame([...$items, 'K (variant)'], $this->shown($each->getVariantEntry(), $on));
        }
        $this->assertItsACopyOfThePages(['test' => $later] + $on, 'K (variant)', $ids);
    }

    /**
     * R44: the page's editor has corrected the second of the two since, on the page. Which of them is right only they
     * know: both stay there, as blocks of the page's own
     *
     * @group needs-slideouts
     */
    public function testABlockThatWasThereTwiceStaysWhereItWasCorrectedOnThePage(): void
    {
        // (sites can have Craft save pages without a draft; then it doesn't make the block one of the page's own itself)
        foreach (['in its slideout', 'without a draft'] as $how) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->pageWithABlockTwice();
            SwitchedOff::during(function () use ($how, $page, $matrix, $group): void {
                if ($how === 'in its slideout') {
                    $form = EntryForm::of($page, $this->admin);
                    $form->open($matrix, 'K (variant)')->type('K, corrected')->save();
                    $form->save();
                } else {
                    $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
                    $changes = ['K (variant)' => $group('K, corrected', null)];
                    $this->saveBlocks($page, $matrix, ['X', 'K', 'K (variant)'], $changes);
                }
            });
            $ids = $this->idsIn($page, $on);

            foreach (['repaired', 'looked at again'] as $when) {
                $where = "{$how}, {$when}";
                ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
                $this->assertSame(['X', 'K', 'K, corrected'], $this->blockTitles($page, $matrix), $where);
                $this->assertSame($ids, $this->idsIn($page, $on), $where);
                $this->assertSame(['X', 'K, corrected'], $this->blockTitles($test->getVariantEntry(), $matrix), $where);
            }
            foreach ($this->blocksOf($page, $matrix) as $block) {
                $this->assertTrue($block->getIsCanonical(), "{$block->title} is a copy of nothing ({$how})");
            }
            $this->publishWinner($test);
            $this->assertSame(['X', 'K, corrected'], $this->blockTitles($page, $matrix), $how);
        }
    }

    /**
     * R44-E-1: up to Craft 5.9.12, what was corrected in the variant's slideout twice was a copy of nothing since (see
     * VariantBlocksIntegrationTest). It's a copy of the page's block again: it gets what the page changes in that from
     * now on, and takes its place once it's published. What it has now stays, also where the page has something else
     * by now: Craft has deleted its records of who changed what
     */
    public function testABlockOfTheVariantsThatWasACopyOfNothingIsOneOfThePagesAgain(): void
    {
        $repairs = ABTestCraft::getInstance()->variantRepairs;
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $ids = $this->idsIn($page, $on);
        $this->giveTheVariantItsOwnBlock($on);
        $draft = $test->getVariantEntry();
        [$y1, $y2, $y3] = array_column($this->blocksOf($this->blocksOf($draft, $matrix)[0], $inner), 'id');
        $this->saveBlocks($draft, $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => array_map('strval', [$y3, $y1, $y2]), 'entries' => []]),
            'K' => $group('K (variant)', null),
        ]);
        $this->addBlock($on, $test->getVariantEntry(), 'Own');
        $blocks = $this->blocksOf($draft, $matrix);
        $this->loseLinks([...$blocks, $this->blocksOf($blocks[0], $inner)[1]]);
        // (and someone's own draft of the page has one of them, from when the page showed it)
        $own = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, provisional: true);
        $key = ['elementId' => $ids[4], 'ownerId' => $own->id];
        Db::update('{{%elements_owners}}', ['elementId' => $blocks[1]->id], $key, updateTimestamp: false);
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($own, $matrix));

        $ys = array_map('strval', array_slice($ids, 1, 3));
        $corrected = ['fields' => [$text => 'New']] + $item('Y1, corrected');
        SwitchedOff::during(fn() => $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => [...$ys, 'new1'], 'entries' => [$ys[0] => $corrected, 'new1' => $item('Y4')]]),
            'K' => $group('K, corrected', null),
        ]));
        $this->countAsMerged($draft);
        $ids = $this->idsIn($page, $on);
        $this->forgetChangesOf($ids);
        $variant = ['X', '- Y3', '- Y1 (variant)', '- Y2', 'K (variant)', 'Own'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->jobsOf(fn() => $repairs->repairOnce())[(int) $page->id]->execute(Craft::$app->getQueue());
        array_splice($variant, 4, 0, ['- Y4']);
        $this->assertSame($variant, $this->shown($draft, $on), 'Repaired');
        $this->assertSame($ids, $this->idsIn($own, $on), "The page's own");

        $ys = array_map('strval', array_slice($ids, 1, 4));
        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K, corrected'], [
            'X' => $group('X, corrected', ['sortOrder' => $ys, 'entries' => [$ys[0] => ['enabled' => false] + $corrected]]),
            'K, corrected' => ['enabled' => false] + $group('K, corrected again', null),
        ]);
        $this->assertSame(
            ['X, corrected', '- Y1, corrected: New (hidden)', '- Y2', '- Y3', '- Y4', 'K, corrected again (hidden)'],
            $this->shown($page, $on)
        );
        $variant = ['X, corrected', '- Y3', '- Y1 (variant) (hidden)', '- Y2', '- Y4', 'K (variant) (hidden)', 'Own'];
        $this->assertSame($variant, $this->shown($draft, $on), 'After the next change');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on), 'Published');
        $published = array_slice($this->idsIn($page, $on), 0, -1);
        $this->assertEqualsCanonicalizing($ids, $published, 'Still the same blocks');
    }

    /**
     * R44-E-1: one that only has the blocks inside it in another order is one the variant changed too. So it stays when
     * the page's editor deletes theirs
     */
    public function testABlockOfTheVariantsWithItsOwnOrderInsideStaysWhenThePagesIsDeleted(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        [$y1, $y2, $y3] = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => [$y3, $y1, $y2], 'entries' => []])]);
        $variant = ['X', '- Y3', '- Y1', '- Y2', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->loseLinks([$this->blocksOf($draft, $matrix)[0]]);

        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        Clock::nextSecond();
        $this->saveBlocks($this->fresh($page), $matrix, ['K']);
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-E-1: one that was added to the page during the test is in the variant twice, as the merge gave it to the
     * variant again. Its editor may also have duplicated it. So it's theirs to delete one. If that's the page's own, the
     * other one gets what's changed on the page, from its next save on
     */
    public function testABlockTheVariantHasTwiceStaysUntilItsEditorDeletesOne(): void
    {
        foreach (['a copy, before 5.9.7', "the page's own"] as $second) {
            foreach (['New', 'New (variant)'] as $deleted) {
                ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
                $this->addBlock($on, $page, 'New');
                $this->makeBlocksOlder($page, $on);
                $draft = $test->getVariantEntry();
                $this->saveBlocks($draft, $matrix, ['X', 'K', 'New'], ['New' => $group('New (variant)', null)]);
                $this->loseLinks([$this->blocksOf($draft, $matrix)[2]]);
                $new = $this->blocksOf($page, $matrix)[2];
                $given = $second === "the page's own" ? $new : $this->giveCopyAsCraftDid($new, $draft);
                Db::upsert('{{%elements_owners}}', ['elementId' => $given->id, 'ownerId' => $draft->id, 'sortOrder' => 4]);
                $both = ['X', 'K', 'New (variant)', 'New'];
                $this->assertSame($both, $this->blockTitles($draft, $matrix));

                ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
                $where = "{$second}, {$deleted}";
                $this->assertSame($both, $this->blockTitles($draft, $matrix), $where);
                $this->saveBlocks($test->getVariantEntry(), $matrix, array_values(array_diff($both, [$deleted])));
                $this->hideOnPage($on, 'New');
                $left = $deleted === 'New' ? 'New (variant) (hidden)' : 'New (hidden)';
                $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', $left];
                $this->assertSame($variant, $this->shown($draft, $on), $where);
                $this->publishWinner($test);
                $this->assertSame($variant, $this->shown($page, $on), $where);
                $this->assertContains((int) $new->id, $this->idsIn($page, $on), "Still the same block ({$where})");
            }
        }
    }

    /**
     * R44-O-1: someone opened a block twice before they saved the page, and the page got a new one in its place. The
     * variant's copy was one of a block that's gone, and the variant got the new one as well. What they had changed in
     * that isn't recorded, as the block was made with it. The variant's gets it
     */
    public function testABlockOfTheVariantsIsACopyOfTheOneThePageHasInItsPlace(): void
    {
        // (since 5.9.7 the merge doesn't copy it for the variant)
        foreach (['a copy', 'the page\'s own'] as $second) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
            $draft = $test->getVariantEntry();
            ABTestCraft::getInstance()->variantBlocks->giveCopy($this->idsIn($page, $on)[0], (int) $draft->id);
            [$ownX] = $this->blocksOf($draft, $matrix);
            $ys = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($ownX, $inner));
            $this->saveBlocks($draft, $matrix, ['X', 'K'], [
                'X' => $group('X (variant)', ['sortOrder' => $ys, 'entries' => [$ys[0] => $item('Y1 (variant)')]]),
                'K' => $group('K (variant)', null),
            ]);
            SwitchedOff::during(function () use ($page, $matrix, $inner, $item, $draft, $second): void {
                foreach ($this->blocksOf($page, $matrix) as $old) {
                    $isX = $old->title === 'X';
                    $this->giveAnEarlierOne($old, $page);
                    $new = $this->replaceAsCraftDid($old, $page, $isX ? ['title' => 'X, corrected', 'enabled' => false] : []);
                    if ($isX) {
                        $ys = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($new, $inner));
                        $new->setFieldValue($inner, ['sortOrder' => [...$ys, 'new1'], 'entries' => ['new1' => $item('Y4')]]);
                        $this->saveAs($new, []);
                    }
                    if ($second === 'a copy') {
                        $this->giveCopyAsCraftDid($new, $draft);
                    } else {
                        Db::upsert('{{%elements_owners}}', ['elementId' => $new->id, 'ownerId' => $draft->id, 'sortOrder' => 3]);
                    }
                }
            });
            $ids = $this->idsIn($page, $on);
            $this->assertCount(4, $this->blocksOf($draft, $matrix));
            // (merged since, and its editor has changed what's left in X)
            $this->countAsMerged($draft);
            $this->recordAsChanged($ownX, $inner);
            Clock::nextSecond();

            $this->saveBlocks($this->fresh($page), $matrix, ['X, corrected', 'K'], ['K' => ['enabled' => false] + $group('K', null)]);
            $this->assertSame(['X, corrected (hidden)', '- Y1', '- Y2', '- Y3', '- Y4', 'K (hidden)'], $this->shown($page, $on), $second);
            $variant = ['X (variant) (hidden)', '- Y1 (variant)', '- Y2', '- Y3', '- Y4', 'K (variant) (hidden)'];
            $this->assertSame($variant, $this->shown($draft, $on), $second);
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), $second);
            $this->assertSame($ids, $this->idsIn($page, $on), "Still the same blocks ($second)");
        }
    }

    /**
     * R44-O-1: 1.11.0 took a group that was replaced for deleted, and kept the blocks inside it for a variant that had
     * changed it. The variant's has those of the new group again, in its own order, each once
     */
    public function testAGroupThatWasReplacedIsInTheVariantOnce(): void
    {
        foreach (['X (variant)', 'X'] as $title) {
            ['test' => $test, 'page' => $page, 'matrix' => $matrix] = $on = $this->variantWithAReplacedGroupTwice($title);
            [$draft, $drafts] = [$test->getVariantEntry(), ABTestCraft::getInstance()->variantDrafts];
            $y1 = $title === 'X' ? '- Y1 (variant)' : '- Y1';
            $kept = [$title, '- Y3', $y1, '- Y2', '- Y2, too'];
            $new = ['X, corrected', '- Y1', '- Y2, corrected', '- Y3', '- Y4'];
            // (in any order: Craft 5.0 puts what's new in a draft behind its other blocks)
            $this->assertEqualsCanonicalizing([...$kept, ...$new, 'K'], $this->shown($draft, $on));
            [$ownX] = $this->blocksOf($draft, $matrix);
            $this->assertTrue($drafts->hasKeptBlocks((int) $ownX->id));

            $drafts->catchUpWithPage((int) $page->id);
            $variant = [$title === 'X' ? 'X, corrected' : $title, '- Y3', $y1, '- Y2, corrected', '- Y4', 'K'];
            $this->assertSame($variant, $this->shown($draft, $on));
            $this->assertFalse($drafts->hasKeptBlocks((int) $ownX->id));
            // (the other one had deleted a block that it had changed. It keeps what it has of one the page removed)
            $second = ['X, corrected', '- Y2, corrected', '- Y3 (second)', '- Y2, too (second)', '- Y4', 'K'];
            $this->assertSame($second, $this->shown($test->getVariantEntry('variant2'), $on));

            // The page's editor deletes the group, and the variants keep their own
            $this->saveBlocks($this->fresh($page), $matrix, ['K']);
            $this->assertSame($variant, $this->shown($draft, $on), 'Deleted from the page');
            $this->assertSame($second, $this->shown($test->getVariantEntry('variant2'), $on), 'Deleted from the page');
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), 'Published');
        }
    }

    /**
     * R44-O-1: what the variant's editor had taken out of a group stays out. Maybe it's all that they changed. A block
     * the page has got since is there
     */
    public function testWhatWasTakenOutOfAGroupThatWasReplacedStaysOut(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup(2);
        // (one that the page got during the test, too)
        $this->addBlock($on, $page, 'Y4', true);
        $takeOut = function (string $key, array $titles, array $changes) use ($test, $matrix, $inner, $group): void {
            $draft = $test->getVariantEntry($key);
            $ids = [];
            foreach ($this->blocksOf($this->blocksOf($draft, $matrix)[0], $inner) as $y) {
                $ids[$y->title] = (string) $y->id;
            }
            $this->assertCount(4, $ids);
            $entries = [];
            foreach ($changes as $title => $data) {
                $entries[$ids[$title]] = $data;
            }
            $kept = array_values(array_diff_key($ids, array_flip($titles)));
            $this->saveBlocks($draft, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => $kept, 'entries' => $entries])]);
        };
        $takeOut('variant', ['Y3', 'Y4'], []);
        $takeOut('variant2', ['Y2'], ['Y1' => $item('Y1 (second)')]);
        $first = ['X', '- Y1', '- Y2', 'K'];
        $second = ['X', '- Y1 (second)', '- Y3', '- Y4', 'K'];
        $this->assertSame($first, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame($second, $this->shown($test->getVariantEntry('variant2'), $on));

        SwitchedOff::during(function () use ($page, $matrix, $on): void {
            $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[0], $page, []);
            $this->addBlock($on, $this->fresh($page), 'Y5', true);
        });
        $this->mergeAsOlderVersionsDid($page);
        $this->assertCount(10, $this->shown($test->getVariantEntry(), $on));
        $this->tenMinutesPass($page);

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $first = ['X', '- Y1', '- Y2', '- Y5', 'K'];
        $second = ['X', '- Y1 (second)', '- Y3', '- Y4', '- Y5', 'K'];
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame($first, $this->shown($test->getVariantEntry(), $on));
            $this->assertSame($second, $this->shown($test->getVariantEntry('variant2'), $on));
            $this->saveAs($this->fresh($page), ['title' => 'Later']);
            Clock::nextSecond();
        }
        $this->publishWinner($test);
        $this->assertSame($first, $this->shown($page, $on));
    }

    /**
     * But a block the page got in the group during the test may never have reached the variant: in a required field with
     * Craft 5.9 (R44-O-8), or while ABTestCraft was off. Nobody took that out
     */
    public function testABlockThatNeverReachedAGroupThatWasReplacedIsInItAfterTheUpdate(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        SwitchedOff::during(function () use ($page, $matrix, $on): void {
            $this->addBlock($on, $page, 'Y4', true);
            $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[0], $page, []);
        });
        $this->mergeAsOlderVersionsDid($page);
        $variant = ['X (variant)', '- Y1', '- Y2', '- Y3', '- Y4', 'K'];
        $before = [...array_diff($variant, ['- Y4']), 'X', '- Y1', '- Y2', '- Y3', '- Y4'];
        // (in any order: Craft 5.0 puts what's new in a draft behind its other blocks)
        $this->assertEqualsCanonicalizing(array_values($before), $this->shown($test->getVariantEntry(), $on));
        $this->tenMinutesPass($page);

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-1: the same if a block inside that the variant has changed had lost its link (R44-E-1). A second one like
     * that stays the variant's own
     */
    public function testABlockThatLostItsLinkIsOnceInAGroupThatWasReplaced(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $draft = $test->getVariantEntry();
        [$ownX] = $this->blocksOf($draft, $matrix);
        [$ownY] = $this->blocksOf($ownX, $inner);
        $second = Craft::$app->getElements()->duplicateElement($ownY, [
            'primaryOwner' => $ownX, 'owner' => $ownX, 'title' => 'Y1 (second)', 'sortOrder' => 0,
        ]);
        $this->loseLinks([$ownY, $second]);
        SwitchedOff::during(fn() => $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[0], $page, []));
        $this->mergeAsOlderVersionsDid($page);
        $this->assertCount(10, $this->shown($draft, $on));

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $variant = ['X', '- Y1 (second)', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on));
        // The first is a copy of the new one again
        [$x] = $this->blocksOf($page, $matrix);
        [$y1, $y2, $y3] = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => [$y1, $y2, $y3], 'entries' => [$y1 => ['enabled' => false] + $item('Y1')],
        ])]);
        $variant[2] = '- Y1 (variant) (hidden)';
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-1: the same if a block inside was replaced before its group was: the variant had both
     */
    public function testABlockThatWasReplacedBeforeItsGroupIsInItOnce(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $draft = $test->getVariantEntry();
        [$y1, $y2, $y3] = array_column($this->blocksOf($this->blocksOf($draft, $matrix)[0], $inner), 'id');
        // (behind the others, so the page's new one comes before it)
        $this->saveBlocks($draft, $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => array_map('strval', [$y2, $y3, $y1]), 'entries' => []]),
        ]);
        SwitchedOff::during(function () use ($page, $matrix, $inner): void {
            [$x] = $this->blocksOf($page, $matrix);
            $this->replaceAsCraftDid($this->blocksOf($x, $inner)[0], $x, []);
            $this->saveAs($this->blocksOf($page, $matrix)[0], []);
        });
        $this->mergeAsOlderVersionsDid($page);
        $were = $this->shown($draft, $on);
        $this->assertEqualsCanonicalizing(['X', '- Y1', '- Y2', '- Y3', '- Y1 (variant)', 'K'], $were);
        if (version_compare(Craft::$app->getVersion(), '5.5', '>=')) {
            // (Craft 5.0 puts what's new in a draft behind its other blocks)
            $this->assertSame('- Y1 (variant)', $were[4]);
        }
        $this->tenMinutesPass($page);

        SwitchedOff::during(fn() => $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[0], $page, []));
        $this->mergeAsOlderVersionsDid($page);
        $this->assertCount(10, $this->shown($draft, $on));
        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $variant = ['X', '- Y2', '- Y3', '- Y1 (variant)', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /** @return array<string, array{string}> */
    public static function doubts(): array
    {
        return [
            'what was kept has been changed' => ['changed'],
            'what was kept has been deleted' => ['deleted'],
            'the blocks inside look the same' => ['alike'],
            // (so nobody can tell which one of the two is there instead)
            'what the page\'s editor deleted was a duplicate, and the variant has changed that' => ['duplicate'],
            // (as with addresses, and with hidden blocks from Craft 5.10 on)
            'there\'s nothing to tell the blocks inside apart by' => ['unknown'],
        ];
    }

    /**
     * R44-O-1: if the variant's editor has changed what was kept, or nobody can tell what one they had changed is now in
     * the new group, both stay, for the editor to delete one
     *
     * @dataProvider doubts
     */
    public function testAGroupThatWasReplacedStaysTwiceIfInDoubt(string $doubt): void
    {
        $on = $this->variantWithAReplacedGroupTwice(in_array($doubt, ['alike', 'unknown'], true) ? 'X' : 'X (variant)');
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item, 'group' => $group] = $on;
        $key = $doubt === 'duplicate' ? 'variant2' : 'variant';
        $draft = $test->getVariantEntry($key);
        $blocks = $this->blocksOf($this->blocksOf($test->getVariantEntry(), $matrix)[0], $inner);
        [$y3, $y1, $y2, $y2b] = array_map(fn(Entry $y) => (string) $y->id, $blocks);
        $onPage = array_slice($this->idsIn($page, $on), 1, -1);
        $inside = [...array_column($blocks, 'id'), $blocks[1]->getCanonicalId(), ...$onPage];
        if ($doubt === 'duplicate') {
            Db::update('{{%elements_sites}}', ['slug' => 'y2'], ['slug' => 'y2-too'], updateTimestamp: false);
        } elseif ($doubt === 'alike') {
            Db::update('{{%elements_sites}}', ['slug' => null], ['elementId' => $inside], updateTimestamp: false);
        } elseif ($doubt === 'unknown') {
            Db::update('{{%entries}}', ['postDate' => null], ['id' => $inside], updateTimestamp: false);
        } else {
            $isDeleted = $doubt === 'deleted';
            $this->saveBlocks($this->fresh($draft), $matrix, ['X (variant)', 'X, corrected', 'K'], [
                'X (variant)' => $group('X (variant)', [
                    'sortOrder' => $isDeleted ? [$y3, $y1, $y2b] : [$y3, $y1, $y2, $y2b],
                    'entries' => $isDeleted ? [] : [$y2 => $item('Y2 (variant)')],
                ]),
            ]);
        }
        $variant = $this->shown($draft, $on);
        $this->assertCount(in_array($doubt, ['deleted', 'duplicate'], true) ? 10 : 11, $variant);

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test, $key);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /** @return array<string, array{bool}> */
    public static function whetherItsClear(): array
    {
        return ['it\'s clear which one is which' => [true], 'nobody can tell' => [false]];
    }

    /**
     * R44-O-1: the same for a block in a block inside. A variant that has changed one has the group once, if it's clear
     * which one that is now. (The first variant has changed the group's title only, and kept all that was inside.)
     *
     * @dataProvider whetherItsClear
     */
    public function testAGroupThatWasReplacedIsInTheVariantOnceWithWhatItChangedFurtherDown(bool $isClear): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup(2);
        [$field, $type] = $this->linesIn($on);
        $lines = $field->handle;
        $line = fn(string $title) => ['type' => $type, 'enabled' => true, 'title' => $title, 'fields' => []];
        $itemsOf = fn(Entry $x): array => $this->blocksOf($x, $inner);
        $changeLines = function (Entry $entry, Entry $x, array $sortOrder, array $entries) use ($on, $lines, $group, $item, $itemsOf): void {
            $ys = array_map(fn(Entry $y) => (string) $y->id, $itemsOf($x));
            $y1 = ['fields' => [$lines => compact('sortOrder', 'entries')]] + $item('Y1');
            $this->saveBlocks($entry, $on['matrix'], $this->blockTitles($entry, $on['matrix']), [
                $x->title => $group($x->title, ['sortOrder' => $ys, 'entries' => [$ys[0] => $y1]]),
            ]);
        };
        $linesOf = fn(Entry $x): array => array_map(fn(Entry $z) => (string) $z->id, $this->blocksOf($itemsOf($x)[0], $lines));
        // (K last: Craft 5.0 puts what's new in a draft behind its other blocks)
        $kLast = function (array $blocks): array {
            usort($blocks, fn(Entry $a, Entry $b) => ($a->title === 'K') <=> ($b->title === 'K'));

            return $blocks;
        };
        $deep = fn(Entry $owner): array => array_map(fn(Entry $x) => [$x->title => array_map(fn(Entry $y) => [
            $y->title, ...array_column($this->blocksOf($y, $lines), 'title'),
        ], $itemsOf($x))], $kLast($this->blocksOf($owner, $matrix)));
        // (made in the same minute, and without a title they have no slug)
        $makeAlike = function () use ($isClear, $field): void {
            $ids = (new Query())->select(['id'])->from('{{%entries}}')->where(['fieldId' => $field->id])->column();
            Db::update('{{%entries}}', ['postDate' => '2026-01-01 00:00:00'], ['id' => $ids], updateTimestamp: false);
            if (!$isClear) {
                Db::update('{{%elements_sites}}', ['slug' => null], ['elementId' => $ids], updateTimestamp: false);
            }
        };

        $changeLines($page, $this->blocksOf($page, $matrix)[0], ['new1', 'new2'], ['new1' => $line('Z1'), 'new2' => $line('Z2')]);
        $makeAlike();
        $first = $test->getVariantEntry();
        $this->saveBlocks($first, $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $second = $test->getVariantEntry('variant2');
        [$x] = $this->blocksOf($second, $matrix);
        [$z1, $z2] = $linesOf($x);
        $changeLines($second, $x, [$z1, $z2], [$z1 => $line('Z1 (second)')]);
        SwitchedOff::during(function () use ($page, $matrix, $changeLines, $linesOf, $line, $makeAlike): void {
            $new = $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[0], $page, ['title' => 'X, corrected']);
            $makeAlike();
            [$z1, $z2] = $linesOf($new);
            $changeLines($this->fresh($page), $new, [$z1, $z2], [$z2 => $line('Z2, corrected')]);
        });
        $this->mergeAsOlderVersionsDid($page);
        $this->tenMinutesPass($page);
        $were = fn(string $z1, string $z2): array => [['Y1', $z1, $z2], ['Y2'], ['Y3']];
        $onPage = ['X, corrected' => $were('Z1', 'Z2, corrected')];
        $twice = [['X' => $were('Z1 (second)', 'Z2')], $onPage, ['K' => []]];
        $this->assertSame([['X (variant)' => $were('Z1', 'Z2')], $onPage, ['K' => []]], $deep($first));
        $this->assertSame($twice, $deep($second));

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame([['X (variant)' => $were('Z1', 'Z2, corrected')], ['K' => []]], $deep($first));
        $variant = $isClear ? [['X, corrected' => $were('Z1 (second)', 'Z2, corrected')], ['K' => []]] : $twice;
        $this->assertSame($variant, $deep($second));
        $this->publishWinner($test, 'variant2');
        $this->assertSame($variant, $deep($page));
    }

    /**
     * R44-O-1: the same if the variant's editor has changed rich text in it. That refers to the entries it has in it by
     * their IDs, and the new group has others
     *
     * @group needs-ckeditor
     */
    public function testAGroupThatWasReplacedStaysTwiceIfItsTextIsTheVariants(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->variantWithAReplacedGroupTwice('X (variant)');
        $draft = $test->getVariantEntry();
        [$ownX] = $this->blocksOf($draft, $matrix);
        foreach (Craft::$app->getFields()->getAllFields(false) as $field) {
            $fieldId = is_a($field, 'craft\\ckeditor\\Field') ? $field->id : $fieldId ?? null;
        }
        $place = ['elementId' => $ownX->id, 'siteId' => $page->siteId];
        $uid = StringHelper::UUID();
        Db::insert('{{%changedfields}}', $place + [
            'fieldId' => $fieldId, 'layoutElementUid' => $uid, 'propagated' => false,
            'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
        ]);
        $id = (int) $this->blocksOf($ownX, $inner)[0]->id;
        $text = "<p>The variant's</p><craft-entry data-entry-id=\"{$id}\">&nbsp;</craft-entry>";
        Db::update('{{%elements_sites}}', ['content' => [$uid => $text]], $place, updateTimestamp: false);
        $this->assertSame([(int) $ownX->id => [(int) $fieldId => [$id]]], NestedElements::inChangedText([(int) $ownX->id]));
        $variant = $this->shown($draft, $on);
        $this->assertCount(11, $variant);

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame($variant, $this->shown($draft, $on));
    }

    /**
     * R44-E-1: a group whose link was lost, with a block inside that the page has replaced. The variant's is a copy of
     * the new one, or it would get that as well
     *
     * @dataProvider whetherItsLinkWasLost
     */
    public function testAGroupWithABlockThatWasReplacedDoesntShowItTwice(bool $isLost): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $draft = $test->getVariantEntry();
        [$ownX] = $this->blocksOf($draft, $matrix);
        $this->loseLinks($isLost ? [$ownX, $this->blocksOf($ownX, $inner)[0]] : [$ownX]);
        [$x] = $this->blocksOf($page, $matrix);
        [$y1] = $this->blocksOf($x, $inner);
        SwitchedOff::during(fn() => $this->replaceAsCraftDid($y1, $x, ['title' => 'Y1, corrected']));

        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $this->assertSame(['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'], $this->shown($draft, $on));
        Clock::nextSecond();
        $ids = $this->idsIn($page, $on);
        $ys = array_map('strval', array_slice($ids, 1, 3));
        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => $ys, 'entries' => [$ys[0] => ['enabled' => false] + $item('Y1, corrected')]]),
        ]);
        $variant = ['X', '- Y1 (variant) (hidden)', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /** @return array<string, array{bool}> */
    public static function whetherItsLinkWasLost(): array
    {
        return ['a copy of nothing' => [true], 'a copy of one that was replaced' => [false]];
    }

    /**
     * R44-E-1: what the variant's editor made of one that had lost its link, by duplicating it, stays the variant's own.
     * The one that was there first is the page's again, in any order
     */
    public function testADuplicateOfABlockThatLostItsLinkIsTheVariantsOwn(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $own = $this->blocksOf($draft, $matrix)[1];
        $made = Craft::$app->getElements()->duplicateElement($own, [
            'primaryOwner' => $draft, 'owner' => $draft, 'title' => 'K (second)', 'sortOrder' => 0,
        ]);
        $this->loseLinks([$own, $made]);

        $this->hideOnPage($on, 'K');
        $variant = ['K (second)', 'X', '- Y1', '- Y2', '- Y3', 'K (variant) (hidden)'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-E-1, R44-O-1: only what was there at the time can be what a block is a copy of. The page can have had another
     * like it before, and its editor can have duplicated it since
     *
     * @dataProvider whetherItsLinkWasLost
     */
    public function testABlockIsACopyOfWhatWasThereAtTheTime(bool $isLost): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        [, $k] = $this->blocksOf($page, $matrix);
        $this->giveAnEarlierOne($k, $page);
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        SwitchedOff::during(function () use ($isLost, $page, $draft, $matrix, $k): void {
            if ($isLost) {
                $this->loseLinks([$this->blocksOf($draft, $matrix)[1]]);
            } else {
                $k = $this->replaceAsCraftDid($k, $page, []);
            }
            Clock::nextSecond();
            Craft::$app->getElements()->duplicateElement($k, [
                'primaryOwner' => $page, 'owner' => $page, 'title' => 'K, too', 'sortOrder' => 3,
            ]);
        });
        $ids = $this->idsIn($page, $on);

        $this->hideOnPage($on, 'K');
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K (variant) (hidden)', 'K, too'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-E-1, R44-O-1: before Craft 5.9.7, the merge gave the variant its own copy of a block that had just replaced
     * another, in the same second. That one lost its link in the variant's slideouts
     */
    public function testACopyOfABlockThatHadJustReplacedAnotherIsOneOfThePagesAgain(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        [, $k] = $this->blocksOf($page, $matrix);
        SwitchedOff::during(function () use ($page, $draft, $k): void {
            $own = $this->giveCopyAsCraftDid($this->replaceAsCraftDid($k, $page, []), $draft);
            $this->saveAs($own, ['title' => 'K (variant)']);
            $this->loseLinks([$own]);
            $then = (new Query())->select(['dateCreated'])->from('{{%elements}}')->where(['id' => $own->id])->scalar();
            Db::update('{{%elements}}', ['dateDeleted' => $then], ['id' => $k->id], updateTimestamp: false);
        });
        $ids = $this->idsIn($page, $on);

        $this->hideOnPage($on, 'K');
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K (variant) (hidden)'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /** @return array<string, array{bool, bool}> */
    public static function notes(): array
    {
        return [
            'a copy of nothing' => [true, false],
            'a copy of nothing, with a note of its own' => [true, true],
            'a copy of one that was replaced' => [false, false],
            'a copy of one that was replaced, with a note of its own' => [false, true],
        ];
    }

    /**
     * R44-E-1, R44-O-1: a content block in the group is the only one in its field. So it's a copy of the page's again
     * too: it gets what's changed there, and what the variant has changed in it stays
     *
     * @group needs-content-blocks
     * @dataProvider notes
     */
    public function testAContentBlockInAGroupIsOneOfThePagesAgain(bool $isLost, bool $isChanged): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        [$note, $text] = $this->contentBlock($on);
        $change = function (Entry $entry, string $title, string $to, ?string $typed) use ($on, $note, $text, $group): void {
            $block = $group($to, null);
            $block['fields'] = $typed === null ? [] : [$note => ['fields' => [$text => $typed]]];
            $entry = $this->fresh($entry);
            $this->saveBlocks($entry, $on['matrix'], $this->blockTitles($entry, $on['matrix']), [$title => $block]);
        };
        $notes = function (Entry $owner) use ($matrix, $note, $text): array {
            $all = array_map(fn(Entry $block) => $block->getFieldValue($note), $this->blocksOf($owner, $matrix));

            return array_map(fn(ContentBlock $block) => (string) $block->getFieldValue($text), $all);
        };
        $change($page, 'X', 'X', 'Note');
        $draft = $test->getVariantEntry();
        $change($draft, 'X', 'X (variant)', $isChanged ? 'Note (variant)' : null);
        [$x] = $this->blocksOf($page, $matrix);
        [$ownX] = $this->blocksOf($draft, $matrix);
        if ($isLost) {
            // (then everything inside was copied too)
            if (!$isChanged) {
                ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $x->getFieldValue($note)->id, (int) $ownX->id);
            }
            $ownNote = $this->blocksOf($draft, $matrix)[0]->getFieldValue($note);
            $this->assertNotSame((int) $x->getFieldValue($note)->id, (int) $ownNote->id);
            $this->loseLinks([$ownX, $ownNote]);
        } else {
            SwitchedOff::during(fn() => $this->replaceAsCraftDid($x, $page, []));
            $this->mergeAsOlderVersionsDid($page);
            $this->assertCount(3, $this->blocksOf($draft, $matrix));
        }
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $was = $isChanged ? 'Note (variant)' : 'Note';
        $this->assertSame([$was, ''], $notes($draft));
        $id = (int) $this->blocksOf($page, $matrix)[0]->getFieldValue($note)->id;

        $change($page, 'X', 'X', 'Note, corrected');
        $this->assertSame(['X (variant)', 'K'], $this->blockTitles($draft, $matrix));
        $variant = [$isChanged ? 'Note (variant)' : 'Note, corrected', ''];
        $this->assertSame($variant, $notes($draft));
        $this->publishWinner($test);
        $this->assertSame($variant, $notes($page));
        $this->assertSame($id, (int) $this->blocksOf($page, $matrix)[0]->getFieldValue($note)->id, 'Still the same one');
    }

    /** @return array<string, array{0: bool, 1: bool, 2?: string}> */
    public static function blocksWithoutSlugs(): array
    {
        return [
            'a copy of nothing' => [false, true],
            'a copy of nothing, and the page has two like it' => [false, false],
            'a copy of nothing, with a title' => [false, true, 'k-variant'],
            'a copy of one that was replaced' => [true, true],
            'a copy of one that was replaced, and the page has another like that' => [true, false],
            'a copy of one that was replaced, with a title' => [true, true, 'k-variant'],
        ];
    }

    /**
     * R44-E-1, R44-O-1: a block from Craft 4, or made by a script, has no slug. Its copy gets one when it's saved in a
     * slideout: from its title, or a temporary one. That leaves its post date to tell which one it's a copy of. If the
     * page has several from the same minute, it stays as it is
     *
     * @dataProvider blocksWithoutSlugs
     */
    public function testABlockWithoutASlugIsOneOfThePagesAgain(bool $isReplaced, bool $isOnlyOne, ?string $slug = null): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        [$x, $k] = $this->blocksOf($page, $matrix);
        $own = $this->blocksOf($draft, $matrix)[1];
        $setSlug = function (?string $slug, Entry ...$blocks): void {
            $where = ['elementId' => array_column($blocks, 'id')];
            Db::update('{{%elements_sites}}', ['slug' => $slug], $where, updateTimestamp: false);
        };
        $setSlug(null, $x, $k);
        $setSlug($slug ?? ElementHelper::tempSlug(), $own);
        if ($isOnlyOne) {
            Db::update('{{%entries}}', ['postDate' => '2026-01-01 00:00:00'], ['id' => $x->id], updateTimestamp: false);
        }
        if ($isReplaced) {
            $new = SwitchedOff::during(fn() => $this->replaceAsCraftDid($k, $page, []));
            $setSlug($slug === null ? ElementHelper::tempSlug() : 'k', $new);
        } else {
            $this->loseLinks([$own]);
        }
        $was = $isReplaced ? $k : $own;
        $ids = $this->idsIn($page, $on);

        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $original = $isOnlyOne ? $this->blocksOf($page, $matrix)[1] : $was;
        $this->assertSame((int) $original->id, (int) $this->blocksOf($draft, $matrix)[1]->getCanonicalId());
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K (variant)', ...($isReplaced && !$isOnlyOne ? ['K'] : [])];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($isOnlyOne, $ids === $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-1: the same for what someone's own draft of the page has changed in the old block, before the update. The
     * page doesn't show both, and nobody's change is lost
     */
    public function testAnEditorsChangeOfABlockThatWasReplacedGoesIntoTheNewOne(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $own = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, provisional: true);
        Clock::nextSecond();
        $this->saveBlocks($own, $matrix, ['X', 'K'], ['X' => $group('X, corrected', null), 'K' => $group('K, corrected', null)]);
        SwitchedOff::during(function () use ($page, $matrix): void {
            foreach ($this->blocksOf($page, $matrix) as $block) {
                $this->replaceAsCraftDid($block, $page, ['enabled' => $block->title === 'X']);
            }
        });
        Clock::nextSecond();
        SwitchedOff::during(fn() => $this->saveAs($this->fresh($page), ['title' => 'Later']));
        Clock::nextSecond();
        $ids = $this->idsIn($page, $on);

        $this->saveEditorsDraft($own);
        $items = ['X, corrected', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K, corrected (hidden)'], $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
        // (in any order: Craft 5.0 puts what's new in a draft behind its other blocks)
        $variant = $this->shown($test->getVariantEntry(), $on);
        $this->assertEqualsCanonicalizing([...$items, 'K (variant) (hidden)'], $variant);
    }

    /**
     * R44-O-1: unless the variant's editor saw both, and changed the new one as well. Only they know which is right
     */
    public function testBothStayIfTheVariantsEditorChangedTheNewOneToo(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        SwitchedOff::during(function () use ($page, $matrix, $draft, $group): void {
            $new = $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[1], $page, []);
            Db::upsert('{{%elements_owners}}', ['elementId' => $new->id, 'ownerId' => $draft->id, 'sortOrder' => 3]);
            $this->saveBlocks($this->fresh($draft), $matrix, ['X', 'K (variant)', 'K'], ['K' => $group('K (second)', null)]);
        });
        $this->hideOnPage($on, 'K');
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K (variant)', 'K (second) (hidden)'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-1: but not of one that the page's editor made of it as a duplicate, and kept when they deleted the first
     */
    public function testABlockOfTheVariantsIsntACopyOfADuplicateThePageKept(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        [, $k] = $this->blocksOf($page, $matrix);
        $other = Craft::$app->getElements()->duplicateElement($k, ['title' => 'Other']);
        Clock::nextSecond();
        $this->saveBlocks($fresh(), $matrix, ['X', 'K', 'Other']);
        $variant = ['X', 'K (variant)', 'Other'];
        $this->assertSame($variant, $this->blockTitles($test->getVariantEntry(), $matrix));

        // (both were on the page for a while)
        $made = [
            (int) $test->getVariantEntry()->id => '-20 minutes',
            (int) $this->blocksOf($test->getVariantEntry(), $matrix)[1]->id => '-15 minutes',
            (int) $other->id => '-10 minutes',
        ];
        foreach ($made as $id => $when) {
            $date = Db::prepareDateForDb(new \DateTime($when));
            Db::update('{{%elements}}', ['dateCreated' => $date], ['id' => $id], updateTimestamp: false);
        }
        $this->saveBlocks($fresh(), $matrix, ['X', 'Other']);
        $this->assertSame($variant, $this->blockTitles($test->getVariantEntry(), $matrix));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->blockTitles($page, $matrix));
    }

    /**
     * R44-E-1: nor is a block of the variant's own taken for a copy of one with the same title that the page has. (Its
     * editor has corrected it in its slideout, so it's a copy of nothing that was made later than its post date.)
     */
    public function testABlockOfTheVariantsOwnStaysOne(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X']);
        $this->addBlock($on, $test->getVariantEntry(), 'K');
        $draft = $test->getVariantEntry();
        $own = (int) $this->blocksOf($draft, $matrix)[1]->id;
        foreach (['2026-01-01 00:00:00' => $this->idsIn($page, $on), '2026-01-02 00:00:00' => [$own]] as $date => $ids) {
            Db::update('{{%entries}}', ['postDate' => $date], ['id' => $ids], updateTimestamp: false);
        }

        $this->hideOnPage($on, 'K');
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $k = $this->blocksOf($draft, $matrix)[1];
        $this->assertSame([$own, $own], [(int) $k->id, (int) $k->getCanonicalId()]);
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /** @return array<string, array{bool}> */
    public static function whoIsFirst(): array
    {
        return ['the page' => [true], 'the other' => [false]];
    }

    /**
     * R44-E-1: nor is one that someone added to both versions in the same minute. (A script may, or two people whose
     * blocks have the same title because their type gives it to them.)
     *
     * @dataProvider whoIsFirst
     */
    public function testTheSameBlockAddedToBothVersionsStaysTwo(bool $isPageFirst): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $this->giveAllTheSamePostDate();
        $add = [
            fn() => $this->addBlock($on, $this->fresh($page), 'New'),
            fn() => $this->addBlock($on, $test->getVariantEntry(), 'New'),
        ];
        foreach ($isPageFirst ? $add : array_reverse($add) as $do) {
            $do();
        }
        $draft = $test->getVariantEntry();
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $this->assertSame(['X', 'K', 'New', 'New'], $this->blockTitles($draft, $matrix));

        // The variant's editor keeps their own
        $isOwn = fn(Entry $block) => $block->title !== 'New'
            || ((int) $block->getPrimaryOwnerId() === (int) $draft->id && $block->getIsCanonical());
        $own = array_values(array_filter($this->blocksOf($draft, $matrix), $isOwn));
        Clock::nextSecond();
        $this->keepBlocks($test->getVariantEntry(), $matrix, array_column($own, 'id'));
        $this->hideOnPage($on, 'New');
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', 'New'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-E-1: nor is one that someone has added to their own draft of the page, while a colleague added the same one
     * to the page. Saving that draft would write it over the colleague's
     *
     * @dataProvider whoIsFirst
     */
    public function testTheSameBlockAddedToThePageByTwoPeopleStaysTwo(bool $isPageFirst): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $draft = Craft::$app->getDrafts()->createDraft($this->fresh($page), (int) $this->admin->id, provisional: true);
        $own = fn(): Entry => Entry::find()->draftId($draft->draftId)->provisionalDrafts()->siteId($page->siteId)->status(null)->one();
        Clock::nextSecond();
        $this->giveAllTheSamePostDate();
        $add = [
            fn() => $this->addBlock($on, $this->fresh($page), 'New'),
            fn() => $this->addBlock($on, $own(), 'New'),
        ];
        foreach ($isPageFirst ? $add : array_reverse($add) as $do) {
            $do();
        }
        $this->saveEditorsDraft($own());
        $this->assertSame(['X', 'K', 'New', 'New'], $this->blockTitles($page, $matrix));
        $this->assertSame(['X', 'K', 'New', 'New'], $this->blockTitles($test->getVariantEntry(), $matrix));
    }

    /** @return array<string, array{string|null}> */
    public static function updates(): array
    {
        return [
            'before the update' => [null],
            'after the update' => ['ABTestCraft'],
            'before the update, but with Craft 5.10 already' => ['Craft'],
        ];
    }

    /** What's done from here on is done after an update of one of the two. Or before both */
    private function update(?string $what): void
    {
        match ($what) {
            null => null,
            'ABTestCraft' => $this->updateAt('now'),
            'Craft' => $this->getCraft510At('now'),
        };
        Clock::nextSecond();
    }

    /**
     * R44-E-1: one the variant's editor made as a duplicate of the page's, which they took out, can't be told from one
     * that lost its link. Before the update it counts as that. Whatever they wrote in it stays, also once Craft has
     * deleted its records of that. One made after the update stays their own, and so does one made with Craft 5.10 or
     * later: since then, none lose it
     *
     * @dataProvider updates
     */
    public function testWhatTheVariantsEditorMadeOfADuplicateStays(?string $updated): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->update($updated);
        $draft = $test->getVariantEntry();
        [$x, $k] = $this->blocksOf($draft, $matrix);
        $made = Craft::$app->getElements()->duplicateElement($k, ['primaryOwner' => $draft, 'owner' => $draft, 'sortOrder' => 3]);
        $this->keepBlocks($test->getVariantEntry(), $matrix, [$x->id, $made->id]);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K, all new', null)]);
        $this->forgetChangesOf([(int) $made->id]);
        if ($updated !== 'ABTestCraft') {
            $this->updateAt('now');
        }

        foreach (['K, corrected', 'K, corrected again'] as $i => $title) {
            $this->saveBlocks($this->fresh($page), $matrix, ['X', $i ? 'K, corrected' : 'K'], [
                $i ? 'K, corrected' : 'K' => ['enabled' => $i === 0] + $group($title, null),
            ]);
            $variant = ['X', '- Y1', '- Y2', '- Y3', 'K, all new' . ($i && $updated === null ? ' (hidden)' : '')];
            $this->assertSame($variant, $this->shown($draft, $on), $title);
        }
        $this->saveBlocks($this->fresh($page), $matrix, ['X']);
        $this->assertSame($variant, $this->shown($draft, $on), 'Deleted from the page');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /** @return array<string, array{string, bool}> */
    public static function duplicatesOnThePage(): array
    {
        return [
            'after the update, on the page' => ['ABTestCraft', false],
            'after the update, in someone\'s own draft of it' => ['ABTestCraft', true],
            'with Craft 5.10, on the page' => ['Craft', false],
            'with Craft 5.10, in someone\'s own draft of it' => ['Craft', true],
        ];
    }

    /**
     * R44-O-1: nor did Craft replace a block since then. The page's editor did: they duplicated it, rewrote the
     * duplicate and deleted the block, all before they saved. So the variant, which had changed the block before the
     * update, keeps that and gets the new one too
     *
     * @dataProvider duplicatesOnThePage
     */
    public function testADuplicateThePagesEditorKeptInsteadOfItsBlockIsANewOne(string $updated, bool $isDraft): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $this->update($updated);
        $entry = $isDraft
            ? Craft::$app->getDrafts()->createDraft($this->fresh($page), (int) $this->admin->id, provisional: true)
            : $page;
        [$x, $k] = $this->blocksOf($entry, $matrix);
        $new = Craft::$app->getElements()->duplicateElement($k, [
            'primaryOwner' => $entry, 'owner' => $entry, 'sortOrder' => 3, 'title' => 'K, all new',
        ]);
        $this->assertSame($k->slug, $new->slug);
        $this->keepBlocks($entry, $matrix, [$x->id, $new->id]);
        if ($isDraft) {
            $this->saveEditorsDraft($entry);
        }

        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K, all new'], $this->shown($page, $on));
        $variant = [...$items, 'K (variant)', 'K, all new'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-1: up to 5.9, Craft still does it while ABTestCraft is switched off, long after the update too
     */
    public function testABlockThatWasReplacedWhileItWasSwitchedOffIsInTheVariantOnce(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->update('ABTestCraft');
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        SwitchedOff::during(function () use ($page, $matrix): void {
            $this->replaceAsCraftDid($this->blocksOf($page, $matrix)[1], $page, ['title' => 'K, corrected']);
        });
        Clock::nextSecond();
        $plugin = ABTestCraft::getInstance();
        $plugin->pageCache->markSwitchedOff();
        $this->assertTrue($plugin->pageCache->clearIfSwitchedBackOn());

        $plugin->variantDrafts->catchUpWithPage((int) $page->id);
        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K (variant)'], $this->shown($test->getVariantEntry(), $on));
        $this->hideOnPage($on, 'K, corrected');
        $this->assertSame([...$items, 'K (variant) (hidden)'], $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R44-O-1: someone's own draft of the page can be older than its first test. Until that was made, Craft up to 5.9
     * took the links away in there, long after the update too
     */
    public function testWhatWasTypedBeforeThePageHadATestGoesIntoTheSameBlock(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $own = Craft::$app->getDrafts()->createDraft($this->fresh($page), (int) $this->admin->id, provisional: true);
        Clock::nextSecond();
        $this->saveBlocks($own, $matrix, ['X', 'K'], ['K' => $group('K, corrected', null)]);
        $ownK = $this->blocksOf($own, $matrix)[1];
        $this->assertSame((int) $own->id, (int) $ownK->getPrimaryOwnerId());
        $this->loseLinks([$ownK]);
        $this->updateAt('-20 minutes');
        $earlier = Db::prepareDateForDb(new \DateTime('-10 minutes'));
        Db::update('{{%elements}}', ['dateCreated' => $earlier], ['id' => [$own->id, $ownK->id]], updateTimestamp: false);
        $ids = $this->idsIn($page, $on);

        $this->saveEditorsDraft($own);
        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K, corrected'], $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
        $this->assertSame([...$items, 'K (variant)'], $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R44-E-1: nor is a hidden one, like a hidden one of the page's that the variant's editor had taken out. From Craft
     * 5.10 on, those have no post date to tell them apart by
     */
    public function testAHiddenBlockOfTheVariantsOwnStaysOne(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->addHiddenBlock($on, $page, ['X', 'K'], 'Sale');
        $this->makeBlocksOlder($page, $on);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K']);
        $this->addHiddenBlock($on, $test->getVariantEntry(), ['X', 'K'], 'Sale');

        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        Clock::nextSecond();
        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K', 'Sale'], ['Sale' => $group('Sale', null)]);
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', 'Sale (hidden)'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-1: nor is a hidden one that the page got in the same save as another like it was deleted, which the variant
     * has changed
     */
    public function testAHiddenBlockThatWasAddedAsAnotherWentIsAnother(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->addHiddenBlock($on, $page, ['X', 'K'], 'Sale');
        $this->makeBlocksOlder($page, $on);
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K', 'Sale'], ['Sale' => $group('Sale (variant)', null)]);

        $this->addHiddenBlock($on, $page, ['X', 'K'], 'Sale');
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        Clock::nextSecond();
        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K', 'Sale'], ['Sale' => $group('Sale, new', null)]);
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', 'Sale (variant)', 'Sale, new'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-E-1: nor is one of the variant's own that the page's editor copied. The variant gets the page's as well, and
     * its editor took that out again
     */
    public function testABlockOfTheVariantsThatThePagesEditorCopiedStaysItsOwn(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $this->addBlock($on, $test->getVariantEntry(), 'Idea');
        $draft = $test->getVariantEntry();
        $this->makeBlocksOlder($draft, $on);
        $blocks = $this->blocksOf($draft, $matrix);
        Craft::$app->getElements()->duplicateElement($blocks[2], ['primaryOwner' => $page, 'owner' => $page, 'sortOrder' => 3]);
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $this->assertSame(['X', 'K', 'Idea', 'Idea'], $this->blockTitles($draft, $matrix));
        Clock::nextSecond();
        $this->keepBlocks($test->getVariantEntry(), $matrix, array_column($blocks, 'id'));

        $this->hideOnPage($on, 'Idea');
        $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', 'Idea'];
        $this->assertSame($variant, $this->shown($draft, $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-E-1: nor is one that was a copy of another one like it, which the page no longer has. (Blocks whose type gives
     * them all the same title have the same slug, and the same post date if they were made in the same minute)
     */
    public function testABlockOfTheVariantsIsntACopyOfAnotherOneLikeIt(): void
    {
        foreach (['the first' => 2, 'the second' => 3] as $which => $i) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
            $this->addBlock($on, $this->fresh($page), 'Same');
            $this->addBlock($on, $this->fresh($page), 'Same');
            $this->makeBlocksOlder($page, $on);
            $keep = function (Entry $entry, int $same) use ($matrix): void {
                $ids = array_column($this->blocksOf($entry, $matrix), 'id');
                $this->keepBlocks($this->fresh($entry), $matrix, [$ids[0], $ids[1], $ids[$same]]);
            };
            $draft = $test->getVariantEntry();
            $keep($draft, $i);
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K', 'Same'], ['Same' => $group('Same (variant)', null)]);
            $this->loseLinks([$this->blocksOf($draft, $matrix)[2]]);
            $this->tenMinutesPass($page);

            $keep($page, 5 - $i);
            $this->hideOnPage($on, 'Same');
            $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', 'Same (variant)'];
            $this->assertSame($variant, $this->shown($draft, $on), $which);
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), $which);
        }
    }

    /**
     * R44-O-1: two blocks that look the same and were on the page for a moment only aren't there in place of each other
     */
    public function testBlocksThatWereThereForAMomentOnlyArentInPlaceOfEachOther(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->addBlock($on, $this->fresh($page), 'Same');
        $this->addBlock($on, $this->fresh($page), 'Same');
        $this->makeBlocksOlder($page, $on);
        $draft = $test->getVariantEntry();
        [$x, $k, $first] = $this->blocksOf($draft, $matrix);
        $this->keepBlocks($test->getVariantEntry(), $matrix, [$x->id, $k->id, $first->id]);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K', 'Same'], ['Same' => $group('Same (variant)', null)]);

        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K']);
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
        $this->assertSame(['X', 'K', 'Same (variant)'], $this->blockTitles($draft, $matrix));
    }

    /**
     * R44-E-1: nor is one its editor duplicated, and then corrected in its slideout, next to the page's own
     *
     * @group needs-slideouts
     */
    public function testABlockTheVariantsEditorDuplicatedStays(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testWithSlideouts();
        $this->addBlock($on, $page, 'New');
        $draft = $test->getVariantEntry();
        $new = $this->blocksOf($draft, $matrix)[2];
        Craft::$app->getElements()->duplicateElement($new, ['primaryOwner' => $draft, 'owner' => $draft, 'sortOrder' => 4]);
        $this->assertSame(['X', 'K', 'New', 'New'], $this->blockTitles($draft, $matrix));
        Db::update('{{%elements_sites}}', ['title' => 'New, too'], [
            'elementId' => $this->blocksOf($draft, $matrix)[3]->id,
        ], updateTimestamp: false);
        $form = EntryForm::of($draft, $this->admin);
        $form->open($matrix, 'New, too')->type('New, corrected')->save();
        $form->save();
        $ids = $this->idsIn($draft, $on);

        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame(['X', 'K', 'New', 'New, corrected'], $this->blockTitles($draft, $matrix));
        $this->assertSame($ids, $this->idsIn($draft, $on));
        $this->publishWinner($test);
        $this->assertSame(['X', 'K', 'New', 'New, corrected'], $this->blockTitles($page, $matrix));
    }

    /**
     * R44-S6: with Craft 5.8.16 to 5.9.21, what the variant changed inside a block of its own could be written over the
     * page's block, which was the variant's from then on: deleted there, it was gone from the page
     *
     * @group needs-slideouts
     */
    public function testABlockOfThePagesThatBecameTheVariantsIsThePagesAgain(): void
    {
        foreach (['in both', 'deleted with the variant\'s group'] as $state) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group, 'item' => $item] = $on = $this->testWithSlideouts();
            $ids = $this->idsIn($page, $on);
            $this->giveThePagesBlockToTheVariant($on);
            $this->forgetChangesOf($ids);
            $both = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
            $this->assertSame($both, $this->shown($page, $on));
            $this->assertSame($both, $this->shown($test->getVariantEntry(), $on));
            if ($state !== 'in both') {
                SwitchedOff::during(fn() => EntryForm::of($test->getVariantEntry(), $this->admin)->remove($matrix, 'X')->save());
                $this->assertSame(['X', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
            }

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame($both, $this->shown($page, $on), $state);
            $this->assertSame($ids, $this->idsIn($page, $on), $state);
            $variant = $state === 'in both' ? $both : ['K'];
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), $state);

            // The page's editor puts its own text back; the variant's stays
            $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', [
                'sortOrder' => array_map('strval', array_slice($ids, 1, 3)),
                'entries' => [(string) $ids[1] => $item('Y1')],
            ])]);
            $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on), $state);
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), $state);
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), "Published ($state)");
        }
    }

    /**
     * R44-S6: if the page's editor has deleted the group since, the block is the variant's, like all it keeps of that
     */
    public function testABlockOfThePagesThatBecameTheVariantsStaysItsOnceThePageHasDeletedTheGroup(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $this->giveThePagesBlockToTheVariant($on);
        $ids = $this->idsIn($test->getVariantEntry(), $on);
        SwitchedOff::during(fn() => $this->saveBlocks($this->fresh($page), $matrix, ['K']));

        $plugin = ABTestCraft::getInstance();
        $this->assertFalse($plugin->variantRepairs->repairPage((int) $page->id), 'Nothing to repair');
        $plugin->variantDrafts->catchUpWithPages();
        $this->assertSame(['K'], $this->shown($page, $on));
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame($ids, $this->idsIn($test->getVariantEntry(), $on), 'Still the same blocks');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * A variant that has changed a group keeps it when the page's editor deletes it. The blocks inside belong to the
     * variant's group from then on. If a colleague's change brings the page's back, that shows them too: they're not
     * the variant's copies of others that look the same, or the page would lose them. What older versions did to
     * others in there is repaired
     */
    public function testBlocksTheVariantKeptAreNoCopiesOnceTheirGroupIsBackOnThePage(): void
    {
        $this->beforeTheUpdate();
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
        // (one is a duplicate of another, which the variant's editor has removed)
        [$x] = $this->blocksOf($page, $matrix);
        $y2 = $this->blocksOf($x, $inner)[1];
        Craft::$app->getElements()->duplicateElement($y2, [
            'primaryOwner' => $x, 'owner' => $x, 'title' => 'Y2, too', 'slug' => $y2->slug, 'sortOrder' => 4,
        ]);
        [$y1, , $y3, $y2b] = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
        $changed = ['sortOrder' => [$y1, $y3, $y2b], 'entries' => [$y3 => $on['item']('Y3 (variant)')]];
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', $changed)]);
        $all = $this->shown($page, $on);
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', '- Y2, too', 'K'], $all);
        $variant = ['X (variant)', '- Y1', '- Y3 (variant)', '- Y2, too', 'K'];
        $this->saveBlocks($this->fresh($page), $matrix, ['K']);
        RequestEnd::reach();
        $this->assertSame(['K'], $this->shown($page, $on));
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        // Back in front of K, with what the variant didn't keep
        $isThere = ['dateDeleted' => null, 'deletedWithOwner' => null];
        Db::update('{{%elements}}', $isThere, ['id' => [$x->id, $y2->id, $y3]], updateTimestamp: false);
        Db::update('{{%elements_owners}}', ['sortOrder' => 0], ['elementId' => $x->id], updateTimestamp: false);
        $this->assertSame($all, $this->shown($page, $on));
        $repairs = ABTestCraft::getInstance()->variantRepairs;
        $this->assertFalse($repairs->repairPage((int) $page->id), 'Nothing to repair');

        [$ownX] = $this->blocksOf($test->getVariantEntry(), $matrix);
        $ownY3 = $this->blocksOf($ownX, $inner)[1];
        $this->loseLinks([$ownY3]);
        Db::update('{{%entries}}', ['primaryOwnerId' => $ownX->id], ['id' => $y2->id], updateTimestamp: false);
        $this->assertTrue($repairs->repairPage((int) $page->id));
        $this->assertSame((int) $y3, (int) $this->fresh($ownY3)->getCanonicalId());
        $ownerIds = (new Query())->select(['primaryOwnerId'])->from('{{%entries}}')->where(['id' => [$y2->id, $y2b]])
            ->orderBy(['id' => SORT_ASC])->column();
        $this->assertSame([(int) $x->id, (int) $ownX->id], array_map('intval', $ownerIds));
        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame($all, $this->shown($page, $on));
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R44-S6: and from Craft 5.10, that showed on the page next to the page's own block
     */
    public function testABlockOfTheVariantsThatThePageListsIsTakenOffIt(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $ids = $this->idsIn($page, $on);
        [$x] = $this->blocksOf($page, $matrix);
        [$ownY] = $this->blocksOf($this->blocksOf($test->getVariantEntry(), $matrix)[0], $inner);
        Db::update('{{%elements_owners}}', ['sortOrder' => 4], ['elementId' => $ids[3], 'ownerId' => $x->id], updateTimestamp: false);
        Db::update('{{%elements_owners}}', ['sortOrder' => 3], ['elementId' => $ids[2], 'ownerId' => $x->id], updateTimestamp: false);
        Db::upsert('{{%elements_owners}}', ['elementId' => $ownY->id, 'ownerId' => $x->id, 'sortOrder' => 2]);
        $this->assertSame(['X', '- Y1', '- Y1 (variant)', '- Y2', '- Y3', 'K'], $this->shown($page, $on));

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on));
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R44-O-7: a variant's own group can show a block twice too, when two people saved it in their slideouts. Only they
     * know which one is right. While something's typed in the group's slideout and not saved, the group was taken for
     * the page's, and the block that the variant had changed was taken out
     *
     * @group needs-slideouts
     */
    public function testABlockThatsTwiceInTheVariantsOwnGroupStays(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testWithSlideouts();
        $this->giveTheVariantItsOwnBlock($on);
        [$ownX] = $this->blocksOf($test->getVariantEntry(), $matrix);
        Db::upsert('{{%elements_owners}}', ['elementId' => $this->idsIn($page, $on)[1], 'ownerId' => $ownX->id, 'sortOrder' => 4]);
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', '- Y1', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        EntryForm::of($test->getVariantEntry(), $this->admin)->open($matrix, 'X')->type('X (typed)');

        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
    }

    /**
     * R44-O-8: with Craft 5.9.0 to 5.12.1, a variant never got what the page changed in a field that's required (see
     * RequiredBlocks), and a block it lacked looked like one that its editor had taken out. After the update it gets it.
     * What the editor takes out after that stays out
     */
    public function testABlockThatNeverReachedTheVariantDoesAfterTheUpdate(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->makeRequired($page, $matrix);
        $draft = $test->getVariantEntry();
        SwitchedOff::during(function () use ($on, $page, $test, $draft, $matrix, $group): void {
            $this->addBlock($on, $page, 'New');
            // (merged, as far as Craft knows)
            $now = Db::prepareDateForDb(new \DateTime());
            Db::update('{{%elements}}', ['dateLastMerged' => $now], ['id' => $draft->id], updateTimestamp: false);
            Clock::nextSecond();
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        });
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($draft, $matrix));

        $plugin = ABTestCraft::getInstance();
        $jobs = $this->jobsOf(function () use ($plugin): void {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $plugin->variantRepairs->repairOnce();
        });
        // (Craft didn't do that before 5.9.0: there, the variant's editor has taken it out)
        $isAffected = version_compare(Craft::$app->getVersion(), '5.9.0', '>=');
        $this->assertSame($isAffected, isset($jobs[(int) $page->id]));
        $plugin->variantDrafts->catchUpWithPage((int) $page->id);
        $variant = ['X', 'K (variant)', ...($isAffected ? ['New'] : [])];
        $this->assertSame($variant, $this->blockTitles($draft, $matrix));

        Clock::nextSecond();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K (variant)']);
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($draft, $matrix));
        $this->publishWinner($test);
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($page, $matrix));
    }

    /** Craft says when the site got 5.10, also if it started with that or a later one */
    public function testItsKnownWhenTheSiteGotCraft510(): void
    {
        $hasIt = version_compare(Craft::$app->getVersion(), '5.10.0', '>=');
        $this->assertSame($hasIt, UpdateTime::ofCraft510() !== null);
    }

    /**
     * R44-O-8: for that, the plugin has to know when it was updated, also where no page was tested yet at the time.
     * Otherwise it would take what the first variant's editors take out for something that never reached it
     */
    public function testTheTimeOfTheUpdateIsKnownWithoutAnyVariants(): void
    {
        $plugin = ABTestCraft::getInstance();
        [$drafts, $before] = [$plugin->variantDrafts, $plugin->state->get(VariantRepairsService::REPAIRED_KEY)];
        $plugin->set('variantDrafts', new class extends VariantDraftsService {
            public function hasDraftTests(): bool
            {
                return false;
            }

            public function pagesWithVariants(): array
            {
                return [];
            }
        });
        try {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $this->assertNull(UpdateTime::of1111());
            $earliest = Db::prepareDateForDb(new \DateTime());
            $plugin->variantRepairs->repairOnce();
            $this->assertGreaterThanOrEqual($earliest, UpdateTime::of1111());
            $this->assertLessThanOrEqual(Db::prepareDateForDb(new \DateTime()), UpdateTime::of1111());
        } finally {
            $plugin->set('variantDrafts', $drafts);
            if ($before !== null) {
                $plugin->state->set(VariantRepairsService::REPAIRED_KEY, $before);
            }
        }
    }

    /**
     * The update was undone for a while: what 1.11.0 did to variants then is repaired as well, once the site has 1.11.1
     * again. Versions before that wrote down only the time as their check ran, that's how it's known
     */
    public function testWhatHappenedWhileAnOlderVersionWasBackIsRepaired(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        [$plugin, $aMinuteAgo] = [ABTestCraft::getInstance(), time() - 61];
        $lastRun = $plugin->state->get(TestRulesService::TICK_STATE_KEY);
        $this->undo[] = fn() => $plugin->state->set(TestRulesService::TICK_STATE_KEY, (string) $lastRun);
        $this->updateAt('-1 day');
        $updatedAt = UpdateTime::of1111();
        $ids = $this->idsIn($page, $on);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $this->loseLinks([$this->blocksOf($test->getVariantEntry(), $matrix)[1]]);

        // The last check was one of 1.11.1's: the site has had that since yesterday
        $plugin->state->set(TestRulesService::TICK_STATE_KEY, $aMinuteAgo . TestRulesService::TICK_MARK);
        $this->assertArrayNotHasKey((int) $page->id, $this->jobsOf(fn() => $plugin->rules->tickNow()));
        $this->assertSame($updatedAt, UpdateTime::of1111());

        // It was one of 1.11.0's
        $plugin->state->set(TestRulesService::TICK_STATE_KEY, (string) $aMinuteAgo);
        $jobs = $this->jobsOf(fn() => $plugin->rules->tickNow());
        $this->assertGreaterThan($updatedAt, UpdateTime::of1111());
        $jobs[(int) $page->id]->execute(Craft::$app->getQueue());
        $this->assertItsACopyOfThePages($on, 'K (variant)', $ids);
        // (once)
        $updatedAt = UpdateTime::of1111();
        Clock::nextSecond();
        $plugin->rules->tickNow();
        $this->assertSame($updatedAt, UpdateTime::of1111());
    }

    /**
     * Someone's page waits while the plugin looks for what's to be repaired. On a site where that takes too long, the
     * rest is left to jobs
     */
    public function testLookingForWhatToRepairDoesntTakeLong(): void
    {
        $page = $this->testOnAPageWithAGroup()['page'];
        $plugin = ABTestCraft::getInstance();
        $repairs = $plugin->variantRepairs;
        $look = fn() => $this->jobsOf(function () use ($plugin): void {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $plugin->variantRepairs->repairOnce();
        });
        $this->assertArrayNotHasKey((int) $page->id, $look());
        $repairs->secondsToLook = 0.0;
        $this->assertArrayHasKey((int) $page->id, $look());
    }

    /**
     * A page that can't be looked at is left to a job, which logs what's wrong with it. It doesn't keep the plugin from
     * looking at the others
     */
    public function testAPageThatCantBeLookedAtKeepsNoOtherFromIt(): void
    {
        $plugin = ABTestCraft::getInstance();
        [$drafts, $before] = [$plugin->variantDrafts, $plugin->state->get(VariantRepairsService::REPAIRED_KEY)];
        // (a block of the variant's own is what asks whether it was kept)
        ['page' => $broken, 'test' => $test] = $on = $this->testOnAPageWithAGroup();
        $this->addBlock($on, $test->getVariantEntry(), 'Own');
        $page = $this->testOnAPageWithAGroup()['page'];
        $plugin->set('variantDrafts', new class extends VariantDraftsService {
            public function keptBlocksIn(int $copyId): array
            {
                throw new \RuntimeException('It can\'t be read');
            }
        });
        try {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $jobs = $this->jobsOf(fn() => $plugin->variantRepairs->repairOnce());
            $this->assertArrayHasKey((int) $broken->id, $jobs);
            $this->assertArrayNotHasKey((int) $page->id, $jobs);
            $this->assertNotNull($plugin->state->get(VariantRepairsService::REPAIRED_KEY));
        } finally {
            $plugin->set('variantDrafts', $drafts);
            if ($before !== null) {
                $plugin->state->set(VariantRepairsService::REPAIRED_KEY, $before);
            }
        }
    }

    /**
     * @return array<int, UpdateVariantDraftsJob> By page, the jobs that were pushed meanwhile. They don't get into the
     *     queue
     */
    private function jobsOf(\Closure $work): array
    {
        $jobs = [];
        $catch = function (PushEvent $event) use (&$jobs): void {
            if ($event->job instanceof UpdateVariantDraftsJob) {
                $jobs[$event->job->pageId] = $event->job;
                $event->handled = true;
            }
        };
        $queue = Craft::$app->getQueue();
        $queue->on(Queue::EVENT_BEFORE_PUSH, $catch);
        try {
            $work();
        } finally {
            $queue->off(Queue::EVENT_BEFORE_PUSH, $catch);
        }

        return $jobs;
    }

    /**
     * A page that shows block K twice, as 1.11.0 and earlier left it: its own, and the variant's changed copy
     *
     * @return array<string, mixed> See testOnAPageWithAGroup(), with that copy, and the IDs of the page's own blocks
     */
    private function pageWithABlockTwice(): array
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testWithSlideouts();
        $ids = $this->idsIn($page, $on);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
        $this->putOnPageAsOlderVersionsDid($copy, $page);
        // (as if that was a while ago: what's done to it from now on is newer)
        Clock::nextSecond();

        return $on + compact('copy', 'ids');
    }

    /**
     * The page's editor saves the page, which is when blocks are looked for that lost their link, and then hides one: a
     * variant's copy of it is hidden too
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     */
    private function hideOnPage(array $on, string $title): void
    {
        ['page' => $page, 'matrix' => $matrix, 'group' => $group] = $on;
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        Clock::nextSecond();
        $hidden = ['enabled' => false] + $group($title, null);
        $this->saveBlocks($this->fresh($page), $matrix, $this->blockTitles($page, $matrix), [$title => $hidden]);
    }

    /**
     * An editor saves an entry with these blocks and a new one, which they don't show yet
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @param string[] $keep
     */
    private function addHiddenBlock(array $on, Entry $entry, array $keep, string $title): void
    {
        $entry = $this->fresh($entry);
        $kept = array_filter($this->blocksOf($entry, $on['matrix']), fn(Entry $b) => in_array($b->title, $keep, true));
        $entry->setFieldValue($on['matrix'], [
            'sortOrder' => [...array_map('strval', array_column($kept, 'id')), 'new1'],
            'entries' => ['new1' => ['enabled' => false] + $on['group']($title, null)],
        ]);
        $this->saveAs($entry, []);
        Clock::nextSecond();
    }

    /** A page, or a variant, as it is in the database */
    private function fresh(Entry $entry): Entry
    {
        return Entry::find()->id($entry->id)->siteId($entry->siteId)->status(null)->drafts(null)->one();
    }

    /**
     * What Craft's clean-up (`gc`) does: its records of what was changed in elements that aren't drafts or copies, and
     * have no drafts, are gone
     *
     * @param int[] $ids
     */
    private function forgetChangesOf(array $ids): void
    {
        foreach (['{{%changedattributes}}', '{{%changedfields}}'] as $table) {
            Db::delete($table, ['elementId' => $ids]);
        }
    }

    /**
     * The variant has changed Y1, and what it wrote is in the page's own Y1, which belongs to the variant's own group
     * now (R44-S6)
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     */
    private function giveThePagesBlockToTheVariant(array $on): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        $this->giveTheVariantItsOwnBlock($on);
        [$ownX] = $this->blocksOf($test->getVariantEntry(), $matrix);
        [$ownY] = $this->blocksOf($ownX, $inner);
        Craft::$app->getElements()->deleteElement($ownY, true);
        [$y] = $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner);
        SwitchedOff::during(fn() => $this->saveAs($y, ['title' => 'Y1 (variant)']));
        Db::update('{{%entries}}', ['primaryOwnerId' => $ownX->id], ['id' => $y->id], updateTimestamp: false);
        Db::upsert('{{%elements_owners}}', ['elementId' => $y->id, 'ownerId' => $ownX->id, 'sortOrder' => 1]);
        Clock::nextSecond();
    }

    /** What the page has now has been merged into the variant, as far as 1.11.0 could */
    private function countAsMerged(Entry $draft): void
    {
        $now = Db::prepareDateForDb(new \DateTime());
        Db::update('{{%elements}}', ['dateLastMerged' => $now], ['id' => $draft->id], updateTimestamp: false);
    }

    /**
     * What saving a slideout did to a copy up to Craft 5.9, some time ago
     *
     * @param ElementInterface[] $blocks
     */
    private function loseLinks(array $blocks): void
    {
        $ids = array_map(fn(ElementInterface $block) => (int) $block->id, $blocks);
        Db::update('{{%elements}}', ['canonicalId' => null, 'dateLastMerged' => null], ['id' => $ids], updateTimestamp: false);
        $this->forgetChangesOf($ids);
    }

    /**
     * What saving a page did up to Craft 5.9 to a block that was opened twice before: the page has a new one instead
     *
     * @param array<string, mixed> $changes What was changed in it
     */
    private function replaceAsCraftDid(Entry $old, Entry $page, array $changes): Entry
    {
        $elements = Craft::$app->getElements();
        $new = $elements->duplicateElement($old, ['primaryOwner' => $page, 'owner' => $page] + $changes);
        $elements->deleteElement($old);

        return $new;
    }

    /**
     * A page that got a new group in place of X that way, as 1.11.0 merged it into the variant, which had changed X: its
     * order, and its title or a block inside. With what the page's editor did in it: they changed a block, and added and
     * deleted one. A second variant had changed three blocks inside, and deleted one of them
     *
     * @param string $title What the first variant calls it: X if it changed a block inside
     * @return array<string, mixed> See testOnAPageWithAGroup()
     */
    private function variantWithAReplacedGroupTwice(string $title): array
    {
        $on = $this->testOnAPageWithAGroup(2);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $elements = Craft::$app->getElements();
        [$x] = $this->blocksOf($page, $matrix);
        $y2 = $this->blocksOf($x, $inner)[1];
        $elements->duplicateElement($y2, [
            'primaryOwner' => $x, 'owner' => $x, 'title' => 'Y2, too', 'slug' => 'y2-too', 'sortOrder' => 4,
        ]);
        Clock::nextSecond();
        [$y1, $y2, $y3, $y2b] = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group($title, [
            'sortOrder' => [$y3, $y1, $y2, $y2b],
            'entries' => $title === 'X' ? [$y1 => $item('Y1 (variant)')] : [],
        ])]);
        $this->saveBlocks($test->getVariantEntry('variant2'), $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => [$y1, $y2, $y3, $y2b],
            'entries' => [
                $y1 => $item('Y1 (second)'), $y3 => $item('Y3 (second)'), $y2b => $item('Y2, too (second)'),
            ],
        ])]);
        $second = $test->getVariantEntry('variant2');
        $ids = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($this->blocksOf($second, $matrix)[0], $inner));
        $this->saveBlocks($second, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => array_slice($ids, 1), 'entries' => [],
        ])]);

        SwitchedOff::during(function () use ($x, $page, $inner, $item, $elements): void {
            $new = $this->replaceAsCraftDid($x, $page, ['title' => 'X, corrected']);
            [$y1, $y2, $y3, $y2b] = $this->blocksOf($new, $inner);
            $elements->deleteElement($y2b, true);
            $new->setFieldValue($inner, [
                'sortOrder' => [(string) $y1->id, (string) $y2->id, (string) $y3->id, 'new1'],
                'entries' => [(string) $y2->id => $item('Y2, corrected'), 'new1' => $item('Y4')],
            ]);
            $this->saveAs($new, []);
        });
        $this->mergeAsOlderVersionsDid($page);
        $this->tenMinutesPass($page);

        return $on;
    }

    /** What 1.11.0 did as a page was saved: the variants got its changes, and nothing was repaired */
    private function mergeAsOlderVersionsDid(Entry $page): void
    {
        Clock::nextSecond();
        $plugin = ABTestCraft::getInstance();
        $repairs = $plugin->variantRepairs;
        $plugin->set('variantRepairs', new class () extends VariantRepairsService {
            public function repairPage(int $pageId): bool
            {
                return false;
            }
        });
        try {
            $plugin->variantDrafts->catchUpWithPage((int) $page->id);
        } finally {
            $plugin->set('variantRepairs', $repairs);
        }
        Clock::nextSecond();
    }

    /** All that was done to a page and its variants so far was ten minutes earlier */
    private function tenMinutesPass(Entry $page): void
    {
        $columns = [
            'elements' => ['dateCreated', 'dateUpdated', 'dateLastMerged', 'dateDeleted'],
            'changedattributes' => ['dateUpdated'],
            'changedfields' => ['dateUpdated'],
        ];
        foreach ($columns as $table => $names) {
            $earlier = fn(string $name) => new Expression("[[{$name}]] - INTERVAL '10' MINUTE");
            $isLater = ['>=', $table === 'elements' ? 'id' : 'elementId', $page->id];
            Db::update("{{%{$table}}}", array_map($earlier, array_combine($names, $names)), $isLater, updateTimestamp: false);
        }
    }

    /** A block was put in place of another the same way before: that has the same post date and slug, and is gone */
    private function giveAnEarlierOne(Entry $block, Entry $page): void
    {
        $elements = Craft::$app->getElements();
        $earlier = $elements->duplicateElement($block, ['primaryOwner' => $page, 'owner' => $page]);
        $elements->deleteElement($earlier);
        $then = Db::prepareDateForDb(new \DateTime('-30 minutes'));
        $dates = ['dateCreated' => $then, 'dateDeleted' => $then];
        Db::update('{{%elements}}', $dates, ['id' => $earlier->id], updateTimestamp: false);
    }

    /**
     * Save an entry's blocks: only these
     *
     * @param array<int|string> $ids
     */
    private function keepBlocks(Entry $entry, string $matrix, array $ids): void
    {
        $entry->setFieldValue($matrix, ['sortOrder' => array_map('strval', $ids), 'entries' => []]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        Clock::nextSecond();
    }

    /** All blocks that are added from here on are made in the same minute: Craft has only that as their post date */
    private function giveAllTheSamePostDate(): void
    {
        $date = new \DateTime('-20 seconds');
        $give = function (ModelEvent $event) use ($date): void {
            if ($event->isNew && $event->sender->fieldId !== null) {
                $event->sender->postDate = $date;
            }
        };
        Event::on(Entry::class, Element::EVENT_BEFORE_SAVE, $give);
        $this->undo[] = fn() => Event::off(Entry::class, Element::EVENT_BEFORE_SAVE, $give);
    }

    /** A copy of a block, as Craft's merge gave a draft one of each that's newer than the draft, before 5.9.7 */
    private function giveCopyAsCraftDid(Entry $block, Entry $draft): Entry
    {
        return Craft::$app->getElements()->duplicateElement($block, [
            'canonicalId' => $block->id,
            'primaryOwner' => $draft,
            'owner' => $draft,
            'propagating' => false,
        ]);
    }

    /**
     * That the variant's version of block K gets what the page changes in it, and takes its place once it's published
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @param string|null $kept Its title there, if it's there
     * @param int[] $ids The page's own blocks
     */
    private function assertItsACopyOfThePages(array $on, ?string $kept, array $ids): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['K' => ['enabled' => false] + $group('K', null)]);
        $items = ['X', '- Y1', '- Y2', '- Y3'];
        $this->assertSame([...$items, 'K (hidden)'], $this->shown($page, $on));
        $variant = $kept === null ? $items : [...$items, "{$kept} (hidden)"];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
        $this->assertSame(array_slice($ids, 0, count($variant)), $this->idsIn($page, $on), 'Still the same blocks');
    }

    /** What Craft's merge did to a variant's copy of a block with 1.11.0 and earlier (R43-1): it's the page's as well */
    private function putOnPageAsOlderVersionsDid(Entry $copy, Entry $onPage): void
    {
        // (right after the page's own: at the same place, Postgres gives them in any order)
        $place = $copy->getSortOrder() + 1;
        Db::update('{{%elements_owners}}', ['sortOrder' => new Expression('[[sortOrder]] + 1')], [
            'and', ['ownerId' => $onPage->id], ['>=', 'sortOrder', $place],
        ], updateTimestamp: false);
        Db::update('{{%entries}}', ['primaryOwnerId' => $onPage->id], ['id' => $copy->id], updateTimestamp: false);
        $now = Db::prepareDateForDb(new \DateTime());
        Db::update('{{%elements}}', ['dateLastMerged' => $now], ['id' => $copy->id], updateTimestamp: false);
        Db::upsert('{{%elements_owners}}', ['elementId' => $copy->id, 'ownerId' => $onPage->id, 'sortOrder' => $place]);
    }
}
