<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\FieldInterface;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\db\Query;
use craft\events\ElementEvent;
use craft\events\PluginEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\services\Elements;
use craft\services\Plugins;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\helpers\OpenDraftForm;
use livehand\abtestcraft\migrations\Install;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\VariantDraftsService;
use livehand\abtestcraft\services\VariantsService;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\EntryForm;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\Slideout;
use livehand\abtestcraft\tests\Support\Statements;
use livehand\abtestcraft\tests\Support\SwitchedOff;
use livehand\abtestcraft\tests\Support\TestedPages;
use yii\base\Event;

/**
 * Same-page tests: the variant is a draft of the original page
 *
 * @group variant-drafts
 */
class VariantDraftsIntegrationTest extends Unit
{
    use TestedPages;

    public function testANewDraftTestGetsANamedDraftOfThePage(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page);

        $this->assertNotNull($test->getFirstVariant()->draftId);
        $this->assertNull($test->getFirstVariant()->entryId);
        $draft = $test->getVariantEntry();
        $this->assertNotNull($draft);
        $this->assertTrue($draft->getIsDraft());
        $this->assertSame((int) $page->id, (int) $draft->getCanonicalId());
        $this->assertSame($page->uri, $draft->uri, 'Shown at the same address');
        $this->assertSame('A/B test variant: ' . $test->name, $this->behavior($draft)->draftName);
        $this->assertSame(VariantDraftsService::LOCKED_NOTES, $this->behavior($draft)->draftNotes);
        $this->assertSame($page->getAuthorIds(), $draft->getAuthorIds(), 'Authors copied (templates use entry.author)');

