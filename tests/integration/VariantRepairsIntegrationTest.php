<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\VariantDraftsService;
use livehand\abtestcraft\services\VariantRepairsService;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\EntryForm;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\SwitchedOff;
use livehand\abtestcraft\tests\Support\TestedPages;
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
     * VariantBlocksIntegrationTest). It's a copy of the page's block again: it gets what the page changes in that, and
     * takes its place once it's published
     */
    public function testABlockOfTheVariantsThatWasACopyOfNothingIsOneOfThePagesAgain(): void
    {
        // What the merge gave the variant of a block the page got during the test, next to its own copy of that
        foreach (['a copy, before 5.9.7', "the page's own"] as $second) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
            $this->giveTheVariantItsOwnBlock($on);
            $this->addBlock($on, $page, 'New');
            $ids = $this->idsIn($page, $on);
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K', 'New'], [
                'K' => $group('K (variant)', null),
                'New' => $group('New (variant)', null),
            ]);
            $this->addBlock($on, $test->getVariantEntry(), 'Own');
            $draft = $test->getVariantEntry();
            $blocks = $this->blocksOf($draft, $matrix);
            $lost = array_map(
                fn(Entry $block) => (int) $block->id,
                [...$blocks, $this->blocksOf($blocks[0], $inner)[0]]
            );
            Db::update('{{%elements}}', ['canonicalId' => null], ['id' => $lost], updateTimestamp: false);
            // (Craft recorded that these were the page's, as they were copied in a slideout)
            $this->recordAsMoved($lost[2], (int) $page->siteId);
            $secondId = $second === "the page's own"
                ? end($ids)
                : (int) $this->giveCopyAsCraftDid($this->blocksOf($page, $matrix)[2], $draft)->id;
            foreach ([4 => $secondId, 5 => $lost[3]] as $place => $id) {
                Db::upsert('{{%elements_owners}}', ['elementId' => $id, 'ownerId' => $draft->id, 'sortOrder' => $place]);
            }
            $this->assertSame(
                ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K (variant)', 'New (variant)', 'New', 'Own'],
                $this->shown($draft, $on)
            );
            // (and someone's own draft of the page has one of them, from when the page showed it)
            $own = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, provisional: true);
            $key = ['elementId' => $ids[4], 'ownerId' => $own->id];
            Db::update('{{%elements_owners}}', ['elementId' => $lost[1]], $key, updateTimestamp: false);
            $this->assertSame(['X', 'K (variant)', 'New'], $this->blockTitles($own, $matrix));

            SwitchedOff::during(fn() => $this->saveBlocks($page, $matrix, ['X', 'K', 'New'], [
                'X' => $group('X', [
                    'sortOrder' => array_map('strval', array_slice($ids, 1, 3)),
                    'entries' => [(string) $ids[1] => ['enabled' => false] + $item('Y1')],
                ]),
                'K' => ['enabled' => false] + $group('K', null),
                'New' => ['enabled' => false] + $group('New', null),
            ]));
            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame(
                ['X', '- Y1 (hidden)', '- Y2', '- Y3', 'K (hidden)', 'New (hidden)'],
                $this->shown($page, $on),
                $second
            );
            $variant = [
                'X', '- Y1 (variant) (hidden)', '- Y2', '- Y3', 'K (variant) (hidden)', 'New (variant) (hidden)', 'Own',
            ];
            $this->assertSame($variant, $this->shown($draft, $on), $second);
            $this->assertSame($ids, $this->idsIn($own, $on), "The page's own ($second)");
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), $second);
            $this->assertSame($ids, array_slice($this->idsIn($page, $on), 0, -1), "Still the same blocks ($second)");
        }
    }

    /**
     * R44-O-1: someone opened a block twice before they saved the page, and the page got a new one in its place. The
     * variant's copy was one of a block that's gone, and the variant got the new one as well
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
            $elements = Craft::$app->getElements();
            SwitchedOff::during(function () use ($elements, $page, $matrix, $draft, $second): void {
                foreach ($this->blocksOf($page, $matrix) as $old) {
                    $new = $elements->duplicateElement($old, ['primaryOwner' => $page, 'owner' => $page]);
                    $elements->deleteElement($old);
                    if ($second === 'a copy') {
                        $this->giveCopyAsCraftDid($new, $draft);
                    } else {
                        Db::upsert('{{%elements_owners}}', ['elementId' => $new->id, 'ownerId' => $draft->id, 'sortOrder' => 3]);
                    }
                }
            });
            $ids = $this->idsIn($page, $on);
            $this->assertCount(4, $this->blocksOf($draft, $matrix));

            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->saveBlocks($page, $matrix, ['X', 'K'], ['K' => ['enabled' => false] + $group('K', null)]);
            $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K (hidden)'], $this->shown($page, $on), $second);
            $variant = ['X (variant)', '- Y1 (variant)', '- Y2', '- Y3', 'K (variant) (hidden)'];
            $this->assertSame($variant, $this->shown($draft, $on), $second);
            $this->publishWinner($test);
            $this->assertSame($variant, $this->shown($page, $on), $second);
            $this->assertSame($ids, $this->idsIn($page, $on), "Still the same blocks ($second)");
        }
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
     * R44-E-1: nor is a block of the variant's own taken for a copy of the page's
     */
    public function testABlockOfTheVariantsOwnStaysOne(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X']);
        $this->addBlock($on, $test->getVariantEntry(), 'K');
        $own = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
        // (added later than the page's, which was there when the test was made)
        Db::update('{{%entries}}', ['postDate' => '2020-01-01 00:00:00'], ['id' => $this->idsIn($page, $on)], updateTimestamp: false);

        $this->saveBlocks($page, $matrix, ['X', 'K'], ['K' => ($on['group'])('K, corrected', null)]);
        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $blocks = $this->blocksOf($test->getVariantEntry(), $matrix);
        $this->assertSame(['X', 'K'], array_column($blocks, 'title'));
        $this->assertSame([(int) $own->id, (int) $own->id], [(int) $blocks[1]->id, (int) $blocks[1]->getCanonicalId()]);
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
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testWithSlideouts();
            $this->giveTheVariantItsOwnBlock($on);
            $ids = $this->idsIn($page, $on);
            [$ownX] = $this->blocksOf($test->getVariantEntry(), $matrix);
            [$ownY] = $this->blocksOf($ownX, $inner);
            Craft::$app->getElements()->deleteElement($ownY, true);
            [$y] = $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner);
            SwitchedOff::during(fn() => $this->saveAs($y, ['title' => 'Y1 (variant)']));
            Db::update('{{%entries}}', ['primaryOwnerId' => $ownX->id], ['id' => $y->id], updateTimestamp: false);
            Db::upsert('{{%elements_owners}}', ['elementId' => $y->id, 'ownerId' => $ownX->id, 'sortOrder' => 1]);
            Clock::nextSecond();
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
            public function hasKeptBlocks(int $copyId): bool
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
        Db::update('{{%elements_owners}}', ['sortOrder' => new \yii\db\Expression('[[sortOrder]] + 1')], [
            'and', ['ownerId' => $onPage->id], ['>=', 'sortOrder', $place],
        ], updateTimestamp: false);
        Db::update('{{%entries}}', ['primaryOwnerId' => $onPage->id], ['id' => $copy->id], updateTimestamp: false);
        $now = Db::prepareDateForDb(new \DateTime());
        Db::update('{{%elements}}', ['dateLastMerged' => $now], ['id' => $copy->id], updateTimestamp: false);
        Db::upsert('{{%elements_owners}}', ['elementId' => $copy->id, 'ownerId' => $onPage->id, 'sortOrder' => $place]);
    }
}
