<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Composer\InstalledVersions;
use Craft;
use craft\db\Query;
use craft\elements\ContentBlock;
use craft\elements\Entry;
use craft\fields\Matrix;
use craft\helpers\Db;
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
                    // (this page's variant only, and only once. A variant with its own copy of a block is nothing to repair)
                    $other = $this->testOnAPageWithAGroup();
                    $changed = ['K' => ($other['group'])('K (variant)', null)];
                    $this->saveBlocks($other['test']->getVariantEntry(), $matrix, ['X', 'K'], $changed);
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
     * editor removed since. Another block is no reason, though (R44-D-x17), nor one like it that was there before
     */
    public function testABlockOlderVersionsTookFromTheVariantStaysAwayWhenItWasReplaced(): void
    {
        $cases = [
            'added to the variant' => ['K (Variant)', ['X', 'K (Variant)']],
            'another added' => ['Another', ['X', 'K (variant)', 'Another']],
            'one like it was there before' => [null, ['X', 'K (variant)', 'K (variant)']],
            'removed from the page' => [null, ['X']],
        ];
        foreach ($cases as $since => [$added, $expected]) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
            if ($since === 'one like it was there before') {
                $this->addBlock($on, $test->getVariantEntry(), 'K (variant)');
            }
            $this->putOnPageAsOlderVersionsDid($copy, $page);
            $this->assertTrue(Craft::$app->getElements()->deleteElement($copy));
            if ($added !== null) {
                $this->addBlock($on, $test->getVariantEntry(), $added);
            }
            $onPage = $since === 'removed from the page' ? ['X'] : ['X', 'K'];
            $this->saveBlocks($this->fresh($page), $matrix, $onPage);
            $this->assertSame($expected, $this->blockTitles($test->getVariantEntry(), $matrix), $since);
            $this->assertSame($onPage, $this->blockTitles($page, $matrix), $since);
        }
    }

    /**
     * Reviewer A of R46: nor one from an earlier test. A later test's variant can have a place for it too: up to
     * 5.12.6, Craft gives a new draft one. Once its editor had removed the block, the earlier test's words were in it
     */
    public function testABlockTakenFromAnEarlierTestsVariantStaysAway(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (earlier test)', null)]);
        $this->putOnPageAsOlderVersionsDid($this->blocksOf($test->getVariantEntry(), $matrix)[1], $page);
        SwitchedOff::during(function () use ($page, $test, $matrix): void {
            $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K']);
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_CONTROL));
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->delete($test));
        });
        RequestEnd::reach();
        Clock::nextSecond();

        $later = $this->createTest($this->fresh($page), Test::STATUS_RUNNING);
        $this->saveBlocks($later->getVariantEntry(), $matrix, ['X']);
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        RequestEnd::reach();
        $this->assertSame(['X'], $this->blockTitles($later->getVariantEntry(), $matrix));
        $this->publishWinner($later);
        $this->assertSame(['X'], $this->blockTitles($page, $matrix));
    }

    /** @return array<string, array{string, string[]}> What else the variant has, and what it has after the repair */
    public static function whatTheVariantHasToo(): array
    {
        return [
            'its own version' => ['K', ['X', 'K (own)']],
            // (one from Craft 4, or made by a script. Its copy has got one)
            'its own version of a block without a slug' => ['K, without a slug', ['X', 'K (own)']],
            'its own version of another block' => ['X', ['X (own)', 'K']],
            'another block of the same name' => ['', ['X', 'K', 'K']],
        ];
    }

    /**
     * R43-1: nor if the variant still has its own version of that block, which has lost its link (R44-E-1). The merge
     * had given it a second one, and that's what was taken
     *
     * @dataProvider whatTheVariantHasToo
     */
    public function testABlockOlderVersionsTookFromTheVariantStaysAwayIfItHasAnotherVersion(string $of, array $expected): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        [, $k] = $this->blocksOf($page, $matrix);
        if ($of === '') {
            $this->saveBlocks($draft, $matrix, ['X']);
            $this->addBlock($on, $draft, 'K');
        } else {
            $this->saveBlocks($draft, $matrix, ['X', 'K'], [$of[0] => $group("{$of[0]} (own)", null)]);
            $this->loseLinks([$this->blocksOf($draft, $matrix)[$of === 'X' ? 0 : 1]]);
            $this->saveBlocks($draft, $matrix, $of === 'X' ? ['X (own)'] : ['X', 'K (own)']);
        }
        $second = $this->giveCopyAsCraftDid($k, $draft);
        if ($of === 'K, without a slug') {
            Db::update('{{%elements_sites}}', ['slug' => null], ['elementId' => [$k->id, $second->id]], updateTimestamp: false);
        }
        $this->putOnPageAsOlderVersionsDid($second, $page);
        $this->assertTrue(Craft::$app->getElements()->deleteElement($second));
        Clock::nextSecond();

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
        $this->assertSame($expected, $this->blockTitles($draft, $matrix));
        $this->publishWinner($test);
        $this->assertSame($expected, $this->blockTitles($page, $matrix));
    }

    /**
     * The same for a content block, which is the only one in its field
     *
     * @group needs-content-blocks
     */
    public function testAContentBlockOlderVersionsTookFromTheVariantStaysAwayIfItHasAnotherVersion(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        [$note, $text] = $this->contentBlock($on);
        $noteIn = fn(Entry $owner): ContentBlock => $this->blocksOf($owner, $matrix)[0]->getFieldValue($note);
        $type = function (Entry $owner, string $typed) use ($matrix, $group, $note, $text): void {
            $block = $group('X', null);
            $block['fields'] = [$note => ['fields' => [$text => $typed]]];
            $this->saveBlocks($owner, $matrix, ['X', 'K'], ['X' => $block]);
        };
        $draft = $test->getVariantEntry();
        $type($page, 'Note');
        $type($draft, 'Note (own)');
        [$onPage, $own] = [$noteIn($page), $noteIn($draft)];
        $this->assertSame((int) $onPage->id, (int) $own->getCanonicalId());
        Db::update('{{%elements}}', ['canonicalId' => null, 'dateLastMerged' => null], ['id' => $own->id], updateTimestamp: false);
        [$x, $ownX] = [$this->blocksOf($page, $matrix)[0], $this->blocksOf($draft, $matrix)[0]];
        $second = Craft::$app->getElements()->duplicateElement($onPage, [
            'canonicalId' => $onPage->id, 'primaryOwner' => $x, 'owner' => $x, 'propagating' => false,
        ]);
        Db::upsert('{{%elements_owners}}', ['elementId' => $second->id, 'ownerId' => $ownX->id, 'sortOrder' => 1]);
        $this->assertTrue(Craft::$app->getElements()->deleteElement($second));
        Clock::nextSecond();

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertTrue(ContentBlock::find()->id($second->id)->siteId($page->siteId)->status(null)->trashed()->exists());
        $texts = fn(): array => [(string) $noteIn($page)->getFieldValue($text), (string) $noteIn($draft)->getFieldValue($text)];
        $this->assertSame(['Note', 'Note (own)'], $texts());
        $this->publishWinner($test);
        $this->assertSame('Note (own)', (string) $noteIn($page)->getFieldValue($text));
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

    /** @return array<string, array{string, bool, 2?: bool}> */
    public static function slideoutsLeftOpen(): array
    {
        $states = [
            'of the group around it, while it\'s on the page twice' => ['twice', true],
            'of the group around it, while it\'s gone from the variant' => ['gone', true],
            'of the group around it, while the page\'s is the variant\'s' => ['taken', true],
            'its own, while it\'s on the page twice' => ['twice', false],
        ];
        // (before Craft 5.10, that was in the variant at once. Not skipped there: GitHub's jobs fail if any test is)
        if (version_compare((string) InstalledVersions::getVersion('craftcms/cms'), '5.10', '>=')) {
            $states['of the group around it, with a change of it, while it\'s on the page twice'] = ['twice', true, true];
        }

        return $states;
    }

    /**
     * Someone typed in a slideout of the variant's, and closed it without saving. That's a draft of the block, which they
     * go on with as they open it again. Saving it doesn't undo what was repaired meanwhile: the variant keeps its block,
     * and the page doesn't get it
     *
     * @group needs-slideouts
     * @dataProvider slideoutsLeftOpen
     */
    public function testASlideoutThatWasLeftOpenDoesntUndoARepair(string $state, bool $isInside, bool $isTypedIn = false): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item] = $on;
        $this->showAs('cards', $matrix);
        $this->showAs($isTypedIn ? Matrix::VIEW_MODE_BLOCKS : 'cards', $inner);
        $draft = $test->getVariantEntry();
        $state === 'taken' ? $this->giveThePagesBlockToTheVariant($on) : $this->giveTheVariantItsOwnBlock($on);
        [$ownX] = $this->blocksOf($draft, $matrix);
        if ($state !== 'taken') {
            $this->putOnPageAsOlderVersionsDid(...($isInside
                ? [$this->blocksOf($ownX, $inner)[0], $this->blocksOf($page, $matrix)[0]]
                : [$ownX, $page]));
        }
        $form = EntryForm::of($draft, $this->admin);
        SwitchedOff::during(function () use ($form, $matrix, $inner, $item, $isTypedIn): void {
            $slideout = $form->open($matrix, 'X')->type('X (typed)');
            if ($isTypedIn) {
                $shown = $slideout->blocks($inner);
                $slideout->type(null, [$inner => [
                    'sortOrder' => array_values($shown),
                    'entries' => ["uid:{$shown['Y1 (variant)']}" => $item('Y1 (typed)')],
                ]]);
            }
        });
        if ($state === 'gone') {
            Craft::$app->getElements()->deleteElement($this->blocksOf($ownX, $inner)[0]);
        }

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $onPage = ['X', $state === 'taken' ? '- Y1 (variant)' : '- Y1', '- Y2', '- Y3', 'K'];
        $this->assertSame($onPage, $this->shown($page, $on), 'The page, repaired');
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on), 'The variant, repaired');
        $ids = $this->idsIn($page, $on);

        $slideout = $form->open($matrix, 'X');
        $y1 = $isTypedIn ? 'Y1 (typed)' : 'Y1 (variant)';
        $this->assertSame([$y1, 'Y2', 'Y3'], $slideout->shown($inner));
        $slideout->type('X (saved)')->save();
        $form->save();
        $variant = ['X (saved)', "- {$y1}", '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on), 'The variant, once the slideout is saved');
        $this->assertSame($onPage, $this->shown($page, $on), 'The page, once the slideout is saved');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on), 'Published');
        $this->assertSame($ids, $this->idsIn($page, $on), 'Still the same blocks');
    }

    /**
     * R43-1: with several variants, the others got that copy too. What someone hadn't saved yet in a slideout of one of
     * them has that one's own block again, although they had deleted that and not the copy
     *
     * @group needs-slideouts
     */
    public function testASlideoutOfAnotherVariantHasThatOnesBlockAgain(): void
    {
        foreach (['Y1', 'Y1 (second)'] as $theirs) {
            $on = $this->testWithSlideouts(1, 2);
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
            $this->showAs('cards', $matrix);
            $this->showAs('cards', $inner);
            [$first, $second] = [$test->getVariantEntry(), $test->getVariantEntry('variant2')];
            $this->giveTheVariantItsOwnBlock($on);
            [$x] = $this->blocksOf($page, $matrix);
            $ys = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
            $this->saveBlocks($second, $matrix, ['X', 'K'], ['X' => $group('X (second)', [
                'sortOrder' => $ys,
                'entries' => $theirs === 'Y1' ? [] : [$ys[0] => $item($theirs)],
            ])]);
            [$copy] = $this->blocksOf($this->blocksOf($first, $matrix)[0], $inner);
            foreach ([$this->blocksOf($second, $matrix)[0], $x] as $alsoIn) {
                $this->putOnPageAsOlderVersionsDid($copy, $alsoIn);
            }
            $form = EntryForm::of($second, $this->admin);
            SwitchedOff::during(
                fn() => $form->open($matrix, 'X (second)')->remove($inner, $theirs)->type('X (typed)')
            );

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $slideout = $form->open($matrix, 'X (second)');
            $this->assertSame([$theirs, 'Y2', 'Y3'], $slideout->shown($inner));
            $slideout->type('X (saved)')->save();
            $form->save();
            $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
            $this->assertSame(['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'], $this->shown($first, $on));
            $this->assertSame(['X (saved)', "- {$theirs}", '- Y2', '- Y3', 'K'], $this->shown($second, $on));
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

    /** @return array<string, array{bool, int}> */
    public static function blocksOnTheirOwn(): array
    {
        return [
            'lost their links' => [false, 1],
            'lost their links, on a page in two languages' => [false, 2],
            'duplicates' => [true, 1],
        ];
    }

    /**
     * R44-E-1: up to Craft 5.9.12, what was corrected in the variant's slideout twice was a copy of nothing since (see
     * VariantBlocksIntegrationTest). An editor's duplicate, kept instead of the block it was made from, looks the same.
     * So it stays what it is, the variant's own: it doesn't get what the page changes, and it's published as the
     * variant shows it. If the page's group is deleted, the variant's keeps the blocks inside, too
     *
     * @dataProvider blocksOnTheirOwn
     */
    public function testABlockThatsACopyOfNothingStaysTheVariantsOwn(bool $areDuplicates, int $languages): void
    {
        $this->useLanguages($languages);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        if ($areDuplicates) {
            $made = array_map(fn(Entry $block) => Craft::$app->getElements()->duplicateElement($block, [
                'primaryOwner' => $draft, 'owner' => $draft,
            ]), $this->blocksOf($draft, $matrix));
            $this->keepBlocks($this->fresh($draft), $matrix, array_column($made, 'id'));
        }
        $this->giveTheVariantItsOwnBlock($on);
        $this->saveBlocks($this->fresh($draft), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        [$ownX, $ownK] = $this->blocksOf($draft, $matrix);
        if (!$areDuplicates) {
            $this->loseLinks([$ownX, $ownK, $this->blocksOf($ownX, $inner)[0]]);
        }
        $ids = $this->idsIn($draft, $on);
        $this->assertFalse(ABTestCraft::getInstance()->variantRepairs->repairPage((int) $page->id), 'Nothing to repair');

        // (Y2 is still the page's, or a duplicate)
        $ys = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
        $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K'], [
            'X' => ['enabled' => false] + $group('X, corrected', ['sortOrder' => [...$ys, 'new1'], 'entries' => [
                $ys[0] => $item('Y1, corrected'), $ys[1] => $item('Y2, corrected'), 'new1' => $item('Y4'),
            ]]),
            'K' => ['enabled' => false] + $group('K, corrected', null),
        ]);
        $y2 = $areDuplicates ? '- Y2' : '- Y2, corrected';
        $variant = ['X', '- Y1 (variant)', $y2, '- Y3', 'K (variant)'];
        $this->assertSame($variant, $this->shown($draft, $on), 'Corrected on the page');
        $this->saveBlocks($this->fresh($page), $matrix, []);
        RequestEnd::reach();
        $this->assertSame([], $this->shown($page, $on));
        $this->assertSame($variant, $this->shown($draft, $on), 'Deleted from the page');
        $this->assertSame($ids, $this->idsIn($draft, $on), 'Still the same blocks');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on), 'Published');
    }

    /**
     * R44-E-1: also if it's only the order of the blocks inside that the variant has changed. And if a colleague's
     * change gives the page its group back, with those blocks: they're the page's again, and once it's deleted there
     * again, the variant's group keeps them
     */
    public function testAGroupThatsACopyOfNothingKeepsTheBlocksInsideWheneverThePageDeletesIts(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        [$y1, $y2, $y3] = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => [$y3, $y1, $y2], 'entries' => []])]);
        $this->loseLinks([$this->blocksOf($draft, $matrix)[0]]);
        $variant = ['X', '- Y3', '- Y1', '- Y2', 'K'];
        $this->assertSame($variant, $this->shown($draft, $on));

        foreach (['once', 'again'] as $when) {
            $this->saveBlocks($this->fresh($page), $matrix, ['K']);
            RequestEnd::reach();
            $this->assertSame(['K'], $this->shown($page, $on), $when);
            $this->assertSame($variant, $this->shown($draft, $on), "Deleted from the page {$when}");
            if ($when === 'once') {
                $this->revertTo($on['revision']);
                $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
                $this->assertSame($variant, $this->shown($draft, $on), 'Back on the page');
            }
        }
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-E-1: one that was added to the page during the test is in the variant twice, as the merge gave it to the
     * variant again. Its editor may also have duplicated it. So it's theirs to delete one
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
                $variant = ['X', '- Y1', '- Y2', '- Y3', 'K', $deleted === 'New' ? 'New (variant)' : 'New (hidden)'];
                $this->assertSame($variant, $this->shown($draft, $on), $where);
                $this->publishWinner($test);
                $this->assertSame($variant, $this->shown($page, $on), $where);
            }
        }
    }

    /** @return array<string, array{bool, bool}> */
    public static function whereABlockWasAdded(): array
    {
        return ['to the page' => [false, false], 'to a group' => [true, false], 'merged at once' => [false, true]];
    }

    /**
     * R45-U1-2: the variant has its own version of a block that the page got during the test, which has lost its link
     * (R44-E-1), and shows it once. The merge after the update gave it the page's as well. It doesn't get that with the
     * page's next change to it either. But one that's made from it on the page is another block. R46-V2-1: up to Craft
     * 5.9.6, the variant has its own as soon as the page has the block, so both are from the same minute
     *
     * @dataProvider whereABlockWasAdded
     */
    public function testTheVariantsOwnVersionOfABlockStaysTheOnlyOneWithoutItsLink(bool $inGroup, bool $isAtOnce): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $draft = $test->getVariantEntry();
        $field = $inGroup ? $inner : $matrix;
        $in = fn(Entry $entry): Entry => $inGroup ? $this->blocksOf($entry, $matrix)[0] : $entry;
        $newIn = fn(Entry $entry): Entry => array_values(array_slice($this->blocksOf($in($entry), $field), -1))[0];
        $retitle = function (Entry $entry, string $title) use ($newIn, $inGroup, $on, $matrix, $group, $item): void {
            $ids = array_map('strval', array_slice($this->idsIn($entry, $on), 1, 4));
            $changes = $inGroup
                ? ['X' => $group('X', ['sortOrder' => $ids, 'entries' => [(string) $newIn($entry)->id => $item($title)]])]
                : [$newIn($entry)->title => $group($title, null)];
            $this->saveBlocks($this->fresh($entry), $matrix, $this->blockTitles($entry, $matrix), $changes);
        };
        $this->addBlock($on, $this->fresh($page), 'New', $inGroup);
        $this->makeBlocksOlder($page, $on);
        $retitle($draft, 'New (variant)');
        if ($isAtOnce) {
            $ids = [(int) $newIn($page)->id, (int) $newIn($draft)->id];
            $made = (new Query())->select(['dateCreated'])->from('{{%elements}}')->where(['id' => $ids[0]])->scalar();
            Db::update('{{%elements}}', ['dateCreated' => $made], ['id' => $ids[1]], updateTimestamp: false);
            Db::update('{{%entries}}', ['postDate' => substr($made, 0, 16) . ':00'], ['id' => $ids], updateTimestamp: false);
        }
        $this->loseLinks([$newIn($draft)]);
        // (Craft hasn't recorded that the block's changed: it was saved in its slideout)
        $this->forgetChangesOf([(int) $draft->id, (int) $in($draft)->id]);
        $shown = fn(string ...$new): array => $inGroup
            ? ['X', '- Y1 (variant)', '- Y2', '- Y3', ...array_map(fn(string $title) => "- {$title}", $new), 'K']
            : ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K', ...$new];
        $this->assertSame($shown('New (variant)'), $this->shown($draft, $on));

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame($shown('New (variant)'), $this->shown($draft, $on), 'After the update');
        $retitle($page, 'New, corrected');
        $this->assertSame($shown('New (variant)'), $this->shown($draft, $on), 'Corrected on the page');

        $owner = $in($page);
        $another = Craft::$app->getElements()->duplicateElement($newIn($page), [
            'primaryOwner' => $owner, 'owner' => $owner, 'title' => 'Another',
        ]);
        $this->keepBlocks($this->fresh($owner), $field, array_unique([
            ...array_column($this->blocksOf($owner, $field), 'id'), $another->id,
        ]));
        $this->saveAs($this->fresh($page), ['title' => 'Later']);
        $this->assertSame($shown('New (variant)', 'Another'), $this->shown($draft, $on), 'Another one on the page');
        $this->publishWinner($test);
        $this->assertSame($shown('New (variant)', 'Another'), $this->shown($page, $on));
    }

    /**
     * Reviewer B of R46: two people add a block of the same name in the same minute, one to the page and one to the
     * variant. The test has ended, so nothing brings the page's to the variant until that's published. It isn't the
     * variant's own version of the page's then, although the two look alike: both stay
     */
    public function testBlocksOfTheSameNameFromTheSameMinuteAreTwo(): void
    {
        foreach ([true, false] as $isEnabled) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
            $draft = $test->getVariantEntry();
            $this->saveAs($this->fresh($page), ['title' => 'Merged once']);
            RequestEnd::reach();
            Clock::nextSecond();
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_CONTROL));
            $ids = [];
            foreach (['Page only' => $page, 'Variant only' => $draft] as $title => $entry) {
                $order = array_map('strval', array_column($this->blocksOf($entry, $matrix), 'id'));
                $inside = ['sortOrder' => ['new1'], 'entries' => ['new1' => $item($title)]];
                $section = ['enabled' => $isEnabled] + $group('Section', $inside);
                $value = ['sortOrder' => [...$order, 'new1'], 'entries' => ['new1' => $section]];
                $this->saveAs($this->fresh($entry), ['fieldValues' => [$matrix => $value]]);
                RequestEnd::reach();
                Clock::nextSecond();
                $ids[] = (int) $this->blocksOf($entry, $matrix)[2]->id;
            }
            if ($isEnabled) {
                // (whenever this runs)
                $made = (new Query())->select(['dateCreated'])->from('{{%elements}}')->where(['id' => $ids[1]])->scalar();
                Db::update('{{%entries}}', ['postDate' => substr($made, 0, 16) . ':00'], ['id' => $ids], updateTimestamp: false);
            }
            $hidden = $isEnabled ? '' : ' (hidden)';
            $shown = ['X', '- Y1', '- Y2', '- Y3', 'K', "Section{$hidden}"];
            $this->assertSame([...$shown, '- Variant only'], $this->shown($draft, $on));

            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
            RequestEnd::reach();
            $published = $this->shown($page, $on);
            $this->assertEqualsCanonicalizing([...$shown, '- Variant only', "Section{$hidden}", '- Page only'], $published);
        }
    }

    /** @return array<string, array{string|null}> */
    public static function whatTheVariantsEditorDeletes(): array
    {
        return ['nothing' => [null], 'the variant\'s own' => ['own'], 'the page\'s' => ['new']];
    }

    /**
     * R44-O-1: someone opened a block twice before they saved the page, and the page got a new one in its place. A
     * variant that had changed the old one shows both, a group with all that's in it. It would show the same if the
     * page's editor had deleted the old one and added another. So it's for the variant's editor to delete one
     *
     * @dataProvider whatTheVariantsEditorDeletes
     */
    public function testABlockThatThePageHasReplacedStaysTwiceUntilTheVariantsEditorDeletesOne(?string $deleted): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $draft = $test->getVariantEntry();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
        SwitchedOff::during(function () use ($page, $matrix): void {
            foreach ($this->blocksOf($page, $matrix) as $block) {
                $this->replaceAsCraftDid($block, $page, ['title' => "{$block->title}, corrected"]);
            }
        });
        $this->mergeAsOlderVersionsDid($page);
        $variant = $this->shown($draft, $on);
        $own = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K (variant)'];
        $new = ['X, corrected', '- Y1', '- Y2', '- Y3', 'K, corrected'];
        // (in any order: Craft 5.0 puts what's new in a draft behind its other blocks)
        $this->assertEqualsCanonicalizing([...$own, ...$new], $variant);

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame($variant, $this->shown($draft, $on), 'After the update');
        if ($deleted !== null) {
            $variant = $deleted === 'own' ? $new : $own;
            $kept = array_values(array_filter($variant, fn(string $title) => !str_starts_with($title, '- ')));
            $this->saveBlocks($test->getVariantEntry(), $matrix, $kept);
        }
        // What the page's editor does from now on is about the new one
        $this->hideOnPage($on, 'K, corrected');
        $variant = str_replace('K, corrected', 'K, corrected (hidden)', $variant);
        $this->assertSame($variant, $this->shown($draft, $on), 'After the next change');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on), 'Published');
    }

    /** @return array<string, array{bool}> */
    public static function duplicatesOnThePage(): array
    {
        return ['on the page' => [false], 'in someone\'s own draft of it' => [true]];
    }

    /** @return array<string, array{int, int[], string[], bool, int}> */
    public static function copiesTheVariantsEditorChanged(): array
    {
        // How many there are, which of them were changed, and what the variant shows. Whether they're in its own group,
        // and in how many languages
        return [
            'the first' => [2, [1], ['New 1', 'New'], false, 1],
            'the last' => [2, [2], ['New', 'New 2'], false, 2],
            'both' => [2, [1, 2], ['New 1', 'New 2'], false, 1],
            'one in between' => [3, [2], ['New', 'New 2', 'New'], false, 2],
            'the first, in a group' => [2, [1], ['New 1', 'New'], true, 2],
            'one in between, in a group' => [3, [2], ['New', 'New 2', 'New'], true, 1],
            'none' => [2, [], ['New', 'New'], false, 1],
        ];
    }

    /**
     * R45-U2-1: before Craft 5.9.7, each merge gave the variant one more copy of a block that the page got during the
     * test. If its editor had changed one, that was lost as the variant was published: Craft put the next copy over it.
     * Now the page gets what the variant shows, or the block once if they haven't changed any. When publishing fails,
     * they're the copies they were
     *
     * @param int[] $changed
     * @param string[] $shown
     * @dataProvider copiesTheVariantsEditorChanged
     */
    public function testWhatWasChangedInOneOfSeveralCopiesIsPublished(
        int $count,
        array $changed,
        array $shown,
        bool $isInGroup,
        int $languages,
    ): void {
        $this->useLanguages($languages);
        foreach (['published, all in one place', 'applied by hand'] as $how) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
            $draft = $test->getVariantEntry();
            if ($isInGroup) {
                $this->giveTheVariantItsOwnBlock($on);
            }
            $this->addBlock($on, $this->fresh($page), 'New', $isInGroup);
            if (!$isInGroup) {
                $inside = ['sortOrder' => ['new1'], 'entries' => ['new1' => $on['item']('Inside')]];
                $this->saveBlocks($this->fresh($page), $matrix, ['X', 'K', 'New'], ['New' => $on['group']('New', $inside)]);
            }
            $in = fn(Entry $entry): Entry => $isInGroup ? $this->blocksOf($entry, $matrix)[0] : $entry;
            $blocksIn = fn(Entry $entry): array => $this->blocksOf($in($entry), $isInGroup ? $inner : $matrix);
            $rest = $isInGroup ? ['Y1 (variant)', 'Y2', 'Y3'] : ['X', 'K'];
            $titles = fn(Entry $entry): array => array_values(array_diff(
                array_map(fn(Entry $block) => $block->title, $blocksIn($entry)),
                $rest
            ));
            $new = array_values(array_filter($blocksIn($page), fn(Entry $block) => $block->title === 'New'))[0];
            foreach ($blocksIn($draft) as $block) {
                if ($block->title === 'New') {
                    Db::delete('{{%elements_owners}}', ['elementId' => $block->id, 'ownerId' => $in($draft)->id]);
                }
            }
            $copies = [];
            for ($i = 1; $i <= $count; $i++) {
                $copies[$i] = $this->giveCopyAsCraftDid($new, $in($draft));
                $place = count($rest) + ($how === 'applied by hand' ? $i : 1);
                Db::update('{{%elements_owners}}', ['sortOrder' => $place], ['elementId' => $copies[$i]->id], [], false);
            }
            Clock::nextSecond();
            foreach ($changed as $i) {
                $this->saveAs($this->fresh($copies[$i]), ['title' => "New {$i}"]);
            }
            Clock::nextSecond();
            // (from 5.12.6, a merge puts one of them where the page has the block)
            $this->saveAs($this->fresh($page), ['title' => 'Later']);
            RequestEnd::reach();
            Clock::nextSecond();
            $variant = $titles($draft);
            $this->assertEqualsCanonicalizing($shown, $variant, $how);

            if ($how === 'applied by hand') {
                $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_CONTROL));
                Craft::$app->getDrafts()->applyDraft($this->fresh($draft));
                RequestEnd::reach();
            } else {
                $ids = array_column($copies, 'id');
                $copyOf = fn(): array => (new Query())->select(['id', 'canonicalId'])->from('{{%elements}}')
                    ->where(['id' => [...$ids, ...array_keys(array_replace(...NestedElements::belongingTo($ids)))]])
                    ->orderBy(['id' => SORT_ASC])->pairs();
                $before = $copyOf();
                $this->assertGreaterThanOrEqual($isInGroup ? $count : 2 * $count, count(array_filter($before)));
                $this->assertStringContainsString('Nothing has changed', (string) $this->publishDuringAConflict($test));
                $this->assertSame($before, $copyOf());
                $this->publishWinner($test);
            }
            $expected = $changed === [] ? ['New'] : $variant;
            if ($count > 2 && version_compare(Craft::$app->getVersion(), '5.12.6', '>=')) {
                // (each merge puts the last of them where the page has the block, so the third goes before the second)
                $this->assertEqualsCanonicalizing($expected, $titles($page), $how);
            } else {
                $this->assertSame($expected, $titles($page), $how);
            }
            $ids = array_map(fn(Entry $block) => (int) $block->id, $blocksIn($page));
            $this->assertContains((int) $new->id, $ids, "The page still has its own ({$how})");
            foreach (Entry::find()->id($page->id)->siteId('*')->status(null)->all() as $onSite) {
                $this->assertCount(count($rest) + count($expected), $blocksIn($onSite), "{$how}, site {$onSite->siteId}");
            }
        }
    }

    /**
     * Craft records a text with entries in it as changed by copying the block that it's in (R44-O-16). So two copies
     * that nobody had changed went to the page as two blocks (R46-A-4)
     *
     * @group needs-ckeditor
     */
    public function testCopiesOfABlockWithATextArePublishedOnceIfNobodyChangedThem(): void
    {
        $this->needsSlideoutsInCopies();
        foreach ([['Text: C1'], ['Text: C1', 'Text (variant): C1']] as $published) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
            $field = $this->giveText($this->nestedMatrix($matrix)[0]);
            $this->addBlock($on, $this->fresh($page), 'New');
            $new = $this->blocksOf($page, $matrix)[2];
            $this->saveAs($new, ['fieldValues' => [$field->handle => "<p>Text</p>{$this->newInText($new, $field, 'C1')}"]]);
            $this->saveAs($this->fresh($page), ['title' => 'Later']);
            RequestEnd::reach();
            Clock::nextSecond();
            $draft = $test->getVariantEntry();
            $copyIds = array_keys(NestedElements::belongingTo([$draft->id])[$draft->id], (int) $new->id, true);
            Db::delete('{{%elements_owners}}', ['elementId' => [$new->id, ...$copyIds], 'ownerId' => $draft->id]);
            foreach ([3, 4] as $place) {
                $copy = $this->fresh($this->giveCopyAsCraftDid($this->fresh($new), $draft));
                $this->giveOwnEntries($copy, $field);
                $this->assertTrue(NestedElements::isChanged((int) $copy->id), 'Craft says so');
                Db::update('{{%elements_owners}}', ['sortOrder' => $place], ['elementId' => $copy->id], [], false);
            }
            Clock::nextSecond();
            if (count($published) === 2) {
                $html = $this->fresh($copy)->getFieldValue($field->handle)->getRawContent();
                $html = str_replace('Text', 'Text (variant)', $html);
                $this->saveAs($this->fresh($copy), ['fieldValues' => [$field->handle => $html]]);
            }
            $texts = fn(Entry $entry): array => array_map(
                fn(Entry $block) => $this->textOf($block, $field),
                array_slice($this->blocksOf($entry, $matrix), 2)
            );
            $this->assertSame(['Text: C1', end($published)], $texts($draft));
            $this->publishWinner($test);
            $this->assertSame($published, $texts($page));
        }
    }

    /** @return array<string, array{bool, string|null}> */
    public static function groupsThatLostTheirLink(): array
    {
        // Whether it has only blocks of its own, and which of the two on the page someone has changed
        return [
            'has the page\'s blocks' => [false, null],
            'has only its own' => [true, null],
            'has only its own, and the copy was changed' => [true, 'copy'],
            'has only its own, and the page\'s own is something else now' => [true, 'original'],
        ];
    }

    /**
     * R45-U1-1: a variant's group that has lost its link is known by the blocks that it has in common with the page's.
     * Once those belong to the page again, it has none. A block that the page's group shows twice stayed there twice.
     * It's there once if they're still the same: someone can have rewritten one, as there were two of it (R46-A-5)
     *
     * @dataProvider groupsThatLostTheirLink
     */
    public function testABlockThatsTwiceInAGroupOnThePageIsThereOnceAfterTheUpdate(bool $hasOnlyItsOwn, ?string $changed): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $this->addBlock($on, $this->fresh($page), 'New', inX: true);
        $plugin = ABTestCraft::getInstance();
        [$x] = $this->blocksOf($page, $matrix);
        [$ownX] = $this->blocksOf($test->getVariantEntry(), $matrix);
        [, $y2, $y3, $new] = $this->blocksOf($x, $inner);
        // (before 5.9.7, Craft's merge has made it a copy of its own by now)
        foreach (array_keys(NestedElements::belongingTo([$ownX->id])[$ownX->id], (int) $new->id, true) as $ownId) {
            Craft::$app->getElements()->deleteElementById($ownId, hardDelete: true);
        }
        $copy = $this->giveCopyAsCraftDid($new, $ownX);
        if ($changed === 'copy') {
            $this->saveAs($copy, ['title' => 'New (variant)']);
        }
        $this->putOnPageAsOlderVersionsDid($copy, $x);
        Db::delete('{{%elements_owners}}', ['elementId' => $copy->id, 'ownerId' => $ownX->id]);
        foreach ([$y2, $y3, $new] as $place => $shared) {
            Db::upsert('{{%elements_owners}}', [
                'elementId' => $shared->id, 'ownerId' => $ownX->id, 'sortOrder' => $place + 2,
            ]);
            if ($hasOnlyItsOwn) {
                $this->assertNotNull($plugin->variantBlocks->giveCopy((int) $shared->id, (int) $ownX->id));
            } else {
                Db::update('{{%entries}}', ['primaryOwnerId' => $ownX->id], ['id' => $shared->id], updateTimestamp: false);
            }
        }
        $this->loseLinks([$ownX, ...($hasOnlyItsOwn ? $this->blocksOf($ownX, $inner) : [])]);
        if ($hasOnlyItsOwn) {
            // (In two languages, Craft makes an empty content block in a group, which its copies share)
            $inPages = (new Query())->select(['elementId'])->from('{{%elements_owners}}')->where(['ownerId' => $x->id])->column();
            Db::delete('{{%elements_owners}}', ['ownerId' => $ownX->id, 'elementId' => $inPages]);
        }
        Clock::nextSecond();
        $titles = ['original' => 'New', 'copy' => 'New'];
        if ($changed === 'copy') {
            $titles['copy'] = 'New (variant)';
        } elseif ($changed === 'original') {
            $titles['original'] = 'Something else';
            SwitchedOff::during(fn() => $this->saveAs($this->fresh($new), ['title' => $titles['original']]));
        }
        $twice = ['X', '- Y1', '- Y2', '- Y3', "- {$titles['original']}", "- {$titles['copy']}", 'K'];
        $this->assertSame($twice, $this->shown($page, $on));
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', '- New', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        $jobs = $this->jobsOf(function () use ($plugin): void {
            $plugin->state->set(PageCacheService::SWITCHED_OFF_KEY, '');
            $plugin->rules->tick();
        });
        ($jobs[(int) $page->id] ?? null)?->execute(Craft::$app->getQueue());
        // (what someone has changed in the copy stays: nothing says whose it is)
        $shown = $changed !== null ? $twice : ['X', '- Y1', '- Y2', '- Y3', '- New', 'K'];
        $this->assertSame($shown, $this->shown($page, $on), 'After the update');
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), 'The variant');

        $again = $plugin->variantRepairs->repairPage((int) $page->id, true);
        $this->assertFalse($again, 'Nothing left to repair');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-1: in the database, a block that Craft replaced looks the same as one that the page's editor did. They
     * duplicated it, rewrote the duplicate and deleted the block, all before they saved. So the variant, which had
     * changed the block, keeps that and gets the new one too. That stays so when ABTestCraft is switched off and on
     * again, or an older version of it was back (R44-6-1)
     *
     * @dataProvider duplicatesOnThePage
     */
    public function testADuplicateThePagesEditorKeptInsteadOfItsBlockIsANewOne(bool $isDraft): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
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

        $plugin = ABTestCraft::getInstance();
        $plugin->pageCache->markSwitchedOff();
        $this->assertTrue($plugin->pageCache->clearIfSwitchedBackOn());
        $this->updateAt('now');
        $plugin->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), 'After another update');
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-S6: with Craft 5.8.16 to 5.9.23, what the variant changed inside a block of its own could be written over the
     * page's block, which was the variant's from then on: deleted there, it was gone from the page. Up to 5.9.12, the
     * variant's own block lost its link then too (R44-E-1). It still shares the other blocks inside with the page's
     *
     * @group needs-slideouts
     */
    public function testABlockOfThePagesThatBecameTheVariantsIsThePagesAgain(): void
    {
        foreach (['in both', 'in both, link lost', 'deleted with the variant\'s group'] as $state) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group, 'item' => $item] = $on = $this->testWithSlideouts();
            $ids = $this->idsIn($page, $on);
            $this->giveThePagesBlockToTheVariant($on);
            $this->forgetChangesOf($ids);
            $both = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
            $this->assertSame($both, $this->shown($page, $on));
            $this->assertSame($both, $this->shown($test->getVariantEntry(), $on));
            if ($state === 'in both, link lost') {
                $this->loseLinks([$this->blocksOf($test->getVariantEntry(), $matrix)[0]]);
            } elseif ($state !== 'in both') {
                SwitchedOff::during(fn() => EntryForm::of($test->getVariantEntry(), $this->admin)->remove($matrix, 'X')->save());
                $this->assertSame(['X', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
            }

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame($both, $this->shown($page, $on), $state);
            $this->assertSame($ids, $this->idsIn($page, $on), $state);
            $variant = str_starts_with($state, 'in both') ? $both : ['K'];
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
     * R44-O-17: the same with an entry in a block's rich text (CKEditor). The variant gets its own copy of it, and its
     * text says by ID which entries are in it. As long as that was the page's, the variant showed what the page's
     * editor made of it later. It's the same for a text that someone has typed in and not saved
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryInATextThatBecameTheVariantsIsThePagesAgain(): void
    {
        foreach (['Variant', 'Typed'] as $words) {
            ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'typeText' => $typeText, 'matrix' => $matrix] = $this->testWithARichText();
            $typeText($test->getVariantEntry(), 'Variant');
            $entry = $groupIn($page)->getFieldValue($field->handle)->getEntries()->title('C1')->one();
            $this->saveAs($entry, ['title' => 'C1 (variant)']);
            // (or the plugin repairs it as soon as that request is over)
            RequestEnd::reach();
            Db::update('{{%entries}}', ['primaryOwnerId' => $groupIn($test->getVariantEntry())->id], ['id' => $entry->id], [], false);
            if ($words === 'Typed') {
                $typeText($test->getVariantEntry(), $words, isSaved: false);
            }
            $this->beforeTheUpdate();

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame('Text: C1 (variant), C2', $this->textOf($groupIn($page), $field));
            $this->assertSame('Variant: C1 (variant), C2', $this->textOf($groupIn($test->getVariantEntry()), $field));

            // The page's editor puts its own title back; the variant's stays
            $this->saveAs(Entry::find()->id($entry->id)->status(null)->one(), ['title' => 'C1']);
            RequestEnd::reach();
            if ($words === 'Typed') {
                $form = EntryForm::of($test->getVariantEntry(), $this->admin);
                $slideout = $form->open($matrix, 'X');
                $this->assertSame(['C1 (variant)', 'C2'], $slideout->shown($field->handle));
                $slideout->save();
                $form->save();
            }
            $this->assertSame('Text: C1, C2', $this->textOf($groupIn($page), $field));
            $this->assertSame("{$words}: C1 (variant), C2", $this->textOf($groupIn($test->getVariantEntry()), $field));
            $this->publishWinner($test);
            $this->assertSame("{$words}: C1 (variant), C2", $this->textOf($groupIn($page), $field));
            $this->assertTrue(Entry::find()->id($entry->id)->status(null)->exists(), 'Still the same entry');
        }
    }

    /**
     * R44-S6: what the variant changed was in a block inside that one. It was written into the page's too, and stays the
     * variant's when the page's editor puts the page's own back. What nobody changed goes on following the page
     */
    public function testWhatTheVariantChangedFurtherInsideStaysItsToo(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        [$field, $lineType] = $this->linesIn($on);
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)[0];
        $lines = fn(Entry $owner): array => $this->blockTitles($y1($owner), $field->handle);
        $line = fn(string $title): array => ['type' => $lineType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $this->saveAs($y1($page), ['fieldValues' => [$field->handle => [
            'sortOrder' => ['new1', 'new2'],
            'entries' => ['new1' => $line('Z1'), 'new2' => $line('Z2')],
        ]]]);
        Clock::nextSecond();
        $this->giveThePagesBlockToTheVariant($on);
        $saveLine = fn(int $i, string $title) => $this->saveByItself($this->blocksOf($y1($page), $field->handle)[$i], ['title' => $title]);
        SwitchedOff::during(fn() => $saveLine(0, 'Z1 (variant)'));
        $both = ['Z1 (variant)', 'Z2'];

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame([$both, $both], [$lines($page), $lines($test->getVariantEntry())]);
        Clock::nextSecond();
        $saveLine(0, 'Z1');
        $saveLine(1, 'Z2 (later)');
        $this->assertSame(['Z1', 'Z2 (later)'], $lines($page));
        $variant = ['Z1 (variant)', 'Z2 (later)'];
        $this->assertSame($variant, $lines($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame($variant, $lines($page));
    }

    /**
     * R44-S6: the same if that's an entry in the block's rich text (CKEditor), which says by ID what's in it
     *
     * @group needs-ckeditor
     */
    public function testAnEntryTheVariantChangedInATextFurtherInsideStaysItsToo(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $field = $this->giveText($this->nestedMatrix($matrix)[2]);
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)[0];
        $text = fn(Entry $owner): string => $this->textOf($y1($owner), $field);
        $entries = $this->newInText($y1($page), $field, 'C1') . $this->newInText($y1($page), $field, 'C2');
        $this->saveAs($y1($page), ['fieldValues' => [$field->handle => "<p>Text</p>{$entries}"]]);
        Clock::nextSecond();
        $this->giveThePagesBlockToTheVariant($on);
        $saveEntry = fn(string $title, string $new) => $this->saveByItself(
            $y1($page)->getFieldValue($field->handle)->getEntries()->title($title)->one(),
            ['title' => $new]
        );
        SwitchedOff::during(fn() => $saveEntry('C1', 'C1 (variant)'));
        $both = 'Text: C1 (variant), C2';

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame([$both, $both], [$text($page), $text($test->getVariantEntry())]);
        Clock::nextSecond();
        $saveEntry('C1 (variant)', 'C1');
        $this->assertSame(['Text: C1, C2', $both], [$text($page), $text($test->getVariantEntry())]);
        $this->publishWinner($test);
        $this->assertSame($both, $text($page));
    }

    /**
     * R44-O-17: an entry in a rich text of the page that had become the variant's was deleted once the variant's editor
     * took it out of the variant's text. The page's text says that it's there. It still showed for a month, until Craft
     * deleted it for good. If the page's editor has taken it out as well, it stays deleted
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryTheVariantTookOutOfItsTextIsBackOnThePage(): void
    {
        foreach ([true, false] as $isOnPage) {
            ['page' => $page, 'test' => $test, 'field' => $field, 'groupIn' => $groupIn, 'typeText' => $typeText] = $this->testWithARichText();
            $typeText($test->getVariantEntry(), 'Variant');
            $entry = $groupIn($page)->getFieldValue($field->handle)->getEntries()->title('C2')->one();
            Db::update('{{%entries}}', ['primaryOwnerId' => $groupIn($test->getVariantEntry())->id], ['id' => $entry->id], [], false);
            SwitchedOff::during(function () use ($page, $test, $typeText, $isOnPage): void {
                $typeText($test->getVariantEntry(), 'Variant', false);
                $isOnPage || $typeText($page, 'Text', false);
            });
            $this->assertFalse(Entry::find()->id($entry->id)->status(null)->exists());
            $this->beforeTheUpdate();

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame($isOnPage, Entry::find()->id($entry->id)->status(null)->exists());
            $this->assertSame($isOnPage ? 'Text: C1, C2' : 'Text: C1', $this->textOf($groupIn($page), $field));
            $this->assertSame('Variant: C1', $this->textOf($groupIn($test->getVariantEntry()), $field));
            if ($isOnPage) {
                $owners = (new Query())->select(['ownerId'])->from('{{%elements_owners}}')->where(['elementId' => $entry->id]);
                $this->assertSame([(int) $groupIn($page)->id], array_map('intval', $owners->column()));
            }
            $this->publishWinner($test);
            $this->assertSame('Variant: C1', $this->textOf($groupIn($page), $field));
        }
    }

    /**
     * R44-S6: and the page's editor has typed something in the slideout of that group, and left it. What they typed is a
     * draft that shares the group's blocks. They still belong to the group: once the draft is discarded, they're there
     *
     * @group needs-slideouts
     */
    public function testAnUnsavedSlideoutOfThePagesGroupDoesntGetItsBlocks(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testWithSlideouts();
        $this->showAs('cards', $matrix);
        $ids = $this->idsIn($page, $on);
        $this->giveThePagesBlockToTheVariant($on);
        $this->loseLinks([$this->blocksOf($test->getVariantEntry(), $matrix)[0]]);
        SwitchedOff::during(fn() => EntryForm::of($page, $this->admin)->open($matrix, 'X')->type('X (typed)'));

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $typed = Entry::find()->draftOf($ids[0])->provisionalDrafts()->status(null)->one();
        $this->assertSame('X (typed)', $typed->title);
        Craft::$app->getElements()->deleteElement($typed, true);
        $both = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
        $this->assertSame($both, $this->shown($page, $on));
        $this->assertSame($ids, $this->idsIn($page, $on));
        $this->assertSame($both, $this->shown($test->getVariantEntry(), $on));
    }

    /**
     * R44-S6: one that went with the group of an earlier variant, whose draft is gone too, stays gone. The page's editor
     * can have written it again since
     */
    public function testABlockOfThePagesThatWentWithAnEarlierVariantStaysGone(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        [$y1] = $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner);
        $deleted = ['dateDeleted' => Db::prepareDateForDb(new \DateTime()), 'deletedWithOwner' => true];
        Db::update('{{%elements}}', $deleted, ['id' => $y1->id]);
        $this->saveAs($page, ['title' => 'Changed']);
        RequestEnd::reach();
        $this->assertSame('Changed', $test->getVariantEntry()->title);
        foreach ([$page, $test->getVariantEntry()] as $entry) {
            $this->assertSame(['X', '- Y2', '- Y3', 'K'], $this->shown($entry, $on));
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
        Db::update('{{%entries}}', ['primaryOwnerId' => $ownX->id], ['id' => $y2->id], updateTimestamp: false);
        $this->assertTrue($repairs->repairPage((int) $page->id));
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

    /**
     * R44-O-13: merging a page into a variant could fail each time, and nobody heard of it. The variant has the page's
     * changes soon after the update, not only once the page is saved again
     */
    public function testAVariantThatIsBehindItsPageCatchesUpAfterTheUpdate(): void
    {
        ['page' => $page, 'test' => $test] = $this->testOnAPageWithAGroup();
        $plugin = ABTestCraft::getInstance();
        $check = fn() => $this->jobsOf(function () use ($plugin): void {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $plugin->variantRepairs->repairOnce();
        });
        $this->assertArrayNotHasKey((int) $page->id, $check());

        SwitchedOff::during(fn() => $this->saveAs($page, ['title' => 'Later']));
        $this->assertNotSame('Later', $test->getVariantEntry()->title);
        $check()[(int) $page->id]->execute(Craft::$app->getQueue());
        $this->assertSame('Later', $test->getVariantEntry()->title);
        $this->assertArrayNotHasKey((int) $page->id, $check());
    }

    /**
     * R44-O-18: Craft 5.10 and 5.11 didn't record what was changed in the variant in a block inside its own copy of
     * another, so the page's next change to that block replaced it. After the update it's the variant's change. What
     * nobody changed there goes on following the page, and so does a block that the page has changed since
     */
    public function testWhatWasChangedInsideTheVariantsOwnBlockIsKeptAfterTheUpdate(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'groupIn' => $groupIn] = $on
            = $this->testWithItsOwnGroup();
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $itemsIn = fn(Entry $owner): array => $this->blocksOf($groupIn($owner), $inner);
        $variant = fn(): array => array_slice($this->shown($test->getVariantEntry(), $on), 0, 4);
        $plugin = ABTestCraft::getInstance();
        foreach (array_slice($itemsIn($page), 1) as $block) {
            $this->assertNotNull($plugin->variantBlocks->giveCopy((int) $block->id, (int) $groupIn($test->getVariantEntry())->id));
        }
        $this->saveAs($itemsIn($test->getVariantEntry())[1], ['fieldValues' => [$text => 'Variant']]);
        $ids = array_map(fn(Entry $copy) => (int) $copy->id, $itemsIn($test->getVariantEntry()));
        $this->assertCount(3, array_diff($ids, $this->idsIn($page, $on)), 'Each is the variant\'s own');
        foreach (['{{%changedattributes}}', '{{%changedfields}}'] as $table) {
            Db::delete($table, ['elementId' => $ids]);
        }
        $check = fn() => $this->jobsOf(function () use ($plugin): void {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $plugin->variantRepairs->repairOnce();
        });
        $this->assertArrayHasKey((int) $page->id, $check());
        Clock::nextSecond();
        SwitchedOff::during(fn() => $this->saveAs($itemsIn($page)[2], ['title' => 'Y3 (page)']));

        $check()[(int) $page->id]->execute(Craft::$app->getQueue());
        $this->assertSame(['X', '- Y1 (variant)', '- Y2: Variant', '- Y3 (page)'], $variant());

        Clock::nextSecond();
        foreach (['Y1', 'Y2', 'Y3'] as $i => $title) {
            $this->saveByItself($itemsIn($page)[$i], ['title' => "{$title} (later)", 'enabled' => $i !== 0]);
        }
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        RequestEnd::reach();
        $changed = ['X', '- Y1 (variant) (hidden)', '- Y2 (later): Variant', '- Y3 (later)'];
        $this->assertSame($changed, $variant());

        // (what the variant has changed stays there, too)
        Clock::nextSecond();
        $this->saveBlocks(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), $matrix, ['K']);
        $this->assertSame($changed, $variant());
        $this->publishWinner($test);
        $this->assertSame([...$changed, 'K'], $this->shown($page, $on));
    }

    /**
     * R44-O-18: Craft (5.6.11 and later) stores nothing in a copy where the block has a dropdown with nothing selected.
     * The variant hasn't changed that: it has what's selected on the page later
     */
    public function testADropdownWithNothingSelectedIsNoChangeOfTheVariants(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'groupIn' => $groupIn]
            = $this->testWithItsOwnGroup();
        $dropdown = $this->useDropdown($inner, $this->nestedMatrix($matrix)[2]);
        $y2 = fn(Entry $owner): Entry => $this->blocksOf($groupIn($owner), $inner)[1];
        $selected = fn(): ?string => $y2($test->getVariantEntry())->getFieldValue($dropdown)->value;
        $this->saveByItself($y2($page), ['fieldValues' => [$dropdown => '']]);
        $groupId = (int) $groupIn($test->getVariantEntry())->id;
        $copyId = ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $y2($page)->id, $groupId);
        $this->assertSame($copyId, (int) $y2($test->getVariantEntry())->id);
        $this->assertEmpty($selected());
        foreach (['{{%changedattributes}}', '{{%changedfields}}'] as $table) {
            Db::delete($table, ['elementId' => $copyId]);
        }

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertFalse(NestedElements::isChanged($copyId));
        Clock::nextSecond();
        $this->saveByItself($y2($page), ['fieldValues' => [$dropdown => 'two']]);
        // (Craft doesn't bring a changed field into any draft's own copy of a block before 5.6.2)
        $this->assertSame(version_compare(Craft::$app->getVersion(), '5.6.2', '<') ? '' : 'two', $selected());
    }

    /**
     * R44-O-18: a rich text (CKEditor) in such a block names the variant's own copies of its entries, which Craft made by
     * itself (R44-O-16). It isn't different because of that, and goes on following the page's
     *
     * @group needs-ckeditor
     */
    public function testATextInsideTheVariantsOwnBlockFollowsThePageAfterTheUpdate(): void
    {
        $this->needsSlideoutsInCopies();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'groupIn' => $groupIn] = $this->testWithItsOwnGroup();
        $field = $this->giveText($this->nestedMatrix($matrix)[2]);
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($groupIn($owner), $inner)[0];
        $entry = $this->newInText($y1($page), $field, 'C1');
        $this->saveByItself($y1($page), ['fieldValues' => [$field->handle => "<p>Text</p>{$entry}"]]);
        $copy = $y1($test->getVariantEntry());
        $this->assertSame('Text: C1', $this->textOf($copy, $field));
        $id = (int) $y1($page)->getFieldValue($field->handle)->getEntries()->one()->id;
        $ownId = ABTestCraft::getInstance()->variantBlocks->giveCopy($id, (int) $copy->id);
        $this->saveAs($copy, ['fieldValues' => [$field->handle => str_replace("\"{$id}\"", "\"{$ownId}\"", "<p>Text</p>{$entry}")]]);
        foreach (['{{%changedattributes}}', '{{%changedfields}}'] as $table) {
            Db::delete($table, ['elementId' => $copy->id]);
        }
        Clock::nextSecond();
        Db::update('{{%elements}}', ['dateCreated' => Db::prepareDateForDb(new \DateTime())], ['id' => $copy->id], [], false);
        Clock::nextSecond();

        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        Clock::nextSecond();
        $this->saveByItself($y1($page), ['fieldValues' => [$field->handle => "<p>Later</p>{$entry}"]]);
        $this->assertSame('Y1 (variant)', $y1($test->getVariantEntry())->title);
        $this->assertSame('Later: C1', $this->textOf($y1($test->getVariantEntry()), $field));
    }

    /**
     * And what was changed by itself inside one of the page's blocks (R43-L-6, R44-O-14). Before Craft 5.12, neither the
     * page's date nor that block's shows it
     */
    public function testAChangeInsideABlockFromBeforeTheUpdateReachesTheVariantAfterIt(): void
    {
        ['page' => $page, 'test' => $test, 'inner' => $inner, 'groupIn' => $groupIn] = $this->testWithItsOwnGroup();
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($groupIn($owner), $inner)[0];
        $plugin = ABTestCraft::getInstance();
        $check = fn() => $this->jobsOf(function () use ($plugin): void {
            $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
            $plugin->variantRepairs->repairOnce();
        });

        SwitchedOff::during(fn() => $this->saveByItself($y1($page), ['slug' => 'later']));
        $this->assertNotSame('later', $y1($test->getVariantEntry())->slug);
        $check()[(int) $page->id]->execute(Craft::$app->getQueue());
        $variants = $y1($test->getVariantEntry());
        $this->assertSame(['Y1 (variant)', 'later'], [$variants->title, $variants->slug]);
        $this->assertArrayNotHasKey((int) $page->id, $check());

        // (nor for one that's merged in the second in which it was saved, as most are. But for the next one)
        $mergedAt = (new Query())
            ->select(['dateLastMerged'])
            ->from('{{%elements}}')
            ->where(['id' => $groupIn($test->getVariantEntry())->id])
            ->scalar();
        $saved = ['id' => [$groupIn($page)->id, $y1($page)->id]];
        Db::update('{{%elements}}', ['dateUpdated' => $mergedAt], $saved, [], false);
        $this->assertArrayNotHasKey((int) $page->id, $check());
        Clock::nextSecond();
        SwitchedOff::during(fn() => $this->saveByItself($y1($page), ['slug' => 'latest']));
        $this->assertArrayHasKey((int) $page->id, $check());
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
        $this->putOnPageAsOlderVersionsDid($this->blocksOf($test->getVariantEntry(), $matrix)[1], $page);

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
     * R44-O-15: an entry that the variant's own text still has, but was deleted along with the page's, is back before
     * Craft deletes it for good
     *
     * @group needs-slideouts
     * @group needs-ckeditor
     */
    public function testAnEntryDeletedFromTheVariantsTextIsBackAfterTheUpdate(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'field' => $field, 'groupIn' => $groupIn, 'typeText' => $typeText] = $this->testWithItsOwnRichText();
        $variants = fn(): string => $this->textOf($groupIn($test->getVariantEntry()), $field);
        $plugin = ABTestCraft::getInstance();
        $isBehind = fn(): bool => $plugin->variantDrafts->isAnyBehind((int) $page->id);
        $this->assertFalse($isBehind());

        // (as Craft merges by itself. 1.11.0 left this part to it)
        SwitchedOff::during(function () use ($typeText, $page, $test): void {
            $typeText($page, 'Text', false);
            Craft::$app->getElements()->mergeCanonicalChanges($test->getVariantEntry());
        });
        $this->assertSame('Variant: C1', $variants());
        Clock::nextSecond();
        $this->assertTrue($isBehind());
        $plugin->state->delete(VariantRepairsService::REPAIRED_KEY);
        $jobs = $this->jobsOf(fn() => $plugin->variantRepairs->repairOnce());
        $jobs[(int) $page->id]->execute(Craft::$app->getQueue());
        $this->assertSame('Variant: C1, C2', $variants());
        $this->assertSame('Text: C1', $this->textOf($groupIn($page), $field));
        $this->assertFalse($isBehind());

        // (nothing to bring back in a block that the variant has removed)
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['K']);
        $this->assertFalse($isBehind());
    }

    /**
     * A page that can't be looked at is left to a job, which logs what's wrong with it. It doesn't keep the plugin from
     * looking at the others
     */
    public function testAPageThatCantBeLookedAtKeepsNoOtherFromIt(): void
    {
        $plugin = ABTestCraft::getInstance();
        [$drafts, $before] = [$plugin->variantDrafts, $plugin->state->get(VariantRepairsService::REPAIRED_KEY)];
        $broken = $this->testOnAPageWithAGroup()['page'];
        $page = $this->testOnAPageWithAGroup()['page'];
        $plugin->set('variantDrafts', new class(['brokenId' => (int) $broken->id]) extends VariantDraftsService {
            public int $brokenId;

            public function isAnyBehind(int $pageId): bool
            {
                return $pageId === $this->brokenId
                    ? throw new \RuntimeException('It can\'t be read')
                    : parent::isAnyBehind($pageId);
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
     * The page's editor saves the page, which is when it's repaired, and then hides one of its blocks: a variant's copy
     * of it is hidden too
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

    /**
     * What saving a slideout did to a copy up to Craft 5.9, some time ago
     *
     * @param Entry[] $blocks
     */
    private function loseLinks(array $blocks): void
    {
        $ids = array_map(fn(Entry $block) => (int) $block->id, $blocks);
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

    /** What 1.11.0 did as a page was saved: the variants got its changes, and nothing was repaired */
    private function mergeAsOlderVersionsDid(Entry $page): void
    {
        Clock::nextSecond();
        $plugin = ABTestCraft::getInstance();
        $repairs = $plugin->variantRepairs;
        $plugin->set('variantRepairs', new class () extends VariantRepairsService {
            public function repairPage(int $pageId, bool $isInFull = false): bool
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