        // Stored and read back
        $reloaded = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame(Test::VARIANT_TYPE_DRAFT, $reloaded->variantType);
        $this->assertSame($test->getFirstVariant()->draftId, $reloaded->getFirstVariant()->draftId);
        $this->assertTrue($reloaded->locksVariantDraft());
    }

    public function testTheDraftCantBeAppliedOrDeletedWhileTheTestHoldsIt(): void
    {
        $test = $this->createTest($this->makePage());
        $draft = $test->getVariantEntry();

        $this->assertFalse(Craft::$app->getElements()->canDelete($draft, $this->admin), 'Delete is hidden and refused');
        $this->assertFalse(Craft::$app->getElements()->deleteElement($draft, true));
        $this->assertNotNull($test->getVariantEntry(), 'Still there');

        try {
            Craft::$app->getDrafts()->applyDraft($draft);
            $this->fail('Applying should be refused');
        } catch (\craft\errors\InvalidElementException $e) {
            $this->assertStringContainsString('can\'t be applied here', $e->getMessage());
            $this->assertStringContainsString('The test hasn’t started', $e->getMessage(), 'Advice fits a test that hasn\'t started');
        }
        $this->assertNotNull($test->getVariantEntry(), 'Not applied');

        // Its name and notes are kept when it's saved
        $draft = $test->getVariantEntry();
        $this->behavior($draft)->draftName = 'My own name';
        $this->behavior($draft)->draftNotes = null;
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $draft = $test->getVariantEntry();
        $this->assertSame('A/B test variant: ' . $test->name, $this->behavior($draft)->draftName);
        $this->assertSame(VariantDraftsService::LOCKED_NOTES, $this->behavior($draft)->draftNotes);

        // Renaming the test renames the draft
        $test->name = 'Renamed test';
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->assertSame('A/B test variant: Renamed test', $this->behavior($test->getVariantEntry())->draftName);
    }

    public function testEndingTheTestLeavesARegularDraft(): void
    {
        $tests = ABTestCraft::getInstance()->tests;

        // The original won: the draft is released
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_CONTROL));
        $draft = $test->getVariantEntry();
        $this->assertSame('Variant from A/B test “' . $test->name . '” (ended)', $this->behavior($draft)->draftName);
        $this->assertNull($this->behavior($draft)->draftNotes);
        $this->assertFalse($test->locksVariantDraft());
        $this->assertTrue(Craft::$app->getElements()->canDelete($draft, $this->admin));

        // Shown to everyone: still held until it stops being shown
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_VARIANT, true));
        $this->assertTrue($test->locksVariantDraft());
        $this->assertSame('A/B test variant: ' . $test->name, $this->behavior($test->getVariantEntry())->draftName);
        $this->assertTrue($tests->setServeWinner($test, false));
        $this->assertFalse($test->locksVariantDraft());
        $this->assertStringEndsWith('(ended)', (string) $this->behavior($test->getVariantEntry())->draftName);
    }

    public function testPublishingAppliesTheDraftAndKeepsTheTest(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = 'The winning headline';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));

        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        // Craft reuses the page's last revision if it was made in the same second (the page was only just created)
        Clock::nextSecond();
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));

        $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame('The winning headline', $published->title, 'The page has the variant');
        $this->assertNull($test->getFirstVariant()->draftId);

        $reloaded = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertNotNull($reloaded, 'The test and its results stay');
        $this->assertNull($reloaded->getFirstVariant()->draftId);
        $this->assertNull($reloaded->getVariantEntry());
        $this->assertSame(Activity::TYPE_VARIANT_PUBLISHED, ABTestCraft::getInstance()->activity->getForTest((int) $test->id)[0]->type);

        if ($page->getSection()?->enableVersioning) {
            $notes = (new \craft\db\Query())->select(['notes'])->from(\craft\db\Table::REVISIONS)
                ->where(['canonicalId' => $page->id])->column();
            $this->assertNotEmpty(
                array_filter($notes, fn($note) => str_contains((string) $note, 'Published the winning variant')),
                'The page\'s revision says where the change came from'
            );
        }
    }

    public function testPublishingKeepsTheAuthorChosenOnTheDraft(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        // (an admin: before Craft 5.9.7, an author needs the right to see the section's entries at every save)
        $author = new User([
            'username' => 'author-' . strtolower(StringHelper::randomString(8)),
            'email' => strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
            'admin' => true,
        ]);
        $elements = Craft::$app->getElements();
        $this->assertTrue($elements->saveElement($author, false));
        try {
            $draft = $test->getVariantEntry();
            $draft->setAuthorIds([(int) $author->id]);
            $this->assertTrue($elements->saveElement($draft));
            $this->assertSame([(int) $author->id], $test->getVariantEntry()->getAuthorIds());
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
            $this->assertSame([(int) $author->id], $test->getControlEntry()->getAuthorIds());
        } finally {
            $elements->deleteElement($author, true);
        }
    }

    public function testDeletingTheDraftKeepsTheTest(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, null));

        $this->assertTrue($drafts->delete($test));
        $reloaded = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertNotNull($reloaded);
        $this->assertNull($reloaded->getFirstVariant()->draftId);
        $this->assertSame(Activity::TYPE_VARIANT_DELETED, ABTestCraft::getInstance()->activity->getForTest((int) $test->id)[0]->type);
    }

    public function testSavingThePageMergesItIntoTheDraft(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // A change to the page reaches the draft (Craft alone only merges when the draft is opened)
        $page->title = 'Updated opening hours';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $this->assertSame('Updated opening hours', $test->getVariantEntry()->title);

        // What the draft changed itself stays the draft's
        $draft = $test->getVariantEntry();
        $draft->title = 'Variant headline';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $page->title = 'Another page edit';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $this->assertSame('Variant headline', $test->getVariantEntry()->title);
    }

    public function testTwoQuickSavesOfThePageBothReachTheVariant(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // e.g. an import saving the same page twice in one request
        $page->title = 'First quick save';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $page->slug = $page->slug . '-2';
        $page->title = 'Second quick save';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));

        $this->assertSame('Second quick save', $test->getVariantEntry()->title);
    }

    public function testSavingThePageInTheEntryEditorMergesItToo(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // The entry editor saves through a provisional draft, applied to the page
        $provisional = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, null, null, [], true);
        $provisional->title = 'Edited in the entry editor';
        $this->assertTrue(Craft::$app->getElements()->saveElement($provisional));
        Craft::$app->getDrafts()->applyDraft($provisional);

        // Craft records what changed at the end of the request, and the merge follows it
        RequestEnd::reach();
        $this->assertSame('Edited in the entry editor', $test->getVariantEntry()->title);
    }

    public function testVariantDraftEditsAreInTheHistoryOnce(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();

        // Craft autosaves drafts as people type: one history item for a run of saves
        foreach (['First try', 'Second try', 'Third try'] as $title) {
            $draft->title = $title;
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        }

        $edits = array_values(array_filter(
            ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
            fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED
        ));
        $this->assertCount(1, $edits);
        $this->assertSame('Variant draft edited', $edits[0]->getSummary());
        $this->assertSame((int) $test->getFirstVariant()->draftId, $edits[0]->data['draftId'] ?? null);

        // Merging the page into the draft isn't an edit
        $page = Entry::find()->id($test->controlEntryId)->siteId($test->siteId)->status(null)->one();
        $page->slug = $page->slug . '-x';
        Craft::$app->getElements()->saveElement($page);
        $variantEdits = array_filter(
            ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
            fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED && isset($item->data['draftId'])
        );
        $this->assertCount(1, $variantEdits);
    }

    /**
     * R19-JH-2: a test whose variant is still a copy of the page ran without a word
     */
    public function testAVariantWithoutChangesIsSaidSo(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page);
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $this->assertSame([Test::VARIANT_VARIANT], $drafts->getUnchangedVariants($test));

        // The page's own edits reaching the draft aren't changes of the variant
        $page->title = 'Changed on the page';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $this->assertSame('Changed on the page', $test->getVariantEntry()->title);
        $this->assertSame([Test::VARIANT_VARIANT], $drafts->getUnchangedVariants($test));

        $draft = $test->getVariantEntry();
        $draft->title = 'Changed in the variant';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $this->assertSame([], $drafts->getUnchangedVariants($test));
    }

    public function testABlockAddedToTheVariantIsAChange(): void
    {
        [$page, $matrix] = $this->makeVersionedPage(true);
        [$type] = $this->nestedMatrix($matrix);
        $block = fn(string $title) => ['type' => $type, 'enabled' => true, 'title' => $title, 'fields' => []];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => ['new1' => $block('One')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page);
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $this->assertSame([Test::VARIANT_VARIANT], $drafts->getUnchangedVariants($test), "The page's own blocks aren't changes");

        $draft = $test->getVariantEntry();
        $shared = $draft->getFieldValue($matrix)->status(null)->one()->id;
        $draft->setFieldValue($matrix, ['sortOrder' => [$shared, 'new1'], 'entries' => ['new1' => $block('Two')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        $this->assertSame([], $drafts->getUnchangedVariants($test));
    }

    public function testVariantEditsWhilePausedSayNobodySawThem(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue(ABTestCraft::getInstance()->tests->pauseTest($test));
        $draft = $test->getVariantEntry();
        $draft->title = 'Edited while paused';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $edits = array_values(array_filter(
            ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
            fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED
        ));
        $this->assertCount(1, $edits);
        $this->assertTrue($edits[0]->data['paused'] ?? null);
    }

    /**
     * R16-J3-F2: saving a variant draft whose CKEditor field holds entries re-saves the entries it shares with the
     * page, and History said "Original page edited"
     */
    public function testContentSavedWithTheVariantDraftIsntAnEditOfThePage(): void
    {
        [$page, $matrix] = $this->makeVersionedPage(true);
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => [
            'new1' => ['type' => $this->nestedMatrix($matrix)[0], 'enabled' => true, 'title' => 'K', 'fields' => []],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $pageEdits = fn() => count(array_filter(
            ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
            fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED && ($item->data['role'] ?? null) === Test::VARIANT_CONTROL,
        ));
        $block = $draft->getFieldValue($matrix)->status(null)->one();
        $this->assertSame((int) $page->id, (int) $block->getPrimaryOwnerId(), "The page's own block, shared with the draft");

        // Saved by the draft
        $block->setOwner($draft);
        ABTestCraft::getInstance()->activity->handleEntrySaved(new \craft\events\ModelEvent(['sender' => $block]));
        $this->assertSame(0, $pageEdits(), 'Not an edit of the page');

        // Saved by the page
        Clock::nextSecond();
        $block = Entry::find()->id($block->id)->status(null)->one();
        $block->setOwner(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one());
        $block->dateUpdated = new \DateTime();
        ABTestCraft::getInstance()->activity->handleEntrySaved(new \craft\events\ModelEvent(['sender' => $block]));
        $this->assertSame(1, $pageEdits(), 'An edit of the page');
    }

    public function testDeletingTheTestLeavesTheDraft(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draftId = (int) $test->getFirstVariant()->draftId;

        $this->assertTrue(ABTestCraft::getInstance()->tests->hardDeleteTest($test));
        $draft = Entry::find()->draftId($draftId)->siteId($test->siteId)->status(null)->one();
        $this->assertNotNull($draft, 'Kept as a regular draft');
        $this->assertStringEndsWith('(ended)', (string) $this->behavior($draft)->draftName);
        $this->assertTrue(Craft::$app->getElements()->canDelete($draft, $this->admin));
    }

    public function testOnlyAnUnusedDraftOfThePageCanBeTheVariant(): void
    {
        $page = $this->makePage();
        $other = $this->makePage();
        $test = $this->createTest($page);

        // Another page's draft
        $otherDraft = Craft::$app->getDrafts()->createDraft($other, $this->admin->id, 'Other');
        $second = $this->newTest($page);
        $second->getFirstVariant()->draftId = (int) $otherDraft->draftId;
        $this->assertFalse($second->validate(['variantDraftIds']));

        // A draft another test already uses
        $second->getFirstVariant()->draftId = $test->getFirstVariant()->draftId;
        $this->assertFalse($second->validate(['variantDraftIds']));

        // The page's own unused draft, which the form offers
        $mine = Craft::$app->getDrafts()->createDraft($page, $this->admin->id, 'Mine');
        $offered = array_column(ABTestCraft::getInstance()->variantDrafts->getDraftOptions((int) $page->id, (int) $page->siteId), 'draftId');
        $this->assertContains((int) $mine->draftId, $offered);
        $this->assertNotContains((int) $test->getFirstVariant()->draftId, $offered, 'Not another test\'s draft');
        $second->getFirstVariant()->draftId = (int) $mine->draftId;
        $this->assertTrue($second->validate(['variantDraftIds']));
    }

    public function testSwitchingToAnotherEntryReleasesTheDraft(): void
    {
        $test = $this->createTest($this->makePage());
        $draftId = (int) $test->getFirstVariant()->draftId;

        $test->variantType = Test::VARIANT_TYPE_ENTRY;
        $test->getFirstVariant()->draftId = null;
        $test->getFirstVariant()->entryId = (int) $this->makePage()->id;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));

        $draft = Entry::find()->draftId($draftId)->siteId($test->siteId)->status(null)->one();
        $this->assertStringEndsWith('(replaced)', (string) $this->behavior($draft)->draftName, 'Its test hasn\'t ended (R18-JF-4)');
        $this->assertTrue(Craft::$app->getElements()->canDelete($draft, $this->admin));
    }

    public function testSwitchingFromAnotherEntryDropsItsChildPageMappings(): void
    {
        $test = $this->createTest($this->makePage());
        $test->variantType = Test::VARIANT_TYPE_ENTRY;
        $test->getFirstVariant()->draftId = null;
        $test->getFirstVariant()->entryId = (int) $this->makePage()->id;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_test_descendants}}', [
            'testId' => $test->id,
            'siteId' => $test->siteId,
            'controlEntryId' => $test->controlEntryId,
            'descendantEntryId' => $test->getFirstVariant()->entryId,
            'variantAncestorId' => $test->getFirstVariant()->entryId,
            'dateCreated' => \craft\helpers\Db::prepareDateForDb(new \DateTime()),
            'dateUpdated' => \craft\helpers\Db::prepareDateForDb(new \DateTime()),
            'uid' => StringHelper::UUID(),
        ])->execute();

        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        $test->getFirstVariant()->entryId = null;
        $test->createVariantDraft = true;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->assertNotNull($test->getFirstVariant()->draftId, 'A new variant draft');
        $left = (new \craft\db\Query())->from('{{%abtestcraft_test_descendants}}')->where(['testId' => $test->id])->count();
        $this->assertSame(0, (int) $left);
    }

    public function testUninstallingLeavesVariantDraftsAsRegularDrafts(): void
    {
        $test = $this->createTest($this->makePage());

        // Uninstalling renames every test's draft. Locally the suite runs against
        // the development database, so put back any drafts of tests it didn't create
        $others = (new \craft\db\Query())
            ->select(['d.id', 'd.name', 'd.notes'])
            ->from(['d' => '{{%drafts}}'])
            ->innerJoin(['v' => '{{%abtestcraft_variants}}'], '[[v.draftId]] = [[d.id]]')
            ->where(['not', ['v.testId' => $test->id]])
            ->all();

        try {
            $install = new Install();
            (fn() => $this->releaseVariantDrafts())->call($install);
        } finally {
            foreach ($others as $other) {
                $values = ['name' => $other['name'], 'notes' => $other['notes']];
                Db::update('{{%drafts}}', $values, ['id' => $other['id']], [], false);
            }
        }

        $draft = Entry::find()->draftId($test->getFirstVariant()->draftId)->siteId($test->siteId)->status(null)->one();
        $this->assertSame('Variant from A/B test “' . $test->name . '” (ended)', $this->behavior($draft)->draftName);
        $this->assertNull($this->behavior($draft)->draftNotes);
    }

    /**
     * R21-JR-F2: an edit to one variant's draft right after another's wasn't in the History.
     * R21-JR-F10: uninstalling named the drafts of a test with several variants all alike.
     */
    public function testEachOfSeveralVariantDraftsIsToldApart(): void
    {
        $page = $this->makePage();
        $test = $this->newTest($page);
        $test->setVariants([...$test->getVariants(), new \livehand\abtestcraft\models\Variant(['key' => 'variant2', 'sortOrder' => 1, 'createDraft' => true, 'trafficShare' => 33])]);
        $test->status = Test::STATUS_RUNNING;
        $test->startedAt = new \DateTime('-1 day');
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;

        $draftIds = [];
        foreach (['variant', 'variant2', 'variant2'] as $i => $key) {
            $draft = $test->getVariantEntry($key);
            $this->assertNotNull($draft?->draftId, $key);
            $draftIds[$key] = (int) $draft->draftId;
            $draft->title = "Edit {$i}";
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        }
        $edited = array_map(fn(Activity $item) => $item->data['draftId'] ?? null, array_filter(
            ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
            fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED
        ));
        $this->assertSame([$draftIds['variant2'], $draftIds['variant']], array_values($edited));

        // (undone at once: the suite can run against a database with other tests)
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            (fn() => $this->releaseVariantDrafts())->call(new Install());
            $names = (new \craft\db\Query())->select(['id', 'name'])->from(['{{%drafts}}'])->where(['id' => $draftIds])->pairs();
        } finally {
            $transaction->rollBack();
        }
        $this->assertSame("Variant A from A/B test “{$test->name}” (ended)", $names[$draftIds['variant']]);
        $this->assertSame("Variant B from A/B test “{$test->name}” (ended)", $names[$draftIds['variant2']]);
    }

    public function testTheEntryEditorSaysWhatADraftIsFor(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $drafts = ABTestCraft::getInstance()->variantDrafts;

        $this->assertSame('variantDraft', $drafts->getEditorContext($test->getVariantEntry())['kind'] ?? null);
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame('original', $drafts->getEditorContext($page)['kind'] ?? null);
        $regular = Craft::$app->getDrafts()->createDraft($page, $this->admin->id, 'Regular');
        $this->assertSame('otherDraft', $drafts->getEditorContext($regular)['kind'] ?? null);

        $html = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', [
            'kind' => 'variantDraft',
            'test' => $test,
        ], \craft\web\View::TEMPLATE_MODE_CP);
        $this->assertStringContainsString('This draft is the variant in the A/B test', $html);
        $this->assertStringContainsString('Visitors who get the variant are seeing this draft now', $html);
        $this->assertStringNotContainsString('Careful with', $html);
    }

    /**
     * "Save draft", pressed before Craft's scripts were there: the browser sent the whole form, and every field in it
     * counted as changed in the variant, which no longer followed the page (R48-Z1-2)
     */
    public function testAVariantsFormIsOnlySentByCraftsScripts(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $view = Craft::$app->getView();
        $request = Craft::$app->getRequest();
        $accepted = $request->getAcceptableContentTypes();
        $scriptsFor = function (Entry $entry, string $type = 'text/html') use ($view, $request): string {
            $context = ABTestCraft::getInstance()->variantDrafts->getEditorContext($entry);
            $view->js = [];
            $request->setAcceptableContentTypes([$type => ['q' => 1]]);
            $view->renderTemplate('abtestcraft/_editor/notice', $context, \craft\web\View::TEMPLATE_MODE_CP);

            return implode("\n", $view->js[\craft\web\View::POS_HEAD] ?? []);
        };
        try {
            // (the script has the names that Craft's own page and script use)
            $craft = dirname((string) (new \ReflectionClass(\craft\web\View::class))->getFileName(), 2);
            $names = ['web/assets/cp/dist/cp.js' => 'data-element-editor', 'templates/_layouts/cp.twig' => "id: 'main-form'"];
            foreach ($names as $file => $name) {
                $this->assertStringContainsString($name, (string) file_get_contents("$craft/$file"), $file);
            }

            $script = $scriptsFor($test->getVariantEntry());
            $this->assertStringContainsString("matches('#main-form:not([data-element-editor])')", $script);
            $this->assertStringContainsString('event.preventDefault()', $script);
            // Not only while the page loads: without Craft's scripts, the browser's form would empty the rich texts
            $this->assertStringNotContainsString('readyState', $script);
            // A slideout only opens once the scripts are there. The page's own form is Craft's
            $this->assertSame('', $scriptsFor($test->getVariantEntry(), 'application/json'));
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertSame('', $scriptsFor($page));
        } finally {
            $request->setAcceptableContentTypes($accepted);
            $view->js = [];
        }
    }

    public function testAddressLayoutWarningsIncludeNestedFieldsOnlyOnce(): void
    {
        $cards = new \craft\fields\Addresses(['name' => 'Studios', 'viewMode' => 'cards']);
        $other = new \craft\fields\Addresses(['name' => 'Offices', 'viewMode' => 'cards']);
        $index = new \craft\fields\Matrix(['name' => 'Directions', 'viewMode' => 'index']);
        $addresses = Craft::$app->getAddresses();
        $mock = $this->createMock(\craft\services\Addresses::class);
        $mock->expects($this->once())->method('getFieldLayout')->willReturn($this->layoutWith([$index, $cards]));
        Craft::$app->set('addresses', $mock);
        try {
            $expected = version_compare(Craft::$app->getVersion(), '5.5.1', '<') ? ['Studios', 'Offices'] : [];
            $expected[] = 'Directions (Studios, Offices)';
            $this->assertSame($expected, $this->warningsFor([$cards, $other]));
        } finally {
            Craft::$app->set('addresses', $addresses);
        }
    }

    public function testStaleResultsCannotPublishAnOfflineDraftWithoutWarning(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $service = ABTestCraft::getInstance()->variantDrafts;
        $this->assertNull($service->publishProblem($test, null, null, []));
        $expired = new \DateTime('-1 hour');
        Db::update('{{%entries}}', [
            'postDate' => Db::prepareDateForDb(new \DateTime('-1 day')),
            'expiryDate' => Db::prepareDateForDb($expired),
        ], ['id' => $draft->id]);
        $problem = $service->publishProblem($test, null, null, []);
        $this->assertStringContainsString('expired', (string) $problem);
        $this->assertSame($problem, $service->publish($test, null, null, []));
        $seen = [$draft->id => $test->getDraftPublishWarning($test->getVariantEntry())];
        $this->assertNull($service->publishProblem($test, null, null, $seen));
        $post = new \DateTime('+1 hour');
        Db::update('{{%entries}}', ['expiryDate' => null, 'postDate' => Db::prepareDateForDb($post)], ['id' => $draft->id]);
        $this->assertStringContainsString('future', (string) $service->publish($test, null, null, $seen));
        $seen = [$draft->id => $test->getDraftPublishWarning($test->getVariantEntry())];
        $this->assertNull($service->publishProblem($test, null, null, $seen));
    }

    public function testMovingThePageNeedsAFreshPublishWarning(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $this->assertSame('', $test->getDraftPublishWarning($draft));
        $draft->slug .= '-moved';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $service = ABTestCraft::getInstance()->variantDrafts;
        $problem = $service->publish($test, null, null, []);
        $this->assertIsString($problem);
        $this->assertStringContainsString('address', $problem);
        $warning = $test->getDraftPublishWarning($test->getVariantEntry());
        $this->assertStringNotContainsString("'", $warning);
        $this->assertNull($service->publishProblem($test, null, null, [$draft->id => $warning]));
    }

    public function testAnotherEntryTypeThanThePagesNeedsAPublishWarning(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $service = ABTestCraft::getInstance()->variantDrafts;
        $notice = fn(string $kind): string => Craft::$app->getView()->renderTemplate(
            'abtestcraft/_editor/notice',
            ['kind' => $kind, 'test' => $test],
            \craft\web\View::TEMPLATE_MODE_CP
        );
        $this->assertStringNotContainsString('another entry type', $notice('original') . $notice('servedOriginal'));
        $this->assertNull($service->publishProblem($test, null, null, []));
        // (The page is the one that's switched here: both ways, their types differ)
        $other = (new Query())->select(['id'])->from('{{%entrytypes}}')->where(['not', ['id' => $draft->typeId]])
            ->andWhere(['dateDeleted' => null])->scalar();
        $this->assertNotFalse($other);
        Db::update('{{%entries}}', ['typeId' => $other], ['id' => $test->controlEntryId]);
        $this->assertStringContainsString('another entry type than this page', $notice('original'));
        $this->assertStringContainsString('another entry type than this page', $notice('servedOriginal'));
        $problem = $service->publish($test, null, null, []);
        $this->assertStringContainsString('another entry type than the page', (string) $problem);
        $warning = $test->getDraftPublishWarning($test->getVariantEntry());
        $this->assertStringNotContainsString("'", $warning);
        $this->assertNull($service->publishProblem($test, null, null, [$draft->id => $warning]));
    }

    /**
     * R45-E1-3, R45-E2-D: something else was saved at the same moment, and the database let that go first. The message
     * was the database's own, with its SQL, or that a variant's entry may be gone. Trying again works
     */
    public function testAConflictInTheDatabaseSaysToTryAgain(): void
    {
        $fail = fn() => throw self::conflict();
        $test = $this->newTest($this->makePage());
        $plugin = ABTestCraft::getInstance();
        $variants = $plugin->variants;
        $plugin->set('variants', new class ($fail) extends VariantsService {
            public function __construct(private readonly \Closure $fail)
            {
                parent::__construct();
            }

            public function saveForTest(Test $test): void
            {
                ($this->fail)();
            }
        });
        try {
            $this->assertFalse($plugin->tests->saveTest($test));
        } finally {
            $plugin->set('variants', $variants);
        }
        $this->assertSame(['name'], array_keys($test->getErrors()));
        $this->assertStringContainsString('at the same moment. Try again.', (string) $test->getFirstError('name'));

        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $problem = $this->publishDuringAConflict($test);
        $this->assertStringContainsString('at the same moment. Nothing has changed. Try again.', (string) $problem);
        $this->assertStringNotContainsString('SQL', (string) $problem);
        $this->assertTrue($plugin->variantDrafts->publish($test));
    }

    public function testDisablingAllSitesNeedsANewWarning(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        Db::update('{{%elements_sites}}', ['enabled' => false], ['elementId' => $draft->id, 'siteId' => $draft->siteId]);
        $warning = $test->getDraftPublishWarning($test->getVariantEntry());
        $this->assertStringContainsString('disabled', $warning);
        Db::update('{{%elements}}', ['enabled' => false], ['id' => $draft->id]);
        $problem = ABTestCraft::getInstance()->variantDrafts->publishProblem($test, null, null, [$draft->id => $warning]);
        $this->assertStringContainsString('all sites', (string) $problem);
    }

    public function testPublishingADisabledDraftNeedsAFreshWarning(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $service = ABTestCraft::getInstance()->variantDrafts;
        $targets = [
            '{{%elements_sites}}' => ['elementId' => $draft->id, 'siteId' => $draft->siteId],
            '{{%elements}}' => ['id' => $draft->id],
        ];
        foreach ($targets as $table => $where) {
            Db::update($table, ['enabled' => false], $where);
            $problem = $service->publishProblem($test, null, null, []);
            $this->assertStringContainsString('disabled', (string) $problem);
            $this->assertSame($problem, $service->publish($test, null, null, []));
            $warning = $test->getDraftPublishWarning($test->getVariantEntry());
            $this->assertStringContainsString('offline', $warning);
            $this->assertNull($service->publishProblem($test, null, null, [$draft->id => $warning]));
            Db::update($table, ['enabled' => true], $where);
        }
    }

    public function testEditorDoesNotPromiseTrafficOnAnExpiredPage(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        Db::update('{{%entries}}', ['expiryDate' => Db::prepareDateForDb(new \DateTime('-1 hour'))], ['id' => $page->id]);
        foreach (['original', 'variantDraft'] as $kind) {
            $html = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', compact('kind', 'test'), \craft\web\View::TEMPLATE_MODE_CP);
            $this->assertStringContainsString('original page is not live', $html);
            $this->assertStringNotContainsString('Some visitors see', $html);
            $this->assertStringNotContainsString('are seeing this draft now', $html);
        }
    }

    public function testWinnerAndPauseNoticesRespectPageStatusAndPermissions(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $test->status = Test::STATUS_COMPLETED;
        $test->winnerVariant = Test::VARIANT_VARIANT;
        $test->serveWinner = true;
        $notice = fn(string $kind) => Craft::$app->getView()->renderTemplate(
            'abtestcraft/_editor/notice',
            ['kind' => $kind, 'test' => $test],
            \craft\web\View::TEMPLATE_MODE_CP
        );
        $this->assertStringNotContainsString('publish the variant on', $notice('servedOriginal'));
        Db::update('{{%elements}}', ['enabled' => false], ['id' => $page->id]);
        foreach (['servedOriginal', 'variantDraft', 'variantEntry'] as $kind) {
            $this->assertStringContainsString('original page is not live', $notice($kind));
            $this->assertStringNotContainsString('Everyone sees', $notice($kind));
            $this->assertStringNotContainsString('shown to everyone', $notice($kind));
        }
        $test->serveWinner = false;
        $test->status = Test::STATUS_PAUSED;
        $this->assertStringContainsString('original page is not live', $notice('original'));
        $this->assertStringNotContainsString('everyone sees', $notice('original'));
    }

    public function testEditorsWithoutTestManagementGetDraftAdviceTheyCanFollow(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        foreach ([false, true] as $canManage) {
            $html = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', [
                'kind' => 'variantDraft',
                'test' => $test,
                'canManage' => $canManage,
            ], \craft\web\View::TEMPLATE_MODE_CP);
            $this->assertSame($canManage, str_contains($html, 'Variant wins, publish it'));
            $this->assertSame(!$canManage, str_contains($html, 'Ask someone who manages A/B tests'));
        }
    }

    public function testWarningsForNestedFields(): void
    {
        $type = $this->createMock(\craft\models\EntryType::class);
        $type->id = 12;
        $type->name = 'Group';
        $outer = $this->createMock(\craft\fields\Matrix::class);
        $outer->name = 'Safe blocks';
        $outer->viewMode = \craft\fields\Matrix::VIEW_MODE_BLOCKS;
        $outer->method('getEntryTypes')->willReturn([$type]);
        $inner = new \craft\fields\Matrix(['name' => 'Items', 'viewMode' => \craft\fields\Matrix::VIEW_MODE_INDEX]);
        $layout = $this->createMock(\craft\models\FieldLayout::class);
        // A group can contain other groups.
        $layout->method('getCustomFields')->willReturn([$outer, $inner]);
        $type->method('getFieldLayout')->willReturn($layout);
        $expected = ['Items (Group)'];
        $this->assertSame($expected, $this->warningsFor([$outer]));
        if (class_exists(\craft\fields\ContentBlock::class)) {
            $block = $this->createMock(\craft\fields\ContentBlock::class);
            $block->name = 'Safe block';
            $block->method('getFieldLayout')->willReturn($this->layoutWith([$outer]));
            $this->assertSame($expected, $this->warningsFor([$block]));
        }
        $inner->viewMode = \craft\fields\Matrix::VIEW_MODE_CARDS;
        $this->assertSame(version_compare(Craft::$app->getVersion(), '5.5.1', '<') ? $expected : [], $this->warningsFor([$outer]));
    }

    public function testWarningsIncludeEveryLabelOfAReusedBlockType(): void
    {
        $logos = new \craft\fields\Matrix(['name' => 'Logos', 'viewMode' => \craft\fields\Matrix::VIEW_MODE_INDEX]);
        $fields = [];
        foreach (['Shipping', 'Billing', 'Shipping'] as $name) {
            $type = $this->createMock(\craft\models\EntryType::class);
            $type->id = 77;
            $type->name = $name;
            $type->method('getFieldLayout')->willReturn($this->layoutWith([$logos]));
            $outer = $this->createMock(\craft\fields\Matrix::class);
            $outer->viewMode = \craft\fields\Matrix::VIEW_MODE_BLOCKS;
            $outer->method('getEntryTypes')->willReturn([$type]);
            $fields[] = $outer;
        }
        $this->assertSame(['Logos (Shipping, Billing)'], $this->warningsFor($fields));
    }

    public function testWarningsForPageAddressesAndAddressesInBlocks(): void
    {
        $index = new \craft\fields\Addresses(['name' => 'Studios', 'viewMode' => 'index']);
        $cards = new \craft\fields\Addresses(['name' => 'Offices', 'viewMode' => 'cards']);
        $expected = version_compare(Craft::$app->getVersion(), '5.5.1', '<') ? ['Studios', 'Offices'] : ['Studios'];
        $this->assertSame($expected, $this->warningsFor([$index, $cards]));

        $type = $this->createMock(\craft\models\EntryType::class);
        $type->id = 15;
        $type->name = 'Contact';
        $type->method('getFieldLayout')->willReturn($this->layoutWith([$index, $cards]));
        $outer = $this->createMock(\craft\fields\Matrix::class);
        $outer->viewMode = \craft\fields\Matrix::VIEW_MODE_BLOCKS;
        $outer->method('getEntryTypes')->willReturn([$type]);
        $this->assertSame(array_map(fn($name) => "$name (Contact)", $expected), $this->warningsFor([$outer]));
    }

    /**
     * Blocks that can each hold all the others: following every order they can be nested in took 10 s with ten of them
     * and two minutes with eleven, each time the variant was opened, and named the same field hundreds of times
     */
    public function testWarningsForBlocksThatCanHoldEachOther(): void
    {
        $reads = 0;
        $blocks = $this->createMock(\craft\fields\Matrix::class);
        $blocks->name = 'Blocks';
        $blocks->viewMode = \craft\fields\Matrix::VIEW_MODE_BLOCKS;
        $logos = new \craft\fields\Matrix(['name' => 'Logos', 'viewMode' => \craft\fields\Matrix::VIEW_MODE_INDEX]);
        $types = [];
        foreach (range(1, 6) as $id) {
            $layout = $this->createMock(\craft\models\FieldLayout::class);
            $layout->method('getCustomFields')->willReturnCallback(function () use (&$reads, $blocks, $logos, $id) {
                $reads++;

                return $id <= 2 ? [$blocks, $logos] : [$blocks];
            });
            $type = $this->createMock(\craft\models\EntryType::class);
            $type->id = $id;
            $type->name = "Type $id";
            $type->method('getFieldLayout')->willReturn($layout);
            $types[] = $type;
        }
        $blocks->method('getEntryTypes')->willReturn($types);

        $this->assertSame(['Logos (Type 1, Type 2)'], $this->warningsFor([$blocks]));
        $this->assertLessThanOrEqual(6, $reads, 'Each block type is looked at once');
        // On the page itself too: its name says enough
        $this->assertSame(['Logos'], $this->warningsFor([$blocks, $logos]));
    }

    /**
     * @group needs-ckeditor
     */
    public function testWarningsForEntriesInText(): void
    {
        [, , $field] = $this->typeWithEntriesInText();
        $expected = version_compare(Craft::$app->getVersion(), '5.5.0', '<') ? [$field->name] : [];
        $this->assertSame($expected, $this->warningsFor([$field]));
        $plain = clone $field;
        $plain->setEntryTypes([]);
        $this->assertSame([], $this->warningsFor([$plain]));

        $inner = new \craft\fields\Matrix(['name' => 'Sources', 'viewMode' => \craft\fields\Matrix::VIEW_MODE_INDEX]);
        $type = $this->createMock(\craft\models\EntryType::class);
        $type->id = 13;
        $type->name = 'Quote';
        $type->method('getFieldLayout')->willReturn($this->layoutWith([$inner]));
        $text = $this->createMock('craft\ckeditor\Field');
        $text->name = $field->name;
        $text->method('getEntryTypes')->willReturn([$type]);
        $this->assertSame([...$expected, 'Sources (Quote)'], $this->warningsFor([$text]));
    }

    private function layoutWith(array $fields): \craft\models\FieldLayout
    {
        $layout = $this->createMock(\craft\models\FieldLayout::class);
        $layout->method('getCustomFields')->willReturn($fields);

        return $layout;
    }

    private function warningsFor(array $fields): array
    {
        $draft = $this->createMock(Entry::class);
        $draft->method('getFieldLayout')->willReturn($this->layoutWith($fields));
        $drafts = ABTestCraft::getInstance()->variantDrafts;

        return (new \ReflectionMethod($drafts, 'liveBlockFieldNames'))->invoke($drafts, $draft);
    }

    /**
     * R20-V4: in a Matrix field shown as an element index, editing a block from the variant draft edits the page's own.
     * Through the plugin's own handler: what it knew about shared fields never got to the notice.
     */
    public function testTheNoticeGetsEverythingThePluginKnowsAboutTheDraft(): void
    {
        [$page, $matrix] = $this->makeVersionedPage(true);
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $plugin = ABTestCraft::getInstance();
        $notice = function () use ($plugin, $test): string {
            $event = new \craft\events\DefineHtmlEvent(['html' => '']);
            $event->sender = $test->getVariantEntry();
            $user = Craft::$app->getUser();
            $before = $user->getIdentity();
            $user->setIdentity($this->admin);
            // (registered in the control panel only)
            $handlers = new \ReflectionProperty(\yii\base\Event::class, '_events');
            $registered = $handlers->getValue();
            try {
                (new \ReflectionMethod($plugin, 'registerEntryEditorUi'))->invoke($plugin);
                $event->sender->trigger(Entry::EVENT_DEFINE_SIDEBAR_HTML, $event);
            } finally {
                $handlers->setValue(null, $registered);
                $user->setIdentity($before);
            }

            return html_entity_decode($event->html, ENT_QUOTES);
        };
        // About the fields this page has: shown as an element index, and before Craft 5.5.1 as cards (R25-E-F2)
        $isOld = version_compare(Craft::$app->getVersion(), '5.5.1', '<');
        $warned = array_filter(
            $test->getVariantEntry()->getFieldLayout()->getCustomFields(),
            fn($field) => $field instanceof \craft\fields\Matrix && ($field->viewMode === \craft\fields\Matrix::VIEW_MODE_INDEX
                || $isOld && $field->viewMode === \craft\fields\Matrix::VIEW_MODE_CARDS)
        );
        $this->assertSame($warned !== [], str_contains($notice(), 'Careful with'));
        $this->assertMatchesRegularExpression('/<input type="hidden" name="abtestcraftOpened" value="\{/', $notice());

        $field = null;
        foreach ($test->getVariantEntry()->getFieldLayout()->getCustomFields() as $candidate) {
            $field = $candidate->handle === $matrix ? $candidate : $field;
        }
        $this->assertInstanceOf(\craft\fields\Matrix::class, $field);
        [$viewMode, $drafts] = [$field->viewMode, $plugin->variantDrafts];
        try {
            $field->viewMode = \craft\fields\Matrix::VIEW_MODE_INDEX;
            $names = (new \ReflectionMethod($drafts, 'liveBlockFieldNames'))->invoke($drafts, $test->getVariantEntry());
            $this->assertContains($field->name, $names);

            // R25-E-F2: cards too, until Craft 5.5.1 kept their changes in the draft
            $field->viewMode = \craft\fields\Matrix::VIEW_MODE_CARDS;
            $names = (new \ReflectionMethod($drafts, 'liveBlockFieldNames'))->invoke($drafts, $test->getVariantEntry());
            $this->assertSame($isOld, in_array($field->name, $names, true));

            $plugin->set('variantDrafts', new class(['testId' => (int) $test->id]) extends VariantDraftsService {
                public int $testId = 0;

                public function getEditorContext(Entry $entry): ?array
                {
                    $context = parent::getEditorContext($entry);

                    return $context === null ? null : ['liveBlockFields' => ['Cards'], 'sharedFields' => ['Summary'], 'otherSiteName' => 'French'] + $context;
                }
            });
            $html = $notice();
            $this->assertStringContainsString('Careful with Cards:', $html);
            $this->assertStringContainsString('Summary', $html);
            $this->assertStringContainsString('French shares', $html);
        } finally {
            $field->viewMode = $viewMode;
            $plugin->set('variantDrafts', $drafts);
        }
    }

    /**
     * R20-V1: a variant draft open in the editor while the page changes posts the form's old title, address and
     * status at its next autosave: they became the variant's own, and publishing put them back on the page
     */
    public function testAnOpenVariantFormDoesntPutThePagesOldValuesBack(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $opened = json_decode(OpenDraftForm::opened($draft), true);
        $posted = [
            'title' => $draft->title,
            'slug' => $draft->slug,
            'typeId' => (string) $draft->getTypeId(),
            'parentId' => '',
            'authorIds' => array_map('strval', $draft->getAuthorIds()),
            'enabledForSite' => [(string) $draft->siteId => '1'],
            'fields' => ['x' => 'y'],
        ];
        $this->assertSame($posted, OpenDraftForm::withoutStaleValues($posted, $opened, $draft), 'Nothing changed');

        $page->title = 'The page\'s new title';
        $page->slug .= '-new';
        $page->setEnabledForSite([(int) $page->siteId => false]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $draft = $test->getVariantEntry();
        $this->assertSame('The page\'s new title', $draft->title);
        $params = OpenDraftForm::withoutStaleValues($posted, $opened, $draft);
        // (an entry that's on one site only is switched off altogether by Craft)
        $status = $draft->enabled ? ['enabledForSite' => [(int) $draft->siteId => '']] : ['enabled' => ''];
        $this->assertEquals($status + array_diff_key($posted, ['title' => 1, 'slug' => 1, 'enabledForSite' => 1]), $params);

        // What someone typed in the form is the variant's own, then and later, also when typed back
        $typed = ['title' => 'A variant title'] + $posted;
        $this->assertSame('A variant title', OpenDraftForm::withoutStaleValues($typed, $opened, $draft)['title']);
        $draft->title = 'A variant title';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $again = OpenDraftForm::withoutStaleValues($posted, $opened, $test->getVariantEntry());
        $this->assertSame($posted['title'], $again['title'] ?? null);
        $this->assertArrayNotHasKey('slug', $again);
    }

    /** R20-V1: the page moved under another parent, which takes its drafts along */
    public function testAnOpenVariantFormDoesntMoveThePageBack(): void
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('guides');
        if (!$section) {
            $this->markTestSkipped('Needs the Guides structure from tests/ci/seed.php');
        }
        $sample = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => (int) Craft::$app->getSites()->getPrimarySite()->id,
        ]);
        [$old, $new, $page] = [$this->makePageIn($sample), $this->makePageIn($sample), $this->makePageIn($sample)];
        $structures = Craft::$app->getStructures();
        $structures->append((int) $section->structureId, $page, $old);
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $opened = json_decode(OpenDraftForm::opened($test->getVariantEntry()), true);
        $this->assertSame($old->id, $opened['parentId']);
        $posted = ['parentId' => [(string) $old->id]];
        $this->assertSame($posted, OpenDraftForm::withoutStaleValues($posted, $opened, $test->getVariantEntry()));

        $structures->append((int) $section->structureId, $page, $new);
        $draft = $test->getVariantEntry();
        $this->assertSame($new->id, $draft->getParentId(), 'Craft moves the draft along');
        $this->assertSame([], OpenDraftForm::withoutStaleValues($posted, $opened, $draft));
        $other = ['parentId' => [(string) $test->id]];
        $this->assertSame($other, OpenDraftForm::withoutStaleValues($other, $opened, $draft), 'Chosen in the form');
    }

    /**
     * R21-R-E: the form is shown again with what was typed after a save that failed on something else. That counted as
     * what it opened with, so the next save left it out as untouched.
     */
    public function testTheOpenFormKnowsWhatWasSavedAfterAFailedSave(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $saved = $draft->title;
        $draft->title = 'Typed title';
        $draft->addError('slug', 'Too long');

        $opened = json_decode(OpenDraftForm::opened($draft), true);
        $this->assertSame($saved, $opened['title']);
        $posted = ['title' => 'Typed title'];
        $this->assertSame($posted, OpenDraftForm::withoutStaleValues($posted, $opened, $test->getVariantEntry()));
    }

    /**
     * R20-V3: Craft's clean-up deletes its records of what changed in a page's blocks (it looks only for drafts of
     * the block itself). Publishing put a block's old text back on the page, and nothing said so.
     */
    public function testPublishingKeepsThePagesNewerTextInABlockAfterCraftsCleanUp(): void
    {
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);
        $text = $this->textField($matrix, $blockType);
        $block = fn(string $title, string $value) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => [$text => $value]];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => ['new1' => $block('Price', '$10')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $first = fn(Entry $entry): Entry => $entry->getFieldValue($matrix)->status(null)->one();

        $draft = $test->getVariantEntry();
        $draftId = $draft->draftId;
        $id = (string) $first($draft)->id;
        $draft->setFieldValue($matrix, ['sortOrder' => [$id], 'entries' => [
            $id => ['type' => $blockType, 'enabled' => true, 'title' => 'Best price', 'fields' => []],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT, false);
        Clock::nextSecond();

        // The page's price is corrected after the test, and Craft cleans up
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $canonical = $first($page);
        $page->setFieldValue($matrix, ['sortOrder' => [(string) $canonical->id], 'entries' => [(string) $canonical->id => $block('Price', '$12')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        RequestEnd::reach();
        foreach ([\craft\db\Table::CHANGEDFIELDS, \craft\db\Table::CHANGEDATTRIBUTES] as $table) {
            Db::delete($table, ['elementId' => $canonical->id]);
        }

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame($draftId, $test->getFirstVariant()->draftId);
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        $published = $first(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one());
        // Before Craft 5.6.2 the variant's own copy of a block never gets the page's later field edits (see the README)
        $price = version_compare(Craft::$app->getVersion(), '5.6.2', '<') ? '$10' : '$12';
        $this->assertSame(['Best price', $price], [$published->title, $published->getFieldValue($text)]);
    }

    /**
     * R20-P8: a module's code for when a draft has been applied fails: the variant was published, but the results said
     * it couldn't be, and History didn't have it
     */
    public function testPublishingWhenAnotherPluginsCodeFailsAfterwards(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = 'Published title';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT, false);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);

        $fails = static fn() => throw new \RuntimeException('A module of the site');
        $service = \craft\services\Drafts::class;
        \yii\base\Event::on($service, $service::EVENT_AFTER_APPLY_DRAFT, $fails);
        try {
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        } finally {
            \yii\base\Event::off($service, $service::EVENT_AFTER_APPLY_DRAFT, $fails);
        }
        $this->assertSame('Published title', Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()->title);
        $this->assertTrue(\livehand\abtestcraft\records\ActivityRecord::find()
            ->where(['testId' => $test->id, 'type' => Activity::TYPE_VARIANT_PUBLISHED])->exists(), 'In the History');
    }

    /**
     * R20-V2: a Matrix field with its own blocks on each site numbers them from 1 on each. Two with the same place on
     * different sites were taken for a tie, and the variant's blocks changed order.
     *
     * @group needs-sites-and-revisions
     */
    public function testBlocksOnDifferentSitesArentTied(): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        if (count($sites) < 2) {
            $this->markTestSkipped('Needs two sites');
        }
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);
        $block = fn(string $title) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2', 'new3', 'new4'], 'entries' => [
            'new1' => $block('A1'), 'new2' => $block('B1'), 'new3' => $block('A2'), 'new4' => $block('B2'),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $ids = array_map(fn(Entry $b) => (int) $b->id, $page->getFieldValue($matrix)->status(null)->all());
        $set = function (array $places) use ($ids, $page): void {
            foreach ($places as $i => $place) {
                Db::update(\craft\db\Table::ELEMENTS_OWNERS, ['sortOrder' => $place], ['elementId' => $ids[$i], 'ownerId' => $page->id], [], false);
            }
        };
        $places = fn(): array => array_map(fn(int $id) => (int) (new \craft\db\Query())->select(['sortOrder'])
            ->from(\craft\db\Table::ELEMENTS_OWNERS)->where(['elementId' => $id, 'ownerId' => $page->id])->scalar(), $ids);
        $untie = fn() => (new \ReflectionMethod(VariantDraftsService::class, 'untieBlockOrder'))
            ->invoke(ABTestCraft::getInstance()->variantDrafts, (int) $page->id, []);

        // (all on one site: a tie)
        $set([1, 1, 2, 2]);
        Db::delete(\craft\db\Table::ELEMENTS_SITES, ['and', ['elementId' => $ids], ['not', ['siteId' => $page->siteId]]]);
        $untie();
        $this->assertSame([1, 2, 3, 4], $places());

        $set([1, 1, 2, 2]);
        $second = $sites[0]->id === $page->siteId ? $sites[1]->id : $sites[0]->id;
        Db::update(\craft\db\Table::ELEMENTS_SITES, ['siteId' => $second], ['elementId' => [$ids[1], $ids[3]]], [], false);
        $untie();
        $this->assertSame([1, 1, 2, 2], $places());
    }

    // ========================================
    // Edge cases
    // ========================================

    public function testATrashedTestStillHoldsItsDraftAndComesBackWithIt(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();

        $this->assertTrue($tests->deleteTest($test));
        $trashed = $tests->getTestById((int) $test->id);
        $this->assertTrue($trashed->locksVariantDraft(), 'It can be restored, so the draft stays put');
        $this->assertFalse(Craft::$app->getElements()->canDelete($draft, $this->admin));

        $this->assertTrue($tests->restoreTest($trashed));
        $restored = $tests->getTestById((int) $test->id);
        $this->assertSame(Test::STATUS_PAUSED, $restored->status);
        $this->assertSame((int) $draft->draftId, $restored->getVariantEntry()?->draftId);
    }

    public function testTheOriginalPageDeletedAndRestored(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // Craft trashes the page's drafts with it: the test has no variant (nobody is assigned)
        $this->assertTrue(Craft::$app->getElements()->deleteElement($page));
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertNotNull($test, 'The test and its results stay');
        $this->assertNull($test->getControlEntry());
        $this->assertNull($test->getVariantEntry());

        // Restoring the page brings the draft back, still the test's
        $this->assertTrue(Craft::$app->getElements()->restoreElement($page));
        $draft = $test->getVariantEntry();
        $this->assertNotNull($draft);
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->getLockingTest($draft) !== null);
    }

    public function testApplyingAnotherDraftOfThePageReachesTheVariant(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // Someone's own draft of the page, published while the test runs: allowed, and it reaches the variant
        $other = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, 'Spring update');
        $other->title = 'Spring opening hours';
        $this->assertTrue(Craft::$app->getElements()->saveElement($other));
        Craft::$app->getDrafts()->applyDraft($other);
        RequestEnd::reach();

        $this->assertSame('Spring opening hours', Entry::find()->id($page->id)->siteId($page->siteId)->one()->title);
        $this->assertSame('Spring opening hours', $test->getVariantEntry()->title);
    }

    /**
     * Needs a section that keeps revisions (CI's fresh site has Articles)
     */
    public function testRevertingThePageToARevisionReachesTheVariant(): void
    {
        [$page] = $this->makeVersionedPage();
        $firstTitle = $page->title;
        Clock::nextSecond();
        $page->title = 'A later title';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertSame('A later title', $test->getVariantEntry()->title);

        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)
            ->orderBy(['elements.id' => SORT_ASC])->all()[0] ?? null;
        $this->assertNotNull($revision);
        Clock::nextSecond();
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        RequestEnd::reach();

        $this->assertSame($firstTitle, $test->getVariantEntry()->title);

        // The page is still the page (R1-1: Craft records `id` as changed by the revert, and its merge copied it
        // onto the draft, which was then saved over the page's own row)
        $row = (new \craft\db\Query())->from(\craft\db\Table::ELEMENTS)->where(['id' => $page->id])
            ->select(['draftId', 'revisionId', 'canonicalId'])->one();
        $this->assertSame([null, null, null], [$row['draftId'], $row['revisionId'], $row['canonicalId']]);
        $live = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertNotNull($live, 'The page is still found as a page');
        $this->assertSame($firstTitle, $live->title);
        $this->assertNotSame((int) $page->id, (int) $test->getVariantEntry()->id, 'The draft is its own element');

        // And editing the page afterwards still reaches the variant
        $live->title = 'Edited after the revert';
        $this->assertTrue(Craft::$app->getElements()->saveElement($live));
        $this->assertSame('Edited after the revert', $test->getVariantEntry()->title);
        $this->assertNotNull(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one());
    }

    public function testABlockAddedToThePageAsTheTestStartsReachesTheVariant(): void
    {
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);

        // Craft merges a block added to a page into its draft only if the block is newer than the draft, to the
        // second (R1-2). Here the page gets a block in the same second as the test (and its draft) is made.
        time_nanosleep(0, (int) ((1 - fmod(microtime(true), 1)) * 1e9));
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => [
            'new1' => ['type' => $blockType, 'enabled' => true, 'title' => 'Added as the test started', 'fields' => []],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

        $titles = fn(Entry $entry) => array_map(fn(Entry $block) => $block->title,
            $entry->getFieldValue($matrix)->status(null)->all());
        $this->assertSame(['Added as the test started'], $titles($test->getVariantEntry()), 'The variant has the block');

        // And publishing the variant keeps it on the page
        $test->status = Test::STATUS_COMPLETED;
        $test->endedAt = new \DateTime();
        $test->winnerVariant = 'variant';
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame(['Added as the test started'], $titles($page));
    }

    public function testABlockTheVariantRemovedStaysRemovedWhenThePageIsEdited(): void
    {
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);
        $block = fn(string $title) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
            'new1' => $block('Kept'), 'new2' => $block('Removed in the variant'),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

        // The test straight after (the page's blocks are from the same moment)
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $keep = array_values(array_filter($draft->getFieldValue($matrix)->status(null)->all(),
            fn(Entry $b) => $b->title === 'Kept'));
        $draft->setFieldValue($matrix, ['sortOrder' => [(string) $keep[0]->id], 'entries' => [
            $keep[0]->id => ['type' => $blockType, 'enabled' => true, 'title' => 'Kept', 'fields' => []],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

        // Editing the page merges into the variant, which must not get the removed block back
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $page->title = 'Edited during the test';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $variant = $test->getVariantEntry();
        $this->assertSame('Edited during the test', $variant->title);
        $this->assertSame(['Kept'], array_map(fn(Entry $b) => $b->title, $variant->getFieldValue($matrix)->status(null)->all()));
    }

    public function testABlockTheVariantEditedStaysWhenThePageRemovesIt(): void
    {
        // R13 J3: Craft keeps a draft's own copy of a block the page deleted only if the copy was saved more than
        // once, so a block the variant edited in one go was deleted from the variant (and publishing it later
        // dropped the block from the page). A block the variant didn't edit still goes, as the README says.
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);
        $block = fn(string $title) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2', 'new3'], 'entries' => [
            'new1' => $block('Kept'), 'new2' => $block('Edited in the variant'), 'new3' => $block('Not edited'),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // The variant edits one block, in one save
        $draft = $test->getVariantEntry();
        $ids = [];
        foreach ($draft->getFieldValue($matrix)->status(null)->all() as $b) {
            $ids[$b->title] = (string) $b->id;
        }
        $draft->setFieldValue($matrix, ['sortOrder' => array_values($ids), 'entries' => [
            $ids['Kept'] => $block('Kept'),
            $ids['Edited in the variant'] => $block('Edited in the variant (variant)'),
            $ids['Not edited'] => $block('Not edited'),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

        // The page removes both other blocks
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $kept = array_values(array_filter(
            $page->getFieldValue($matrix)->status(null)->all(),
            fn(Entry $b) => $b->title === 'Kept'
        ))[0];
        $page->setFieldValue($matrix, [
            'sortOrder' => [(string) $kept->id],
            'entries' => [(string) $kept->id => $block('Kept')],
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

        $titles = array_map(
            fn(Entry $b) => $b->title,
            $test->getVariantEntry()->getFieldValue($matrix)->status(null)->all()
        );
        $this->assertSame(['Kept', 'Edited in the variant (variant)'], $titles);
    }

    /**
     * R14-M1: the R13 J3 fix only looked at the draft's own blocks. A block inside a block (Matrix in Matrix, or
     * nested entries in CKEditor inside a block) that the variant edited in one save was still removed when the page
     * removed it.
     */
    public function testANestedBlockTheVariantEditedStaysWhenThePageRemovesIt(): void
    {
        [$page, $matrix] = $this->makeVersionedPage(true);
        [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
        $item = fn(string $title) => ['type' => $itemType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $group = fn(array $innerValue) => ['type' => $groupType, 'enabled' => true, 'title' => 'Group', 'fields' => [$inner => $innerValue]];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => [
            'new1' => $group(['sortOrder' => ['new1', 'new2'], 'entries' => ['new1' => $item('Y1'), 'new2' => $item('Y2')]]),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // The variant edits Y1, in one save
        $draft = $test->getVariantEntry();
        $x = $draft->getFieldValue($matrix)->status(null)->one();
        $ys = $x->getFieldValue($inner)->status(null)->all();
        $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id], 'entries' => [
            (string) $x->id => $group(['sortOrder' => [(string) $ys[0]->id, (string) $ys[1]->id], 'entries' => [
                (string) $ys[0]->id => $item('Y1 (variant)'),
            ]]),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

        // The page removes Y1
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $px = $page->getFieldValue($matrix)->status(null)->one();
        $pys = $px->getFieldValue($inner)->status(null)->all();
        $page->setFieldValue($matrix, ['sortOrder' => [(string) $px->id], 'entries' => [
            (string) $px->id => $group(['sortOrder' => [(string) $pys[1]->id], 'entries' => []]),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

        $variantGroup = $test->getVariantEntry()->getFieldValue($matrix)->status(null)->one();
        $this->assertSame(
            ['Y1 (variant)', 'Y2'],
            array_map(fn(Entry $b) => $b->title, $variantGroup->getFieldValue($inner)->status(null)->all())
        );
    }

    /**
     * R15-M1: a group the variant edited stayed in the variant when the page removed it, but the blocks inside it
     * that the variant didn't edit were deleted with the page's group: the variant showed an empty or partial group,
     * and publishing put that on the page. The variant edits the group's title, a block inside it, or adds a block
     * to it. A card is saved by itself: up to Craft 5.9.6 the group didn't count as edited then, and went (R44).
     */
    public function testAGroupTheVariantEditedKeepsItsBlocksWhenThePageRemovesIt(): void
    {
        foreach (['title', 'inner block', 'added block', 'inner card', 'added card'] as $edit) {
            [$page, $matrix] = $this->makeVersionedPage(true);
            [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
            $item = fn(string $title) => ['type' => $itemType, 'enabled' => true, 'title' => $title, 'fields' => []];
            $group = fn(string $title, ?array $innerValue) => ['type' => $groupType, 'enabled' => true, 'title' => $title, 'fields' => $innerValue === null ? [] : [$inner => $innerValue]];
            $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
                'new1' => $group('X', ['sortOrder' => ['new1', 'new2'], 'entries' => ['new1' => $item('Y1'), 'new2' => $item('Y2')]]),
                'new2' => $group('K', null),
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            $test = $this->createTest($page, Test::STATUS_RUNNING);

            $draft = $test->getVariantEntry();
            [$x, $k] = $draft->getFieldValue($matrix)->status(null)->all();
            $ys = $x->getFieldValue($inner)->status(null)->all();
            $order = [(string) $ys[0]->id, (string) $ys[1]->id];
            $draftX = match ($edit) {
                'title' => $group('X (variant)', null),
                'inner block' => $group('X', ['sortOrder' => $order, 'entries' => [(string) $ys[0]->id => $item('Y1 (variant)')]]),
                'added block' => $group('X', ['sortOrder' => [...$order, 'new1'], 'entries' => ['new1' => $item('Added')]]),
                default => null,
            };
            if ($draftX !== null) {
                $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id, (string) $k->id], 'entries' => [(string) $x->id => $draftX]]);
                $this->saveAs($draft, []);
            } else {
                $this->assertNotNull(ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $x->id, (int) $draft->id));
                $x = $this->blocksOf($draft, $matrix)[0];
                $y1 = $this->blocksOf($x, $inner)[0];
                $added = new Entry(['fieldId' => $y1->fieldId, 'typeId' => $y1->typeId, 'siteId' => $y1->siteId]);
                $added->setOwner($x);
                $edit === 'inner card'
                    ? $this->saveAs($y1, ['title' => 'Y1 (variant)'])
                    : $this->saveAs($added, ['title' => 'Added']);
            }

            // The page removes the group
            Clock::nextSecond();
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $pk = $page->getFieldValue($matrix)->status(null)->all()[1];
            $page->setFieldValue($matrix, ['sortOrder' => [(string) $pk->id], 'entries' => []]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

            $expected = match ($edit) {
                'title' => ['X (variant)' => ['Y1', 'Y2'], 'K' => []],
                'inner block', 'inner card' => ['X' => ['Y1 (variant)', 'Y2'], 'K' => []],
                'added block', 'added card' => ['X' => ['Y1', 'Y2', 'Added'], 'K' => []],
            };
            $blocks = function(Entry $owner) use ($matrix, $inner): array {
                $out = [];
                foreach ($owner->getFieldValue($matrix)->status(null)->all() as $b) {
                    $out[$b->title] = array_map(fn(Entry $y) => $y->title, $b->getFieldValue($inner)->status(null)->all());
                }
                return $out;
            };
            $this->assertSame($expected, $blocks($test->getVariantEntry()), "The variant keeps the whole group ($edit)");

            if ($edit === 'title') {
                $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
                Clock::nextSecond();
                $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
                $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
                $this->assertSame($expected, $blocks($published), 'Publishing puts the whole group on the page');
            }
        }
    }

    /**
     * R44-O-12: before Craft 5.9.7, the variant had its own copy of a block the page's editor had added to that group.
     * Publishing left it out, as Craft has no record of a change to it. And the page's own was deleted with its group
     */
    public function testAGroupTheVariantKeptIsPublishedWithABlockThePageHadAddedToIt(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $this->addBlock($on, $page, 'N', true);
        RequestEnd::reach();
        $this->giveTheVariantTheLast($on, true, 1);
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->saveBlocks($page, $matrix, ['K']);
        RequestEnd::reach();
        $this->assertSame(['K'], $this->shown($page, $on));
        $variant = ['X (variant)', '- Y1', '- Y2', '- Y3', '- N', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));

        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R16-N1: the R15-M1 fix made the variant's copy of the group the owner of the page's blocks inside it. Craft
     * deletes a draft for good when it's published or deleted, and the blocks went with it: a revision of the page
     * from before the test came back with an empty group. R16-N4: the copy kept the removed group's place, and so
     * did the next block, so their order was a toss-up.
     */
    public function testThePagesRevisionsKeepTheBlocksOfAGroupTheVariantKept(): void
    {
        foreach (['publish', 'delete'] as $end) {
            [$page, $matrix] = $this->makeVersionedPage(true);
            [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
            $item = fn(string $title) => ['type' => $itemType, 'enabled' => true, 'title' => $title, 'fields' => []];
            $group = fn(string $title, ?array $innerValue) => ['type' => $groupType, 'enabled' => true, 'title' => $title, 'fields' => $innerValue === null ? [] : [$inner => $innerValue]];
            $blocks = function(Entry $owner) use ($matrix, $inner): array {
                $out = [];
                foreach ($owner->getFieldValue($matrix)->status(null)->all() as $b) {
                    $out[$b->title] = array_map(fn(Entry $y) => $y->title, $b->getFieldValue($inner)->status(null)->all());
                }
                return $out;
            };
            Clock::nextSecond();
            $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
                'new1' => $group('X', ['sortOrder' => ['new1', 'new2'], 'entries' => ['new1' => $item('Y1'), 'new2' => $item('Y2')]]),
                'new2' => $group('K', null),
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($revision));
            Clock::nextSecond();
            $test = $this->createTest($page, Test::STATUS_RUNNING);

            // The variant renames the group and removes Y2 from it; the page removes the group
            $draft = $test->getVariantEntry();
            [$x, $k] = $draft->getFieldValue($matrix)->status(null)->all();
            $y1 = $x->getFieldValue($inner)->status(null)->one();
            $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id, (string) $k->id], 'entries' => [
                (string) $x->id => $group('X (variant)', ['sortOrder' => [(string) $y1->id], 'entries' => []]),
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            Clock::nextSecond();
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $pk = $page->getFieldValue($matrix)->status(null)->all()[1];
            $page->setFieldValue($matrix, ['sortOrder' => [(string) $pk->id], 'entries' => []]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

            $this->assertSame([1, 2], $this->placesIn($test->getVariantEntry()), "The kept group and the next block don't share a place ($end)");
            $this->assertSame(['X (variant)', 'K'], array_keys($blocks($test->getVariantEntry())));

            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $end === 'publish' ? Test::VARIANT_VARIANT : Test::VARIANT_CONTROL));
            Clock::nextSecond();
            $this->assertTrue($end === 'publish'
                ? ABTestCraft::getInstance()->variantDrafts->publish($test)
                : ABTestCraft::getInstance()->variantDrafts->delete($test));
            RequestEnd::reach();
            if ($end === 'publish') {
                $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
                $this->assertSame(['X (variant)' => ['Y1'], 'K' => []], $blocks($published), "Publishing puts the variant's group on the page");
            }

            $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($revision), "The revision from before the test keeps the group's blocks ($end)");
            Clock::nextSecond();
            Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
            RequestEnd::reach();
            $reverted = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($reverted), "Reverting brings the group back as it was ($end)");

            // R17-V1: after publishing, the reverted page's blocks inside the group were that revision's own, so the
            // page's next edit changed the revision from before the test too
            Clock::nextSecond();
            [$rx, $rk] = $reverted->getFieldValue($matrix)->status(null)->all();
            $ys = $rx->getFieldValue($inner)->status(null)->all();
            $reverted->setFieldValue($matrix, ['sortOrder' => [(string) $rx->id, (string) $rk->id], 'entries' => [
                (string) $rx->id => $group('X', [
                    'sortOrder' => array_map(fn(Entry $y) => (string) $y->id, $ys),
                    'entries' => [(string) $ys[0]->id => $item('Y1 later')],
                ]),
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($reverted), json_encode($reverted->getErrors()));
            $edited = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1 later', 'Y2'], 'K' => []], $blocks($edited));
            $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($revision), "The revision from before the test stays as it was ($end)");
        }
    }

    /**
     * R17-V3: the record of kept blocks was read once per request and written back whole, so a record another
     * request saved in between was lost, and publishing that test's variant later took its page's blocks from its
     * revisions (as R16-N1)
     */
    public function testAKeptBlocksRecordSavedByAnotherRequestIsKept(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $key = \livehand\abtestcraft\services\VariantDraftsService::KEPT_BLOCKS_KEY;
        $before = $state->get($key);
        try {
            [$page, $matrix] = $this->makeVersionedPage(true);
            [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
            $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => [
                'new1' => ['type' => $groupType, 'enabled' => true, 'title' => 'X', 'fields' => [$inner => [
                    'sortOrder' => ['new1'],
                    'entries' => ['new1' => ['type' => $itemType, 'enabled' => true, 'title' => 'Y1', 'fields' => []]],
                ]]],
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            $test = $this->createTest($page, Test::STATUS_RUNNING);
            $draft = $test->getVariantEntry();
            $x = $draft->getFieldValue($matrix)->status(null)->one();
            $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id], 'entries' => [
                (string) $x->id => ['type' => $groupType, 'enabled' => true, 'title' => 'X (variant)', 'fields' => []],
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

            // This request reads the record; another request records its own kept group meanwhile
            ABTestCraft::getInstance()->variantDrafts->hasKeptBlocks(0);
            $other = ['999999' => ['owners' => [], 'restored' => []]];
            $state->set($key, (string) json_encode($other));

            // Then the page removes the group the variant kept, and this request records it
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $page->setFieldValue($matrix, ['sortOrder' => [], 'entries' => []]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            RequestEnd::reach();

            $kept = json_decode((string) $state->get($key), true);
            $this->assertArrayHasKey('999999', $kept, "The other request's record is kept");
            $this->assertCount(2, $kept, "This request's record is there too");
        } finally {
            $state->set($key, $before ?? '{}');
        }
    }

    /**
     * R15-M2: two saves of the page in one second that both edit a block the variant has its own copy of (an
     * import, a script): Craft took the copy as up to date after the first, so the second never reached the
     * variant, and publishing put the page's older text back.
     */
    public function testTwoQuickPageSavesBothReachABlockTheVariantEdited(): void
    {
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);
        $text = $this->textField($matrix, $blockType);
        $block = fn(string $title, ?string $value) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => $value === null ? [] : [$text => $value]];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => ['new1' => $block('B', 't1')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        $draft = $test->getVariantEntry();
        $b = $draft->getFieldValue($matrix)->status(null)->one();
        $draft->setFieldValue($matrix, ['sortOrder' => [(string) $b->id], 'entries' => [(string) $b->id => $block('B (variant)', null)]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

        // Both saves at the start of one second
        Clock::nextSecond();
        time_nanosleep(0, (int) ((1 - fmod(microtime(true), 1)) * 1e9));
        foreach (['t2', 't3'] as $value) {
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $pb = $page->getFieldValue($matrix)->status(null)->one();
            $page->setFieldValue($matrix, ['sortOrder' => [(string) $pb->id], 'entries' => [(string) $pb->id => $block('B', $value)]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        }

        $vb = $test->getVariantEntry()->getFieldValue($matrix)->status(null)->one();
        if (version_compare(Craft::$app->getVersion(), '5.6.2', '<')) {
            // Before Craft 5.6.2 the page's edits to a block's fields never reach a draft's copy of the block
            // (craftcms/cms#16519, in the README)
            $this->assertSame(['B (variant)', 't1'], [$vb->title, (string) $vb->getFieldValue($text)]);
            return;
        }
        $this->assertSame(['B (variant)', 't3'], [$vb->title, (string) $vb->getFieldValue($text)]);
    }

    /**
     * R44-O-9: someone deletes blocks from the page and gets them back by reverting the page. A variant that had its own
     * copy of one, as it has of every card in a group once it has changed one of them, lost that with the page's. It
     * stayed deleted, and publishing the variant deleted the block from the page. What the variant's editor has removed
     * stays out.
     *
     * @dataProvider languages
     */
    public function testABlockThatIsBackOnTheRevertedPageIsBackInTheVariant(int $languages): void
    {
        $this->useLanguages($languages);
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'revision' => $revision] = $on;
        $draft = $test->getVariantEntry();
        foreach ($this->blocksOf($draft, $matrix) as $block) {
            $this->assertNotNull(ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $block->id, (int) $draft->id));
        }
        // (the variant has changed two of them, and removed another)
        [$x, $k] = $this->blocksOf($draft, $matrix);
        [$y1, , $y3] = $this->blocksOf($x, $inner);
        $this->saveAs($y1, ['title' => 'Y1 (variant)']);
        $this->saveAs($k, ['title' => 'K (variant)']);
        // (made and saved within a second, it's one nobody has changed to Craft: it's deleted again with the page's)
        $made = Db::prepareDateForDb($y3->dateCreated);
        Db::update('{{%elements}}', ['dateUpdated' => $made], ['id' => $y3->id], updateTimestamp: false);
        $this->assertTrue(Craft::$app->getElements()->deleteElement($y3));
        $this->recordAsChanged($x, $inner);
        $this->assertSame(['X', '- Y1 (variant)', '- Y2', 'K (variant)'], $this->shown($test->getVariantEntry(), $on));
        Clock::nextSecond();

        foreach (['once' => ['K (variant)'], 'twice' => []] as $time => $kept) {
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $ids = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner));
            // (it had changed one of them before)
            $renamed = ['sortOrder' => $ids, 'entries' => [$ids[1] => $on['item']('Y2 (page)')]];
            $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $on['group']('X', $renamed)]);
            $this->saveBlocks($page, $matrix, ['X'], ['X' => $on['group']('X', ['sortOrder' => [$ids[0]], 'entries' => []])]);
            RequestEnd::reach();
            $this->assertSame(['X', '- Y1'], $this->shown($page, $on));
            $shown = ['X', '- Y1 (variant)', ...$kept];
            $this->assertSame($shown, $this->shown($test->getVariantEntry(), $on), "Deleted {$time}");
            // (the variant's editor removes that one too)
            foreach ($kept as $title) {
                $this->assertTrue(Craft::$app->getElements()->deleteElement($this->blocksOf($draft, $matrix)[1]), $title);
                $this->recordAsChanged($test->getVariantEntry(), $matrix);
                Clock::nextSecond();
            }

            $this->revertTo($revision);
            $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
            $variant = ['X', '- Y1 (variant)', '- Y2'];
            $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on), "Reverted {$time}");
        }
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /** @return array<string, array{int, bool, bool}> */
    public static function variantsMadeLater(): array
    {
        return [
            'a new draft' => [1, false, false],
            'a new draft with a group of its own, two languages' => [2, false, true],
            'an editor\'s draft, two languages' => [2, true, false],
            'an editor\'s draft with a group of its own' => [1, true, true],
        ];
    }

    /**
     * R45-E1-2: the same, if they were deleted before the variant was made. Its editor hasn't removed them then: they've
     * never seen them. (From 5.12.7, Craft doesn't give a new draft the places of such blocks.) What they remove once
     * it's back stays out.
     *
     * @dataProvider variantsMadeLater
     */
    public function testABlockDeletedBeforeTheVariantWasMadeIsInItOnceItsBackOnThePage(
        int $languages,
        bool $isEditorsDraft,
        bool $hasOwnGroup,
    ): void {
        $this->useLanguages($languages);
        ['page' => $page, 'matrix' => $matrix, 'group' => $group] = $on = $this->pageWithAGroup();
        $this->deleteBlocks($on);
        $draft = $isEditorsDraft
            ? Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, 'Mine')
            : null;
        $test = $this->createTest($page, Test::STATUS_RUNNING, $draft);
        $x = $hasOwnGroup ? 'X (variant)' : 'X';
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X'], $hasOwnGroup ? ['X' => $group($x, null)] : []);
        $this->assertSame([$x, '- Y1', '- Y3'], $this->shown($test->getVariantEntry(), $on));

        $this->revertTo($on['revision']);
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
        $this->assertSame([$x, '- Y1', '- Y2', '- Y3', 'K'], $this->shown($test->getVariantEntry(), $on));

        [, , $y2, $y3] = array_map('strval', $this->idsIn($test->getVariantEntry(), $on));
        $kept = ['sortOrder' => [$y2, $y3], 'entries' => []];
        $this->saveBlocks($test->getVariantEntry(), $matrix, [$x], [$x => $group($x, $kept)]);
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame([$x, '- Y2', '- Y3'], $this->shown($test->getVariantEntry(), $on), 'What its editor removed');
        $this->publishWinner($test);
        $this->assertSame([$x, '- Y2', '- Y3'], $this->shown($page, $on));
    }

    /**
     * R45-E1-2: the same for a test that was running as the site was updated: the first check after that gives the
     * variant what it lacks. A variant that lacks nothing needs no job.
     */
    public function testABlockDeletedBeforeTheVariantWasMadeIsInItAfterTheUpdate(): void
    {
        $on = $this->testOnAPageWithAGroup(before: $this->deleteBlocks(...));
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X'], ['X' => $group('X (variant)', null)]);
        $plugin = ABTestCraft::getInstance();
        $this->assertFalse($plugin->variantDrafts->isAnyBehind((int) $page->id));

        // As 1.11.0 left it
        $ids = array_keys(NestedElements::copiesIn($test->getVariantEntry()));
        $deleted = (new Query())->select(['id'])->from('{{%elements}}')->where(['not', ['dateDeleted' => null]]);
        $isNew = version_compare(Craft::$app->getVersion(), '5.12.7', '>=');
        if ($isNew) {
            Db::delete('{{%elements_owners}}', ['ownerId' => $ids, 'elementId' => $deleted]);
        }
        $this->assertSame($isNew, $plugin->variantDrafts->isAnyBehind((int) $page->id));
        $plugin->variantDrafts->catchUpWithPage((int) $page->id);
        $this->assertFalse($plugin->variantDrafts->isAnyBehind((int) $page->id));

        $this->revertTo($on['revision']);
        $variant = ['X (variant)', '- Y1', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * Reviewer A of R46: a card in a group was deleted with it before the test, and the group came back without it. The
     * variant that has its own copy of the group has a place for that card too. (Up to 5.12.6, Craft gives it that.)
     * But when the page deletes the group during the test, the variant keeps what it shows, not what was gone before
     */
    public function testWhatWasDeletedBeforeTheVariantWasMadeStaysOutOfAGroupItKeeps(): void
    {
        $add = function (array $on): void {
            $page = fn(): Entry => Entry::find()->id($on['page']->id)->siteId($on['page']->siteId)->status(null)->one();
            $this->addBlock($on, $page(), 'Y4, long gone', inX: true);
            $this->saveBlocks($page(), $on['matrix'], ['K']);
            $this->revertTo($on['revision']);
        };
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup(before: $add);
        $this->giveTheVariantItsOwnBlock($on);
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
        $this->saveBlocks($page, $matrix, ['K']);
        $variant = ['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-9: the same, when it's back because someone else had changed it in their own draft of the page before it was
     * deleted, and saves that afterwards. The variant's copy also gets what it had missed before, as it does while the
     * plugin is switched off.
     *
     * @dataProvider languages
     */
    public function testABlockThatAColleagueBringsBackIsBackInTheVariant(int $languages): void
    {
        $this->useLanguages($languages);
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
        $draft = $test->getVariantEntry();
        foreach ($this->blocksOf($draft, $matrix) as $block) {
            $this->assertNotNull(ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $block->id, (int) $draft->id));
        }
        Clock::nextSecond();
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['K' => ['enabled' => false] + $on['group']('K', null)]);
        Db::update('{{%elements}}', ['enabled' => true], ['id' => $this->blocksOf($draft, $matrix)[1]->id]);

        // (Craft gives a draft the page's authors only if they've been looked up, as the entry form does)
        $this->assertNotSame([], $page->getAuthorIds());
        $own = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, provisional: true);
        $k = $this->blocksOf($own, $matrix)[1];
        $this->assertNotNull(ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $k->id, (int) $own->id));
        // (Craft's merge takes a block that was only saved once for one they haven't changed)
        Clock::nextSecond();
        $this->saveAs($this->blocksOf($own, $matrix)[1], ['title' => 'K (colleague)']);
        $this->recordAsChanged($own, $matrix);
        Clock::nextSecond();

        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->saveBlocks($page, $matrix, ['X']);
        RequestEnd::reach();
        $this->assertSame(['X', '- Y1', '- Y2', '- Y3'], $this->shown($test->getVariantEntry(), $on));

        $this->saveEditorsDraft($own);
        $shown = ['X', '- Y1', '- Y2', '- Y3', 'K (colleague) (hidden)'];
        $this->assertSame($shown, $this->shown($page, $on), 'The page');
        $this->assertSame($shown, $this->shown($test->getVariantEntry(), $on), 'The variant');
        $this->publishWinner($test);
        $this->assertSame($shown, $this->shown($page, $on));
    }

    /**
     * R44-O-9: they're back in their places, also if the variant was saved without them since: that numbers its blocks
     * anew, so two that were deleted one after the other can have had the same place
     */
    public function testBlocksThatAreBackOnThePageAreBackInTheirPlaces(): void
    {
        // What the page still has, and what the variant is saved with after that, if it is
        $front = ['Own 1', 'Own 2'];
        $cases = [
            'at once' => [[['X', 'M'], ['X', 'M']]],
            'one by one' => [[['X', 'L', 'M'], ['X', 'L', 'M']], [['X', 'M'], ['X', 'M']]],
            'one before the variant was saved, one after' => [[['X', 'L', 'M'], ['X', 'L', 'M']], [['X', 'M'], null]],
            'one before the variant got others in front, one after' => [
                [['X', 'L', 'M'], [...$front, 'X', 'L', 'M']],
                [['X', 'M'], null],
            ],
        ];
        foreach ($cases as $how => $steps) {
            $on = $this->testOnAPageWithAGroup();
            ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
            $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->addBlock($on, $fresh(), 'L');
            $this->addBlock($on, $fresh(), 'M');
            $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)
                ->orderBy(['elements.id' => SORT_DESC])->one();
            $draft = $test->getVariantEntry();
            foreach ($this->blocksOf($draft, $matrix) as $block) {
                // (Craft itself gives a variant its own copies of new blocks before 5.9.7)
                if ($block->getIsCanonical()) {
                    $blocks = ABTestCraft::getInstance()->variantBlocks;
                    $this->assertNotNull($blocks->giveCopy((int) $block->id, (int) $draft->id));
                }
            }
            Clock::nextSecond();

            $own = [];
            foreach ($steps as [$onPage, $inVariant]) {
                $this->saveBlocks($fresh(), $matrix, $onPage);
                RequestEnd::reach();
                if ($inVariant !== null) {
                    $own = array_values(array_intersect($front, $inVariant));
                    foreach ($own as $title) {
                        $this->addBlock($on, $test->getVariantEntry(), $title);
                    }
                    $this->saveBlocks($test->getVariantEntry(), $matrix, $inVariant);
                }
                $this->assertSame([...$own, ...$onPage], $this->blockTitles($draft, $matrix), $how);
            }
            $this->revertTo($revision);
            $variant = [...$own, 'X', 'K', 'L', 'M'];
            $this->assertSame(['X', 'K', 'L', 'M'], $this->blockTitles($page, $matrix), $how);
            $this->assertSame($variant, $this->blockTitles($draft, $matrix), $how);
            $this->publishWinner($test);
            $this->assertSame($variant, $this->blockTitles($page, $matrix), "Published, {$how}");
        }
    }

    /**
     * R44-O-9: a copy that can't be brought back (because of another plugin, say) doesn't keep the page's other changes
     * from the variant, or the variant from being published. It's tried again each time
     */
    public function testABlockThatCantBeBroughtBackKeepsNothingElseBack(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on;
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $draft = $test->getVariantEntry();
        $k = $this->blocksOf($draft, $matrix)[1];
        $copyId = ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $k->id, (int) $draft->id);
        Clock::nextSecond();
        $this->saveBlocks($page, $matrix, ['X']);
        RequestEnd::reach();

        $fail = function (ElementEvent $event) use ($copyId): void {
            if ((int) $event->element->id === $copyId) {
                throw new \RuntimeException('It can\'t be restored');
            }
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_RESTORE_ELEMENT, $fail);
        $stopFailing = fn() => Event::off(Elements::class, Elements::EVENT_BEFORE_RESTORE_ELEMENT, $fail);
        $this->undo[] = $stopFailing;
        $this->revertTo($on['revision']);
        $this->saveAs($fresh(), ['title' => 'Later']);
        $this->assertSame('Later', $test->getVariantEntry()->title);
        $this->assertSame(['X'], $this->blockTitles($draft, $matrix));

        $stopFailing();
        Clock::nextSecond();
        $this->publishWinner($test);
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
    }

    /**
     * R14-M2: a revert only marked the page's own changes as new, not its blocks'. A block the variant has its own
     * copy of (it edited the block's title) kept the text the page was reverted away from, and publishing the
     * variant put it back on the page.
     */
    public function testRevertingThePageReachesABlockTheVariantEdited(): void
    {
        [$page, $matrix, $blockType] = $this->makeVersionedPage(true);
        $text = $this->textField($matrix, $blockType);
        $block = fn(string $title, string $value) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => [$text => $value]];
        // (a second later: Craft makes no revision of a page saved in the same second as its last one)
        Clock::nextSecond();
        $page->setFieldValue($matrix, ['sortOrder' => ['new1'], 'entries' => ['new1' => $block('X', 'T1')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // The variant edits the block's title: it has its own copy of the block
        $draft = $test->getVariantEntry();
        $x = $draft->getFieldValue($matrix)->status(null)->one();
        // (only the title, as the entry editor posts only what changed)
        $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id], 'entries' => [
            (string) $x->id => ['type' => $blockType, 'enabled' => true, 'title' => 'X (variant)', 'fields' => []],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

        // The page edits the block's text, then (a second later) its title
        $save = function(string $title, string $value) use ($page, $matrix, $block) {
            Clock::nextSecond();
            $live = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $px = $live->getFieldValue($matrix)->status(null)->one();
            $live->setFieldValue($matrix, ['sortOrder' => [(string) $px->id], 'entries' => [(string) $px->id => $block($title, $value)]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($live), json_encode($live->getErrors()));
        };
        $save('X', 'T2');
        $save('X2', 'T2');
        $variantBlock = fn() => $test->getVariantEntry()->getFieldValue($matrix)->status(null)->one();
        if (version_compare(Craft::$app->getVersion(), '5.6.2', '<')) {
            // Before Craft 5.6.2 the page's edits to a block's fields never reach a draft's copy of the block
            // (craftcms/cms#16519, in the README), so there's nothing for a revert to reach
            $this->assertSame('T1', (string) $variantBlock()->getFieldValue($text));
            return;
        }
        $this->assertSame('T2', (string) $variantBlock()->getFieldValue($text), 'The page\'s edit reached the variant');

        // Back to the revision with T1
        $revision = null;
        foreach (Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_ASC])->all() as $candidate) {
            $candidateBlock = $candidate->getFieldValue($matrix)->status(null)->one();
            if ($candidateBlock && (string) $candidateBlock->getFieldValue($text) === 'T1') {
                $revision = $candidate;
            }
        }
        $this->assertNotNull($revision, 'A revision with the block\'s first text');
        Clock::nextSecond();
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        RequestEnd::reach();

        $this->assertSame('T1', (string) $variantBlock()->getFieldValue($text), 'The revert reached the variant');
        $this->assertSame('X (variant)', $variantBlock()->title, 'The variant\'s own edit stays');
    }

    public function testOnePublishOfATestAtATime(): void
    {
        // A double click or two people publishing at once (R1-3): without a lock both could apply the draft (two
        // revisions, "published" twice), or the second showed a database error. Another request holds the lock
        // here (another database connection), so this publish waits, then says so and changes nothing.
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = 'Published once';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $test->status = Test::STATUS_COMPLETED;
        $test->endedAt = new \DateTime();
        $test->winnerVariant = 'variant';
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));

        // (Craft gives its test app a mutex that never locks; a real site's locks in the database)
        $testMutex = Craft::$app->getMutex();
        $realMutex = fn(\craft\db\Connection $db) => new \craft\mutex\Mutex([
            'mutex' => array_merge(\craft\helpers\App::dbMutexConfig(), ['db' => $db]),
        ]);
        Craft::$app->set('mutex', $realMutex(Craft::$app->getDb()));
        $otherDb = Craft::createObject(\craft\helpers\App::dbConfig());
        $otherRequest = $realMutex($otherDb);
        $service = ABTestCraft::getInstance()->variantDrafts;
        $wait = $service->publishWaitSeconds;
        $service->publishWaitSeconds = 1;
        try {
            $this->assertTrue($otherRequest->acquire('abtestcraft:publish:' . $test->id));
            $result = $service->publish($test);
            $this->assertIsString($result);
            $this->assertStringContainsString('being published in another request', $result);
            $this->assertNotNull($test->getVariantEntry(), 'The draft is still there');
            $this->assertNotSame('Published once', Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()->title);

            // Once the other request is done, publishing works, and a second publish says the draft is gone
            $otherRequest->release('abtestcraft:publish:' . $test->id);
            $this->assertTrue($service->publish($test));
            $this->assertSame('Published once', Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()->title);
            $again = $service->publish(ABTestCraft::getInstance()->tests->getTestById((int) $test->id));
            $this->assertSame('The variant draft no longer exists.', $again);
            $published = (new \craft\db\Query())->from('{{%abtestcraft_activity}}')
                ->where(['testId' => $test->id, 'type' => Activity::TYPE_VARIANT_PUBLISHED])->count();
            $this->assertSame(1, (int) $published, 'Published once in the history');
        } finally {
            $service->publishWaitSeconds = $wait;
            Craft::$app->set('mutex', $testMutex);
            $otherDb->close();
        }
    }

    /**
     * Someone's save of the page was under way when the variant was published: it had read the page before, and put
     * the old content back. Craft holds a lock while it saves a page; publishing waits for it now, and holds it too.
     */
    public function testPublishingTakesTurnsWithSavesOfThePage(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = 'Published after the save';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $title = fn() => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()->title;

        $testMutex = Craft::$app->getMutex();
        $realMutex = fn(\craft\db\Connection $db) => new \craft\mutex\Mutex([
            'mutex' => array_merge(\craft\helpers\App::dbMutexConfig(), ['db' => $db]),
        ]);
        Craft::$app->set('mutex', $realMutex(Craft::$app->getDb()));
        $otherDb = Craft::createObject(\craft\helpers\App::dbConfig());
        $otherRequest = $realMutex($otherDb);
        $service = ABTestCraft::getInstance()->variantDrafts;
        $wait = $service->pageWaitSeconds;
        $service->pageWaitSeconds = 1;
        $pageLock = "element:{$page->id}";
        $freeWhilePublishing = null;
        $look = function () use ($otherRequest, $pageLock, &$freeWhilePublishing): void {
            $freeWhilePublishing = $otherRequest->acquire($pageLock);
        };
        \yii\base\Event::on(\craft\services\Drafts::class, \craft\services\Drafts::EVENT_BEFORE_APPLY_DRAFT, $look);
        try {
            // As Craft's Save button holds it
            $this->assertTrue($otherRequest->acquire($pageLock));
            $this->assertStringContainsString('Someone is saving the page right now', (string) $service->publish($test));
            $this->assertNull($freeWhilePublishing, 'Nothing was applied');
            $this->assertNotSame('Published after the save', $title());
            $otherRequest->release($pageLock);

            $this->assertTrue($service->publish($test));
            $this->assertFalse($freeWhilePublishing, 'A save waits while the variant is being published');
            $this->assertSame('Published after the save', $title());
            $this->assertTrue($otherRequest->acquire($pageLock), 'Let go afterwards');
        } finally {
            \yii\base\Event::off(\craft\services\Drafts::class, \craft\services\Drafts::EVENT_BEFORE_APPLY_DRAFT, $look);
            $otherRequest->release($pageLock);
            $service->pageWaitSeconds = $wait;
            Craft::$app->set('mutex', $testMutex);
            $otherDb->close();
        }
    }

    /**
     * Someone presses Save on the page while its variant is being published, and Craft keeps them waiting. It had read
     * the page before that, took their draft for up to date, and put the page's old content back. And it lets the next
     * one at a page before it has recorded what changed on it, which the save goes by to keep it.
     */
    public function testASaveThatWaitedForAPublishKeepsWhatWasPublished(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->saveAs($test->getVariantEntry(), ['title' => 'Published']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $drafts = Craft::$app->getDrafts();
        $edit = $drafts->createDraft($page, (int) $this->admin->id, null, null, [], true);
        $this->saveAs($edit, ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        Clock::nextSecond();

        $this->duringTwoRequests(function (callable $publisher, callable $editor) use ($page, $test, $drafts, $edit): void {
            $mutex = fn() => Craft::$app->getMutex();
            $lock = "element:{$page->id}";
            // As far as Craft's Save has come by the time it asks for the lock
            $saving = Entry::find()->draftId($edit->draftId)->provisionalDrafts()->siteId($page->siteId)->status(null)->one();
            $this->assertSame($page->title, $saving->getCanonical()->title);
            $saving->getCanonical(true);

            $this->assertTrue($publisher(fn() => ABTestCraft::getInstance()->variantDrafts->publish($test)));
            $this->assertFalse($editor(fn() => $mutex()->acquire($lock)), 'Not before Craft has recorded what was published');
            $publisher(fn() => RequestEnd::reach());

            $editor(function () use ($mutex, $lock, $drafts, $saving): void {
                $this->assertTrue($mutex()->acquire($lock));
                $drafts->applyDraft($saving);
                $mutex()->release($lock);
                RequestEnd::reach();
            });
        });

        $saved = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame('2020-01-02 03:04', $saved->postDate->format('Y-m-d H:i'), 'What they changed');
        $this->assertSame('Published', $saved->title, 'What was published');
    }

    /**
     * The other way round: the variant is published just as someone's save of the page is done. Craft had let go of the
     * page, but not recorded yet what changed on it, so the variant didn't have it, and put the old content back.
     */
    public function testAPublishThatWaitedForASaveKeepsWhatWasSaved(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->saveAs($test->getVariantEntry(), ['title' => 'Published']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $drafts = Craft::$app->getDrafts();
        $edit = $drafts->createDraft($page, (int) $this->admin->id, null, null, [], true);
        $this->saveAs($edit, ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        Clock::nextSecond();

        $this->duringTwoRequests(function (callable $publisher, callable $editor) use ($test, $drafts, $edit): void {
            $publish = fn() => ABTestCraft::getInstance()->variantDrafts->publish($test);
            // (Craft has let go of the page's lock by now)
            $editor(fn() => $drafts->applyDraft($edit));
            $this->assertStringContainsString('Someone is saving the page right now', (string) $publisher($publish));
            $editor(fn() => RequestEnd::reach());

            $this->assertTrue($publisher($publish));
            $publisher(fn() => RequestEnd::reach());
        });

        $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame('Published', $published->title);
        $this->assertSame('2020-01-02 03:04', $published->postDate->format('Y-m-d H:i'), 'What they had changed');
    }

    /**
     * A draft can be applied without asking for Craft's lock on the page: by GraphQL's `publishDraft`, say. One applied
     * while the variant is being published put the page's old content back.
     */
    public function testADraftAppliedByCodeWaitsForAPublishToo(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->saveAs($test->getVariantEntry(), ['title' => 'Published']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $drafts = Craft::$app->getDrafts();
        $edit = $drafts->createDraft($page, (int) $this->admin->id);
        $this->saveAs($edit, ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        Clock::nextSecond();

        $this->duringTwoRequests(function (callable $publisher, callable $code) use ($test, $drafts, $edit): void {
            $endRequest = fn() => RequestEnd::reach();
            $this->assertTrue($publisher(fn() => ABTestCraft::getInstance()->variantDrafts->publish($test)));
            $code(fn() => $drafts->applyDraft($edit), fn() => $publisher($endRequest));
            $code($endRequest);
        });

        $saved = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame(['Published', '2020-01-02 03:04'], [$saved->title, $saved->postDate->format('Y-m-d H:i')]);
    }

    /**
     * Two people save the page right after each other. Craft lets go of it before it has recorded what the first one
     * changed. What the other saved then reached the variants before that: once recorded, with the time of its save,
     * the first change was older than the variants and never reached them, and publishing one undid it on the page.
     */
    public function testTwoSavesAtTheSameTimeBothReachTheVariant(): void
    {
        $drafts = Craft::$app->getDrafts();
        $endRequest = fn() => RequestEnd::reach();
        $read = fn(Entry $page): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $date = ['postDate' => new \DateTime('2020-01-02 03:04:00')];
        $secondSaves = [
            'as the entry editor does' => function (Entry $page) use ($drafts, $date): \Closure {
                $edit = $drafts->createDraft($page, (int) $this->admin->id);
                $this->saveAs($edit, $date);

                return fn() => $drafts->applyDraft($edit);
            },
            'the page itself' => fn(Entry $page) => fn() => $this->saveAs($read($page), $date),
        ];
        foreach ($secondSaves as $how => $prepare) {
            $page = $this->makePage();
            $test = $this->createTest($page, Test::STATUS_RUNNING);
            $first = $drafts->createDraft($page, (int) $this->admin->id);
            $this->saveAs($first, ['title' => 'Changed by the first']);
            $second = $prepare($page);
            Clock::nextSecond();

            $this->duringTwoRequests(function (callable $one, callable $other) use ($drafts, $first, $second, $endRequest): void {
                $one(fn() => $drafts->applyDraft($first));
                Clock::nextSecond();
                $other($second, function () use ($one, $endRequest): void {
                    Clock::nextSecond();
                    $one($endRequest);
                });
                $other($endRequest);
            });

            foreach (['page' => $read($page), 'variant' => $test->getVariantEntry()] as $where => $entry) {
                $this->assertSame(
                    ['Changed by the first', '2020-01-02 03:04'],
                    [$entry->title, $entry->postDate->format('Y-m-d H:i')],
                    "The $where, after a save $how"
                );
            }
        }
    }

    /**
     * Someone types in the variant while the page is saved. Craft saves a draft without a lock: what it had read before the
     * page was merged into it was written over what that merge had just brought.
     */
    public function testTypingInAVariantWaitsForThePagesChange(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $drafts = Craft::$app->getDrafts();
        $edit = $drafts->createDraft($page, (int) $this->admin->id);
        $this->saveAs($edit, ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        $own = $drafts->createDraft($page, (int) $this->admin->id);
        Clock::nextSecond();
        $mustWait = function () use ($page): bool {
            $lock = "abtestcraft:saved:{$page->id}";
            $isFree = Craft::$app->getMutex()->acquire($lock);

            return !($isFree && Craft::$app->getMutex()->release($lock));
        };

        $this->duringTwoRequests(function (callable $typist, callable $editor) use ($test, $drafts, $edit, $own, $mustWait): void {
            $endRequest = fn() => RequestEnd::reach();
            $isEditDone = false;
            $endEdit = function () use (&$isEditDone, $editor, $endRequest): void {
                if (!$isEditDone) {
                    $isEditDone = true;
                    $mutex = Craft::$app->getMutex();
                    $editor($endRequest);
                    Craft::$app->set('mutex', $mutex);
                }
            };

            $editor(fn() => $drafts->applyDraft($edit));
            $typist(function () use ($test, $endEdit): void {
                $this->startAutosave($test->getVariantEntry());
                $draft = $test->getVariantEntry();
                // (at the latest now: the page is merged into the draft that has just been read)
                $endEdit();
                $this->saveAs($draft, ['title' => 'Typed']);
            }, $endEdit);
            $isHeld = $editor($mustWait);
            $typist($endRequest);

            $variant = $test->getVariantEntry();
            $this->assertSame(['Typed', '2020-01-02 03:04'], [$variant->title, $variant->postDate->format('Y-m-d H:i')]);
            $this->assertTrue($isHeld, 'Nor is the page merged into a draft while that is being saved');
            $this->assertFalse($editor($mustWait), 'It has let go of it');
            $typist(fn() => $this->startAutosave($own));
            $this->assertFalse($editor($mustWait), 'Someone\'s own draft of the page is left to Craft');
            $typist(fn() => $this->startAutosave($test->getVariantEntry(), false));
            $this->assertFalse($editor($mustWait), 'Nobody waits for a request from anyone who isn\'t logged in');
        });
    }

    /**
     * The slideout of a block in the variant is typed in or saved while the page is saved: what's in it is merged with
     * the page's as well, and then applied to the variant's block. Slideouts of the page, and of someone's own draft,
     * are left to Craft
     *
     * @group needs-slideouts
     */
    public function testASlideoutInAVariantWaitsForThePagesChange(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $this->testWithSlideouts();
        $form = EntryForm::of($test->getVariantEntry(), $this->admin);
        $form->open($matrix, 'X')->type('X (variant)')->save();
        $form->save();
        $variant = $test->getVariantEntry();
        $own = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id);
        [$x, $k] = $this->blocksOf($variant, $matrix);
        $mustWait = function () use ($page): bool {
            $lock = "abtestcraft:saved:{$page->id}";
            $isFree = Craft::$app->getMutex()->acquire($lock);

            return !($isFree && Craft::$app->getMutex()->release($lock));
        };
        $new = 'save-nested-element-for-derivative';
        $requests = [
            'typing in the variant\'s own' => ['save-draft', $x, $variant, null, true],
            'saving it' => ['apply-draft', $x, $variant, null, true],
            'saving it as it is' => ['save', $x, $variant, null, true],
            'typing in one it shares' => ['save-draft', $k, $variant, null, true],
            'saving that' => [$new, $k, $page, $variant, true],
            'saving it on the page' => ['apply-draft', $k, $page, null, false],
            'saving it in someone\'s own draft' => [$new, $k, $page, $own, false],
            // (Craft locks the page first then, and only after that the plugin does. The other way round, two people who
            // save it at the same moment would wait for each other)
            'saving the page' => ['save', $page, null, null, false],
            'saving what was typed in it' => ['apply-draft', $page, null, null, false],
        ];
        $this->duringTwoRequests(function (callable $one, callable $other) use ($requests, $mustWait): void {
            foreach ($requests as $what => [$action, $block, $owner, $newOwner, $isHeld]) {
                foreach ([[$this->admin, $isHeld], [null, false]] as [$user, $expected]) {
                    $one(fn() => $this->startRequest($action, [
                        'elementId' => $block->id,
                        'ownerId' => $owner?->id,
                        'newOwnerId' => $newOwner?->id,
                    ], $user));
                    $this->assertSame($expected, $other($mustWait), $what . ($user ? '' : ', not logged in'));
                    $one(fn() => RequestEnd::reach());
                    $this->assertFalse($other($mustWait), "{$what}: it has let go of it");
                }
            }
        });
    }

    /**
     * Someone starts typing in the page while it's saved, or its variant published. The draft Craft makes for them had the
     * content from before that, and was made after it: Craft took it for up to date, and saving it undid the change.
     */
    public function testADraftStartedDuringASaveGetsItsChange(): void
    {
        $page = $this->makePage();
        $this->createTest($page, Test::STATUS_RUNNING);
        $drafts = Craft::$app->getDrafts();
        $edit = $drafts->createDraft($page, (int) $this->admin->id);
        $this->saveAs($edit, ['title' => 'Saved meanwhile']);
        $read = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        Clock::nextSecond();

        $own = null;
        $this->duringTwoRequests(function (callable $typist, callable $editor) use ($drafts, $edit, $read, &$own): void {
            $endRequest = fn() => RequestEnd::reach();
            $readPage = $typist(function () use ($read): Entry {
                $this->startAutosave($read());

                return $read();
            });
            $editor(fn() => $drafts->applyDraft($edit), function () use ($typist, $drafts, $readPage, $endRequest, &$own): void {
                Clock::nextSecond();
                $own = $typist(fn() => $drafts->createDraft($readPage, (int) $this->admin->id));
                $typist($endRequest);
            });
            $editor($endRequest);
        });
        $this->assertSame('Saved meanwhile', $read()->title);
        Clock::nextSecond();
        $this->saveAs($own, ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        $drafts->applyDraft($own);
        RequestEnd::reach();

        $saved = $read();
        $this->assertSame(['Saved meanwhile', '2020'], [$saved->title, $saved->postDate->format('Y')]);
    }

    /** Craft's autosave of a draft, or the first one of a page, up to where Craft reads it */
    private function startAutosave(Entry $entry, bool $isLoggedIn = true): void
    {
        $ids = ['elementId' => $entry->getCanonicalId(), 'draftId' => $entry->draftId];
        $this->startRequest('save-draft', $ids, $isLoggedIn ? $this->admin : null);
    }

    /**
     * Published by code that holds the page's lock itself: it isn't waited for, and stays held
     */
    public function testPublishingFromCodeThatHoldsThePagesLock(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $mutex = Craft::$app->getMutex();
        $this->assertTrue($mutex->acquire("element:{$page->id}"));
        try {
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
            $this->assertTrue($mutex->isAcquired("element:{$page->id}"));
        } finally {
            $mutex->release("element:{$page->id}");
        }
    }

    public function testAVariantShownToEveryoneCanThenBePublished(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = 'Shown to everyone';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));

        $this->assertTrue($tests->completeTest($test, Test::VARIANT_VARIANT, true));
        $this->assertTrue($test->isServingWinner());
        $this->assertSame('Shown to everyone', $tests->getTestById((int) $test->id)->getVariantEntry()->title);

        Clock::nextSecond();
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        $reloaded = $tests->getTestById((int) $test->id);
        $this->assertFalse($reloaded->isServingWinner(), 'Nothing left to show: the page has it now');
        $this->assertSame('Shown to everyone', Entry::find()->id($page->id)->siteId($page->siteId)->one()->title);
        $this->assertSame(Test::VARIANT_VARIANT, $reloaded->winnerVariant);
    }

    /**
     * R11-D1/D2: a draft the test takes (back) while the page has moved on
     * (an ended test's draft shown to everyone, or an existing draft chosen as
     * the variant) is brought up to date first: Craft only merges a draft when
     * someone opens it, so visitors saw the page as it was
     */
    public function testADraftTakenBehindThePageIsBroughtUpToDate(): void
    {
        $tests = ABTestCraft::getInstance()->tests;

        // Shown to everyone after the test ended and the page was edited
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_VARIANT));
        Clock::nextSecond();
        $page->title = 'New opening hours';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->setServeWinner($test, true));
        $this->assertSame('New opening hours', $tests->getTestById((int) $test->id)->getVariantEntry()->title, 'Shown up to date');

        // An existing draft of the page, made before its last edit
        $page = $this->makePage();
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, 'My draft');
        Clock::nextSecond();
        $page->title = 'Edited after the draft';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $test = $this->createTest($page, draft: $draft);
        $this->assertSame('Edited after the draft', $test->getVariantEntry()->title, 'The variant is up to date');
    }

    public function testTheScheduleEndingTheTestReleasesTheDraft(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        TestRecord::updateAll(
            ['scheduledEndAt' => \craft\helpers\Db::prepareDateForDb(new \DateTime('-1 minute'))],
            ['id' => $test->id]
        );

        ABTestCraft::getInstance()->rules->runSchedules();

        $ended = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame(Test::STATUS_COMPLETED, $ended->status);
        $this->assertFalse($ended->locksVariantDraft());
        $this->assertStringEndsWith('(ended)', (string) $this->behavior($ended->getVariantEntry())->draftName);
    }

    public function testPublishingAnEndedTestsDraftTwiceSaysItsGone(): void
    {
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $drafts = ABTestCraft::getInstance()->variantDrafts;

        $this->assertTrue($drafts->publish($test));
        $this->assertSame('The variant draft no longer exists.', $drafts->publish($test));
        $this->assertSame('The variant draft no longer exists.', $drafts->delete($test));
    }

    /**
     * Needs a site with two sites and a section that keeps revisions (like a typical
     * multi-site install). CI's fresh site has neither, so it leaves this group out.
     *
     * @group needs-sites-and-revisions
     */
    public function testATestOnAnotherSite(): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        if (count($sites) < 2) {
            $this->markTestSkipped('Needs two sites');
        }
        $page = $this->makePage((int) $sites[1]->id);
        $other = Entry::find()->id($page->id)->siteId($sites[1]->id)->status(null)->one();
        if (!$other) {
            $this->markTestSkipped('The page isn\'t on the second site');
        }

        $test = $this->createTest($other, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $this->assertSame((int) $sites[1]->id, (int) $draft->siteId, 'The draft in the test\'s site');
        $this->assertSame((int) $other->id, (int) $draft->getCanonicalId());

        // R16-J3-F1: the same draft opened on the page's first site said its visitors were seeing it, though the
        // test runs on the other site only (and publishing the variant publishes that version too)
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $elsewhere = Entry::find()->draftId($test->getVariantEntry()->draftId)->siteId($sites[0]->id)->status(null)->one();
        if ($elsewhere) {
            $context = $drafts->getEditorContext($elsewhere);
            $this->assertSame('variantDraft', $context['kind'] ?? null);
            $this->assertSame($sites[0]->getName(), $context['otherSiteName'] ?? null);
            $html = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', [
                'kind' => 'variantDraft',
                'test' => $test,
                'otherSiteName' => $context['otherSiteName'],
                'testSiteName' => $context['testSiteName'],
                'sharedFields' => [],
            ], \craft\web\View::TEMPLATE_MODE_CP);
            $this->assertStringContainsString('no visitors see what you save here', $html);
            $this->assertStringNotContainsString('seeing this draft now', $html);
        }
        $this->assertNull($drafts->getEditorContext($test->getVariantEntry())['otherSiteName'] ?? null, 'On its own site');

        // A change on that site's page reaches that site's draft
        if ($other->getType()->hasTitleField && $other->getIsTitleTranslatable()) {
            $other->title = 'Titre modifié';
            $this->assertTrue(Craft::$app->getElements()->saveElement($other));
            $this->assertSame('Titre modifié', $test->getVariantEntry()->title);
        }
    }

    public function testADraftWithErrorsIsntPublished(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = '';
        $draft->setScenario(\craft\base\Element::SCENARIO_ESSENTIALS);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft, false));

        // Craft's own "Apply draft" validates; applying from code doesn't, so the plugin does
        $problem = ABTestCraft::getInstance()->variantDrafts->publishProblem($test);
        $this->assertNotNull($problem);
        $this->assertStringContainsString('has errors', $problem);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertSame($problem, ABTestCraft::getInstance()->variantDrafts->publish($test));
        $this->assertSame($page->title, Entry::find()->id($page->id)->siteId($page->siteId)->one()->title, 'Page unchanged');
        $this->assertNotNull($test->getVariantEntry(), 'The draft stays, to be fixed');
    }

    public function testDraftsFollowCraftsPermissions(): void
    {
        $page = $this->makePage();
        $section = $page->getSection();
        $user = new User([
            'username' => 'variant-editor-' . strtolower(StringHelper::randomString(6)),
            'email' => strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        $permissions = Craft::$app->getUserPermissions();
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        try {
            $permissions->saveUserPermissions($user->id, ['abtestcraft:managetests']);
            $user = User::find()->id($user->id)->status(null)->one();

            // ABTestCraft's permission alone isn't enough to create, publish or delete page drafts
            $new = $this->newTest($page);
            $this->assertNotNull($drafts->draftChoiceProblem($new, null, $user), 'Can\'t create drafts of the page');
            $test = $this->createTest($page, Test::STATUS_RUNNING);
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
            $this->assertSame('You don’t have permission to publish to this page.', $drafts->publishProblem($test, $user));
            $this->assertSame('You don’t have permission to delete this draft.', $drafts->delete($test, $user));
            $this->assertNotNull($test->getVariantEntry());

            // Someone else's draft can't be taken as the variant without permission to edit it
            $theirs = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, 'Admin draft');
            $new->getFirstVariant()->draftId = (int) $theirs->draftId;
            $this->assertNotNull($drafts->draftChoiceProblem($new, null, $user));

            // With the section's permissions, as in the entry editor
            $uid = $section->uid;
            $permissions->saveUserPermissions($user->id, [
                'abtestcraft:managetests', "viewentries:$uid", "createentries:$uid", "saveentries:$uid",
                "deleteentries:$uid", "viewpeerentrydrafts:$uid", "savepeerentrydrafts:$uid", "deletepeerentrydrafts:$uid",
                "viewpeerentries:$uid", "savepeerentries:$uid", "deletepeerentries:$uid",
                // Multi-site: editing the page's site
                'editsite:' . $page->getSite()->uid,
            ]);
            // Craft remembers permissions per user (reset() isn't in Craft 5.0)
            (function () {
                foreach (['_permissionsByUserId', '_permissionMapsByUserId'] as $property) {
                    if (property_exists($this, $property)) {
                        $this->$property = [];
                    }
                }
            })->call($permissions);
            $user = User::find()->id($user->id)->status(null)->one();
            $new->getFirstVariant()->draftId = null;
            $this->assertNull($drafts->draftChoiceProblem($new, null, $user));
            $new->getFirstVariant()->draftId = (int) $theirs->draftId;
            $this->assertNull($drafts->draftChoiceProblem($new, null, $user));
            $this->assertNull($drafts->publishProblem($test, $user));

            // Saving an ended test whose draft is gone creates nothing, so needs no draft permission
            $permissions->saveUserPermissions($user->id, ['abtestcraft:managetests']);
            $ended = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
            $ended->getFirstVariant()->draftId = null;
            $ended->createVariantDraft = false;
            $this->assertNull($drafts->draftChoiceProblem($ended, null, $user));
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    public function testATestWhoseDraftIsGoneDoesntGetANewOne(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_VARIANT));
        Clock::nextSecond();
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        $draftsBefore = Entry::find()->draftOf($page->id)->siteId($page->siteId)->status(null)->count();

        // Saving learnings (or anything else) on the ended test
        $test = $tests->getTestById((int) $test->id);
        $test->learnings = 'Shorter headlines win.';
        $this->assertTrue($tests->saveTest($test));
        $this->assertNull($test->getFirstVariant()->draftId);
        $this->assertSame($draftsBefore, Entry::find()->draftOf($page->id)->siteId($page->siteId)->status(null)->count(), 'No new draft');

        // Nothing to show to everyone
        $this->assertIsString($tests->setServeWinner($test, true));

        // A paused test whose draft was deleted outside the test can't start without one
        $paused = $this->createTest($this->makePage(), Test::STATUS_PAUSED);
        \livehand\abtestcraft\records\GoalRecord::deleteAll(['testId' => $paused->id]);
        (new \livehand\abtestcraft\records\GoalRecord(['testId' => $paused->id, 'goalType' => 'phone', 'isEnabled' => true, 'config' => [], 'sortOrder' => 0]))->save(false);
        Db::update('{{%abtestcraft_variants}}', ['draftId' => null], ['testId' => $paused->id]);
        ABTestCraft::getInstance()->variants->forget((int) $paused->id);
        $paused = $tests->getTestById((int) $paused->id);
        $this->assertStringContainsString('no variant draft', (string) $tests->startTest($paused));
    }

    public function testEndingRenamesOnceAndLeavesLaterEditsAlone(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_CONTROL));
        $draft = $test->getVariantEntry();
        $this->assertStringEndsWith('(ended)', (string) $this->behavior($draft)->draftName);

        // Someone renames the regular draft it became; saving the ended test later keeps that
        $this->behavior($draft)->draftName = 'Headline idea for later';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $test->learnings = 'Noted.';
        $this->assertTrue($tests->saveTest($test));
        $this->assertSame('Headline idea for later', (string) $this->behavior($test->getVariantEntry())->draftName);
    }

    public function testRestoringATestThatShowedTheWinnerLetsGoOfTheDraft(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_VARIANT, true));
        $this->assertTrue($tests->deleteTest($test));
        $this->assertTrue($tests->restoreTest($tests->getTestById((int) $test->id)));

        $restored = $tests->getTestById((int) $test->id);
        $this->assertFalse($restored->locksVariantDraft(), 'Comes back not showing the winner');
        $this->assertStringEndsWith('(ended)', (string) $this->behavior($restored->getVariantEntry())->draftName);
    }

    public function testAnEndedTestsDraftCanBeUsedAgain(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $page = $this->makePage();
        $first = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($first, Test::VARIANT_CONTROL));
        $draftId = (int) $first->getFirstVariant()->draftId;

        $offered = array_column(ABTestCraft::getInstance()->variantDrafts->getDraftOptions((int) $page->id, (int) $page->siteId), 'draftId');
        $this->assertContains($draftId, $offered, 'Offered again');

        $second = $this->newTest($page);
        $second->createVariantDraft = false;
        $second->getFirstVariant()->draftId = $draftId;
        $second->status = Test::STATUS_RUNNING;
        $this->assertTrue($tests->saveTest($second), json_encode($second->getErrors()));
        $this->testIds[] = (int) $second->id;
        $this->assertSame('A/B test variant: ' . $second->name, (string) $this->behavior($second->getVariantEntry())->draftName);
        $this->assertFalse(Craft::$app->getElements()->canDelete($second->getVariantEntry(), $this->admin), 'Held again');

        // The ended test can't publish, delete or show the draft the new test holds
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $first = $tests->getTestById((int) $first->id);
        $this->assertSame((int) $second->id, $first->getOtherTestHoldingDraft()?->id);
        $this->assertStringContainsString('uses this draft', (string) $drafts->publishProblem($first));
        $this->assertStringContainsString('uses this draft', (string) $drafts->publish($first));
        $this->assertStringContainsString('uses this draft', (string) $drafts->delete($first));
        // The variant won (stored: showing it acts on the test as it's saved)
        TestRecord::updateAll(['winnerVariant' => Test::VARIANT_VARIANT], ['id' => $first->id]);
        $this->assertIsString($tests->setServeWinner($first, true));
        $this->assertNotNull($second->getVariantEntry(), 'Still the new test\'s');

        // The first test letting go (or being deleted) doesn't unlock it
        $this->assertTrue($tests->hardDeleteTest($first));
        $this->assertSame('A/B test variant: ' . $second->name, (string) $this->behavior($second->getVariantEntry())->draftName);
    }

    /**
     * Needs a site with two sites and a section that keeps revisions (like a typical
     * multi-site install). CI's fresh site has neither, so it leaves this group out.
     *
     * @group needs-sites-and-revisions
     */
    public function testTheDraftCantBeDeletedForOneSite(): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        if (count($sites) < 2) {
            $this->markTestSkipped('Needs two sites');
        }
        $page = $this->makePage((int) $sites[1]->id);
        if (!Entry::find()->id($page->id)->siteId($sites[0]->id)->status(null)->exists()) {
            $this->markTestSkipped('The page isn\'t on both sites');
        }
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();

        // Refused (so the entry editor doesn't offer it), as for deleting it altogether
        $this->assertFalse(Craft::$app->getElements()->canDeleteForSite($draft, $this->admin));
        $this->assertNotNull($test->getVariantEntry());
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * A page of its own (title field, URL, an author), so these tests control what's in it
     */
    /**
     * R17-JB-F2: the variant draft opened on another of the page's sites said no visitors see what's saved there, but
     * fields that site shares with the test's site (not translated per site, Craft's default) change the variant at
     * once; and the History said variant visitors saw an edit made there to that site's own fields, which they don't
     *
     * @group needs-sites-and-revisions
     */
    public function testSavingTheVariantOnAnotherSiteSaysWhatReachesItsVisitors(): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        if (count($sites) < 2) {
            $this->markTestSkipped('Needs two sites');
        }
        $page = $this->makePage((int) $sites[1]->id);
        $other = Entry::find()->id($page->id)->siteId($sites[1]->id)->status(null)->one();
        if (!$other || !$other->getType()->hasTitleField) {
            $this->markTestSkipped('Needs the page on the second site, with a title');
        }
        $test = $this->createTest($other, Test::STATUS_RUNNING);
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $find = fn() => Entry::find()->draftId($test->getVariantEntry()->draftId)->siteId($sites[0]->id)->status(null)->one();
        if ($find() === null) {
            $this->markTestSkipped('The draft isn\'t on the first site');
        }
        $edits = fn() => (int) \livehand\abtestcraft\records\ActivityRecord::find()
            ->where(['testId' => $test->id, 'type' => Activity::TYPE_PAGE_EDITED])->count();
        $type = $other->getType();
        $method = $type->titleTranslationMethod;
        try {
            // Titles translated per site: a title saved on the first site stays there
            $type->titleTranslationMethod = \craft\base\Field::TRANSLATION_METHOD_SITE;
            $elsewhere = $find();
            $this->assertNotContains('Title', $drafts->sharedFieldNames($elsewhere, (int) $sites[1]->id));
            $elsewhere->title = 'Only on the first site';
            $this->assertTrue(Craft::$app->getElements()->saveElement($elsewhere));
            $this->assertNotSame('Only on the first site', $test->getVariantEntry()->title);
            $this->assertSame(0, $edits(), 'Not in the History: no variant visitor saw it');

            // Titles shared by every site: the notice names it, and saving it there changes the variant
            $type->titleTranslationMethod = \craft\base\Field::TRANSLATION_METHOD_NONE;
            $elsewhere = $find();
            $context = $drafts->getEditorContext($elsewhere);
            $this->assertContains('Title', $context['sharedFields'] ?? []);
            $html = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', $context, \craft\web\View::TEMPLATE_MODE_CP);
            $this->assertStringContainsString($sites[0]->getName() . ' shares', $html);
            $this->assertStringContainsString('Title', $html);
            $this->assertStringContainsString('visitors see the change right away', $html);
            $this->assertStringNotContainsString('no visitors see what you save here', $html);
            $elsewhere->title = 'On every site';
            $this->assertTrue(Craft::$app->getElements()->saveElement($elsewhere));
            $this->assertSame('On every site', $test->getVariantEntry()->title, 'The variant changed');
            $this->assertSame(1, $edits(), 'In the History');
        } finally {
            $type->titleTranslationMethod = $method;
        }
    }

    /**
     * R17-JB-F1: a variant that reordered the page's blocks got the page's order back at the page's next save. Block
     * order is one for every site the blocks are shared with, but Craft records the change on the site it was made
     * on, and its merge copied the page's blocks, in the page's order, on the draft's other site. Fails on the old
     * code with three sites, two of them in a group (R17's JB site); two sites alone don't make Craft copy them.
     *
     * @group needs-sites-and-revisions
     */
    public function testAVariantsBlockOrderSurvivesThePagesNextSave(): void
    {
        $this->checkBlockOrderSurvivesAPageSave('during');
    }

    /**
     * R18-V2: the same once the test ended. The page's saves don't reach the draft any more, and bringing it up to
     * date when it was published, shown to everyone, or chosen for a new test was Craft's merge alone.
     *
     * @group needs-sites-and-revisions
     */
    public function testAVariantsBlockOrderSurvivesAPageSaveAfterTheTest(): void
    {
        foreach (['publish', 'serve', 'reuse'] as $then) {
            $this->checkBlockOrderSurvivesAPageSave($then);
        }
    }

    /** @return array<string, array{int}> */
    public static function eachOfTwoLanguages(): array
    {
        return ['in the first language' => [0], 'in the second' => [1]];
    }

    /**
     * R49-K-1: Craft itself merges the page into a draft that's older as the draft's form opens, and as it loads again
     * after it was saved. From 5.12 on, a new entry inside one of the page's blocks makes the page newer, also one that
     * only the variant gets, or that nobody saves. What a variant had put in another order was recorded as changed for
     * the language of its form only. So with two, Craft 5.12.6 and later put it back in the page's order
     *
     * @dataProvider eachOfTwoLanguages
     */
    public function testAVariantKeepsItsOrderWhenCraftMergesByItself(int $changedIn): void
    {
        $this->useLanguages(2);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
        $x = $this->blocksOf($page, $matrix)[0];
        [$y1, $y2, $y3] = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
        $variantId = (int) $test->getVariantEntry()->id;
        $siteIds = Entry::find()->id($page->id)->site('*')->status(null)->orderBy(['siteId' => SORT_ASC])->select(['elements_sites.siteId'])->column();
        $this->assertCount(2, $siteIds);
        $in = fn(int $id, int $language): Entry => Entry::find()->id($id)->drafts(null)->siteId($siteIds[$language])->status(null)->one();
        $this->saveBlocks($in($variantId, $changedIn), $matrix, ['K', 'X'], [
            'X' => $group('X', ['sortOrder' => [$y3, $y1, $y2], 'entries' => []]),
        ]);
        $variant = ['K', 'X', '- Y3', '- Y1', '- Y2'];

        $isNewer = ['dateUpdated' => Db::prepareDateForDb(new \DateTime())];
        Db::update('{{%elements}}', $isNewer, ['id' => [$page->id, $x->id]], [], false);
        Clock::nextSecond();
        EntryForm::of($in($variantId, 0), $this->admin);
        foreach ([0, 1] as $language) {
            $this->assertSame($variant, $this->shown($in($variantId, $language), $on), "Language {$language}");
        }
        $this->publishWinner($test);
        foreach ([0, 1] as $language) {
            $this->assertSame($variant, $this->shown($in((int) $page->id, $language), $on), "Published, language {$language}");
        }
    }

    /**
     * R51-K-1: the same inside a group. When an entry inside one of its cards is saved, Craft makes the variant's group
     * newer than the draft of its slideout, and merges the one into the other as the slideout is saved. A card that only
     * the variant has went back to its old place (Craft 5.12.6 and later)
     *
     * @group needs-slideouts
     * @dataProvider eachOfTwoLanguages
     */
    public function testAVariantKeepsTheOrderInAGroupWhenABlockInThereGetsALine(int $changedIn): void
    {
        $on = $this->testWithSlideouts(2);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        [$lines, $lineType] = $this->linesIn($on);
        $ids = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner));
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => [...$ids, 'new1'], 'entries' => [
                $ids[0] => $item('Y1 (variant)'),
                'new1' => $item('Y4'),
            ]]),
        ]);
        $variantId = (int) $test->getVariantEntry()->id;
        $siteIds = Entry::find()->id($page->id)->site('*')->status(null)->orderBy(['siteId' => SORT_ASC])->select(['elements_sites.siteId'])->column();
        $in = fn(int $id, int $language): Entry => Entry::find()->id($id)->drafts(null)->siteId($siteIds[$language])->status(null)->one();

        $form = EntryForm::of($in($variantId, $changedIn), $this->admin);
        $x = $form->open($matrix, 'X');
        $x->sort($inner, ['Y4', $x->shown($inner)[0], 'Y2', 'Y3']);
        Clock::nextSecond();
        $x->open($inner, $x->shown($inner)[1])->add($lines->handle, $lineType, 'Z')->save();
        $x->save();
        $form->save();
        RequestEnd::reach();

        $check = function (int $id, string $what) use ($in, $on): void {
            foreach ([0, 1] as $language) {
                $shown = array_slice($this->shown($in($id, $language), $on), 1, 4);
                $this->assertSame(['- Y4', '- Y1', '- Y2', '- Y3'], array_map(fn($y) => substr($y, 0, 4), $shown), "{$what}, {$language}");
            }
        };
        $check($variantId, 'The variant');
        $this->publishWinner($test);
        $check((int) $page->id, 'Published');
    }

    private function checkBlockOrderSurvivesAPageSave(string $then): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        if (count($sites) < 2) {
            $this->markTestSkipped('Needs two sites');
        }
        $page = $this->makePage((int) $sites[1]->id);
        $page = Entry::find()->id($page->id)->siteId($sites[1]->id)->status(null)->one();
        $matrix = null;
        $blockType = null;
        foreach ($page?->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (
                $field instanceof \craft\fields\Matrix
                && in_array((int) $sites[0]->id, array_map('intval', array_map(
                    fn($site) => is_array($site) ? $site['siteId'] : $site,
                    \craft\helpers\ElementHelper::supportedSitesForElement($page)
                )), true)
                && $field->propagationMethod === \craft\enums\PropagationMethod::All
            ) {
                $matrix = $field->handle;
                $blockType = $field->getEntryTypes()[0] ?? null;
                break;
            }
        }
        if ($matrix === null || $blockType === null) {
            $this->markTestSkipped('Needs a Matrix field shared by both sites');
        }
        $block = fn() => array_filter([
            'type' => $blockType->handle,
            'enabled' => true,
            'title' => $blockType->hasTitleField ? 'Block ' . StringHelper::randomString(4) : null,
            'fields' => [],
        ], fn($v) => $v !== null);
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2', 'new3'], 'entries' => [
            'new1' => $block(), 'new2' => $block(), 'new3' => $block(),
        ]]);
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->markTestSkipped('Couldn\'t add blocks: ' . json_encode($page->getErrors()));
        }
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $key = fn(Entry $b) => (int) ($b->getCanonicalId() ?? $b->id);
        $order = fn() => array_map($key, $test->getVariantEntry()->getFieldValue($matrix)->status(null)->all());

        // The variant moves the last block to the top, and changes nothing else
        $draft = $test->getVariantEntry();
        [$a, $b, $c] = array_map(fn(Entry $e) => (string) $e->id, $draft->getFieldValue($matrix)->status(null)->all());
        $draft->setFieldValue($matrix, ['sortOrder' => [$c, $a, $b]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        $reordered = $order();
        $this->assertSame(3, count($reordered));
        $draftId = (int) $test->getFirstVariant()->draftId;
        if ($then !== 'during') {
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
            Clock::nextSecond();
        }

        // A translator edits a text in one of the page's blocks on the test's site, in the entry editor: through a
        // provisional draft, applied to the page
        $text = null;
        foreach ($blockType->getFieldLayout()->getCustomFields() as $field) {
            if ($field instanceof \craft\fields\PlainText) {
                $text = $field->handle;
                break;
            }
        }
        if ($text === null) {
            $this->markTestSkipped('Needs a block type with a plain text field');
        }
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $provisional = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, null, null, [], true);
        $blocks = $provisional->getFieldValue($matrix)->status(null)->all();
        $provisional->setFieldValue($matrix, [
            'sortOrder' => array_map(fn(Entry $e) => (string) $e->id, $blocks),
            'entries' => [
                $blocks[0]->id => array_merge($block(), ['fields' => [$text => 'Edited by a translator']]),
            ],
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($provisional), json_encode($provisional->getErrors()));
        Craft::$app->getDrafts()->applyDraft($provisional);
        RequestEnd::reach();
        if ($then === 'serve') {
            $this->assertTrue(ABTestCraft::getInstance()->tests->setServeWinner($test, true));
        } elseif ($then === 'reuse') {
            $test = $this->newTest($page);
            $test->createVariantDraft = false;
            $test->getFirstVariant()->draftId = $draftId;
            $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
            $this->testIds[] = (int) $test->id;
        } elseif ($then === 'publish') {
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
            RequestEnd::reach();
            $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertSame($reordered, array_map($key, $published->getFieldValue($matrix)->status(null)->all()), 'Published in its own order');

            return;
        }
        $this->assertSame($reordered, $order(), "The variant keeps its own order ($then)");
        if ($then === 'during') {
            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame($reordered, $order(), 'Also after the plugin was switched off for a while');
        }
    }

    /**
     * R44-O-11: the page gets a block during the test, and its editor moves it later. Publishing a variant that hasn't
     * changed these blocks put the page's in an order that neither had shown: Craft leaves out the places of those the
     * variant has its own copies of. Before 5.9.7, that's every block the page got during the test.
     *
     * @dataProvider languages
     */
    public function testPublishingGivesThePageTheVariantsOrder(int $languages): void
    {
        $this->useLanguages($languages);
        $cases = [
            'on the page' => ['X', '- Y1', '- Y2', '- Y3', 'K', 'N'],
            'in a group' => ['X (variant)', '- Y1', '- Y2', '- Y3', '- N', 'K'],
        ];
        if (self::pagesOrderReachesVariants()) {
            $cases = [
                'on the page' => ['N', 'X', '- Y1', '- Y2', '- Y3', 'K'],
                'in a group' => ['X (variant)', '- N', '- Y1', '- Y2', '- Y3', 'K'],
            ];
        }
        foreach ($cases as $where => $shown) {
            $on = $this->testOnAPageWithAGroup();
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
            $inX = $where === 'in a group';
            // (of the group it changes only the title: it shares the blocks inside with the page)
            $inX
                ? $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)])
                : $this->saveAs($test->getVariantEntry(), ['title' => 'Variant']);
            Clock::nextSecond();
            $this->addBlock($on, $page, 'N', $inX);
            RequestEnd::reach();
            $this->moveLastToTheFront($on, $inX, 1);

            $this->assertSame($shown, $this->shown($test->getVariantEntry(), $on), "The variant ($where)");
            $this->publishWinner($test);
            $this->assertSame($shown, $this->shown($page, $on), "Published ($where)");
        }
    }

    /**
     * R44-O-11: also where a group has blocks of its own in each language. Craft publishes the group's one language after
     * the other then
     */
    public function testPublishingGivesEachLanguageOfThePageTheVariantsOrder(): void
    {
        $this->useLanguages(2);
        [, $matrix] = $this->makeVersionedPage(true);
        $this->giveEachLanguageItsOwnBlocks([$this->nestedMatrix($matrix)[1]]);
        // (so is the group's title)
        foreach (['X (variant)', 'X'] as $i => $x) {
            $on = $this->testOnAPageWithAGroup();
            ['page' => $page, 'test' => $test, 'group' => $group] = $on;
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
            $siteId = Entry::find()->id($page->id)->site('*')->status(null)->orderBy(['siteId' => SORT_ASC])->all()[$i]->siteId;
            $on['page'] = $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
            $this->addBlock($on, $page, 'N', true);
            RequestEnd::reach();
            $this->moveLastToTheFront($on, true, 1);

            $variant = Entry::find()->id($test->getVariantEntry()->id)->drafts()->siteId($siteId)->status(null)->one();
            $shown = $this->shown($variant, $on);
            $order = self::pagesOrderReachesVariants() ? ['- N', '- Y1', '- Y2', '- Y3'] : ['- Y1', '- Y2', '- Y3', '- N'];
            $this->assertSame([$x, ...$order, 'K'], $shown);
            $this->publishWinner($test);
            $this->assertSame($shown, $this->shown($page, $on), "Published (language {$i})");
        }
    }

    /** @return array<string, array{bool}> */
    public static function fieldsOfEachLanguage(): array
    {
        return ['the page has its own in each language' => [false], 'its groups do' => [true]];
    }

    /**
     * R44-O-13: where each language has its own blocks, Craft 5.9.0 to 5.12 looked for the variant's in the wrong
     * language. When the page got a block in another one than the test's, the variant had one more of it after each save
     * of the page up to 5.9.6. From 5.9.7 to 5.9.17 it got nothing any more, and couldn't be published
     *
     * @dataProvider fieldsOfEachLanguage
     */
    public function testAVariantGoesOnAfterThePageGotABlockInAnotherLanguage(bool $inX): void
    {
        $this->useLanguages(2);
        [, $matrix] = $this->makeVersionedPage(true);
        $inner = $this->nestedMatrix($matrix)[1];
        $this->giveEachLanguageItsOwnBlocks($inX ? [$inner] : [$matrix, $inner]);
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'group' => $group, 'item' => $item] = $on;
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $draftId = $test->getVariantEntry()->id;
        $otherId = Entry::find()->id($page->id)->siteId(['not', $page->siteId])->status(null)->one()->siteId;
        $other = ['page' => Entry::find()->id($page->id)->siteId($otherId)->status(null)->one()] + $on;
        $shown = fn(int $id) => $this->shown(Entry::find()->id($id)->drafts(null)->siteId($otherId)->status(null)->one(), $on);
        // (the page's own had none in this language yet)
        $with = fn(string ...$titles) => $inX ? ['X', '- Y1', '- Y2', '- Y3', ...array_map(fn(string $t) => "- $t", $titles), 'K'] : $titles;
        $renamed = fn(string $title) => fn(array $ids) => ['sortOrder' => $ids, 'entries' => [end($ids) => $inX ? $item($title) : $group($title, null)]];

        $this->addBlock($other, $other['page'], 'N', $inX);
        $this->addBlock($other, Entry::find()->id($page->id)->siteId($otherId)->status(null)->one(), 'M', $inX);
        RequestEnd::reach();
        foreach (['First', 'Second'] as $title) {
            $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => $title]);
            RequestEnd::reach();
            Clock::nextSecond();
            $this->assertSame($title, $test->getVariantEntry()->title);
            $this->assertSame($with('N', 'M'), $shown($draftId));
        }
        // What the page changes in one that the variant has its own copy of
        $this->giveTheVariantTheLast($other, $inX, 1);
        $this->savePagesBlocks($other, $inX, $renamed('M (later)'));
        $this->assertSame($with('N', 'M (later)'), $shown($draftId));
        $this->savePagesBlocks($other, $inX, fn(array $ids) => ['sortOrder' => array_slice($ids, 0, -1), 'entries' => []]);
        $this->assertSame($with('N'), $shown($draftId));

        $this->publishWinner($test);
        $this->assertSame($with('N'), $shown($page->id));
        $this->assertSame(['X (variant)', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
    }

    /** @return array<string, array{bool, bool}> */
    public static function fieldsOfEachLanguageOnceTested(): array
    {
        $all = [];
        foreach (self::fieldsOfEachLanguage() as $fields => [$inX]) {
            $all += [$fields => [$inX, false], "{$fields}, the variant is published" => [$inX, true]];
        }

        return $all;
    }

    /**
     * R44-O-13: nor could someone's own draft be applied after that, from Craft 5.9.7 to 5.9.17. There, that's also
     * after a change that Craft wouldn't have merged by itself, but the plugin does (R44-O-22). Before 5.10, it still
     * does that once the page isn't tested any more
     *
     * @dataProvider fieldsOfEachLanguageOnceTested
     */
    public function testSomeonesDraftCanBeAppliedAfterThePageGotABlockInAnotherLanguage(bool $inX, bool $isPublished): void
    {
        $this->useLanguages(2);
        [, $matrix] = $this->makeVersionedPage(true);
        [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
        $this->giveEachLanguageItsOwnBlocks($inX ? [$inner] : [$matrix, $inner]);
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'group' => $group] = $on;
        $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        $otherId = Entry::find()->id($page->id)->siteId(['not', $page->siteId])->status(null)->one()->siteId;
        $this->saveBlocks($in($draftId, $page->siteId), $matrix, ['X', 'K'], ['X' => $group('X (own)', null)]);
        if ($isPublished) {
            $this->publishWinner($test);
            $this->endRequest();
        }

        $this->addBlock($on, $in($page->id, $otherId), 'N', $inX);
        $this->endRequest();
        // Someone opens the draft
        Craft::$app->getElements()->mergeCanonicalChanges($in($draftId, $page->siteId));
        $this->endRequest();
        $other = $in($page->id, $otherId);
        $inX
            ? $this->addByItself($this->blocksOf($other, $matrix)[0], $inner, $itemType, 'M')
            : $this->addByItself($other, $matrix, $groupType, 'M');
        $this->endRequest();
        Craft::$app->getDrafts()->applyDraft($in($draftId, $page->siteId));
        RequestEnd::reach();

        $this->assertSame(['X (own)', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
        if ($isPublished && version_compare(Craft::$app->getVersion(), '5.10', '>=')) {
            return; // (what the draft missed is up to Craft again)
        }
        $expected = $inX ? ['X', '- Y1', '- Y2', '- Y3', '- N', '- M', 'K'] : ['N', 'M'];
        $this->assertSame($expected, $this->shown($in($page->id, $otherId), $on));
    }

    /**
     * A page that was never tested is Craft's own business, also while others are tested: a card that was added to it by
     * itself is gone once such a draft is applied. Before 5.10, the plugin merged the page into the draft first. Where
     * that isn't possible (see above), nobody could apply it
     */
    public function testSomeonesDraftOfAPageThatWasNeverTestedIsLeftToCraft(): void
    {
        $this->useLanguages(2);
        [, $matrix] = $this->makeVersionedPage(true);
        [, $inner, $itemType] = $this->nestedMatrix($matrix);
        $this->giveEachLanguageItsOwnBlocks([$matrix, $inner]);
        $this->testOnAPageWithAGroup();
        $story = function () use ($matrix, $inner, $itemType): array {
            ['page' => $page, 'group' => $group, 'item' => $item] = $on = $this->pageWithAGroup();
            $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
            $otherId = Entry::find()->id($page->id)->siteId(['not', $page->siteId])->status(null)->one()->siteId;
            $this->addBlock($on, $in($page->id, $otherId), 'M');
            $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;
            [, $y1, $y2, $y3] = $this->idsIn($page, $on);
            $this->saveBlocks($in($draftId, $page->siteId), $matrix, ['X', 'K'], ['X' => $group('X', [
                'sortOrder' => [(string) $y1, (string) $y2, (string) $y3],
                'entries' => [(string) $y1 => $item('Y1 (own)')],
            ])]);
            $this->addBlock($on, $in($page->id, $otherId), 'N');
            $this->endRequest();
            // Someone opens the draft
            Craft::$app->getElements()->mergeCanonicalChanges($in($draftId, $page->siteId));
            $this->endRequest();
            $x = $this->blocksOf($page, $matrix)[0];
            $this->saveByItself($this->blocksOf($x, $inner)[1], ['title' => 'Y2 (later)']);
            $this->addByItself($x, $inner, $itemType, 'Y4');
            $this->endRequest();
            Craft::$app->getDrafts()->applyDraft($in($draftId, $page->siteId));
            RequestEnd::reach();

            return [$this->shown($page, $on), $this->shown($in($page->id, $otherId), $on)];
        };

        $byCraft = SwitchedOff::during($story);
        $this->assertContains('- Y1 (own)', $byCraft[0]);
        $this->assertNotContains('- Y4', $byCraft[0]);
        $this->assertSame($byCraft, $story());
    }

    /**
     * R44-O-23: a language is added during a test, and each has blocks of its own. Craft starts the new one with copies
     * of another's, for the page and for each draft by itself. So the variant had both, and once it was published, every
     * block was on the page twice. (Some versions of Craft give a new language no blocks at all)
     *
     * @dataProvider fieldsOfEachLanguage
     */
    public function testALanguageAddedDuringATestHasEachBlockOnce(bool $inX): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $this->giveEachLanguageItsOwnBlocks($inX ? [$inner] : [$matrix, $inner]);
        $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        [, $y1, $y2, $y3] = array_map('strval', $this->idsIn($page, $on));
        $this->saveBlocks($in($draftId, $page->siteId), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => [$y1, $y2, $y3], 'entries' => [$y2 => $item('Y2 (own)')]]),
        ]);
        $this->giveTheVariantItsOwnBlock($on);
        $variantId = (int) $test->getVariantEntry()->id;
        $this->saveAs($test->getVariantEntry(), ['title' => 'Headline (variant)']);

        $other = $this->addLanguage($page);
        $there = $this->shown($other, $on);
        $this->assertSame(array_unique($there), $there);
        foreach ([$variantId, $draftId] as $id) {
            $this->assertSame($there, $this->shown($in($id, $other->siteId), $on));
        }
        // (so is the headline, which each language has for itself)
        $this->assertSame($page->title, $in($variantId, $other->siteId)->title);
        // It's worked on there
        $this->addBlock($on, $in($page->id, $other->siteId), 'N', $inX);
        RequestEnd::reach();
        $this->assertCount(count($there) + 1, $there = $this->shown($other, $on));
        $this->assertSame($there, $this->shown($in($variantId, $other->siteId), $on));

        Craft::$app->getDrafts()->applyDraft($in($draftId, $page->siteId));
        RequestEnd::reach();
        $this->assertSame(['X', '- Y1', '- Y2 (own)', '- Y3', 'K'], $this->shown($page, $on));
        $this->assertSame($there, $this->shown($other, $on));
        $this->publishWinner($test);
        $this->assertSame(['X', '- Y1 (variant)', '- Y2 (own)', '- Y3', 'K'], $this->shown($page, $on));
        $this->assertSame($there, $this->shown($other, $on));
        $titles = array_map(fn(Entry $entry) => $in($page->id, $entry->siteId)->title, [$page, $other]);
        $this->assertSame(['Headline (variant)', $page->title], $titles);
    }

    /**
     * And the page may be translated before its drafts have the language: one of a section that lets its entries choose
     * gets it in the page first, say. Craft starts a draft there with a copy of its own other language, so publishing
     * the variant put that over the translation
     *
     * @dataProvider blocksOfAddedLanguages
     */
    public function testWhatIsTranslatedBeforeTheVariantHasTheLanguageStays(bool $isInX, bool $isOnPage): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $this->giveEachLanguageItsOwnBlocks([...($isOnPage ? [$matrix] : []), ...($isInX ? [$inner] : [])]);
        $fields = array_fill_keys($this->giveEachLanguageItsOwnTexts($page), 'Translated');
        // (it's emptied there, so it isn't the default)
        $ofEachLanguage = ['translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE];
        $number = $this->addField([$page->getType()], \craft\fields\Number::class, ['defaultValue' => 5] + $ofEachLanguage);
        $fields[$number] = null;
        $variantId = (int) $test->getVariantEntry()->id;
        $this->giveTheVariantItsOwnBlock($on);
        $this->saveAs($test->getVariantEntry(), ['title' => 'Headline (variant)']);
        // (someone's own draft has no blocks at all)
        $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        $this->saveBlocks($in($draftId, $page->siteId), $matrix, []);

        $slug = 'translated-' . StringHelper::randomString(8);
        $other = $this->addLanguage($page, function (Entry $other) use ($page, $in, $on, $fields, $slug): void {
            $other->setFieldValues($fields);
            $other->setEnabledForSite(false);
            $this->saveAs($other, ['title' => 'Translated', 'slug' => $slug]);
            $ids = array_map('strval', $this->idsIn($other, $on));
            if (count($ids) === 5) {
                ['matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
                $y1 = ['fields' => [$this->textField($inner, $this->nestedMatrix($matrix)[2]) => 'Text']] + $item('Y1 (there)');
                $this->saveBlocks($in($page->id, $other->siteId), $matrix, ['X', 'K'], [
                    'X' => $group('X (there)', ['sortOrder' => array_slice($ids, 1, 3), 'entries' => [$ids[1] => $y1]]),
                ]);
            } else {
                // (some versions of Craft give a new language no blocks where each has its own)
                $this->addBlock($on, $in($page->id, $other->siteId), 'N', $ids !== []);
            }
            RequestEnd::reach();
            Clock::nextSecond();
            // (the page is merged into its variant once more, which knows nothing of that language)
            $this->saveAs($in($page->id, $page->siteId), ['title' => 'Headline (page)']);
            RequestEnd::reach();
            Clock::nextSecond();
        });
        $see = fn(int $id): array => [
            ($there = $in($id, $other->siteId))->title, $there->slug, $there->getEnabledForSite(),
            array_intersect_key($there->getSerializedFieldValues(), $fields), $this->shown($there, $on), $there->uri,
        ];
        $translated = $see((int) $page->id);
        $this->assertSame(['Translated', $slug, false, $fields], array_slice($translated, 0, 4));
        $isNew = count($translated[4]) < 5;
        $this->assertContains($isNew ? ($isOnPage ? 'N' : '- N') : '- Y1 (there): Text', $translated[4]);
        $this->assertSame($translated, $see($variantId));
        $this->assertSame(array_replace($translated, $isOnPage ? [] : [4 => []]), $see($draftId));
        $this->assertSame(5, (new Entry(['sectionId' => $page->sectionId, 'typeId' => $page->typeId]))->getFieldValue($number));

        $this->publishWinner($test);
        $this->assertSame($translated, $see((int) $page->id));
        $this->assertSame('Headline (variant)', $in($page->id, $page->siteId)->title);
        $this->assertSame(['X', '- Y1 (variant)', '- Y2', '- Y3', 'K'], $this->shown($page, $on));
    }

    /** @return array<string, array{bool, bool}> Whether each language has its own blocks inside X, and on the page */
    public static function blocksOfAddedLanguages(): array
    {
        return ['shared' => [false, false], 'its own in the group' => [true, false], 'all its own' => [true, true]];
    }

    /**
     * What's the same in every language is the variant's in a new one too, and stays that when the page changes it later.
     * Craft records nothing as changed in a language that an entry has only just got. So the next merge undid it there,
     * the one before publishing for example
     *
     * @dataProvider waysToGetALanguage
     */
    public function testWhatIsTheSameInEveryLanguageStaysTheVariants(string $how): void
    {
        if ($how !== 'job') {
            $this->letEntriesChooseTheirLanguages();
        }
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $this->useOneTextForAllLanguages();
        // (Craft keeps a relation for all languages together, and a text for each)
        [$class, $settings, $byPage, $byVariant] = $how === 'in one save'
            ? [\craft\fields\PlainText::class, [], 'Page', 'Variant']
            : [\craft\fields\Entries::class, ['sources' => '*'], [(int) $this->makePage()->id], [(int) $page->id]];
        $shared = $this->addField([$page->getType()], $class, $settings);
        $text = $this->textField($inner, $this->nestedMatrix($matrix)[2]);
        $variantId = (int) $test->getVariantEntry()->id;
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        // Two cards get other titles, and texts if any
        $change = function (int $id, string $by, array $texts, array $isEnabled = []) use ($page, $on, $in, $text, $shared, $byPage, $byVariant): void {
            ['matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
            $entry = $in($id, $page->siteId);
            [$entry->title, $entry->slug] = ["Headline ($by)", StringHelper::randomString(8)];
            $entry->setEnabledForSite($isEnabled ?: true);
            $entry->setFieldValue($shared, $entry->getIsCanonical() ? $byPage : $byVariant);
            $x = $this->blocksOf($entry, $matrix)[0];
            $ids = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
            $cards = [];
            foreach (array_slice($ids, 0, 2) as $i => $cardId) {
                $cards[$cardId] = ['fields' => isset($texts[$i]) ? [$text => $texts[$i]] : []] + $item('Y' . ($i + 1) . " ($by)");
            }
            $this->saveBlocks($entry, $matrix, [$x->title, 'K'], [
                $x->title => $group("X ($by)", ['sortOrder' => $ids, 'entries' => $cards]),
            ]);
            RequestEnd::reach();
        };

        // (what changes in the very save that adds the language is the variant's own there too)
        if ($how !== 'in one save') {
            $change($variantId, 'variant', ['Variant']);
        }
        if ($how === 'job') {
            $otherId = $this->addLanguage($page)->siteId;
        } elseif ($how === 'variant first') {
            $otherId = $this->chooseLanguage($page, $variantId, true)->siteId;
            $this->chooseLanguage($page, (int) $page->id, true);
        } else {
            $otherId = $this->chooseLanguage($page, (int) $page->id, true)->siteId;
            $change($variantId, 'variant 2', ['Variant 2'], [$page->siteId => true, $otherId => true]);
        }
        $change((int) $page->id, 'later', ['Later', 'Later']);

        $see = fn(int $id): array => array_map(function (int $siteId) use ($in, $id, $on, $shared): array {
            $entry = $in($id, $siteId);
            $value = $entry->getFieldValue($shared);

            return [$entry->slug, is_string($value) ? $value : $value->status(null)->ids(), $entry->title, ...$this->shown($entry, $on)];
        }, [$page->siteId, $otherId]);
        $by = $how === 'in one save' ? 'variant 2' : 'variant';
        [$here, $there] = $shown = $see($variantId);
        $this->assertSame($here, $there);
        // (from Craft 5.6.2 on, what only the page has changed reaches a block that the variant has its own copy of)
        $later = version_compare(Craft::$app->getVersion(), '5.6.2', '>=') ? ': Later' : '';
        $this->assertSame([
            $byVariant, "Headline ($by)", "X ($by)", "- Y1 ($by): " . ucfirst($by), "- Y2 ($by){$later}", '- Y3', 'K',
        ], array_slice($here, 1));
        $this->publishWinner($test);
        $this->assertSame($shown, $see((int) $page->id));
    }

    /** @return array<string, array{string}> */
    public static function waysToGetALanguage(): array
    {
        return [
            'the section gets it' => ['job'],
            'someone adds it to the page, and then to the variant with a change' => ['in one save'],
            'someone adds it to the variant, and then to the page' => ['variant first'],
        ];
    }

    /** For the rest of the test, titles, slugs and plain texts aren't translated. Changed in memory only */
    private function useOneTextForAllLanguages(): void
    {
        $none = \craft\base\Field::TRANSLATION_METHOD_NONE;
        $types = Craft::$app->getEntries()->getAllEntryTypes();
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            array_push($types, ...$section->getEntryTypes());
        }
        foreach (self::fieldsInLayouts() as $field) {
            array_push($types, ...($field instanceof \craft\fields\Matrix ? $field->getEntryTypes() : []));
            if ($field instanceof \craft\fields\PlainText) {
                $method = $field->translationMethod;
                $field->translationMethod = $none;
                $this->undo[] = fn() => $field->translationMethod = $method;
            }
        }
        foreach ($types as $type) {
            $before = [$type->titleTranslationMethod, $type->slugTranslationMethod];
            $type->titleTranslationMethod = $type->slugTranslationMethod = $none;
            $this->undo[] = function () use ($type, $before): void {
                [$type->titleTranslationMethod, $type->slugTranslationMethod] = $before;
            };
        }
    }

    /**
     * Without a title field, an entry has a title made of its other fields: of the variant's own, not the page's title
     */
    public function testATitleMadeOfOtherFieldsGoesByTheVariants(): void
    {
        ['page' => $page, 'test' => $test] = $this->testOnAPageWithAGroup();
        $type = $page->getType();
        $colour = $this->addField([$type], \craft\fields\PlainText::class);
        $before = [$type->hasTitleField, $type->titleFormat];
        [$type->hasTitleField, $type->titleFormat] = [false, "{{$colour}} {siteId}"];
        $this->undo[] = function () use ($type, $before): void {
            [$type->hasTitleField, $type->titleFormat] = $before;
        };
        $this->saveAs($page, ['fieldValues' => [$colour => 'red']]);
        RequestEnd::reach();
        Clock::nextSecond();
        $variant = $test->getVariantEntry();
        $this->saveAs($variant, ['fieldValues' => [$colour => 'blue']]);

        $other = $this->addLanguage($page);
        $this->assertSame("red {$other->siteId}", $other->title);
        $there = Entry::find()->id($variant->id)->drafts()->siteId($other->siteId)->status(null)->one();
        $this->assertSame("blue {$other->siteId}", $there->title);
        $this->publishWinner($test);
        $this->assertSame("blue {$other->siteId}", Entry::find()->id($page->id)->siteId($other->siteId)->status(null)->one()->title);
    }

    /**
     * A variant can have another entry type than its page. What each language has for itself is the page's in a new one,
     * as far as both types have the field
     */
    public function testAVariantOfAnotherTypeHasWhatIsTranslatedToo(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $type = $page->getType();
        $isOther = fn(EntryType $other) => $other->hasTitleField && $other->getFieldLayout()->getTabs() !== []
            && $other->getFieldLayout()->getFieldByHandle($matrix) === null;
        $otherType = current(array_filter(Craft::$app->getEntries()->getAllEntryTypes(), $isOther));
        if (!$otherType) {
            $this->markTestSkipped('Needs an entry type without the Matrix field (the CI site\'s Page)');
        }
        $section = $page->getSection();
        $types = $section->getEntryTypes();
        $section->setEntryTypes([...$types, $otherType]);
        $this->undo[] = fn() => $section->setEntryTypes($types);
        $text = \craft\fields\PlainText::class;
        $ofEachLanguage = ['translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE];
        $only = $this->addField([$otherType], $text, $ofEachLanguage);
        $this->addToLayout($otherType, ...array_map([Craft::$app->getFields(), 'getFieldByHandle'], [$inner, $matrix]));
        $this->giveEachLanguageItsOwnBlocks([$matrix, $inner]);
        [$translated, $shared, $left] = [
            $this->addField([$type, $otherType], $text, $ofEachLanguage),
            $this->addField([$type, $otherType], $text),
            $this->addField([$type, $otherType], $text),
        ];
        $edit = function (Entry $entry, array $values): void {
            $this->saveAs($entry, ['fieldValues' => $values]);
            RequestEnd::reach();
            Clock::nextSecond();
        };
        $edit($page, [$translated => 'Page', $shared => 'Page', $left => 'Page']);
        $this->saveAs($test->getVariantEntry(), ['typeId' => $otherType->id]);
        $edit($test->getVariantEntry(), [
            $translated => 'Variant', $shared => 'Variant', $only => 'Variant',
            $inner => ['sortOrder' => ['new1'], 'entries' => ['new1' => $on['item']('Only')]],
        ]);
        if ((string) $test->getVariantEntry()->getFieldValue($shared) !== 'Variant') {
            $this->markTestSkipped('Needs Craft 5.8.16: before, an entry went on showing what it had with its former type');
        }
        $variantId = (int) $test->getVariantEntry()->id;
        // (Craft merges no fields into a draft of another type)
        $edit(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), [$left => 'Later']);

        $other = $this->addLanguage($page, function (Entry $other) use ($translated): void {
            $this->saveAs($other, ['title' => 'Translated', 'fieldValues' => [$translated => 'Translated']]);
            RequestEnd::reach();
        });
        $see = function (int $id, int $siteId) use ($on, $shared, $left, $only, $translated): array {
            $entry = Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
            $values = array_map(fn(string $field) => (string) $entry->getFieldValue($field), [$shared, $left, $only, $translated]);

            return [...$values, $entry->title, $this->shown($entry, $on)];
        };
        $here = $see($variantId, $page->siteId);
        $this->assertSame(['Variant', 'Variant', 'Variant'], [$here[0], $here[2], $here[3]]);
        $expected = [...array_slice($here, 0, 3), 'Translated', 'Translated', $blocks = $this->shown($other, $on)];
        $this->assertSame($expected, $see($variantId, $other->siteId));
        // (some versions of Craft give a new language no blocks where each has its own)
        $there = Entry::find()->id($variantId)->drafts()->siteId($other->siteId)->status(null)->one();
        $this->assertSame($blocks === [] ? [] : ['Only'], $this->blockTitles($there, $inner));
        $this->publishWinner($test);
        $this->assertSame($expected, $see((int) $page->id, $other->siteId));
    }

    /**
     * R46-W1-B: someone gives the page another entry type. From 5.12.8, Craft keeps what the page has in its other
     * languages then. A variant got the type too, and was empty there: its visitors saw that at once, and once it was
     * published, so did everyone. (Some versions before that empty the page as well)
     *
     * @dataProvider languagesOfASwitch
     */
    public function testAVariantKeepsItsLanguagesWhenThePageGetsAnotherType(int $switched): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'see' => $see] = $this->pageWithAnotherType();
        $save = function (Entry $entry, array $values): void {
            $this->saveAs($entry, $values);
            RequestEnd::reach();
            Clock::nextSecond();
        };
        foreach ([0, 1] as $language) {
            $save($in($page->id, $language), ['fieldValues' => array_combine($fields, ["Intro {$language}", "Body {$language}", "Badge {$language}"])]);
        }
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        $other = 1 - $switched;
        $save($in($variantId, $other), ['fieldValues' => [$fields[1] => 'Variant']]);

        $entry = $in($page->id, $switched);
        $entry->setAttributesFromRequest(['typeId' => $types[1]->id]);
        $save($entry, []);
        $this->assertSame($types[1]->id, $in($variantId, $other)->getTypeId());
        if ((new \ReflectionClass(Entry::class))->hasMethod('moveCarriedOverContentInOtherSites')) {
            $this->assertSame(["Intro {$other}", "Body {$other}", "Badge {$other}"], $see($page->id)[$other]);
        }
        $expected = [
            $switched => ["Intro {$switched}", "Body {$switched}", "Badge {$switched}"],
            $other => ["Intro {$other}", 'Variant', "Badge {$other}"],
        ];
        ksort($expected);
        $this->assertSame($expected, $see($variantId));
        $this->publishWinner($test);
        $this->assertSame($expected, $see($page->id));
    }

    /**
     * R47-Y1-2: the same in Craft's own editor, where someone changes a field at once. Before 5.12.8 Craft kept only that
     * one in the variant, and emptied its others: there with that save, and in the other language with the next
     *
     * @dataProvider waysOnAfterASwitch
     */
    public function testAVariantKeepsItsFieldsWhenSomeoneGivesThePageAnotherType(int $switched, string $then): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'see' => $see] = $this->pageWithAnotherType();
        [$intro, $body, $badge] = $fields;
        $other = 1 - $switched;
        // (a text in the page's own type, and a number in the other: Craft doesn't keep that)
        $ofEachLanguage = ['translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE];
        $price = $this->addField([$types[0]], \craft\fields\PlainText::class, $ofEachLanguage);
        $text = $types[0]->getFieldLayout()->getFieldByHandle($price);
        $isAnother = fn(FieldInterface $field) => $field->id !== $text->id;
        $id = current(array_filter(Craft::$app->getFields()->getAllFields(), $isAnother))->id;
        $like = ['id' => $id, 'uid' => $text->uid, 'name' => $price, 'handle' => $price] + $ofEachLanguage;
        $this->addToLayout($types[1], new \craft\fields\Number($like));
        // (and one that the other type doesn't have)
        $only = $this->addField([$types[0]], \craft\fields\PlainText::class, $ofEachLanguage);
        $edit = function (int $id, int $language, array $values, ?EntryType $type = null) use ($in): void {
            $form = EntryForm::of($in($id, $language), $this->admin);
            ($type === null ? $form : $form->switchType($type->id))->type(null, $values)->save();
        };
        foreach ([0, 1] as $language) {
            $edit($page->id, $language, [$intro => "Intro {$language}", $body => "Body {$language}", $badge => "Badge {$language}", $price => '100', $only => 'Page']);
        }
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        foreach ([0, 1] as $language) {
            $edit($variantId, $language, [$body => "Variant {$language}", $only => 'Variant']);
        }
        $expected = [['Intro 0', 'Variant 0', 'Badge 0'], ['Intro 1', 'Variant 1', 'Badge 1']];
        $this->assertSame($expected, $see($variantId));
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();

        $edit($page->id, $switched, [$intro => 'Switched'], $types[1]);
        // (Craft before 5.8.16 can lose what's typed along with that, on the page itself)
        $expected[$switched][0] = $see($page->id)[$switched][0];
        if (version_compare(Craft::$app->getVersion(), '5.8.16', '>=')) {
            $this->assertSame('Switched', $expected[$switched][0]);
        }
        // (from Craft 5.12.6 on, all of the page's fields in that language count as changed. The variant keeps its own)
        $this->assertSame($expected, $see($variantId));
        $this->assertSame($types[1]->id, $in($variantId, $other)->getTypeId());
        $edit($page->id, $other, [$intro => 'Later']);
        $expected[$other][0] = 'Later';
        $this->assertSame($expected, $see($variantId));
        // (before that, an entry can go on showing what it had with its former type. And until 5.12.8, a page keeps what
        // was in such a field in the other language)
        if (version_compare(Craft::$app->getVersion(), '5.8.16', '>=')) {
            $prices = array_map(fn(int $language) => $in($variantId, $language)->getFieldValue($price), [0, 1]);
            $this->assertSame([null, null], $prices);
            $this->assertNull($in($page->id, $switched)->getFieldValue($price));
        }
        if (version_compare(Craft::$app->getVersion(), '5.12.8', '>=')) {
            $this->assertNull($in($page->id, $other)->getFieldValue($price));
        }

        if ($then === 'switched back') {
            $edit($page->id, $switched, [$badge => 'Back'], $types[0]);
            $expected[$switched][2] = 'Back';
            $this->assertSame($types[0]->id, $in($variantId, $other)->getTypeId());
        } elseif ($then === 'reverted') {
            $this->revertTo($revision);
            [$expected[0][0], $expected[1][0]] = ['Intro 0', 'Intro 1'];
        }
        $this->assertSame($expected, $see($variantId));
        // (R48-D1: what the variant had there itself is gone with the switch. So it has what the page has. Where Craft
        // doesn't clean up, both have their own again)
        $isCleanedUp = !$this->craftKeepsFormerContents();
        $seeOnly = fn(int $id): array => array_map(fn(int $language) => (string) $in($id, $language)->getFieldValue($only), [0, 1]);
        if ($then !== 'published') {
            $pagesOnly = $seeOnly($page->id);
            $this->assertSame($isCleanedUp ? $pagesOnly : ['Variant', 'Variant'], $seeOnly($variantId));
            if ($then === 'reverted') {
                $this->assertSame(['Page', 'Page'], $pagesOnly);
            }
        }
        $this->publishWinner($test);
        $this->assertSame($expected, $see($page->id));
        if ($then !== 'published') {
            $this->assertSame($isCleanedUp ? $pagesOnly : ['Variant', 'Variant'], $seeOnly($page->id));
        }
    }

    /** @return array<string, array{int, string}> */
    public static function waysOnAfterASwitch(): array
    {
        return [
            'in the first language' => [0, 'published'],
            'in the second' => [1, 'published'],
            'in the first, and back' => [0, 'switched back'],
            'in the second, and back' => [1, 'switched back'],
            'in the first, and reverted' => [0, 'reverted'],
            'in the second, and reverted' => [1, 'reverted'],
        ];
    }

    /**
     * R48-D1: in a language that the page wasn't saved in meanwhile, the variant's own text is still there. So that's still
     * the variant's own change
     *
     * @dataProvider waysBackToTheFirstType
     */
    public function testAVariantKeepsItsTextInALanguageThatAnotherTypeDidntReach(int $switched, bool $isReverted): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in] = $this->pageWithAnotherType();
        $ofEachLanguage = ['translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE];
        $only = $this->addField([$types[0]], \craft\fields\PlainText::class, $ofEachLanguage);
        $edit = function (int $id, int $language, array $values, ?EntryType $type = null) use ($in): void {
            $form = EntryForm::of($in($id, $language), $this->admin);
            ($type === null ? $form : $form->switchType($type->id))->type(null, $values)->save();
        };
        foreach ([0, 1] as $language) {
            $edit($page->id, $language, [$only => "Page {$language}"]);
        }
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        foreach ([0, 1] as $language) {
            $edit($variantId, $language, [$only => "Variant {$language}"]);
        }
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();

        $edit($page->id, $switched, [$fields[0] => 'Switched'], $types[1]);
        if ($isReverted) {
            $this->revertTo($revision);
        } else {
            $edit($page->id, $switched, [$fields[0] => 'Back'], $types[0]);
        }
        $other = 1 - $switched;
        $seeOnly = fn(int $id): string => (string) $in($id, $other)->getFieldValue($only);
        // (up to Craft 5.3, a save writes all contents anew, in every language. So it's gone there too, as on the page)
        $isStillThere = version_compare(Craft::$app->getVersion(), '5.4.0', '>=');
        $this->assertSame($isStillThere ? "Variant {$other}" : $seeOnly($page->id), $seeOnly($variantId));
        $edit($page->id, $other, [$only => 'Later']);
        $expected = $isStillThere ? "Variant {$other}" : 'Later';
        $this->assertSame($expected, $seeOnly($variantId));
        $this->publishWinner($test);
        $this->assertSame($expected, $seeOnly($page->id));
    }

    /** Whether an entry that gets another type keeps what was in the fields that only its former type has */
    private function craftKeepsFormerContents(): bool
    {
        $version = Craft::$app->getVersion();

        return version_compare($version, '5.4.0', '>=') && version_compare($version, '5.8.16', '<');
    }

    /** @return array<string, array{int, bool}> The language that the page is switched in, and whether it's reverted */
    public static function waysBackToTheFirstType(): array
    {
        return ['in the first, and reverted' => [0, true], 'in the second, and back' => [1, false]];
    }

    /**
     * That someone emptied a field in the variant is a change too. It stays empty in the page's next type, also where that
     * has the field at the same place (a type that was copied in the project config)
     */
    public function testAVariantKeepsFieldsEmptyWhenThePageGetsAnotherType(): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'see' => $see] = $this->pageWithAnotherType();
        [$place, $otherPlace] = array_map(
            fn(EntryType $type) => $type->getFieldLayout()->getFieldByHandle($fields[0])->layoutElement,
            $types
        );
        $otherPlace->uid = $place->uid;
        [$intro, $body, $badge] = $fields;
        $edit = function (int $id, array $values, ?EntryType $type = null) use ($in): void {
            $form = EntryForm::of($in($id, 0), $this->admin);
            ($type === null ? $form : $form->switchType($type->id))->type(null, $values)->save();
        };
        $edit($page->id, [$intro => 'Intro', $body => 'Body', $badge => 'Badge']);
        $test = $this->createTest($in($page->id, 0), Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        $edit($variantId, [$intro => '', $body => '']);
        $this->assertSame(['', '', 'Badge'], $see($variantId)[0]);

        $edit($page->id, [], $types[1]);
        $this->assertSame([$types[1]->id, ['', '', 'Badge']], [$in($variantId, 0)->getTypeId(), $see($variantId)[0]]);
        $edit($page->id, [$intro => 'New intro', $body => 'New body', $badge => 'New badge']);
        $this->assertSame(['', '', 'New badge'], $see($variantId)[0]);
        $this->publishWinner($test);
        $this->assertSame(['', '', 'New badge'], $see($page->id)[0]);
    }

    /**
     * R48-D1, by way of a third type: the first two have the variant's own text, the third has no field for it
     */
    public function testAVariantHasThePagesTextAfterTwoOtherTypes(): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'see' => $see] = $this->pageWithAnotherType();
        $isThird = fn(EntryType $type) => $type->hasTitleField && !in_array($type->id, [$types[0]->id, $types[1]->id], true)
            && $type->getFieldLayout()->getTabs() !== [];
        $third = current(array_filter(Craft::$app->getEntries()->getAllEntryTypes(), $isThird));
        if (!$third) {
            $this->markTestSkipped('No third entry type on this site');
        }
        $section = $page->getSection();
        $before = $section->getEntryTypes();
        $section->setEntryTypes([...$before, $third]);
        $this->undo[] = fn() => $section->setEntryTypes($before);

        $edit = function (int $id, array $values) use ($in): void {
            EntryForm::of($in($id, 0), $this->admin)->type(null, $values)->save();
        };
        $edit($page->id, array_combine($fields, ['Intro', 'Body', 'Badge']));
        $test = $this->createTest($in($page->id, 0), Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        $edit($variantId, [$fields[0] => 'Variant']);
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
        // (with something else changed, or Craft before 5.12.6 leaves the variant's old text where it is)
        EntryForm::of($in($page->id, 0), $this->admin)->switchType($types[1]->id)->type(null, [$fields[2] => 'New'])->save();
        $this->assertSame(['Variant', 'Body', $see($page->id)[0][2]], $see($variantId)[0]);
        EntryForm::of($in($page->id, 0), $this->admin)->switchType($third->id)->save();
        $this->assertSame($third->id, $in($variantId, 0)->getTypeId());
        $this->revertTo($revision);
        $this->assertSame([['Intro', 'Body', 'Badge'], ['Intro', 'Body', 'Badge']], [$see($page->id)[0], $see($variantId)[0]]);
    }

    /**
     * R48-D1: in a type without a title field, Craft makes the title itself. The variant's own title is gone with that,
     * so it gets the page's as that has its former type back
     */
    public function testAVariantHasThePagesTitleAfterATypeThatMakesItsOwn(): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in] = $this->pageWithAnotherType();
        EntryForm::of($in($page->id, 0), $this->admin)->type('The page', [$fields[0] => 'Intro'])->save();
        $test = $this->createTest($in($page->id, 0), Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        EntryForm::of($in($variantId, 0), $this->admin)->type('The variant')->save();
        $titles = fn(): array => [$in($page->id, 0)->title, $in($variantId, 0)->title];
        $this->assertSame(['The page', 'The variant'], $titles());
        // (in one that has the field, it keeps its own)
        foreach ([$types[1], $types[0]] as $type) {
            EntryForm::of($in($page->id, 0), $this->admin)->switchType($type->id)->type('The page, again')->save();
            $this->assertSame([$type->id, 'The variant'], [$in($variantId, 0)->getTypeId(), $in($variantId, 0)->title]);
        }
        EntryForm::of($in($page->id, 0), $this->admin)->type('The page')->save();
        $this->assertSame(['The page', 'The variant'], $titles());
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();

        [$hasTitleField, $titleFormat] = [$types[1]->hasTitleField, $types[1]->titleFormat];
        $this->undo[] = fn() => [$types[1]->hasTitleField, $types[1]->titleFormat] = [$hasTitleField, $titleFormat];
        [$types[1]->hasTitleField, $types[1]->titleFormat] = [false, "Made of {{$fields[0]}}"];
        EntryForm::of($in($page->id, 0), $this->admin)->switchType($types[1]->id)->save();
        $this->assertSame(['Made of Intro', 'Made of Intro'], $titles());
        $this->revertTo($revision);
        $this->assertSame(['The page', 'The page'], $titles());
        $this->publishWinner($test);
        $this->assertSame('The page', $in($page->id, 0)->title);
    }

    /**
     * R48-D2: a merge that failed had moved the variant's contents already. What someone types in the variant after that
     * counts, as the next merge moves them again
     */
    public function testAVariantKeepsWhatWasTypedAfterItsMergeFailed(): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'see' => $see] = $this->pageWithAnotherType();
        $edit = function (int $id, int $language, array $values) use ($in): void {
            EntryForm::of($in($id, $language), $this->admin)->type(null, $values)->save();
        };
        $edit($page->id, 0, array_combine($fields, ['Intro 0', 'Body 0', 'Badge 0']));
        $edit($page->id, 1, array_combine($fields, ['Intro 1', 'Body 1', 'Badge 1']));
        $test = $this->createTest($in($page->id, 0), Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        $edit($variantId, 0, [$fields[1] => 'Variant 0']);

        $fail = function (ElementEvent $event) use ($variantId): void {
            if ((int) $event->element->id === $variantId) {
                throw new \RuntimeException('Something is wrong with the variant');
            }
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $fail);
        try {
            EntryForm::of($in($page->id, 0), $this->admin)->switchType($types[1]->id)->save();
        } finally {
            Event::off(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $fail);
        }
        $this->assertSame([$types[1]->id, $types[0]->id], [$in($page->id, 0)->getTypeId(), $in($variantId, 0)->getTypeId()]);
        $this->assertSame([['Intro 0', 'Variant 0', 'Badge 0'], ['Intro 1', 'Body 1', 'Badge 1']], $see($variantId));

        // (in one language: Craft cleans up what's stored for the others)
        $edit($variantId, 0, [$fields[1] => 'Later 0']);
        $edit($page->id, 0, [$fields[0] => 'New 0']);
        $this->assertSame($types[1]->id, $in($variantId, 0)->getTypeId());
        $this->assertSame([['New 0', 'Later 0', 'Badge 0'], ['Intro 1', 'Body 1', 'Badge 1']], $see($variantId));
    }

    /**
     * Someone chose the variant's type itself (the one it has, in the end). So it keeps that, with everything in it
     */
    public function testAVariantWithATypeOfItsOwnKeepsItsFieldsWhenThePageGetsAnotherType(): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'see' => $see] = $this->pageWithAnotherType();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        foreach ([$types[1], $types[0]] as $type) {
            EntryForm::of($in($variantId, 0), $this->admin)->switchType($type->id)->save();
        }
        $expected = [];
        foreach ([0, 1] as $language) {
            $expected[$language] = ["Intro {$language}", "Body {$language}", "Badge {$language}"];
            EntryForm::of($in($variantId, $language), $this->admin)->type(null, array_combine($fields, $expected[$language]))->save();
        }
        $this->assertSame($expected, $see($variantId));

        EntryForm::of($in($page->id, 0), $this->admin)->switchType($types[1]->id)->type(null, [$fields[0] => 'Switched'])->save();
        $this->assertSame([$types[1]->id, $types[0]->id], [$in($page->id, 0)->getTypeId(), $in($variantId, 0)->getTypeId()]);
        $this->assertSame($expected, $see($variantId));
    }

    /**
     * A page in two languages, in a section with another entry type than its own, and three fields that both types have,
     * with other values in each language
     *
     * @return array<string, mixed> page, types (its own and the other), fields (their handles), in (what an entry is in a
     * language, by their IDs' order), see (what an entry has in the fields, in each language)
     */
    private function pageWithAnotherType(): array
    {
        $this->useLanguages(2);
        [$page] = $this->makeVersionedPage();
        [$own, $another] = [$page->getType(), $this->anotherTypeFor($page)];
        $ofEachLanguage = ['translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE];
        $fields = array_map(
            fn() => $this->addField([$own, $another], \craft\fields\PlainText::class, $ofEachLanguage),
            ['intro', 'body', 'badge']
        );
        $siteIds = Entry::find()->id($page->id)->site('*')->status(null)->orderBy(['siteId' => SORT_ASC])->select(['elements_sites.siteId'])->column();
        $this->assertCount(2, $siteIds);
        $in = fn(int $id, int $language): Entry => Entry::find()->id($id)->drafts(null)->siteId($siteIds[$language])->status(null)->one();
        $see = fn(int $id): array => array_map(
            fn(int $language) => array_map(fn(string $field) => (string) $in($id, $language)->getFieldValue($field), $fields),
            [0, 1]
        );
        // (or Craft makes no revision of the next save)
        Clock::nextSecond();

        return ['page' => $page, 'types' => [$own, $another], 'fields' => $fields, 'in' => $in, 'see' => $see];
    }

    /** Another entry type than the page's own, which its section has too now */
    private function anotherTypeFor(Entry $page): EntryType
    {
        $isOther = fn(EntryType $type) => $type->hasTitleField && $type->id !== $page->getTypeId() && $type->getFieldLayout()->getTabs() !== [];
        $another = current(array_filter(Craft::$app->getEntries()->getAllEntryTypes(), $isOther));
        $section = $page->getSection();
        $before = $section->getEntryTypes();
        $section->setEntryTypes([...array_filter($before, fn(EntryType $type) => $type->id !== $another->id), $another]);
        $this->undo[] = fn() => $section->setEntryTypes($before);

        return $another;
    }

    /**
     * The order that the variant's editor gave its blocks is a change of its own too. And blocks stay with the page and
     * the variant while their type has no field for them
     *
     * @dataProvider typesForBlocks
     */
    public function testAVariantKeepsTheOrderOfItsBlocksWhenThePageGetsAnotherType(bool $hasField): void
    {
        ['page' => $page, 'matrix' => $matrix] = $this->pageWithAGroup();
        $own = $page->getTypeId();
        $another = $this->anotherTypeFor($page);
        if ($hasField) {
            $this->addToLayout($another, Craft::$app->getFields()->getFieldByHandle($matrix));
        }
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['K', 'X']);
        RequestEnd::reach();
        Clock::nextSecond();
        foreach ($hasField ? [$another->id] : [$another->id, $own] as $typeId) {
            $entry = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $entry->setAttributesFromRequest(['typeId' => $typeId]);
            $this->saveAs($entry, []);
            RequestEnd::reach();
            Clock::nextSecond();
            $this->assertSame($typeId, $test->getVariantEntry()->getTypeId());
        }
        $this->assertSame([['X', 'K'], ['K', 'X']], [$this->blockTitles($page, $matrix), $this->blockTitles($test->getVariantEntry(), $matrix)]);
        $this->publishWinner($test);
        $this->assertSame(['K', 'X'], $this->blockTitles($page, $matrix));
    }

    /** @return array<string, array{bool}> */
    public static function typesForBlocks(): array
    {
        return ['which has the field' => [true], 'without the field, and back' => [false]];
    }

    /**
     * R47-Y1-1: the same if it's a block of the page that gets another type. Once the test has ended, Craft gives that to
     * the variant's own copy as someone opens the draft
     *
     * @dataProvider timesOfASwitch
     */
    public function testAVariantsBlockKeepsItsWordsWhenThePagesGetsAnotherType(int $switched, bool $isEnded): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'in' => $in, 'blockIn' => $blockIn, 'save' => $save] = $this->pageWithABlockForTwoTypes();
        $values = fn(int $id, int $language): array => array_map(fn(string $field) => (string) $blockIn($id, $language)->getFieldValue($field), $fields);
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        $other = 1 - $switched;
        $save($variantId, $other, [$fields[1] => 'Variant']);
        $save($variantId, $switched, [$fields[0] => 'Variant']);
        $this->assertNotSame($blockIn($page->id, $other)->id, $blockIn($variantId, $other)->id);
        if ($isEnded) {
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        }

        $block = $blockIn($page->id, $switched);
        $block->setAttributesFromRequest(['typeId' => $types[1]->id]);
        $this->saveAs($block, []);
        Clock::nextSecond();
        $isEnded ? Craft::$app->getElements()->mergeCanonicalChanges($in($variantId, $switched)) : RequestEnd::reach();
        Clock::nextSecond();
        $this->assertSame($types[1]->id, $blockIn($variantId, $other)->getTypeId());
        [$here, $onPage] = [$values($page->id, $switched), $values($page->id, $other)];
        $isKept = $onPage === ["Intro {$other}", "Body {$other}"];
        if ((new \ReflectionClass(Entry::class))->hasMethod('moveCarriedOverContentInOtherSites')) {
            $this->assertTrue($isKept);
            $this->assertSame(["Intro {$switched}", "Body {$switched}"], $here);
        }
        // (a running test's variant gets what the page has in the fields that it hasn't changed itself, and some versions
        // of Craft empty those of the page's block)
        $expected = [$isEnded ? "Intro {$other}" : $onPage[0], 'Variant'];
        $expectedHere = ['Variant', $isEnded ? "Body {$switched}" : $here[1]];
        $this->assertSame([$expected, $expectedHere], [$values($variantId, $other), $values($variantId, $switched)]);
        if ($isEnded) {
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
            RequestEnd::reach();
        } else {
            $this->publishWinner($test);
        }
        $this->assertContains($values($page->id, $switched), [$expectedHere, ['Variant', $here[1]]]);
        // (where Craft has emptied the page's block, that can count as a change of the page, and win)
        $this->assertContains($values($page->id, $other), $isKept ? [$expected] : [$expected, $onPage]);
    }

    /**
     * R48-Z1-1: the page's block gets its former type back, which has a field that the other one doesn't have. What the
     * variant had changed there is gone, so it has what the page has
     */
    public function testAVariantsBlockHasThePagesTextOnceThePagesHasItsTypeBack(): void
    {
        ['page' => $page, 'types' => $types, 'fields' => $fields, 'blockIn' => $blockIn, 'save' => $save] = $this->pageWithABlockForTwoTypes();
        $fields[1] = $this->addField([$types[0]], \craft\fields\PlainText::class);
        $values = fn(int $id): array => array_map(fn(string $field) => $blockIn($id, 0)->getFieldValue($field), $fields);
        $save($page->id, 0, [$fields[1] => 'Page']);
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $variantId = (int) $test->getVariantEntry()->id;
        $save($variantId, 0, array_fill_keys($fields, 'Variant'));
        $this->assertSame([['Intro 0', 'Page'], ['Variant', 'Variant']], [$values($page->id), $values($variantId)]);

        foreach ([[$types[1], []], [$types[0], [$fields[1] => 'Page again']]] as [$type, $typed]) {
            $block = $blockIn($page->id, 0);
            $block->setAttributesFromRequest(['typeId' => $type->id]);
            $block->setFieldValues($typed);
            $this->saveAs($block, []);
            Clock::nextSecond();
            RequestEnd::reach();
            Clock::nextSecond();
            $this->assertSame($type->id, $blockIn($variantId, 0)->getTypeId());
        }
        // (where Craft doesn't clean up, it has its own again. Before 5.4 that's gone at once, and Craft before 5.6.2 doesn't
        // bring the page's text into a block that a draft has changed: see the README)
        $expected = ['Variant', match (true) {
            $this->craftKeepsFormerContents() => 'Variant',
            version_compare(Craft::$app->getVersion(), '5.4.0', '<') => null,
            default => 'Page again',
        }];
        $this->assertSame($expected, $values($variantId));
        $this->publishWinner($test);
        $this->assertSame($expected, $values($page->id));
    }

    /**
     * A page in two languages with two blocks, of which the second, K, can have either of two types. They share two
     * fields, with other values in each language
     *
     * @return array{page: Entry, types: EntryType[], fields: string[], in: \Closure(int, int): Entry,
     *     blockIn: \Closure(int, int): Entry, save: \Closure(int, int, array<string, string>): void}
     */
    private function pageWithABlockForTwoTypes(): array
    {
        $this->useLanguages(2);
        ['page' => $page, 'matrix' => $matrix, 'inner' => $inner] = $this->pageWithAGroup();
        [$x, $k] = $this->blocksOf($page, $matrix);
        $types = array_map(
            fn(Entry $block) => Craft::$app->getEntries()->getEntryTypeById($block->getTypeId()),
            [$k, $this->blocksOf($x, $inner)[0]],
        );
        // (from Craft 5.6 to 5.8.15, a query for blocks asks the field itself which types there are)
        foreach ([...self::fieldsInLayouts(), Craft::$app->getFields()->getFieldByHandle($matrix)] as $field) {
            if ($field->handle === $matrix) {
                $before = $field->getEntryTypes();
                $field->setEntryTypes([...$before, $types[1]]);
                $this->undo[] = fn() => $field->setEntryTypes($before);
            }
        }
        $ofEachLanguage = ['translationMethod' => \craft\base\Field::TRANSLATION_METHOD_SITE];
        $fields = array_map(fn() => $this->addField($types, \craft\fields\PlainText::class, $ofEachLanguage), ['intro', 'body']);
        $siteIds = Entry::find()->id($page->id)->site('*')->status(null)->orderBy(['siteId' => SORT_ASC])->select(['elements_sites.siteId'])->column();
        $this->assertCount(2, $siteIds);
        $in = fn(int $id, int $language): Entry => Entry::find()->id($id)->drafts(null)->siteId($siteIds[$language])->status(null)->one();
        $blockIn = fn(int $id, int $language): Entry => $this->blocksOf($in($id, $language), $matrix)[1];
        $save = function (int $id, int $language, array $values) use ($in, $matrix, $types): void {
            $data = ['type' => $types[0]->handle, 'enabled' => true, 'title' => 'K', 'fields' => $values];
            $this->saveBlocks($in($id, $language), $matrix, ['X', 'K'], ['K' => $data]);
            RequestEnd::reach();
            Clock::nextSecond();
        };
        foreach ([0, 1] as $language) {
            $save($page->id, $language, array_combine($fields, ["Intro {$language}", "Body {$language}"]));
        }

        return compact('page', 'types', 'fields', 'in', 'blockIn', 'save');
    }

    /** @return array<string, array{int}> */
    public static function languagesOfASwitch(): array
    {
        return ['in the first language' => [0], 'in the second' => [1]];
    }

    /** @return array<string, array{int, bool}> */
    public static function timesOfASwitch(): array
    {
        return [
            'in the first language' => [0, false],
            'in the second' => [1, false],
            'in the first, of an ended test' => [0, true],
            'in the second, of an ended test' => [1, true],
        ];
    }

    /**
     * Whether it's enabled in the test's language is no concern of the new one's either
     */
    public function testAVariantsStatusInItsLanguageSaysNothingAboutANewOne(): void
    {
        ['page' => $page, 'test' => $test] = $this->testOnAPageWithAGroup();
        $variant = $test->getVariantEntry();
        $variant->setEnabledForSite(false);
        $this->saveAs($variant, []);
        // (as Craft records it once a page has two languages)
        \livehand\abtestcraft\helpers\RecordedChanges::add($variant, ['enabledForSite'], []);
        $other = $this->addLanguage($page);
        $isEnabled = fn() => Entry::find()->id($variant->id)->drafts()->siteId($other->siteId)->status(null)->one()->getEnabledForSite();
        $this->assertTrue($isEnabled());
        $other->setEnabledForSite(false);
        $this->saveAs($other, []);
        RequestEnd::reach();
        $this->assertFalse($isEnabled());
    }

    /**
     * A draft that's saved once its section has another language, but before Craft's job gives that to the page, has it
     * first: with blocks of its own, where each language has those. A merge would put the page's next to them, so
     * applying it isn't preceded by one, unless Craft does that itself (newer versions do, with the same result)
     */
    public function testALanguageThatADraftHasBeforeThePageIsLeftToCraft(): void
    {
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        $drafts = [];
        foreach (['with the plugin', 'without it'] as $how) {
            ['page' => $page, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
            $drafts[$how] = [$on, (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id];
            $ids = array_map('strval', $this->idsIn($page, $on));
            $this->saveBlocks($in($drafts[$how][1], $page->siteId), $matrix, ['X', 'K'], [
                'X' => $group('X', ['sortOrder' => array_slice($ids, 1, 3), 'entries' => [$ids[1] => $item('Y1 (own)')]]),
            ]);
        }
        $this->giveEachLanguageItsOwnBlocks([$matrix, $inner]);
        $this->useLanguages(2);
        $apply = function (array $on, int $draftId) use ($in): array {
            ['page' => $page] = $on;
            $this->saveAs($in($draftId, $page->siteId), ['title' => 'Own']);
            RequestEnd::reach();
            Clock::nextSecond();
            $other = $this->addLanguage($page);
            Craft::$app->getDrafts()->applyDraft($in($draftId, $page->siteId));
            RequestEnd::reach();
            // (blocks that are there twice have the same place, so they come in any order)
            $there = preg_split('/ (?!- )/', implode(' ', $this->shown($other, $on)));
            sort($there);

            return [$in($page->id, $page->siteId)->title, $this->shown($page, $on), $there];
        };
        $byCraft = SwitchedOff::during(fn() => $apply(...$drafts['without it']));
        $this->assertSame(['Own', ['X', '- Y1 (own)', '- Y2', '- Y3', 'K']], array_slice($byCraft, 0, 2));
        $this->assertSame($byCraft, $apply(...$drafts['with the plugin']));
    }

    /**
     * Where the languages share their blocks, nothing can be there twice: such a draft gets what it missed, as others do
     * (R44-O-22)
     */
    public function testADraftThatHasALanguageBeforeThePageGetsWhatItMissed(): void
    {
        ['page' => $page, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;
        $ids = array_map('strval', array_slice($this->idsIn($page, $on), 1, 3));
        $this->saveBlocks($in($draftId, $page->siteId), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => $ids, 'entries' => [$ids[0] => $item('Y1 (own)')]]),
        ]);
        $this->addBlock($on, $in($draftId, $page->siteId), 'N');
        $this->useLanguages(2);
        $this->saveAs($in($draftId, $page->siteId), ['title' => 'Own']);
        $this->endRequest();
        $other = $this->addLanguage($page);
        $this->endRequest();

        $this->addByItself($this->blocksOf($in($page->id, $page->siteId), $matrix)[0], $inner, $this->nestedMatrix($matrix)[2], 'Y4');
        $this->endRequest();
        Craft::$app->getDrafts()->applyDraft($in($draftId, $page->siteId));
        RequestEnd::reach();
        $this->assertSame(['X', '- Y1 (own)', '- Y2', '- Y3', '- Y4', 'K', 'N'], $this->shown($in($page->id, $page->siteId), $on));
        $this->assertContains('- Y4', $this->shown($in($page->id, $other->siteId), $on));
    }

    /**
     * And where a section lets its entries choose their languages, a variant can have one that the page hasn't got. The
     * blocks Craft starts it with are the variant's own then, there are none to share
     */
    public function testALanguageOnlyTheVariantHasKeepsItsBlocks(): void
    {
        $this->letEntriesChooseTheirLanguages();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on = $this->testOnAPageWithAGroup();
        $this->giveEachLanguageItsOwnBlocks([$matrix, $inner]);
        $add = fn(int $id): array => $this->shown($this->chooseLanguage($page, $id, true), $on);
        $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;

        $byCraft = SwitchedOff::during(fn() => $add($draftId));
        $this->assertSame($byCraft, $add((int) $test->getVariantEntry()->id));
        $this->assertNull(Entry::find()->id($page->id)->siteId(['not', $page->siteId])->status(null)->one());
    }

    /**
     * Whoever adds one to the variant says whether it's enabled there: that isn't the page's
     */
    public function testALanguageIsEnabledAsWasSaidInTheVariant(): void
    {
        $this->letEntriesChooseTheirLanguages();
        ['page' => $page, 'test' => $test] = $this->testOnAPageWithAGroup();
        $this->assertFalse($this->chooseLanguage($page, (int) $page->id, false)->getEnabledForSite());
        $variant = $this->chooseLanguage($page, (int) $test->getVariantEntry()->id, true);
        $this->assertTrue($variant->getEnabledForSite());
    }

    /**
     * Addresses aren't translated: Craft keeps them in the primary language only, also those of a page that isn't in it.
     * When the page gets it back, its variant has had them all along
     */
    public function testAnAddressTheVariantRemovedStaysAwayInTheMainLanguage(): void
    {
        $this->letEntriesChooseTheirLanguages();
        ['page' => $page] = $this->pageWithAGroup();
        $offices = $this->useAddresses($page);
        $address = fn(string $title) => ['title' => $title, 'countryCode' => 'US', 'addressLine1' => '1 Main St']
            + ['locality' => 'Springfield', 'administrativeArea' => 'IL', 'postalCode' => '62701'];
        $page->setFieldValue($offices, ['new1' => $address('A'), 'new2' => $address('B')]);
        $this->saveAs($page, []);
        $only = $this->chooseLanguage($page, (int) $page->id, true);
        Craft::$app->getElements()->deleteElementForSite($page);
        $variant = $this->createTest($only)->getVariantEntry();
        Clock::nextSecond();
        // (as Craft does it when someone deletes an address's card)
        [$removed] = $this->blocksOf($variant, $offices);
        Db::delete('{{%elements_owners}}', ['elementId' => $removed->id, 'ownerId' => $variant->id]);
        $this->assertSame(['B'], $this->blockTitles($variant, $offices));

        foreach ([$only, $variant] as $entry) {
            $entry = Entry::find()->id($entry->id)->drafts(null)->siteId($only->siteId)->status(null)->one();
            $entry->setEnabledForSite(array_fill_keys(Craft::$app->getSites()->getAllSiteIds(), true));
            $this->saveAs($entry, []);
            RequestEnd::reach();
        }
        $this->assertNotNull(Entry::find()->id($variant->id)->drafts()->siteId($page->siteId)->status(null)->one());
        $this->assertSame(['B'], $this->blockTitles($variant, $offices));
        $this->assertSame(['A', 'B'], $this->blockTitles($only, $offices));
    }

    private function letEntriesChooseTheirLanguages(): void
    {
        $this->useLanguages(2);
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $before = $section->propagationMethod;
            $section->propagationMethod = \craft\enums\PropagationMethod::Custom;
            $this->undo[] = fn() => $section->propagationMethod = $before;
        }
    }

    /** Someone adds the other language in the editor of $page, or of a draft of it. What it is in that language */
    private function chooseLanguage(Entry $page, int $id, bool $isEnabled): Entry
    {
        $in = fn(mixed $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        $siteIds = array_fill_keys(Craft::$app->getSites()->getAllSiteIds(), $isEnabled);
        $entry = $in($page->siteId);
        $entry->setEnabledForSite([$page->siteId => true] + $siteIds);
        $this->saveAs($entry, []);
        RequestEnd::reach();

        return $in(['not', $page->siteId]);
    }

    /**
     * A page without a test, and its drafts, get a language as Craft gives it to them
     */
    public function testALanguageAddedToAPageWithoutATestIsLeftToCraft(): void
    {
        $in = fn(int $id, int $siteId) => Entry::find()->id($id)->drafts(null)->siteId($siteId)->status(null)->one();
        $add = function (array $on, int $draftId) use ($in): array {
            $translate = fn(Entry $other) => $this->saveAs($other, ['title' => 'Translated']);
            $there = $in($draftId, (int) $this->addLanguage($on['page'], $translate)->siteId);

            return [$there->title, $this->shown($there, $on)];
        };
        $pages = [];
        foreach (range(1, 2) as $ignored) {
            ['page' => $page, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on = $this->pageWithAGroup();
            $draftId = (int) Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id)->id;
            $this->saveAs($in($draftId, $page->siteId), ['title' => 'Own']);
            $this->saveBlocks($in($draftId, $page->siteId), $matrix, ['X', 'K'], ['X' => $group('X (own)', null)]);
            $pages[] = [$on, $draftId];
        }
        $this->giveEachLanguageItsOwnBlocks([$matrix, $inner]);

        $byCraft = SwitchedOff::during(fn() => $add(...$pages[0]));
        $this->assertSame('Own', $byCraft[0]);
        $this->assertSame($byCraft, $add(...$pages[1]));
    }

    /** With the request, what compareOnTheSameSite() does "from now on, in this request" is over too */
    private function endRequest(): void
    {
        RequestEnd::reach();
        $drafts = ABTestCraft::getInstance()->variantDrafts;
        (new \ReflectionProperty($drafts, 'isComparedOnTheSameSite'))->setValue($drafts, false);
        SwitchedOff::forget(ElementQuery::class, ElementQuery::EVENT_BEFORE_PREPARE);
        Clock::nextSecond();
    }

    /**
     * R44-O-11: where the variant has its own copies of all of them (in a group the page got during the test, before
     * Craft 5.9.7), Craft leaves out every place, so they stay in the order the page's editor gave them
     */
    public function testPublishingLeavesTheOrderOfBlocksOnlyThePageHasChanged(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $this->moveLastToTheFront($on, true, 3);
        if (!self::pagesOrderReachesVariants()) {
            $this->assertSame(['X (variant)', '- Y1', '- Y2', '- Y3', 'K'], $this->shown($test->getVariantEntry(), $on));
        }
        $this->publishWinner($test);
        $this->assertSame(['X (variant)', '- Y3', '- Y1', '- Y2', 'K'], $this->shown($page, $on));
    }

    /**
     * R44-O-11: where an editor's own draft of a page puts its blocks is up to Craft
     */
    public function testApplyingAnEditorsDraftMovesNoBlocks(): void
    {
        [$page, $matrix, $type] = $this->makeVersionedPage(true);
        $block = fn(string $title) => ['type' => $type, 'enabled' => true, 'title' => $title, 'fields' => []];
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
            'new1' => $block('One'), 'new2' => $block('Two'),
        ]]);
        $this->saveAs($page, []);
        Clock::nextSecond();
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id);
        $this->saveBlocks($draft, $matrix, ['One', 'Two'], ['Two' => $block('Two (own)')]);

        $sent = Statements::ofThePlugin(fn() => Craft::$app->getDrafts()->applyDraft($draft));
        $this->assertSame([], preg_grep('/^UPDATE .*elements_owners/', $sent));
        $this->assertSame(['One', 'Two (own)'], $this->blockTitles($page, $matrix));
    }

    /** That a variant which hasn't changed a field's blocks gets the order the page's editor gives them */
    private static function pagesOrderReachesVariants(): bool
    {
        return version_compare(Craft::$app->getVersion(), '5.12.6', '>=');
    }

    /**
     * For the rest of the test, each language has its own blocks in these fields. Changed in memory only, wherever Craft
     * has read them already
     *
     * @param string[] $handles Matrix fields of pages, or of blocks in them
     */
    private function giveEachLanguageItsOwnBlocks(array $handles): void
    {
        $own = \craft\enums\PropagationMethod::None;
        $change = function (\craft\fields\Matrix $field) use ($own): void {
            $manager = (new \ReflectionMethod($field, 'entryManager'))->invoke($field);
            $before = [$field->propagationMethod, $manager->propagationMethod];
            [$field->propagationMethod, $manager->propagationMethod] = [$own, $own];
            $this->undo[] = function () use ($field, $manager, $before): void {
                [$field->propagationMethod, $manager->propagationMethod] = $before;
            };
        };
        $fields = array_map(fn(string $handle) => Craft::$app->getFields()->getFieldByHandle($handle), $handles);
        foreach ([...$fields, ...self::fieldsInLayouts()] as $field) {
            if (in_array($field->handle, $handles, true) && $field->propagationMethod !== $own) {
                $change($field);
            }
        }
    }

    /**
     * The same for every plain text field
     *
     * @return string[] Those of a page
     */
    private function giveEachLanguageItsOwnTexts(Entry $page): array
    {
        $isText = fn(object $field) => $field instanceof \craft\fields\PlainText;
        foreach (array_filter(self::fieldsInLayouts(), $isText) as $field) {
            $before = $field->translationMethod;
            $field->translationMethod = \craft\base\Field::TRANSLATION_METHOD_SITE;
            $this->undo[] = fn() => $field->translationMethod = $before;
        }
        $fields = array_filter($page->getFieldLayout()->getCustomFields(), $isText);

        return array_values(array_map(fn(object $field) => $field->handle, $fields));
    }

    /** @return \craft\base\FieldInterface[] The fields of pages and their blocks: each layout has its own of them */
    private static function fieldsInLayouts(): array
    {
        $types = Craft::$app->getEntries()->getAllEntryTypes();
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            array_push($types, ...$section->getEntryTypes());
        }
        $fields = [];
        for ($depth = 0; $depth < 3; $depth++) {
            $inside = [];
            foreach ($types as $type) {
                foreach ($type->getFieldLayout()->getCustomFields() as $field) {
                    $fields[] = $field;
                    if ($field instanceof \craft\fields\Matrix) {
                        array_push($inside, ...$field->getEntryTypes());
                    }
                }
            }
            $types = $inside;
        }

        return $fields;
    }

    /**
     * The variant gets its own copies of the last blocks (of the page, or of group X), as on a site that had Craft 5.9.6
     * or earlier as the page got them
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     */
    private function giveTheVariantTheLast(array $on, bool $inX, int $copies): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        $own = Entry::find()->id($test->getVariantEntry()->id)->drafts()->siteId($page->siteId)->status(null)->one();
        $own = $inX ? $this->blocksOf($own, $matrix)[0] : $own;
        foreach (array_slice($this->blocksOf($own, $inX ? $inner : $matrix), -$copies) as $block) {
            if ((int) $block->getPrimaryOwnerId() !== (int) $own->id) {
                $this->assertNotNull(ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $block->id, (int) $own->id));
            }
        }
    }

    /**
     * The page's editor moves the last block (of the page, or of group X) to the front. The variant has its own copies
     * of the last ones
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     */
    private function moveLastToTheFront(array $on, bool $inX, int $copies): void
    {
        $this->giveTheVariantTheLast($on, $inX, $copies);
        $this->savePagesBlocks($on, $inX, fn(array $ids) => ['sortOrder' => [array_pop($ids), ...$ids], 'entries' => []]);
    }

    /**
     * The page's editor saves its blocks (or those of group X)
     *
     * @param array<string, mixed> $on See testOnAPageWithAGroup()
     * @param \Closure(string[]): array{sortOrder: string[], entries: array<string, mixed>} $change What they make of the
     *     blocks with these IDs
     */
    private function savePagesBlocks(array $on, bool $inX, \Closure $change): void
    {
        ['matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
        $page = Entry::find()->id($on['page']->id)->siteId($on['page']->siteId)->status(null)->one();
        $ids = fn(Entry $of, string $in): array => array_map(fn(Entry $b) => (string) $b->id, $this->blocksOf($of, $in));
        $all = $ids($page, $matrix);
        $value = $change($inX ? $ids($this->blocksOf($page, $matrix)[0], $inner) : $all);
        $page->setFieldValue($matrix, $inX ? ['sortOrder' => $all, 'entries' => [$all[0] => $group('X', $value)]] : $value);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        RequestEnd::reach();
        Clock::nextSecond();
    }

    /**
     * R18-V1: "Save as a new entry" on a variant draft that kept a group (or pasting the group into another page)
     * made the page's revisions from before the test copies of the new entry's blocks
     */
    public function testCopyingAKeptGroupLeavesThePagesRevisionsAlone(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'revision' => $revision, 'group' => $group, 'inner' => $inner, 'blocks' => $blocks] = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $this->saveBlocks($page, $matrix, ['K']);
        $this->assertSame(['X (variant)' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($test->getVariantEntry()));

        $canonicals = function () use ($revision, $matrix, $inner): array {
            $x = Entry::find()->id($revision->id)->revisions()->siteId($revision->siteId)->status(null)->one()
                ->getFieldValue($matrix)->status(null)->one();
            $ids = array_map(fn(Entry $y) => $y->id, $x->getFieldValue($inner)->status(null)->all());

            return array_map('intval', (new \craft\db\Query())->select(['canonicalId'])->from(\craft\db\Table::ELEMENTS)
                ->where(['id' => $ids])->orderBy(['id' => SORT_ASC])->column());
        };
        $before = $canonicals();
        $this->assertCount(3, $before);
        $draft = $test->getVariantEntry();
        $draft->getAuthorIds();
        $copy = Craft::$app->getElements()->duplicateElement($draft, [
            'draftId' => null, 'isProvisionalDraft' => false, 'slug' => null, 'canonicalId' => null,
        ]);
        $this->assertSame(['X (variant)' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($copy));
        $this->assertSame($before, $canonicals());
    }

    /**
     * R18-V3: two variants kept the group the page removed. They share the blocks in it, and deleting one's draft
     * deleted them: the winner shown to everyone had an empty group.
     */
    public function testDeletingOneVariantsDraftLeavesTheOthersKeptGroup(): void
    {
        foreach (['delete', 'publish'] as $end) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'revision' => $revision, 'group' => $group, 'blocks' => $blocks] = $this->testOnAPageWithAGroup(2);
            $keys = $test->getVariantKeys();
            $this->assertCount(2, $keys);
            foreach ($keys as $key) {
                $this->saveBlocks($test->getVariantEntry($key), $matrix, ['X', 'K'], ['X' => $group("X ($key)", null)]);
            }
            $this->saveBlocks($page, $matrix, ['K']);
            $seen = fn(string $key) => ["X ($key)" => ['Y1', 'Y2', 'Y3'], 'K' => []];
            foreach ($keys as $key) {
                $this->assertSame($seen($key), $blocks($test->getVariantEntry($key)));
            }
            // The first is the one the blocks were brought back for
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $keys[$end === 'publish' ? 0 : 1], $end === 'delete'));
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->$end($test, null, $keys[0]));
            RequestEnd::reach();
            $this->assertSame($seen($keys[1]), $blocks($test->getVariantEntry($keys[1])), "The other variant's group ($end)");

            // And the page's revisions still get them back once both are gone
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->delete($test, null, $keys[1]));
            $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($revision));
            Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
            RequestEnd::reach();
            $reverted = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($reverted), "Reverted ($end)");
        }
    }

    /**
     * R18-V4: a page's block saved by itself (its own editor page, or a field shown as cards) didn't reach a variant
     * with its own copy of the block until the page's next save. Nor one deleted by itself.
     */
    public function testAPagesBlockSavedByItselfReachesTheVariant(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'blocks' => $blocks] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);

        $block = $page->getFieldValue($matrix)->status(null)->one();
        $block->title = 'X, new title';
        $this->assertTrue(Craft::$app->getElements()->saveElement($block), json_encode($block->getErrors()));
        RequestEnd::reach();
        $this->assertSame(['X, new title', 'K'], array_keys($blocks($test->getVariantEntry())));
        $this->assertSame(['Y1 (variant)', 'Y2', 'Y3'], $blocks($test->getVariantEntry())['X, new title'], "The variant's own changes stay");

        Clock::nextSecond();
        $y3 = $page->getFieldValue($matrix)->status(null)->one()->getFieldValue($inner)->status(null)->all()[2];
        $this->assertTrue(Craft::$app->getElements()->deleteElement($y3));
        RequestEnd::reach();
        $this->assertSame(['Y1 (variant)', 'Y2'], $blocks($test->getVariantEntry())['X, new title']);
    }

    /**
     * An ended test's draft is a regular draft again, so a new test can use it. After that, nothing could be saved in
     * the ended test any more: not what it taught, and it couldn't be brought back from the trash.
     */
    public function testAnEndedTestWhoseDraftANewTestUsesCanStillBeSaved(): void
    {
        $page = $this->makePage();
        $tests = ABTestCraft::getInstance()->tests;
        $ended = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertTrue($tests->completeTest($ended, Test::VARIANT_VARIANT));
        $withItsDraft = function () use ($page, $ended): Test {
            $test = $this->newTest($page);
            $test->createVariantDraft = false;
            $test->getFirstVariant()->draftId = $ended->getFirstVariant()->draftId;

            return $test;
        };
        $new = $withItsDraft();
        $this->assertTrue($tests->saveTest($new), json_encode($new->getErrors()));
        $this->testIds[] = (int) $new->id;

        $ended = $tests->getTestById((int) $ended->id);
        $ended->learnings = 'Shorter forms win';
        $this->assertTrue($tests->saveSettings($ended), json_encode($ended->getErrors()));
        $this->assertTrue($tests->deleteTest($ended));
        $this->assertTrue($tests->restoreTest($tests->getTestById((int) $ended->id)));
        $ended = $tests->getTestById((int) $ended->id);
        $this->assertSame(['Shorter forms win', false], [$ended->learnings, $ended->isTrashed()]);

        // The new test holds the draft: the ended one can't show it, and no third test can take it
        $this->assertStringContainsString($new->name, (string) $tests->setServeWinner($ended, true));
        $this->assertFalse($tests->getTestById((int) $ended->id)->serveWinner);
        $third = $withItsDraft();
        $this->assertFalse($tests->saveTest($third));
        $this->assertStringContainsString($new->name, implode(' ', $third->getFirstErrors()));
    }

    /**
     * What was changed on a page while ABTestCraft was off never reached its variant before the page's next save.
     * Switched back on (in the control panel, or by a deploy, which the next check notices), it does at once: in every
     * test that holds a draft, and a block saved by itself too, which before Craft 5.12 didn't change its page's date.
     */
    public function testEditsMadeWhileThePluginWasOffReachTheVariants(): void
    {
        ['test' => $test, 'matrix' => $matrix, 'blocks' => $blocks] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $plugin = ABTestCraft::getInstance();
        $elements = Craft::$app->getElements();
        $shown = $this->createTest($this->makeVersionedPage()[0], Test::STATUS_RUNNING);
        $this->assertTrue($plugin->tests->completeTest($shown, Test::VARIANT_VARIANT, true));
        $paused = $this->createTest($this->makeVersionedPage()[0], Test::STATUS_RUNNING);
        $this->assertTrue($plugin->tests->pauseTest($paused));
        $tests = [$test, $shown, $paused, $this->createTest($this->makeVersionedPage()[0])];
        $pageOf = fn(Test $on): Entry => Entry::find()->id($on->controlEntryId)->siteId($on->siteId)->status(null)->one();
        $dates = fn(): array => array_map(
            fn(Test $on) => $plugin->tests->getTestById((int) $on->id)->getVariantEntry()->postDate->getTimestamp(),
            $tests
        );

        $state = $plugin->state;
        foreach ([
            'control panel' => fn() => Event::trigger(
                Plugins::class,
                Plugins::EVENT_AFTER_ENABLE_PLUGIN,
                new PluginEvent(['plugin' => $plugin])
            ),
            'deploy' => function () use ($plugin): void {
                $plugin->pageCache->markSwitchedOff();
                $plugin->rules->tick();
            },
        ] as $how => $switchOn) {
            Clock::nextSecond();
            $before = $dates();
            $postDate = $before[0] - 86400;
            SwitchedOff::during(function () use ($tests, $pageOf, $postDate, $elements, $matrix, $how): void {
                foreach ($tests as $on) {
                    $edited = $pageOf($on);
                    $edited->postDate = new \DateTime('@' . $postDate);
                    $this->assertTrue($elements->saveElement($edited), json_encode($edited->getErrors()));
                }
                Clock::nextSecond();
                $block = $pageOf($tests[0])->getFieldValue($matrix)->status(null)->one();
                $block->title = "X, edited ($how)";
                $this->assertTrue($elements->saveElement($block), json_encode($block->getErrors()));
                RequestEnd::reach();
            });
            $this->assertSame($before, $dates(), 'Off: the variants stay as they were');

            try {
                $switchOn();
            } finally {
                $state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
            }

            $this->assertSame(array_fill(0, 4, $postDate), $dates(), $how);
            $variant = $plugin->tests->getTestById((int) $test->id)->getVariantEntry();
            $this->assertSame(["X, edited ($how)" => ['Y1 (variant)', 'Y2', 'Y3'], 'K' => []], $blocks($variant), $how);
        }
    }

    /**
     * And a page reverted to an older revision meanwhile. Craft records as changed only what had been changed by the
     * time of that revision. What was first changed after it keeps the time of that edit, which the variant has.
     */
    public function testARevertMadeWhileThePluginWasOffReachesTheVariant(): void
    {
        [$page] = $this->makeVersionedPage();
        $firstTitle = $page->title;
        // (as Craft's clean-up leaves it)
        Db::delete('{{%changedattributes}}', ['elementId' => $page->id]);
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->saveAs($test->getVariantEntry(), ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        Clock::nextSecond();
        // (in the past: with one still to come, Blitz stumbles over the page's deletion after this test)
        $this->saveAs($page, ['expiryDate' => new \DateTime('2022-01-02 03:04:00')]);
        Clock::nextSecond();
        $this->saveAs($page, ['title' => 'A later title', 'postDate' => new \DateTime('2021-01-02 03:04:00')]);
        // (merged a moment after it was changed, as when the entry editor saves it)
        Clock::nextSecond();
        ABTestCraft::getInstance()->variantDrafts->mergeIntoVariantDrafts($page);
        $variant = fn(): array => [$test->getVariantEntry()->title, $test->getVariantEntry()->postDate->format('Y')];
        $this->assertSame(['A later title', '2020'], $variant());

        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)
            ->orderBy(['elements.id' => SORT_DESC])->offset(1)->one();
        $this->assertSame([$firstTitle, '2022'], [$revision->title, $revision->expiryDate?->format('Y')]);
        Clock::nextSecond();
        SwitchedOff::during(function () use ($revision): void {
            Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
            RequestEnd::reach();
        });
        $this->assertSame($firstTitle, Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()->title);
        $this->assertSame(['A later title', '2020'], $variant(), 'Off: the variant stays as it was');

        $switchedOn = new PluginEvent(['plugin' => ABTestCraft::getInstance()]);
        Event::trigger(Plugins::class, Plugins::EVENT_AFTER_ENABLE_PLUGIN, $switchedOn);

        $this->assertSame([$firstTitle, '2020'], $variant(), 'The page as it is now, and the variant\'s own change');
    }

    /**
     * It's mostly noticed during someone's page view, which merged every page's changes before it was answered: that's
     * left to Craft's queue, a job for each page with a variant draft. A page being saved just then was skipped for
     * good: another job tries again.
     */
    public function testCatchingUpAfterSwitchingOnIsLeftToTheQueue(): void
    {
        $plugin = ABTestCraft::getInstance();
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $published = $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $this->assertTrue($plugin->tests->completeTest($published, Test::VARIANT_VARIANT));
        $this->assertTrue($plugin->variantDrafts->publish($published));
        $variantTitle = fn(): string => $plugin->tests->getTestById((int) $test->id)->getVariantEntry()->title;
        $editWhileOff = function (string $title) use ($page): void {
            Clock::nextSecond();
            $edited = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            SwitchedOff::during(fn() => $this->saveAs($edited, ['title' => $title]));
        };
        $jobs = [];
        $delays = [];
        $isQueueDown = false;
        $catch = function (\yii\queue\PushEvent $event) use (&$jobs, &$delays, &$isQueueDown): void {
            if ($event->job instanceof UpdateVariantDraftsJob) {
                if ($isQueueDown) {
                    throw new \RuntimeException('The queue is down');
                }
                $jobs[$event->job->pageId] = $event->job;
                $delays[] = (int) $event->delay;
                $event->handled = true;
            }
        };
        $queue = Craft::$app->getQueue();
        $queue->on(\yii\queue\Queue::EVENT_BEFORE_PUSH, $catch);

        try {
            $this->duringTwoRequests(function (callable $visitor, callable $editor) use ($page, $published, $plugin, $variantTitle, $editWhileOff, $queue, &$jobs, &$delays, &$isQueueDown): void {
                $pageId = (int) $page->id;
                $startSave = fn() => $this->assertTrue(Craft::$app->getMutex()->acquire("element:{$pageId}"));
                $endSave = fn() => Craft::$app->getMutex()->release("element:{$pageId}");

                $editWhileOff('Edited while off');
                $plugin->pageCache->markSwitchedOff();
                $visitor(fn() => $plugin->rules->tick());
                $this->assertSame($page->title, $variantTitle(), 'Not while the visitor waits');
                $this->assertArrayHasKey($pageId, $jobs);
                $this->assertArrayNotHasKey((int) $published->controlEntryId, $jobs, 'Nothing left to update there');

                // Tried again by another job a minute later, twice (Craft's own retry keeps other jobs waiting on a site
                // without a queue worker)
                $editor($startSave);
                $delays = [];
                $visitor(fn() => $jobs[$pageId]->execute($queue));
                $visitor(fn() => $jobs[$pageId]->execute($queue));
                $this->assertSame([60, 60], $delays);
                $this->assertSame($page->title, $variantTitle(), 'Not while the page is being saved');
                try {
                    $visitor(fn() => $jobs[$pageId]->execute($queue));
                    $this->fail('The last attempt shows in Craft\'s queue as failed');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('still being saved', $e->getMessage());
                }
                $editor($endSave);
                $visitor(fn() => $jobs[$pageId]->execute($queue));
                $this->assertSame('Edited while off', $variantTitle());
                $this->assertCount(2, $delays, 'And not again');

                // Switched on in the control panel while the queue is down: the next check tries again
                $jobs = [];
                $plugin->pageCache->markSwitchedOff();
                $isQueueDown = true;
                $visitor(fn() => Event::trigger(
                    Plugins::class,
                    Plugins::EVENT_AFTER_ENABLE_PLUGIN,
                    new PluginEvent(['plugin' => $plugin])
                ));
                $isQueueDown = false;
                $this->assertSame([], $jobs);
                $visitor(fn() => $plugin->rules->tick());
                $this->assertArrayHasKey($pageId, $jobs);

                // Nobody waits for a command, so it does it at once, and leaves only what it can't do to a job
                Craft::$app->getRequest()->setIsConsoleRequest(true);
                $editWhileOff('Edited while off again');
                $jobs = [];
                $editor($startSave);
                $visitor(fn() => $plugin->variantDrafts->catchUpWithPages());
                $this->assertSame([$pageId], array_keys($jobs));
                $this->assertSame('Edited while off', $variantTitle());
                $jobs = [];
                $editor($endSave);
                $visitor(fn() => $plugin->variantDrafts->catchUpWithPages());
                $this->assertSame([], $jobs);
                $this->assertSame('Edited while off again', $variantTitle());
            });
        } finally {
            $queue->off(\yii\queue\Queue::EVENT_BEFORE_PUSH, $catch);
            $plugin->state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
        }
    }

    /**
     * Before Craft 5.12 that block doesn't change its page's date
     */
    public function testABlockSavedWhileThePluginWasOffReachesTheVariantWhateverThePagesDate(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'blocks' => $blocks] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        SwitchedOff::during(function () use ($page, $matrix): void {
            $block = $page->getFieldValue($matrix)->status(null)->one();
            $block->title = 'X, edited';
            $this->assertTrue(Craft::$app->getElements()->saveElement($block), json_encode($block->getErrors()));
        });
        Db::update(
            '{{%elements}}',
            ['dateUpdated' => Db::prepareDateForDb($page->dateUpdated)],
            ['id' => $page->id],
            updateTimestamp: false
        );
        $this->assertSame(['X', 'K'], array_keys($blocks($test->getVariantEntry())));

        $switchedOn = new PluginEvent(['plugin' => ABTestCraft::getInstance()]);
        Event::trigger(Plugins::class, Plugins::EVENT_AFTER_ENABLE_PLUGIN, $switchedOn);

        $this->assertSame(['X, edited', 'K'], array_keys($blocks($test->getVariantEntry())));
    }

    /**
     * R43-L-6: a block inside a block, opened in a browser tab of its own and saved there. Before Craft 5.12 that didn't
     * touch the block it's in, so Craft's merge skipped both: a variant that had changed something else in it never got
     * the edit, and publishing it undid the edit
     */
    public function testABlockInAGroupSavedByItselfReachesTheVariant(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $this->testOnAPageWithAGroup();
        $x = $this->blocksOf($page, $matrix)[0];
        $ys = $this->blocksOf($x, $inner);
        $text = $this->textField($inner, $ys[0]->getType()->handle);
        $ids = array_map(fn(Entry $y) => (string) $y->id, $ys);
        $variants = array_replace($item('Y1'), ['fields' => [$text => 'As the variant has it']]);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], [
            'X' => $group('X', ['sortOrder' => $ids, 'entries' => [$ids[0] => $variants]]),
        ]);

        $this->saveByItself($ys[0], ['title' => 'Y1, corrected in its own tab']);

        $y1 = function (Entry $owner) use ($matrix, $inner, $text): array {
            $y = $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)[0];

            return [$y->title, $y->getFieldValue($text)];
        };
        $expected = ['Y1, corrected in its own tab', 'As the variant has it'];
        $this->assertSame($expected, $y1($test->getVariantEntry()));
        Clock::nextSecond();
        $this->publishWinner($test);
        $this->assertSame($expected, $y1($page));
    }

    /**
     * R18-V5: the same tie as in the page's own blocks (R16-N4), between the blocks in a group: the page removes a
     * block the variant edited, and the next block got its place
     */
    public function testAKeptBlockInAGroupDoesntShareItsPlace(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item, 'blocks' => $blocks] = $this->testOnAPageWithAGroup();
        $ids = fn(Entry $owner) => array_column(array_map(
            fn(Entry $y) => [$y->title, (string) $y->id],
            $owner->getFieldValue($matrix)->status(null)->one()->getFieldValue($inner)->status(null)->all()
        ), 1, 0);
        $draft = $test->getVariantEntry();
        $y = $ids($draft);
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => array_values($y), 'entries' => [$y['Y1'] => $item('Y1 (variant)')]])]);
        $y = $ids($page);
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => [$y['Y2'], $y['Y3']], 'entries' => []])]);

        // ...and adds one as its second
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->saveBlocks($page, $matrix, ['X', 'K'], ['X' => $group('X', ['sortOrder' => [$y['Y2'], 'new1', $y['Y3']], 'entries' => ['new1' => $item('Y4')]])]);

        $draft = $test->getVariantEntry();
        // (with several sites, Craft's merge puts it last on some versions, as in any draft)
        $this->assertContains($blocks($draft)['X'], [['Y1 (variant)', 'Y2', 'Y4', 'Y3'], ['Y1 (variant)', 'Y2', 'Y3', 'Y4']]);
        $this->assertSame([1, 2, 3, 4], $this->placesIn($draft->getFieldValue($matrix)->status(null)->one()));
    }

    /**
     * R21-E-F2: Craft's clean-up (`gc`) deletes a page's record of changes while it has no drafts. Reverting an edit
     * from before the test then didn't reach the variant, and publishing it undid the revert
     */
    public function testARevertReachesTheVariantAfterCraftsCleanUp(): void
    {
        [$page] = $this->makeVersionedPage();
        $firstTitle = $page->title;
        $firstDate = $page->postDate->getTimestamp();
        Clock::nextSecond();
        $page->title = 'A later title';
        $page->postDate = new \DateTime('-40 days');
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        \craft\helpers\Db::delete(\craft\db\Table::CHANGEDATTRIBUTES, ['elementId' => $page->id]);
        \craft\helpers\Db::delete(\craft\db\Table::CHANGEDFIELDS, ['elementId' => $page->id]);
        $test = $this->createTest($page, Test::STATUS_RUNNING);

        // (by itself, as the control panel gets it: from Craft 5.7, a revision taken from a list loses its author)
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)
            ->orderBy(['elements.id' => SORT_ASC])->one();
        $this->assertNotNull($revision);
        Clock::nextSecond();
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        RequestEnd::reach();

        $draft = $test->getVariantEntry();
        $this->assertSame([$firstTitle, $firstDate], [$draft->title, $draft->postDate->getTimestamp()]);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        $this->assertSame($firstTitle, Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()?->title);
    }

    /**
     * R21-E-F4: Craft's merge gives a draft every block of the page that's newer than it, each time. One the variant
     * had removed came back at the page's next save, and on the page when the variant was published
     */
    public function testABlockTheVariantRemovedStaysRemoved(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item, 'group' => $group, 'blocks' => $blocks] = $this->testOnAPageWithAGroup();
        $add = function (Entry $entry, string $title) use ($matrix, $group): void {
            $ids = array_map(fn(Entry $b) => (string) $b->id, $entry->getFieldValue($matrix)->status(null)->all());
            $entry->setFieldValue($matrix, ['sortOrder' => [...$ids, 'new1'], 'entries' => ['new1' => $group($title, null)]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
            Clock::nextSecond();
        };
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $names = fn(Entry $owner): array => array_map('strval', array_keys($blocks($owner)));

        Clock::nextSecond();
        $add($fresh(), 'Q');
        $this->assertSame(['X', 'K', 'Q'], $names($test->getVariantEntry()), 'The page\'s new block reaches the variant');
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K']);
        $this->assertSame(['X', 'K'], $names($test->getVariantEntry()));

        // Another block, after the variant last changed the field: that one is new to it
        $add($fresh(), 'R');
        $this->assertSame(['X', 'K', 'R'], $names($test->getVariantEntry()));
        $this->assertSame(['X', 'K', 'Q', 'R'], $names($fresh()), 'The page keeps its own');

        // Nor when the plugin was switched off for a while, and the variant takes over all of the page again
        ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
        $this->assertSame(['X', 'K', 'R'], $names($test->getVariantEntry()));

        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();
        $this->assertSame(['X', 'K', 'R'], $names($fresh()), 'Published without the one it removed');
    }

    /**
     * R22-JU-1: on 1.9.0 a tab with the draft open dropped a block the page got meanwhile. Nobody removed it, but after
     * the update it counted as removed, and publishing the variant took it off the page
     */
    public function testABlockTheVariantLostBeforeTheUpdateComesBack(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'blocks' => $blocks] = $on = $this->testOnAPageWithAGroup();
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $names = fn(Entry $owner): array => array_map('strval', array_keys($blocks($owner)));
        Clock::nextSecond();
        $this->addBlock($on, $fresh(), 'Q');
        Clock::nextSecond();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K']);
        $this->assertSame(['X', 'K'], $names($test->getVariantEntry()));
        // Before Craft 5.10 the variant got a copy of the page's block, and Craft itself keeps a deleted copy deleted
        $onPage = $fresh()->getFieldValue($matrix)->status(null)->all();
        $q = array_column(array_map(fn(Entry $b) => [$b->title, $b->id], $onPage), 1, 0)['Q'];
        $copyDeleted = (new Query())->from('{{%elements}}')->where(['canonicalId' => $q])
            ->andWhere(['not', ['dateDeleted' => null]])->exists();

        $this->get110At('+1 minute');
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();
        $this->assertSame($copyDeleted ? ['X', 'K'] : ['X', 'K', 'Q'], $names($fresh()));
    }

    /**
     * R44-O-8: where there have to be blocks in a field, Craft 5.9.0 to 5.12.1 saves all of them with every save of a
     * draft, instead of merging the page's (see RequiredBlocks). What the page changed in them never reached the variant,
     * and publishing that deleted the blocks the page got during the test
     */
    public function testWhatThePageChangesInARequiredFieldReachesTheVariant(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $on;
        $this->makeRequired($page, $matrix);
        $makeOptional = $this->makeRequired($this->blocksOf($page, $matrix)[0], $inner);
        $this->giveTheVariantItsOwnBlock($on);
        $this->addBlock($on, $page, 'New');
        $this->addBlock($on, $page, 'Y4', true);
        $this->saveBlocks($page, $matrix, ['X', 'K', 'New'], ['X' => ['enabled' => false] + $group('X', null)]);
        $variant = ['X (hidden)', '- Y1 (variant)', '- Y2', '- Y3', '- Y4', 'K', 'New'];
        $this->assertSame($variant, $this->shown($test->getVariantEntry(), $on));
        // (there are none in K and New)
        $makeOptional();
        $this->publishWinner($test);
        $this->assertSame($variant, $this->shown($page, $on));
    }

    /**
     * R44-O-8: and every save of the page or its variant went on until PHP stopped it. The blocks the variant shares are
     * the page's own: as they were saved, the page was merged into the variant once more
     */
    public function testSavingAPageWithARequiredFieldEnds(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $this->testOnAPageWithAGroup();
        $this->makeRequired($page, $matrix);
        $this->assertSavesEnd($page, $test);
    }

    /**
     * R44-O-8: also where what's required is a rich text with an entry in it
     *
     * @group needs-ckeditor
     */
    public function testSavingAPageWithARequiredRichTextEnds(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $this->testOnAPageWithAGroup();
        $text = $this->giveText($this->nestedMatrix($matrix)[0]);
        $this->addToLayout($page->getType(), $text);
        $write = function (string $words, string $title) use ($page, $text): void {
            $html = "<p>{$words}</p>" . $this->newInText($page, $text, $title);
            $this->saveAs($page, ['fieldValues' => [$text->handle => $html]]);
            RequestEnd::reach();
            Clock::nextSecond();
        };
        $write('Text', 'C1');
        $this->makeRequired($page, $text->handle);
        $this->assertSavesEnd($page, $test);
        $write('Later', 'C2');
        $this->assertSame('Later: C2', $this->textOf($test->getVariantEntry(), $text));
    }

    private function assertSavesEnd(Entry $page, Test $test): void
    {
        $merges = 0;
        $count = function () use (&$merges): void {
            if (++$merges > 20) {
                throw new \RuntimeException('Merged again and again');
            }
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_MERGE_CANONICAL_CHANGES, $count);
        $this->undo[] = fn() => Event::off(Elements::class, Elements::EVENT_BEFORE_MERGE_CANONICAL_CHANGES, $count);
        foreach (['the page' => $page, 'the variant' => $test->getVariantEntry()] as $which => $entry) {
            $merges = 0;
            $this->saveAs($entry, ['title' => 'Later']);
            RequestEnd::reach();
            $this->assertLessThan(5, $merges, $which);
        }
    }

    /**
     * R44-O-8: and up to 5.9.22, the blocks had the variant's order on the page, too
     */
    public function testTheVariantsOrderInARequiredFieldStaysOutOfThePage(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $this->testOnAPageWithAGroup();
        $this->makeRequired($page, $matrix);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['K', 'X']);
        $this->saveAs($test->getVariantEntry(), ['title' => 'Later, in the variant']);
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
        $this->saveAs(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one(), ['title' => 'Later']);
        $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix));
        $this->assertSame(['K', 'X'], $this->blockTitles($test->getVariantEntry(), $matrix));
    }

    /**
     * R44-O-8: there still have to be blocks in it whenever Craft looks, in every language, and also after a save of the
     * variant that failed
     */
    public function testARequiredFieldStaysRequired(): void
    {
        $this->useLanguages(2);
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $this->testOnAPageWithAGroup();
        $this->makeRequired($page, $matrix);
        $layoutElement = $page->getFieldLayout()->getFieldByHandle($matrix)->layoutElement;
        $draft = $test->getVariantEntry();
        $elements = Craft::$app->getElements();
        $isRequired = [];
        $look = function (Event $event) use ($draft, $layoutElement, &$isRequired): void {
            if ($event->sender->id === $draft->id) {
                $isRequired[] = $layoutElement->required;
            }
        };
        Event::on(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $look);
        $this->undo[] = fn() => Event::off(Entry::class, Entry::EVENT_BEFORE_VALIDATE, $look);
        // (in the other language, Craft only looks at what was changed there)
        $other = Entry::find()->draftId($draft->draftId)->siteId(['not', $draft->siteId])->status(null)->one();
        $this->recordAsChanged($other, $matrix);
        $this->assertTrue($elements->saveElement($draft, crossSiteValidate: true), json_encode($draft->getErrors()));
        $this->assertSame([true, true], $isRequired);
        $this->assertTrue($layoutElement->required);

        $fail = fn() => throw new \RuntimeException('Not saved');
        Event::on(Entry::class, Entry::EVENT_AFTER_SAVE, $fail);
        try {
            $elements->saveElement($draft);
            $this->fail('Saving should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('Not saved', $e->getMessage());
        } finally {
            Event::off(Entry::class, Entry::EVENT_AFTER_SAVE, $fail);
        }
        $page->setFieldValue($matrix, []);
        $page->setScenario(Entry::SCENARIO_LIVE);
        $this->assertFalse($elements->saveElement($page));
        $this->assertArrayHasKey($matrix, $page->getErrors());
    }

    /**
     * R23-E-F1: an edited block is posted with its title and status, changed or not. An open form showed a block again
     * that was disabled on the page meanwhile, and publishing the variant did so on the page
     */
    public function testAnOpenVariantFormKeepsABlocksNewerTitleAndStatus(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $opened = json_decode(OpenDraftForm::opened($test->getVariantEntry()), true);
        $uids = array_column(array_map(
            fn(Entry $b) => [$b->title, $b->uid],
            $test->getVariantEntry()->getFieldValue($matrix)->status(null)->all()
        ), 1, 0);
        // What the open form posts, saved as the entry editor does
        $save = function (array $blocks) use ($test, $matrix, $opened): array {
            $draft = $test->getVariantEntry();
            $sortOrder = array_map(fn(Entry $b) => $b->uid, $draft->getFieldValue($matrix)->status(null)->all());
            $params = ['fields' => [$matrix => ['sortOrder' => $sortOrder, 'entries' => $blocks]]];
            $params = OpenDraftForm::withNewBlocks($params, $opened, $draft);
            $draft->setFieldValue($matrix, $params['fields'][$matrix]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            Clock::nextSecond();

            return $params['fields'][$matrix]['entries'];
        };
        $state = fn(Entry $owner) => array_column(array_map(
            fn(Entry $b) => [$b->uid, [$b->title, $b->enabled]],
            $owner->getFieldValue($matrix)->status(null)->all()
        ), 1);
        $k = ['uid:' . $uids['K'] => $group('K in the variant', null)];
        $save($k);

        // The page hides K and renames X, which the variant has never edited
        $this->saveBlocks($fresh(), $matrix, ['X', 'K'], [
            'K' => ['enabled' => ''] + $group('K', null),
            'X' => $group('X on the page', null),
        ]);
        $this->assertSame([['X on the page', true], ['K in the variant', false]], $state($test->getVariantEntry()));

        $sent = $save([
            'uid:' . $uids['K'] => $group('K again', null),
            'uid:' . $uids['X'] => $group('X', null),
        ]);
        $this->assertSame(['K again', ''], [$sent['uid:' . $uids['K']]['title'], $sent['uid:' . $uids['K']]['enabled']]);
        $this->assertSame([['X on the page', true], ['K again', false]], $state($test->getVariantEntry()));

        // Hidden and shown again in the same form: its own choice
        $save(['uid:' . $uids['X'] => ['enabled' => ''] + $group('X', null)]);
        $this->assertFalse($state($test->getVariantEntry())[0][1]);
        $save(['uid:' . $uids['X'] => $group('X', null)]);
        $this->assertSame(['X on the page', true], $state($test->getVariantEntry())[0]);

        $this->publishWinner($test);
        $this->assertSame([['X on the page', true], ['K again', false]], $state($fresh()));
    }

    /**
     * R24-R-1: a block the variant made itself, hidden and shown again (or renamed and back) in one tab stayed hidden
     */
    public function testAnOpenVariantFormSavesWhatItShowsOfTheVariantsOwnBlock(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup();
        $draft = $test->getVariantEntry();
        $ids = array_map(fn(Entry $b) => (string) $b->id, $draft->getFieldValue($matrix)->status(null)->all());
        $draft->setFieldValue($matrix, ['sortOrder' => [...$ids, 'new1'], 'entries' => ['new1' => $group('Mine', null)]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        Clock::nextSecond();
        $opened = json_decode(OpenDraftForm::opened($test->getVariantEntry()), true);

        // A block of the variant's own, and one of the page's: changed and changed back in one tab
        foreach (['Mine' => 2, 'K' => 1] as $title => $position) {
            $steps = [['enabled' => ''] + $group($title, null), $group($title, null), $group("{$title}, longer", null), $group($title, null)];
            $saved = [];
            foreach ($steps as $posted) {
                $draft = $test->getVariantEntry();
                $blocks = $draft->getFieldValue($matrix)->status(null)->all();
                $params = OpenDraftForm::withNewBlocks(['fields' => [$matrix => [
                    'sortOrder' => array_map(fn(Entry $b) => $b->uid, $blocks),
                    'entries' => ['uid:' . $blocks[$position]->uid => $posted],
                ]]], $opened, $draft);
                $draft->setFieldValue($matrix, $params['fields'][$matrix]);
                $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
                Clock::nextSecond();
                $block = $test->getVariantEntry()->getFieldValue($matrix)->status(null)->all()[$position];
                $saved[] = [$block->title, $block->enabled];
            }
            $this->assertSame([[$title, false], [$title, true], ["{$title}, longer", true], [$title, true]], $saved);
        }

        $this->publishWinner($test);
        $live = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()->getFieldValue($matrix)->status(null)->all();
        $this->assertSame([['X', true], ['K', true], ['Mine', true]], array_map(fn(Entry $b) => [$b->title, $b->enabled], $live));
    }

    /**
     * R47-C-5: Preview has a form of its own, and that didn't say what it had. Whatever someone changed there undid what
     * the page had got since it opened: the page's new name at once, and a new block along with any change to the list
     *
     * @group needs-slideouts
     */
    public function testWhatThePageGetsWhilePreviewIsOpenStays(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testWithSlideouts();
        $see = fn(Entry $entry): array => [$entry->title, $this->blockTitles($entry, $matrix)];
        $variant = $test->getVariantEntry();
        [$name, $blocks] = $see($variant);
        $form = EntryForm::ofPreview($variant, $this->admin);
        $uids = $form->blocks($matrix);

        $ids = array_map(fn(Entry $block) => (string) $block->id, $this->blocksOf($page, $matrix));
        $list = ['sortOrder' => [...$ids, 'new1'], 'entries' => ['new1' => $group('New', null)]];
        $this->saveAs($page, ['title' => "{$name}, new", 'fieldValues' => [$matrix => $list]]);
        RequestEnd::reach();
        Clock::nextSecond();
        $this->assertSame(["{$name}, new", [...$blocks, 'New']], $see($test->getVariantEntry()));

        // Someone removes the last block there. Its form has the old name, and nothing of the new block
        $form->type(null, [$matrix => ['sortOrder' => [$uids[$blocks[0]]], 'entries' => []]]);
        $this->assertSame(["{$name}, new", [$blocks[0], 'New']], $see($test->getVariantEntry()));
        $form->type('Typed in Preview');
        $expected = ['Typed in Preview', [$blocks[0], 'New']];
        $this->assertSame($expected, $see($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame($expected, $see(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()));
        // (what tells that form from the editor's own)
        $script = (string) file_get_contents(Craft::getAlias('@app/web/assets/cp/dist/cp.js'));
        $this->assertStringContainsString('"' . OpenDraftForm::PREVIEW_CONTAINER . '"', $script);
    }

    /**
     * R23-E-F2, F3: the page switched off (one site posts `enabled`), and the draft's name once the test has ended
     */
    public function testAnOpenVariantFormLeavesThePagesStatusAndTheDraftsName(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $opened = json_decode(OpenDraftForm::opened($draft), true);
        $posted = ['enabled' => '1', 'draftName' => $draft->draftName, 'notes' => $draft->draftNotes];
        $this->assertSame($posted, OpenDraftForm::withoutStaleValues($posted, $opened, $draft), 'Nothing changed');

        Clock::nextSecond();
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $page->enabled = false;
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_CONTROL));
        $draft = Entry::find()->draftId($draft->draftId)->siteId($page->siteId)->status(null)->one();
        $this->assertFalse($draft->enabled);
        $this->assertStringContainsString('(ended)', $draft->draftName);
        $params = OpenDraftForm::withoutStaleValues($posted, $opened, $draft);
        $this->assertSame(['', $draft->draftName, (string) $draft->draftNotes], array_values($params));
        $off = ['enabled' => ''];
        $this->assertSame($off, OpenDraftForm::withoutStaleValues($off, $opened, $draft), 'Switched off in the form');
    }

    /**
     * R23-E-F4: a draft's form that was open before the draft became a variant had nothing to compare with
     */
    public function testEveryDraftsFormSaysWhatItHad(): void
    {
        $page = $this->makePage();
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id);
        $this->assertStringContainsString('name="' . OpenDraftForm::PARAM . '"', OpenDraftForm::inputFor($draft));
        $this->assertSame('', OpenDraftForm::inputFor($page));
    }

    /**
     * R23-R-F1: the same for a list of blocks inside a Content Block field
     */
    public function testAnOpenVariantFormKeepsNewBlocksInAContentBlock(): void
    {
        if (!class_exists('craft\\fields\\ContentBlock')) {
            $this->assertTrue(version_compare(Craft::$app->getVersion(), '5.8.0', '<'), 'Craft has them from 5.8');

            return;
        }
        [$page] = $this->makeVersionedPage(true);
        $panel = $list = $type = null;
        foreach ($page->getFieldLayout()->getCustomFields() as $field) {
            foreach ($field instanceof \craft\fields\ContentBlock ? $field->getFieldLayout()->getCustomFields() : [] as $inner) {
                if ($inner instanceof \craft\fields\Matrix && $inner->getEntryTypes()[0]->hasTitleField) {
                    [$panel, $list, $type] = [$field->handle, $inner->handle, $inner->getEntryTypes()[0]->handle];
                }
            }
        }
        if ($panel === null) {
            $this->markTestSkipped('Needs a Content Block field with a Matrix field (the CI site\'s Panel)');
        }
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $uids = fn(Entry $owner) => array_column(array_map(
            fn(Entry $b) => [$b->title, $b->uid],
            $owner->getFieldValue($panel)->getFieldValue($list)->status(null)->all()
        ), 1, 0);
        $save = function (Entry $entry, array $sortOrder, array $new) use ($panel, $list, $type): void {
            $entries = array_map(fn($title) => ['type' => $type, 'enabled' => true, 'title' => $title, 'fields' => []], $new);
            $entry->setFieldValue($panel, ['fields' => [$list => ['sortOrder' => $sortOrder, 'entries' => $entries]]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
            Clock::nextSecond();
        };
        $ids = fn(Entry $owner) => array_map(
            fn(Entry $b) => (string) $b->id,
            $owner->getFieldValue($panel)->getFieldValue($list)->status(null)->all()
        );
        $save($fresh(), ['new1', 'new2'], ['new1' => 'A', 'new2' => 'B']);
        $test = $this->createTest($fresh(), Test::STATUS_RUNNING);
        Clock::nextSecond();

        $opened = json_decode(OpenDraftForm::opened($test->getVariantEntry()), true);
        $before = $uids($test->getVariantEntry());
        $this->assertSame(['A', 'B'], array_keys($before));
        $page = $fresh();
        $save($page, [...$ids($page), 'new1'], ['new1' => 'Q']);
        $draft = $test->getVariantEntry();
        $this->assertSame(['A', 'B', 'Q'], array_keys($uids($draft)), 'The page\'s new block reaches the variant');

        // The tab from before deletes B
        $posted = ['fields' => [$panel => ['fields' => [$list => ['sortOrder' => [$before['A']]]]]]];
        $kept = OpenDraftForm::withNewBlocks($posted, $opened, $draft);
        $this->assertSame([$before['A'], $uids($draft)['Q']], $kept['fields'][$panel]['fields'][$list]['sortOrder']);
        $draft->setFieldValue($panel, $kept['fields'][$panel]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        Clock::nextSecond();
        $this->publishWinner($test);
        $this->assertSame(['A', 'Q'], array_keys($uids($fresh())));
    }

    /**
     * R23-H3: an ended test's draft applied with Craft's own button. The results said it was deleted and that everyone
     * saw the original
     */
    public function testApplyingAnEndedTestsDraftInTheEntryEditorIsPublishingIt(): void
    {
        $page = $this->makePage();
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $draft->title = 'Applied by hand';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertFalse($test->wasVariantPublished());

        Craft::$app->getDrafts()->applyDraft($test->getVariantEntry());
        $this->assertSame('Applied by hand', Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one()?->title);
        $this->assertTrue($test->wasVariantPublished());
        $this->assertNull(ABTestCraft::getInstance()->tests->getTestById((int) $test->id)->getFirstVariant()->draftId);

        // Another draft of the page isn't the variant
        $other = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id);
        Craft::$app->getDrafts()->applyDraft($other);
        $published = array_filter(
            ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
            fn(Activity $item) => $item->type === Activity::TYPE_VARIANT_PUBLISHED
        );
        $this->assertCount(1, $published);
    }

    /**
     * R22-R-1: a variant draft open in a tab while the page gets blocks. Adding, removing or moving a block in that tab
     * posts the whole list of blocks without the new ones: they left the variant, and publishing it deleted them from
     * the page without a word
     */
    public function testAnOpenVariantFormKeepsBlocksThePageGotSince(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item, 'blocks' => $blocks] = $on;
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $uids = fn(Entry $owner, string $field) => array_column(array_map(
            fn(Entry $b) => [$b->title, $b->uid],
            $owner->getFieldValue($field)->status(null)->all()
        ), 1, 0);
        $draft = $test->getVariantEntry();
        $opened = json_decode(OpenDraftForm::opened($draft), true);
        $top = $uids($draft, $matrix);
        $in = $uids($draft->getFieldValue($matrix)->status(null)->one(), $inner);
        $post = fn(mixed $value) => ['fields' => [$matrix => $value]];
        $whole = $post(['sortOrder' => array_values($top)]);
        $this->assertSame($whole, OpenDraftForm::withNewBlocks($whole, $opened, $draft), 'Nothing new');

        Clock::nextSecond();
        $this->addBlock($on, $fresh(), 'Q');
        $this->addBlock($on, $fresh(), 'Z', true);
        $draft = $test->getVariantEntry();
        $q = $uids($draft, $matrix)['Q'];
        $z = $uids($draft->getFieldValue($matrix)->status(null)->one(), $inner)['Z'];
        $list = fn(mixed $value) => OpenDraftForm::withNewBlocks($post($value), $opened, $draft)['fields'][$matrix];

        $this->assertSame([$top['X'], $top['K'], $q], $list(['sortOrder' => [$top['X'], $top['K']]])['sortOrder']);
        $this->assertSame([$top['K'], $q, $top['X']], $list(['sortOrder' => [$top['K'], $top['X']]])['sortOrder']);
        $this->assertSame([$q], $list('')['sortOrder'], 'Every block removed');
        $this->assertSame(['entries' => []], $list(['entries' => []]), 'No list, nothing to add to it');
        $known = json_decode(OpenDraftForm::opened($draft), true);
        $without = $post(['sortOrder' => [$top['X'], $top['K']]]);
        $this->assertSame($without, OpenDraftForm::withNewBlocks($without, $known, $draft), 'Removed by someone who saw it');

        // The open form changes group X's own blocks and drops K
        $value = $list(['sortOrder' => [$top['X']], 'entries' => ['uid:' . $top['X'] => $group('X', [
            'sortOrder' => [$in['Y2'], $in['Y1']],
        ])]]);
        $this->assertSame([$in['Y2'], $z, $in['Y1']], $value['entries']['uid:' . $top['X']]['fields'][$inner]['sortOrder']);
        $draft->setFieldValue($matrix, $value);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        Clock::nextSecond();
        $expected = ['X' => ['Y2', 'Z', 'Y1'], 'Q' => []];
        $this->assertSame($expected, $blocks($test->getVariantEntry()));

        // A block the form itself added, and then removed, isn't the page's
        $this->addBlock($on, $test->getVariantEntry(), 'Own');
        $draft = $test->getVariantEntry();
        $now = $uids($draft, $matrix);
        unset($now['Own']);
        $this->assertSame(array_values($now), $list(['sortOrder' => array_values($now)])['sortOrder']);
        $this->saveBlocks($draft, $matrix, ['X', 'Q']);

        $this->publishWinner($test);
        $this->assertSame($expected, $blocks($fresh()));
    }

    /**
     * R44-O-9: the form was opened while a block was gone from the page, which someone then reverted. It's in the
     * variant again, but not in that form: the next change to the list of blocks there took it out, and publishing the
     * variant deleted it from the page. It isn't new, only the form doesn't know it
     */
    public function testAnOpenVariantFormKeepsABlockThatCameBack(): void
    {
        foreach (["the page's own", "the variant's copy"] as $whose) {
            $on = $this->testOnAPageWithAGroup();
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on;
            $draft = $test->getVariantEntry();
            [, $k] = $this->blocksOf($draft, $matrix);
            if ($whose === "the variant's copy") {
                $copyId = ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $k->id, (int) $draft->id);
                $this->assertNotNull($copyId);
            }
            Clock::nextSecond();
            $this->saveBlocks($page, $matrix, ['X']);
            RequestEnd::reach();
            $opened = json_decode(OpenDraftForm::opened($test->getVariantEntry()), true);
            $x = $this->blocksOf($draft, $matrix)[0]->uid;
            $this->revertTo($on['revision']);

            $post = ['fields' => [$matrix => [
                'sortOrder' => [$x, 'new1'],
                'entries' => ['new1' => $group('New', null)],
            ]]];
            $draft = $test->getVariantEntry();
            $post = OpenDraftForm::withNewBlocks($post, $opened, $draft);
            $draft->setFieldValue($matrix, $post['fields'][$matrix]);
            $this->saveAs($draft, []);
            $this->assertSame(['X', 'K', 'New'], $this->blockTitles($draft, $matrix), $whose);
            $this->publishWinner($test);
            $this->assertSame(['X', 'K', 'New'], $this->blockTitles($page, $matrix), $whose);
        }
    }

    /**
     * A field can have its own blocks on each site. The form shows its site's, and another's aren't new to it
     */
    public function testAnOpenVariantFormGoesByItsOwnSitesBlocks(): void
    {
        $this->useLanguages(2);
        $on = $this->testOnAPageWithAGroup();
        ['test' => $test, 'matrix' => $matrix] = $on;
        $draft = $test->getVariantEntry();
        [$x, $k] = $this->blocksOf($draft, $matrix);
        Db::delete('{{%elements_sites}}', ['elementId' => $k->id, 'siteId' => $draft->siteId]);
        $opened = json_decode(OpenDraftForm::opened($draft), true);
        $post = ['fields' => [$matrix => ['sortOrder' => [$x->uid]]]];
        $this->assertSame($post, OpenDraftForm::withNewBlocks($post, $opened, $draft));
    }

    /**
     * R22-R-2: a block the page added inside a group the variant has its own copy of, removed from the variant, came
     * back: what settles the variant's blocks before a merge changed when the group was last merged, also after a revert
     */
    public function testABlockInAGroupTheVariantRemovedStaysRemoved(): void
    {
        foreach ([false, true] as $reverted) {
            $on = $this->testOnAPageWithAGroup();
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'blocks' => $blocks] = $on;
            $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
            $this->addBlock($on, $fresh(), 'Z', true);
            $this->assertSame(['Y1', 'Y2', 'Y3', 'Z'], $blocks($test->getVariantEntry())['X (variant)']);
            $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();

            $draft = $test->getVariantEntry();
            $ys = array_slice(array_map(
                fn(Entry $y) => (string) $y->id,
                $draft->getFieldValue($matrix)->status(null)->one()->getFieldValue($inner)->status(null)->all()
            ), 0, 3);
            $this->saveBlocks($draft, $matrix, ['X (variant)', 'K'], ['X (variant)' => $group('X (variant)', ['sortOrder' => $ys])]);
            if ($reverted) {
                $edited = $fresh();
                $edited->title = 'A mistake';
                $this->assertTrue(Craft::$app->getElements()->saveElement($edited));
                Clock::nextSecond();
                Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
                RequestEnd::reach();
                Clock::nextSecond();
            }
            $expected = ['X (variant)' => ['Y1', 'Y2', 'Y3'], 'K' => []];
            $edited = $fresh();
            $edited->title = 'Saved again';
            $this->assertTrue(Craft::$app->getElements()->saveElement($edited));
            $this->assertSame($expected, $blocks($test->getVariantEntry()), $reverted ? 'After a revert' : 'After a save');
            $this->publishWinner($test);
            $this->assertSame($expected, $blocks($fresh()));
        }
    }

    /**
     * A block inside a block is merged by itself if the page's was saved by itself, before Craft 5.12 (R43-L-6). That
     * brought back what the variant had removed from it, also on the page when the variant was published
     */
    public function testALineTheVariantRemovedStaysRemovedWhenItsBlockIsSavedByItself(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        [$field, $lineType] = $this->linesIn($on);
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)[0];
        $lines = fn(Entry $owner): array => array_map(fn(Entry $line) => $line->title, $this->blocksOf($y1($owner), $field->handle));
        // Y1 in the variant or on the page, with these new lines and no others
        $saveLines = function (Entry $owner, string $title, array $titles) use ($matrix, $inner, $group, $item, $field, $lineType): void {
            $new = [];
            foreach ($titles as $i => $name) {
                $new['new' . ($i + 1)] = ['type' => $lineType, 'enabled' => true, 'title' => $name, 'fields' => []];
            }
            $ids = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner));
            $changed = array_replace($item($title), ['fields' => [
                $field->handle => ['sortOrder' => array_keys($new), 'entries' => $new],
            ]]);
            $this->saveBlocks($owner, $matrix, ['X', 'K'], [
                'X' => $group('X', ['sortOrder' => $ids, 'entries' => [$ids[0] => $changed]]),
            ]);
        };
        $saveLines($test->getVariantEntry(), 'Y1 (variant)', []);
        $saveLines($page, 'Y1', ['Z']);
        $this->assertSame(['Z'], $lines($test->getVariantEntry()));
        $saveLines($test->getVariantEntry(), 'Y1 (variant)', []);

        $this->saveByItself($y1($page), ['slug' => 'corrected-in-its-own-tab']);
        $variants = $y1($test->getVariantEntry());
        $this->assertSame(['Y1 (variant)', 'corrected-in-its-own-tab'], [$variants->title, $variants->slug]);
        $this->assertSame([], $lines($test->getVariantEntry()));
        Clock::nextSecond();
        $this->publishWinner($test);
        $this->assertSame([], $lines($page));
    }

    /** @return array<string, array{0: string[]}> What the page is saved with after it got the lines */
    public static function savesAfterTheLines(): array
    {
        return ['removed right away' => [[]], 'removed after another save of the page' => [['Saved again']]];
    }

    /**
     * And a line that got into the variant that way: the variant's editor removed it in the block's slideout, and the
     * page's next save brought it back (Craft 5.9.13 to 5.11). It did so on more versions, and each time, if the group
     * had been merged in a later second than the page's had changed in: the block in it is merged by itself then
     * (R50-K-1)
     *
     * @group needs-slideouts
     * @dataProvider savesAfterTheLines
     * @param string[] $saves
     */
    public function testALineRemovedInItsBlocksSlideoutStaysRemoved(array $saves): void
    {
        $on = $this->testWithSlideouts();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner] = $on;
        [$field, $lineType] = $this->linesIn($on);
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)[0];
        $editInVariant = function (string $title, callable $edit) use ($test, $matrix, $inner): void {
            $form = EntryForm::of($test->getVariantEntry(), $this->admin);
            $x = $form->open($matrix, 'X');
            $edit($x->open($inner, $title))->save();
            $x->save();
            $form->save();
        };
        $editInVariant('Y1', fn(Slideout $slideout) => $slideout->type('Y1 (variant)'));
        $block = $y1($page);
        $block->setFieldValue($field->handle, ['sortOrder' => ['new1', 'new2'], 'entries' => [
            'new1' => ['type' => $lineType, 'enabled' => true, 'title' => 'Z1', 'fields' => []],
            'new2' => ['type' => $lineType, 'enabled' => true, 'title' => 'Z2', 'fields' => []],
        ]]);
        $this->saveByItself($block, []);
        $savePage = function (string $title) use ($page, $test, $y1, $field): array {
            Clock::nextSecond();
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->saveAs($page, ['title' => $title]);
            RequestEnd::reach();
            $this->assertSame($title, $test->getVariantEntry()->title);

            return $this->blockTitles($y1($test->getVariantEntry()), $field->handle);
        };
        array_map($savePage, $saves);
        $this->assertSame(['Z1', 'Z2'], $this->blockTitles($y1($test->getVariantEntry()), $field->handle));
        Clock::nextSecond();
        $editInVariant('Y1 (variant)', fn(Slideout $slideout) => $slideout->remove($field->handle, 'Z1'));

        $this->assertSame(['Z2'], $savePage('Changed'));
        $this->assertSame(['Z2'], $savePage('Changed again'));
        $this->publishWinner($test);
        $this->assertSame(['Z2'], $this->blockTitles($y1($page), $field->handle));
    }

    /**
     * R44-O-14: a block that a script puts into a group of the page by itself, as an import can. Before Craft 5.12 that
     * didn't touch the group either: a variant with its own copy of it never got the block, and publishing the variant
     * took it off the page
     */
    public function testABlockAddedToAGroupByItselfReachesTheVariant(): void
    {
        $on = $this->testWithItsOwnGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'groupIn' => $groupIn] = $on;
        $this->addByItself($groupIn($page), $inner, $this->nestedMatrix($matrix)[2], 'Y4');

        $expected = ['Y1 (variant)', 'Y2', 'Y3', 'Y4'];
        $this->assertSame($expected, $this->blockTitles($groupIn($test->getVariantEntry()), $inner));
        $this->publishWinner($test);
        $this->assertSame($expected, $this->blockTitles($groupIn($page), $inner));
    }

    /** @return array<string, array{bool}> */
    public static function groupsOfVariants(): array
    {
        return ['a copy of the page\'s' => [true], 'one that has lost its link with it (R44-E-1)' => [false]];
    }

    /**
     * And one that's further in: the variant has its own copy of what it's in, and a group of its own around that
     *
     * @dataProvider groupsOfVariants
     */
    public function testALineAddedToABlockInAGroupByItselfReachesTheVariant(bool $isLinked): void
    {
        $on = $this->testWithItsOwnGroup();
        ['page' => $page, 'test' => $test, 'inner' => $inner, 'groupIn' => $groupIn] = $on;
        [$field, $lineType] = $this->linesIn($on);
        if (!$isLinked) {
            $ownId = (int) $groupIn($test->getVariantEntry())->id;
            Db::update('{{%elements}}', ['canonicalId' => null, 'dateLastMerged' => null], ['id' => $ownId], [], false);
        }
        $y1 = fn(Entry $owner): Entry => $this->blocksOf($groupIn($owner), $inner)[0];
        $this->addByItself($y1($page), $field->handle, $lineType, 'Z');

        $this->assertSame(['Z'], $this->blockTitles($y1($test->getVariantEntry()), $field->handle));
        $this->publishWinner($test);
        $this->assertSame('Y1 (variant)', $y1($page)->title);
        $this->assertSame(['Z'], $this->blockTitles($y1($page), $field->handle));
    }

    /**
     * And one that's deleted by itself: a variant kept its own copy of it, which nobody had changed, and publishing the
     * variant put it back on the page. No version of Craft touches the group then
     */
    public function testABlockDeletedFromAGroupByItselfIsGoneFromTheVariantToo(): void
    {
        ['page' => $page, 'test' => $test, 'inner' => $inner, 'groupIn' => $groupIn] = $this->testWithItsOwnGroup();
        $y2 = $this->blocksOf($groupIn($page), $inner)[1];
        $ownId = (int) $groupIn($test->getVariantEntry())->id;
        $this->assertNotNull(ABTestCraft::getInstance()->variantBlocks->giveCopy((int) $y2->id, $ownId));
        // (once the variant's group is saved in its slideout, Craft has forgotten when it was merged)
        Db::update('{{%elements}}', ['dateLastMerged' => null], ['id' => $ownId], [], false);
        $this->assertSame(['Y1 (variant)', 'Y2', 'Y3'], $this->blockTitles($groupIn($test->getVariantEntry()), $inner));
        Clock::nextSecond();
        $this->assertTrue(Craft::$app->getElements()->deleteElement($y2));
        RequestEnd::reach();

        $this->assertSame(['Y1 (variant)', 'Y3'], $this->blockTitles($groupIn($test->getVariantEntry()), $inner));
        $this->publishWinner($test);
        $this->assertSame(['Y1 (variant)', 'Y3'], $this->blockTitles($groupIn($page), $inner));
    }

    /**
     * A variant that gets its own copy of a group after a block inside was saved by itself has the change already. It
     * isn't taken to be behind the page
     */
    public function testACopyMadeAfterAChangeInsideTheGroupIsntBehind(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group] = $this->testOnAPageWithAGroup();
        $y2 = $this->blocksOf($this->blocksOf($page, $matrix)[0], $inner)[1];
        $this->saveByItself($y2, ['title' => 'Y2 (corrected)']);
        Clock::nextSecond();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $own = $this->blocksOf($test->getVariantEntry(), $matrix)[0];
        $this->assertSame(['X (variant)', 'Y2 (corrected)'], [$own->title, $this->blocksOf($own, $inner)[1]->title]);
        $this->assertFalse(ABTestCraft::getInstance()->variantDrafts->isAnyBehind((int) $page->id));
        // (once it's saved in its slideout, Craft has forgotten when it was merged)
        Db::update('{{%elements}}', ['dateLastMerged' => null], ['id' => $own->id], [], false);
        $this->assertFalse(ABTestCraft::getInstance()->variantDrafts->isAnyBehind((int) $page->id));
    }

    /**
     * R22-R-3: Craft merges the page into an ended test's draft itself when someone opens it. A removed block came back
     */
    public function testABlockTheVariantRemovedStaysRemovedWhenTheEndedTestsDraftIsOpened(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'blocks' => $blocks] = $on;
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        Clock::nextSecond();
        $this->addBlock($on, $fresh(), 'Q');
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $edited = $fresh();
        $edited->title = 'Saved after the test';
        $this->assertTrue(Craft::$app->getElements()->saveElement($edited));
        Clock::nextSecond();

        Craft::$app->getElements()->mergeCanonicalChanges($test->getVariantEntry());
        $this->assertSame('Saved after the test', $test->getVariantEntry()->title);
        $this->assertSame(['X', 'K'], array_map('strval', array_keys($blocks($test->getVariantEntry()))));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();
        $this->assertSame(['X', 'K'], array_map('strval', array_keys($blocks($fresh()))));
    }

    /**
     * R19-R4: a group on the page edited in its own editor, its title and a block inside it: the block inside asked
     * for the merge before Craft asked to record the new title, so the title never reached the variant, and
     * publishing put the old one back
     */
    public function testAPagesBlockEditedInItsOwnEditorReachesTheVariant(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'item' => $item, 'group' => $group, 'blocks' => $blocks] = $this->testOnAPageWithAGroup();
        $titles = fn(Entry $owner) => array_column(array_map(
            fn(Entry $y) => [$y->title, (string) $y->id],
            $owner->getFieldValue($matrix)->status(null)->one()->getFieldValue($inner)->status(null)->all()
        ), 1, 0);
        $draft = $test->getVariantEntry();
        $y = $titles($draft);
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['X' => $group('X', [
            'sortOrder' => array_values($y), 'entries' => [$y['Y1'] => $item('Y1 (variant)')],
        ])]);

        $x = $page->getFieldValue($matrix)->status(null)->one();
        $provisional = Craft::$app->getDrafts()->createDraft($x, (int) $this->admin->id, null, null, [], true);
        $provisional->title = 'X, new price';
        $ys = array_map(fn(Entry $b) => (string) $b->id, $provisional->getFieldValue($inner)->status(null)->all());
        $provisional->setFieldValue($inner, ['sortOrder' => [$ys[0], $ys[1]], 'entries' => []]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($provisional), json_encode($provisional->getErrors()));
        Craft::$app->getDrafts()->applyDraft($provisional);
        // (the request ends in a later second than the save)
        sleep(2);
        RequestEnd::reach();

        $this->assertSame(['X, new price' => ['Y1 (variant)', 'Y2'], 'K' => []], $blocks($test->getVariantEntry()));
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();
        $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame(['X, new price' => ['Y1 (variant)', 'Y2'], 'K' => []], $blocks($published));
    }

    /**
     * R19-V1: publishing a group the page had removed left its old blocks in no page, and Craft's clean-up (no month's
     * wait) deleted them, and with them the copies in every older revision
     */
    public function testCraftsCleanUpLeavesTheRevisionsOfAPublishedGroup(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'revision' => $revision, 'group' => $group, 'blocks' => $blocks] = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $this->saveBlocks($page, $matrix, ['K']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        RequestEnd::reach();

        // (Craft 5.0 has no such clean-up, nor the setting that keeps it quiet)
        $gc = Craft::$app->getGc();
        if (property_exists($gc, 'silent')) {
            $gc->silent = true;
        }
        if (method_exists($gc, 'deleteOrphanedNestedElements')) {
            $gc->deleteOrphanedNestedElements(Entry::class, \craft\db\Table::ENTRIES);
        }

        $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $this->assertSame(['X (variant)' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($published));
        $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
        $this->assertSame(['X' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($revision));
    }

    /**
     * R19-V4: two variants kept the group the page removed, and both were published: the group had every block twice.
     * Nor does a block the second variant had removed come back.
     */
    public function testPublishingBothVariantsDoesntDoubleAKeptGroupsBlocks(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'blocks' => $blocks] = $this->testOnAPageWithAGroup(2);
        [$a, $b] = $test->getVariantKeys();
        $this->saveBlocks($test->getVariantEntry($a), $matrix, ['X', 'K'], ['X' => $group('X (A)', null)]);
        $draft = $test->getVariantEntry($b);
        $ys = $draft->getFieldValue($matrix)->status(null)->one()->getFieldValue($inner)->status(null)->all();
        $this->saveBlocks($draft, $matrix, ['X', 'K'], ['X' => $group('X (B)', [
            'sortOrder' => [(string) $ys[1]->id, (string) $ys[2]->id], 'entries' => [],
        ])]);
        $this->saveBlocks($page, $matrix, ['K']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $a));
        $onPage = fn() => $blocks(Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one());

        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test, null, $a));
        RequestEnd::reach();
        $this->assertSame(['X (A)' => ['Y1', 'Y2', 'Y3'], 'K' => []], $onPage());
        $this->assertSame(['X (B)' => ['Y2', 'Y3'], 'K' => []], $blocks($test->getVariantEntry($b)));
        Clock::nextSecond();
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test, null, $b));
        RequestEnd::reach();
        $this->assertSame(['X (B)' => ['Y2', 'Y3'], 'K' => []], $onPage());
    }

    /**
     * R19-V5: after the test, the variant's draft (a regular draft now) lost what's in its group when the page removed
     * the group: for good a month later, where the page keeps no revisions
     */
    public function testAnEndedTestsDraftKeepsItsGroupsBlocks(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group, 'blocks' => $blocks] = $this->testOnAPageWithAGroup();
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['X' => $group('X (variant)', null)]);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_CONTROL));
        $page->title = 'Page, new title';
        $this->saveBlocks($page, $matrix, ['K']);
        $draft = $test->getVariantEntry();
        $this->assertSame(['X (variant)' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($draft));
        $this->assertNotSame('Page, new title', $draft->title, "The page's changes aren't merged into it");
    }

    /**
     * R19-V2: an entry in a rich text field that the page removed, and the variant's own text still has, stayed
     * deleted: gone for good a month later, from the running variant and from the page once published
     *
     * @group needs-ckeditor
     */
    public function testAnEntryInTheVariantsTextStaysWhenThePageRemovesIt(): void
    {
        [$section, $type, $field, $nestedType] = $this->typeWithEntriesInText();
        if (!$nestedType->hasTitleField) {
            $this->markTestSkipped('Needs entries in text with a title');
        }
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        foreach (['publish', 'delete'] as $end) {
            $page = $this->makePageIn(new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $siteId]));
            $tags = [];
            foreach (['C1', 'C2'] as $title) {
                $nested = new Entry(['fieldId' => $field->id, 'typeId' => $nestedType->id, 'siteId' => $siteId, 'title' => $title]);
                $nested->setOwner($page);
                $nested->setPrimaryOwner($page);
                $this->assertTrue(Craft::$app->getElements()->saveElement($nested, false), json_encode($nested->getErrors()));
                $tags[] = '<craft-entry data-entry-id="' . $nested->id . '"></craft-entry>';
            }
            $page->setFieldValue($field->handle, '<p>Page</p>' . implode('', $tags));
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            Clock::nextSecond();
            $test = $this->createTest(Entry::find()->id($page->id)->siteId($siteId)->status(null)->one(), Test::STATUS_RUNNING);
            $draft = $test->getVariantEntry();
            $html = (string) $draft->getFieldValue($field->handle)->getRawContent();
            $draft->setFieldValue($field->handle, str_replace('Page', 'Variant', $html));
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            Clock::nextSecond();

            $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
            $page->setFieldValue($field->handle, '<p>Page</p>' . $tags[0]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

            // (shown entries include deleted ones, until Craft deletes those for good)
            $deleted = fn(Entry $e) => array_column($e->getFieldValue($field->handle)->getEntries()->asArray()->all(), 'dateDeleted', 'title');
            $this->assertEquals(['C1' => null, 'C2' => null], $deleted($test->getVariantEntry()));
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $end === 'publish' ? Test::VARIANT_VARIANT : Test::VARIANT_CONTROL));
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->$end($test));
            RequestEnd::reach();
            $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
            $this->assertEquals($end === 'publish' ? ['C1' => null, 'C2' => null] : ['C1' => null], $deleted($page));
            preg_match('/data-entry-id="(\d+)"/', $tags[1], $c2);
            $row = (new \craft\db\Query())->select(['n.primaryOwnerId', 'e.dateDeleted'])->from(['n' => \craft\db\Table::ENTRIES])
                ->innerJoin(['e' => \craft\db\Table::ELEMENTS], '[[e.id]] = [[n.id]]')->where(['n.id' => (int) $c2[1]])->one();
            $this->assertSame((int) $page->id, (int) $row['primaryOwnerId'], "The old one is the page's again ($end)");
            $this->assertNotNull($row['dateDeleted'], "And deleted, as the page left it ($end)");
        }
    }

    /**
     * R25-E-F1: opening Preview posts a text with entries in it, unchanged. Craft took that for the variant's own change,
     * so the page's later edits of it never arrived and publishing put the old text back
     *
     * @group needs-ckeditor
     */
    public function testTextPostedUnchangedIsntTheVariantsOwn(): void
    {
        [$section, $type, $field, $nestedType] = $this->typeWithEntriesInText();
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        $page = $this->makePageIn(new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $siteId]));
        $nested = new Entry(['fieldId' => $field->id, 'typeId' => $nestedType->id, 'siteId' => $siteId, 'title' => 'C1']);
        $nested->setOwner($page);
        $nested->setPrimaryOwner($page);
        $this->assertTrue(Craft::$app->getElements()->saveElement($nested, false));
        // As saved by a script, and as the editor and the preview post it
        $stored = fn(string $text) => "<p>{$text}</p>\n<craft-entry data-entry-id=\"{$nested->id}\"></craft-entry><p>End</p>";
        $posted = fn(string $text) => ['fields' => [$field->handle => "<p>{$text}</p><craft-entry data-entry-id=\"{$nested->id}\" "
            . "data-site-id=\"{$siteId}\" data-card-html=\"&lt;div&gt;C1&lt;/div&gt;\">&nbsp;</craft-entry><p>End</p>"]];
        $page->setFieldValue($field->handle, $stored('Call 0100'));
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        Clock::nextSecond();
        $test = $this->createTest(Entry::find()->id($page->id)->siteId($siteId)->status(null)->one(), Test::STATUS_RUNNING);
        $draft = $test->getVariantEntry();
        $opened = json_decode(OpenDraftForm::opened($draft), true);

        // (the preview's form doesn't say what it had)
        $this->assertSame(['fields' => []], OpenDraftForm::withoutUntouchedTexts($posted('Call 0100'), [], $draft));
        $typed = $posted('Call now');
        $this->assertSame($typed, OpenDraftForm::withoutUntouchedTexts($typed, $opened, $draft), 'Typed in the form');
        $removed = ['fields' => [$field->handle => '<p>Call 0100</p><p>End</p>']];
        $this->assertSame($removed, OpenDraftForm::withoutUntouchedTexts($removed, $opened, $draft), 'The entry removed');

        // The page gets a new number, with the variant's form still open
        Clock::nextSecond();
        $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
        $page->setFieldValue($field->handle, $stored('Call 0199'));
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $draft = $test->getVariantEntry();
        $this->assertStringContainsString('0199', (string) $draft->getFieldValue($field->handle)->getRawContent());
        $this->assertSame(['fields' => []], OpenDraftForm::withoutUntouchedTexts($posted('Call 0100'), $opened, $draft));

        // Changed in the variant and typed back: its own
        foreach (['Call now', 'Call 0100'] as $text) {
            $draft->setFieldValueFromRequest($field->handle, $posted($text)['fields'][$field->handle]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            $draft = $test->getVariantEntry();
            $same = $posted('Call 0100');
            $this->assertSame($same, OpenDraftForm::withoutUntouchedTexts($same, $opened, $draft), $text);
        }
    }

    /**
     * @return array{0: \craft\models\Section, 1: \craft\models\EntryType, 2: \craft\base\FieldInterface, 3: \craft\models\EntryType}
     */
    private function typeWithEntriesInText(): array
    {
        $found = null;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            foreach ($section->type === \craft\models\Section::TYPE_SINGLE ? [] : $section->getEntryTypes() as $type) {
                foreach ($type->getFieldLayout()->getCustomFields() as $field) {
                    if (is_a($field, 'craft\ckeditor\Field') && $type->hasTitleField && $field->getEntryTypes() !== []) {
                        $found ??= [$section, $type, $field, array_values($field->getEntryTypes())[0]];
                    }
                }
            }
        }
        if ($found === null) {
            $this->markTestSkipped('Needs a CKEditor field with nested entries');
        }

        return $found;
    }

    /**
     * R19-V3: as testAVariantsBlockOrderSurvivesThePagesNextSave(), for blocks in a Matrix field inside a content
     * block, which were only looked for in entries
     *
     * @group needs-sites-and-revisions
     */
    public function testAVariantsBlockOrderInAContentBlockSurvivesThePagesNextSave(): void
    {
        $sites = Craft::$app->getSites()->getAllSites();
        $found = null;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if ($section->type === \craft\models\Section::TYPE_SINGLE || count($section->getSiteIds()) < 2) {
                continue;
            }
            foreach ($section->getEntryTypes() as $type) {
                foreach ($type->getFieldLayout()->getCustomFields() as $field) {
                    if (!is_a($field, 'craft\fields\ContentBlock')) {
                        continue;
                    }
                    foreach ($field->getFieldLayout()->getCustomFields() as $inner) {
                        if (
                            $inner instanceof \craft\fields\Matrix
                            && $inner->propagationMethod === \craft\enums\PropagationMethod::All
                            && $inner->getEntryTypes()[0]->hasTitleField
                        ) {
                            $found ??= [$section, $type, $field->handle, $inner->handle, $inner->getEntryTypes()[0]->handle];
                        }
                    }
                }
            }
        }
        if (count($sites) < 2 || $found === null) {
            $this->markTestSkipped('Needs a content block with a Matrix field shared by two sites');
        }
        [$section, $type, $content, $matrix, $blockType] = $found;
        // (Craft goes through the sites in the order the database returns them)
        foreach ([$section->getSiteIds()[0], $section->getSiteIds()[count($section->getSiteIds()) - 1]] as $siteId) {
            $siteId = (int) $siteId;
            $page = $this->makePageIn(new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $siteId]));
            $block = fn(string $title) => ['type' => $blockType, 'enabled' => true, 'title' => $title, 'fields' => []];
            $page->setFieldValueFromRequest($content, ['fields' => [$matrix => ['sortOrder' => ['new1', 'new2', 'new3'], 'entries' => [
                'new1' => $block('K1'), 'new2' => $block('K2'), 'new3' => $block('K3'),
            ]]]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            Clock::nextSecond();
            $test = $this->createTest(Entry::find()->id($page->id)->siteId($siteId)->status(null)->one(), Test::STATUS_RUNNING);
            $of = fn(Entry $e) => array_column(array_map(
                fn(Entry $b) => [$b->title, (string) $b->id],
                $e->getFieldValue($content)->getFieldValue($matrix)->status(null)->all()
            ), 1, 0);

            $draft = $test->getVariantEntry();
            $ids = $of($draft);
            $draft->setFieldValueFromRequest($content, ['fields' => [$matrix => ['sortOrder' => array_values(array_reverse($ids)), 'entries' => []]]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            $this->assertSame(['K3', 'K2', 'K1'], array_map('strval', array_keys($of($test->getVariantEntry()))));
            Clock::nextSecond();

            $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
            $provisional = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, null, null, [], true);
            $ids = $of($provisional);
            $provisional->setFieldValueFromRequest($content, ['fields' => [$matrix => [
                'sortOrder' => array_values($ids),
                'entries' => [$ids['K1'] => $block('K1, typo fixed')],
            ]]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($provisional), json_encode($provisional->getErrors()));
            Craft::$app->getDrafts()->applyDraft(Entry::find()->draftId($provisional->draftId)->provisionalDrafts()->siteId($siteId)->status(null)->one());
            RequestEnd::reach();
            $this->assertSame(['K3', 'K2', 'K1, typo fixed'], array_keys($of($test->getVariantEntry())));
        }
    }

    /**
     * Craft asks twice for every row of a list whether it may be deleted. The plugin got the database ready each time
     * (four statements on MySQL), and only then saw that it was a published entry, or a draft no test uses: a list of
     * 100 entries sent 800 statements more, and took twice as long.
     */
    public function testTheRowsOfAListCostNothing(): void
    {
        $held = $this->createTest($this->makePage(), Test::STATUS_RUNNING)->getVariantEntry();
        $page = $this->makePage();
        $drafts = array_map(
            fn(int $i) => Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, "Draft $i"),
            [1, 2, 3]
        );
        $elements = Craft::$app->getElements();
        $ask = fn(array $rows) => fn() => array_map(
            fn(Entry $row) => [$elements->canDelete($row, $this->admin), $elements->canDeleteForSite($row, $this->admin)],
            $rows
        );
        $ask([$page, $held, ...$drafts])(); // (what Craft remembers for the rest of the request)

        $request = Craft::$app->getRequest();
        $isConsole = $request->getIsConsoleRequest();
        $request->setIsConsoleRequest(false);
        $variantDrafts = ABTestCraft::getInstance()->variantDrafts;
        $variantDrafts->forgetDraftTests();
        try {
            $this->assertSame([], Statements::ofThePlugin($ask([$page, $page])), 'Published entries');
            $this->assertNotSame([], Statements::ofThePlugin($ask([$drafts[0]])), 'Which drafts are variants, once');
            $this->assertSame([], Statements::ofThePlugin($ask($drafts)), 'Drafts no test uses');
            $this->assertSame([[false, false]], $ask([$held])(), 'The variant itself is still held');
        } finally {
            $request->setIsConsoleRequest($isConsole);
            $variantDrafts->forgetDraftTests();
        }
        $this->assertNotSame([], Statements::ofThePlugin($ask($drafts)), 'A queue worker looks each time');
    }

    /**
     * Likewise a save that can't change anything for a test: a resave (`resave/entries` does every entry), a new page
     */
    public function testSavesThatArentEditsCostNothing(): void
    {
        $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        [$page] = $this->makeVersionedPage();
        $save = fn(bool $isResave) => function () use ($page, $isResave): void {
            $entry = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $entry->resaving = $isResave;
            $this->assertTrue(Craft::$app->getElements()->saveElement($entry));
        };
        $this->assertSame([], Statements::ofThePlugin($save(true)), 'A resave');
        $this->assertNotSame([], Statements::ofThePlugin($save(false)), 'An edit: the page may be in a test');
        $this->assertSame([], Statements::ofThePlugin(fn() => $this->makeVersionedPage()), 'A new page');
    }

    /**
     * R19-Q3: a browser that runs the queue does all its jobs in one request, so a test made meanwhile wasn't noticed
     */
    public function testAQueueJobNoticesATestMadeSinceTheRequestStarted(): void
    {
        $drafts = new \livehand\abtestcraft\services\VariantDraftsService();
        $memo = new \ReflectionProperty($drafts, 'variantDraftIds');
        $memo->setValue($drafts, []);
        $this->createTest($this->makePage(), Test::STATUS_RUNNING);
        $queue = Craft::$app->getQueue();
        $event = new \yii\queue\ExecEvent(['id' => 'r19', 'ttr' => 300, 'attempt' => 1]);
        $request = Craft::$app->getRequest();
        $isConsole = $request->getIsConsoleRequest();
        $request->setIsConsoleRequest(false);
        try {
            $this->assertFalse($drafts->hasDraftTests(), 'Remembered for the request');
            $queue->trigger(\yii\queue\Queue::EVENT_BEFORE_EXEC, $event);
            $this->assertTrue($drafts->hasDraftTests());
        } finally {
            $queue->trigger(\yii\queue\Queue::EVENT_AFTER_EXEC, $event);
            $request->setIsConsoleRequest($isConsole);
        }
    }

    /**
     * Two requests at the same time, with locks as a real site has them (Craft gives its test app a mutex that never
     * locks). $do gets a function for each, which does something as that request. Its second argument is what happens
     * meanwhile: when that request first has to wait for a lock, or else once it's done.
     */
    private function duringTwoRequests(callable $do): void
    {
        $testMutex = Craft::$app->getMutex();
        $otherDb = Craft::createObject(\craft\helpers\App::dbConfig());
        $as = function (\craft\db\Connection $db): \Closure {
            $mutex = new class (['mutex' => array_merge(\craft\helpers\App::dbMutexConfig(), ['db' => $db])]) extends \craft\mutex\Mutex {
                public ?\Closure $meanwhile = null;

                public function acquire($name, $timeout = 0): bool
                {
                    if (parent::acquire($name)) {
                        return true;
                    }
                    if ($timeout > 0) {
                        $this->runMeanwhile();
                    }

                    return parent::acquire($name, $timeout);
                }

                public function runMeanwhile(): void
                {
                    [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                    if ($meanwhile !== null) {
                        $meanwhile();
                        Craft::$app->set('mutex', $this);
                    }
                }
            };

            return function (callable $work, ?\Closure $meanwhile = null) use ($mutex): mixed {
                Craft::$app->set('mutex', $mutex);
                $mutex->meanwhile = $meanwhile;
                $result = $work();
                $mutex->runMeanwhile();

                return $result;
            };
        };
        $request = Craft::$app->getRequest();
        $isConsole = $request->getIsConsoleRequest();
        $request->setIsConsoleRequest(false);
        $service = ABTestCraft::getInstance()->variantDrafts;
        $service->forgetDraftTests();
        $wait = $service->pageWaitSeconds;
        $service->pageWaitSeconds = 1;
        try {
            $do($as(Craft::$app->getDb()), $as($otherDb));
        } finally {
            $service->pageWaitSeconds = $wait;
            $service->forgetDraftTests();
            $request->setIsConsoleRequest($isConsole);
            Craft::$app->set('mutex', $testMutex);
            $otherDb->close();
        }
    }

    private function behavior(?Entry $draft): \craft\behaviors\DraftBehavior
    {
        $this->assertNotNull($draft);
        $behavior = VariantDraftsService::draftBehavior($draft);
        $this->assertNotNull($behavior);

        return $behavior;
    }
}
