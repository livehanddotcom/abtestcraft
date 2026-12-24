<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\controllers\ElementsController;
use craft\elements\Entry;
use craft\elements\User;
use craft\db\Query;
use craft\events\PluginEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\Plugins;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use livehand\abtestcraft\helpers\OpenDraftForm;
use livehand\abtestcraft\migrations\Install;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\VariantDraftsService;
use livehand\abtestcraft\tests\Support\Statements;
use livehand\abtestcraft\tests\Support\SwitchedOff;
use yii\base\ActionEvent;
use yii\base\Controller;
use yii\base\Event;
use yii\base\InlineAction;

/**
 * Same-page tests: the variant is a draft of the original page
 */
class VariantDraftsIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] Pages made for these tests (their drafts go with them) */
    private array $pageIds = [];

    private ?User $admin = null;

    protected function _before(): void
    {
        $this->admin = User::find()->admin()->status(null)->one();
        if (!$this->admin) {
            $this->markTestSkipped('Needs an admin user');
        }
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            TestRecord::deleteAll(['id' => $id]);
        }
        foreach ($this->pageIds as $id) {
            foreach (Entry::find()->draftOf($id)->site('*')->status(null)->unique()->all() as $draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
            $page = Entry::find()->id($id)->site('*')->status(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
        }
    }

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
        sleep(1);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        sleep(1);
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
        $this->assertSame(['typeId', 'parentId', 'authorIds', 'enabledForSite', 'fields'], array_keys($params));
        $this->assertSame([(string) $draft->siteId => ''], array_combine(
            array_map('strval', array_keys($params['enabledForSite'])),
            $params['enabledForSite']
        ));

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
        sleep(1);

        // The page's price is corrected after the test, and Craft cleans up
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $canonical = $first($page);
        $page->setFieldValue($matrix, ['sortOrder' => [(string) $canonical->id], 'entries' => [(string) $canonical->id => $block('Price', '$12')]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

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
        sleep(1);
        $page->title = 'A later title';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $test = $this->createTest($page, Test::STATUS_RUNNING);
        $this->assertSame('A later title', $test->getVariantEntry()->title);

        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)
            ->orderBy(['elements.id' => SORT_ASC])->all()[0] ?? null;
        $this->assertNotNull($revision);
        sleep(1);
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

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
     * to it.
     */
    public function testAGroupTheVariantEditedKeepsItsBlocksWhenThePageRemovesIt(): void
    {
        foreach (['title', 'inner block', 'added block'] as $edit) {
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
            };
            $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id, (string) $k->id], 'entries' => [(string) $x->id => $draftX]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));

            // The page removes the group
            sleep(1);
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $pk = $page->getFieldValue($matrix)->status(null)->all()[1];
            $page->setFieldValue($matrix, ['sortOrder' => [(string) $pk->id], 'entries' => []]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

            $expected = match ($edit) {
                'title' => ['X (variant)' => ['Y1', 'Y2'], 'K' => []],
                'inner block' => ['X' => ['Y1 (variant)', 'Y2'], 'K' => []],
                'added block' => ['X' => ['Y1', 'Y2', 'Added'], 'K' => []],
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
                sleep(1);
                $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
                $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
                $this->assertSame($expected, $blocks($published), 'Publishing puts the whole group on the page');
            }
        }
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
            sleep(1);
            $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
                'new1' => $group('X', ['sortOrder' => ['new1', 'new2'], 'entries' => ['new1' => $item('Y1'), 'new2' => $item('Y2')]]),
                'new2' => $group('K', null),
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
            $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($revision));
            sleep(1);
            $test = $this->createTest($page, Test::STATUS_RUNNING);

            // The variant renames the group and removes Y2 from it; the page removes the group
            $draft = $test->getVariantEntry();
            [$x, $k] = $draft->getFieldValue($matrix)->status(null)->all();
            $y1 = $x->getFieldValue($inner)->status(null)->one();
            $draft->setFieldValue($matrix, ['sortOrder' => [(string) $x->id, (string) $k->id], 'entries' => [
                (string) $x->id => $group('X (variant)', ['sortOrder' => [(string) $y1->id], 'entries' => []]),
            ]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            sleep(1);
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $pk = $page->getFieldValue($matrix)->status(null)->all()[1];
            $page->setFieldValue($matrix, ['sortOrder' => [(string) $pk->id], 'entries' => []]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

            $draftId = (int) $test->getVariantEntry()->id;
            // (entries only: a page can have blocks in other fields, a Content Block for one)
            $places = (new Query())->select(['o.sortOrder'])->from(['o' => '{{%elements_owners}}'])
                ->innerJoin(['n' => '{{%entries}}'], '[[n.id]] = [[o.elementId]]')
                ->where(['o.ownerId' => $draftId])->orderBy(['o.sortOrder' => SORT_ASC])->column();
            $this->assertSame([1, 2], array_map('intval', $places), "The kept group and the next block don't share a place ($end)");
            $this->assertSame(['X (variant)', 'K'], array_keys($blocks($test->getVariantEntry())));

            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $end === 'publish' ? Test::VARIANT_VARIANT : Test::VARIANT_CONTROL));
            sleep(1);
            $this->assertTrue($end === 'publish'
                ? ABTestCraft::getInstance()->variantDrafts->publish($test)
                : ABTestCraft::getInstance()->variantDrafts->delete($test));
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
            if ($end === 'publish') {
                $published = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
                $this->assertSame(['X (variant)' => ['Y1'], 'K' => []], $blocks($published), "Publishing puts the variant's group on the page");
            }

            $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($revision), "The revision from before the test keeps the group's blocks ($end)");
            sleep(1);
            Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
            $reverted = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2'], 'K' => []], $blocks($reverted), "Reverting brings the group back as it was ($end)");

            // R17-V1: after publishing, the reverted page's blocks inside the group were that revision's own, so the
            // page's next edit changed the revision from before the test too
            sleep(1);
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
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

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
        sleep(1);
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
        sleep(1);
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
            sleep(1);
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
        sleep(1);
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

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
        sleep(1);

        $this->duringTwoRequests(function (callable $publisher, callable $editor) use ($page, $test, $drafts, $edit): void {
            $mutex = fn() => Craft::$app->getMutex();
            $lock = "element:{$page->id}";
            // As far as Craft's Save has come by the time it asks for the lock
            $saving = Entry::find()->draftId($edit->draftId)->provisionalDrafts()->siteId($page->siteId)->status(null)->one();
            $this->assertSame($page->title, $saving->getCanonical()->title);
            $saving->getCanonical(true);

            $this->assertTrue($publisher(fn() => ABTestCraft::getInstance()->variantDrafts->publish($test)));
            $this->assertFalse($editor(fn() => $mutex()->acquire($lock)), 'Not before Craft has recorded what was published');
            $publisher(fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST));

            $editor(function () use ($mutex, $lock, $drafts, $saving): void {
                $this->assertTrue($mutex()->acquire($lock));
                $drafts->applyDraft($saving);
                $mutex()->release($lock);
                Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        sleep(1);

        $this->duringTwoRequests(function (callable $publisher, callable $editor) use ($test, $drafts, $edit): void {
            $publish = fn() => ABTestCraft::getInstance()->variantDrafts->publish($test);
            // (Craft has let go of the page's lock by now)
            $editor(fn() => $drafts->applyDraft($edit));
            $this->assertStringContainsString('Someone is saving the page right now', (string) $publisher($publish));
            $editor(fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST));

            $this->assertTrue($publisher($publish));
            $publisher(fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST));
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
        sleep(1);

        $this->duringTwoRequests(function (callable $publisher, callable $code) use ($test, $drafts, $edit): void {
            $endRequest = fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        $endRequest = fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            sleep(1);

            $this->duringTwoRequests(function (callable $one, callable $other) use ($drafts, $first, $second, $endRequest): void {
                $one(fn() => $drafts->applyDraft($first));
                sleep(1);
                $other($second, function () use ($one, $endRequest): void {
                    sleep(1);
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
        sleep(1);
        $mustWait = function () use ($page): bool {
            $lock = "abtestcraft:saved:{$page->id}";
            $isFree = Craft::$app->getMutex()->acquire($lock);

            return !($isFree && Craft::$app->getMutex()->release($lock));
        };

        $this->duringTwoRequests(function (callable $typist, callable $editor) use ($test, $drafts, $edit, $own, $mustWait): void {
            $endRequest = fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        sleep(1);

        $own = null;
        $this->duringTwoRequests(function (callable $typist, callable $editor) use ($drafts, $edit, $read, &$own): void {
            $endRequest = fn() => Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
            $readPage = $typist(function () use ($read): Entry {
                $this->startAutosave($read());

                return $read();
            });
            $editor(fn() => $drafts->applyDraft($edit), function () use ($typist, $drafts, $readPage, $endRequest, &$own): void {
                sleep(1);
                $own = $typist(fn() => $drafts->createDraft($readPage, (int) $this->admin->id));
                $typist($endRequest);
            });
            $editor($endRequest);
        });
        $this->assertSame('Saved meanwhile', $read()->title);
        sleep(1);
        $this->saveAs($own, ['postDate' => new \DateTime('2020-01-02 03:04:00')]);
        $drafts->applyDraft($own);
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

        $saved = $read();
        $this->assertSame(['Saved meanwhile', '2020'], [$saved->title, $saved->postDate->format('Y')]);
    }

    /** Craft's autosave of a draft, or the first one of a page, up to where Craft reads it */
    private function startAutosave(Entry $entry): void
    {
        Craft::$app->getRequest()->setBodyParams(array_filter([
            'elementId' => (string) $entry->getCanonicalId(),
            'draftId' => (string) $entry->draftId,
        ]));
        $action = new InlineAction('save-draft', new ElementsController('elements', Craft::$app), 'actionSaveDraft');
        Event::trigger(ElementsController::class, Controller::EVENT_BEFORE_ACTION, new ActionEvent($action));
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

        sleep(1);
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
        sleep(1);
        $page->title = 'New opening hours';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->setServeWinner($test, true));
        $this->assertSame('New opening hours', $tests->getTestById((int) $test->id)->getVariantEntry()->title, 'Shown up to date');

        // An existing draft of the page, made before its last edit
        $page = $this->makePage();
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, 'My draft');
        sleep(1);
        $page->title = 'Edited after the draft';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        $test = $this->newTest($page);
        $test->createVariantDraft = false;
        $test->getFirstVariant()->draftId = (int) $draft->draftId;
        $this->assertTrue($tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;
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
        sleep(1);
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
            sleep(1);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
     * A page with a group (X: Y1, Y2, Y3) and a block after it (K), and a running test on it
     *
     * @return array{page: Entry, test: Test, matrix: string, inner: string, revision: Entry, group: \Closure, item: \Closure, blocks: \Closure}
     */
    private function testOnAPageWithAGroup(int $variants = 1): array
    {
        [$page, $matrix] = $this->makeVersionedPage(true);
        [$groupType, $inner, $itemType] = $this->nestedMatrix($matrix);
        $item = fn(string $title) => ['type' => $itemType, 'enabled' => true, 'title' => $title, 'fields' => []];
        $group = fn(string $title, ?array $items) => ['type' => $groupType, 'enabled' => true, 'title' => $title, 'fields' => $items === null ? [] : [$inner => $items]];
        $blocks = function(Entry $owner) use ($matrix, $inner): array {
            $out = [];
            foreach ($owner->getFieldValue($matrix)->status(null)->all() as $b) {
                $out[$b->title] = array_map(fn(Entry $y) => $y->title, $b->getFieldValue($inner)->status(null)->all());
            }
            return $out;
        };
        sleep(1);
        $page->setFieldValue($matrix, ['sortOrder' => ['new1', 'new2'], 'entries' => [
            'new1' => $group('X', ['sortOrder' => ['new1', 'new2', 'new3'], 'entries' => ['new1' => $item('Y1'), 'new2' => $item('Y2'), 'new3' => $item('Y3')]]),
            'new2' => $group('K', null),
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
        sleep(1);
        $test = $this->newTest($page);
        if ($variants === 2) {
            $test->setVariants([...$test->getVariants(), new \livehand\abtestcraft\models\Variant([
                'key' => 'variant2', 'sortOrder' => 1, 'createDraft' => true, 'trafficShare' => 33,
            ])]);
        }
        $test->status = Test::STATUS_RUNNING;
        $test->startedAt = new \DateTime('-1 day');
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;
        $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();

        return compact('page', 'test', 'matrix', 'inner', 'revision', 'group', 'item', 'blocks');
    }

    /** The variant changes Y1, so it has its own X and Y1. (Blocks it hasn't changed are the page's own.) */
    private function giveTheVariantItsOwnBlock(array $on): void
    {
        ['test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'blocks' => $blocks] = $on;
        $draft = $test->getVariantEntry();
        $x = $draft->getFieldValue($matrix)->status(null)->one();
        $ys = $x->getFieldValue($inner)->status(null)->all();
        $type = $ys[0]->getType()->handle;
        $draft->setFieldValue($matrix, ['sortOrder' => array_map(fn(Entry $b) => (string) $b->id, $draft->getFieldValue($matrix)->status(null)->all()), 'entries' => [
            (string) $x->id => ['type' => $x->getType()->handle, 'enabled' => true, 'fields' => [$inner => [
                'sortOrder' => array_map(fn(Entry $y) => (string) $y->id, $ys),
                'entries' => [(string) $ys[0]->id => ['type' => $type, 'enabled' => true, 'title' => 'Y1 (variant)', 'fields' => []]],
            ]]],
        ]]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
        $this->assertSame(['Y1 (variant)', 'Y2', 'Y3'], $blocks($test->getVariantEntry())['X']);
        sleep(1);
    }

    /** Save an entry's blocks: those of $keep (by title), with the changes in $changes (title => block data) */
    private function saveBlocks(Entry $entry, string $matrix, array $keep, array $changes = []): void
    {
        $ids = [];
        foreach ($entry->getFieldValue($matrix)->status(null)->all() as $block) {
            $ids[$block->title] = (string) $block->id;
        }
        $entries = [];
        foreach ($changes as $title => $data) {
            $entries[$ids[$title]] = $data;
        }
        $entry->setFieldValue($matrix, ['sortOrder' => array_map(fn($title) => $ids[$title], $keep), 'entries' => $entries]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        sleep(1);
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
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
            $this->assertSame($seen($keys[1]), $blocks($test->getVariantEntry($keys[1])), "The other variant's group ($end)");

            // And the page's revisions still get them back once both are gone
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->delete($test, null, $keys[1]));
            $revision = Entry::find()->id($revision->id)->revisions()->siteId($page->siteId)->status(null)->one();
            $this->assertSame(['X' => ['Y1', 'Y2', 'Y3'], 'K' => []], $blocks($revision));
            Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
        $this->assertSame(['X, new title', 'K'], array_keys($blocks($test->getVariantEntry())));
        $this->assertSame(['Y1 (variant)', 'Y2', 'Y3'], $blocks($test->getVariantEntry())['X, new title'], "The variant's own changes stay");

        sleep(1);
        $y3 = $page->getFieldValue($matrix)->status(null)->one()->getFieldValue($inner)->status(null)->all()[2];
        $this->assertTrue(Craft::$app->getElements()->deleteElement($y3));
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            sleep(1);
            $before = $dates();
            $postDate = $before[0] - 86400;
            SwitchedOff::during(function () use ($tests, $pageOf, $postDate, $elements, $matrix, $how): void {
                foreach ($tests as $on) {
                    $edited = $pageOf($on);
                    $edited->postDate = new \DateTime('@' . $postDate);
                    $this->assertTrue($elements->saveElement($edited), json_encode($edited->getErrors()));
                }
                sleep(1);
                $block = $pageOf($tests[0])->getFieldValue($matrix)->status(null)->one();
                $block->title = "X, edited ($how)";
                $this->assertTrue($elements->saveElement($block), json_encode($block->getErrors()));
                Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        sleep(1);
        // (in the past: with one still to come, Blitz stumbles over the page's deletion after this test)
        $this->saveAs($page, ['expiryDate' => new \DateTime('2022-01-02 03:04:00')]);
        sleep(1);
        $this->saveAs($page, ['title' => 'A later title', 'postDate' => new \DateTime('2021-01-02 03:04:00')]);
        // (merged a moment after it was changed, as when the entry editor saves it)
        sleep(1);
        ABTestCraft::getInstance()->variantDrafts->mergeIntoVariantDrafts($page);
        $variant = fn(): array => [$test->getVariantEntry()->title, $test->getVariantEntry()->postDate->format('Y')];
        $this->assertSame(['A later title', '2020'], $variant());

        $revision = Entry::find()->revisionOf($page->id)->siteId($page->siteId)->status(null)
            ->orderBy(['elements.id' => SORT_DESC])->offset(1)->one();
        $this->assertSame([$firstTitle, '2022'], [$revision->title, $revision->expiryDate?->format('Y')]);
        sleep(1);
        SwitchedOff::during(function () use ($revision): void {
            Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            sleep(1);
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
     * R43-1: with blocks shown as cards, an editor adds one to the tested page, and corrects it later in its slideout.
     * Before Craft 5.9.7 the variant had its own copy of it by then, which became the page's: visitors saw the card
     * twice, also after the variant was published
     */
    public function testABlockAddedDuringTheTestAndCorrectedInItsSlideoutIsOnThePageOnce(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix] = $on = $this->testOnAPageWithAGroup();
        sleep(1);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
        $this->assertSame(['X', 'K (variant)'], $this->blockTitles($page, $matrix));
    }

    /**
     * R43-1: and for a block inside a block: the page's group had it twice, and publishing left an empty group
     */
    public function testABlockInAGroupTheVariantChangedIsOnThePageOnce(): void
    {
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on = $this->testOnAPageWithAGroup();
        $this->giveTheVariantItsOwnBlock($on);
        $titles = fn(Entry $owner): array => array_map(
            fn(Entry $block) => [$block->title, $this->blockTitles($block, $inner)],
            $this->blocksOf($owner, $matrix)
        );
        $x = $this->blocksOf($page, $matrix)[0];
        $ys = array_map(fn(Entry $y) => (string) $y->id, $this->blocksOf($x, $inner));
        foreach ([(int) $x->id, (int) $ys[0]] as $id) {
            $this->recordAsMoved($id, (int) $page->siteId);
        }
        $this->saveBlocks($page, $matrix, ['X', 'K'], [
            'X' => $group('X, corrected', ['sortOrder' => $ys, 'entries' => [$ys[0] => $item('Y1, corrected')]]),
        ]);

        $this->assertSame([['X, corrected', ['Y1, corrected', 'Y2', 'Y3']], ['K', []]], $titles($page));
        $variant = [['X, corrected', ['Y1 (variant)', 'Y2', 'Y3']], ['K', []]];
        $this->assertSame($variant, $titles($test->getVariantEntry()));
        $this->publishWinner($test);
        $this->assertSame($variant, $titles($page));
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
                Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            sleep(1);
            $this->publishWinner($test);
            $this->assertSame($inVariant, $titles($page), "Published ($how)");
        }
    }

    /**
     * R43-1: what 1.11.0 and earlier left behind is repaired: a block on the page twice, or (from the page's next save
     * on) gone from the variant, and from the page once that was published
     */
    public function testWhatOlderVersionsDidToAVariantsBlockIsRepaired(): void
    {
        $plugin = ABTestCraft::getInstance();
        $jobs = [];
        $catch = function (\yii\queue\PushEvent $event) use (&$jobs): void {
            if ($event->job instanceof UpdateVariantDraftsJob) {
                $jobs[$event->job->pageId] = $event->job;
                $event->handled = true;
            }
        };
        $queue = Craft::$app->getQueue();
        $queue->on(\yii\queue\Queue::EVENT_BEFORE_PUSH, $catch);
        $cases = [['twice', 'check'], ['twice', 'check, ended'], ['twice', 'publish'], ['gone', 'save'], ['gone', 'publish']];
        $pageCache = $plugin->get('pageCache');
        try {
            foreach ($cases as [$state, $when]) {
                $clears = new class extends \livehand\abtestcraft\services\PageCacheService {
                    public array $cleared = [];

                    public function clearTestPages(Test $test): void
                    {
                        $this->cleared[] = (int) $test->id;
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
                    $plugin->state->delete(VariantDraftsService::REPAIRED_KEY);
                    // (nor just switched back on: then the check itself does it, from the console at once)
                    $plugin->state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
                    $jobs = [];
                    $plugin->rules->tick();
                    $this->assertArrayHasKey((int) $page->id, $jobs);
                    $this->assertArrayNotHasKey((int) $other['page']->id, $jobs);
                    $plugin->set('pageCache', $clears);
                    $jobs[(int) $page->id]->execute($queue);
                    $plugin->set('pageCache', $pageCache);
                    // (the page showed it twice, and it wasn't saved, which is what a page cache goes by)
                    $this->assertContains((int) $test->id, $clears->cleared);
                    $this->assertSame($onPage, $titles($page));
                    $jobs = [];
                    $this->putOnPageAsOlderVersionsDid($this->blocksOf($test->getVariantEntry(), $matrix)[0], $page);
                    $plugin->rules->tick();
                    $this->assertSame([], $jobs, 'Not looked for again');
                    $plugin->variantDrafts->catchUpWithPage((int) $page->id);
                }
                if ($when !== 'publish') {
                    $this->assertSame($onPage, $titles($page), "The page ($state, $when)");
                    $this->assertSame($inVariant, $titles($test->getVariantEntry()), "The variant ($state, $when)");
                }
                sleep(1);
                if ($when === 'check, ended') {
                    $this->assertTrue($plugin->variantDrafts->publish($test));
                    Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
                } else {
                    $this->publishWinner($test);
                }
                $this->assertSame($inVariant, $titles($page), "Published ($state, $when)");
            }
        } finally {
            $plugin->set('pageCache', $pageCache);
            $queue->off(\yii\queue\Queue::EVENT_BEFORE_PUSH, $catch);
        }
    }

    /**
     * R43-1: not once someone has given the variant the block again: it would have it twice. Nor a block the page's
     * editor removed since.
     */
    public function testABlockOlderVersionsTookFromTheVariantStaysAwayWhenItWasReplaced(): void
    {
        foreach (['added to the variant', 'removed from the page'] as $since) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $on = $this->testOnAPageWithAGroup();
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
            $this->putOnPageAsOlderVersionsDid($copy, $page);
            $this->assertTrue(Craft::$app->getElements()->deleteElement($copy));
            $page = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            if ($since === 'added to the variant') {
                $this->addBlock($on, $test->getVariantEntry(), 'K again');
                $this->saveAs($page, ['title' => 'Later']);
                $this->assertSame(['X', 'K again'], $this->blockTitles($test->getVariantEntry(), $matrix));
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
            sleep(1);
            $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K'], ['K' => $group('K (variant)', null)]);
            $copy = $this->blocksOf($test->getVariantEntry(), $matrix)[1];
            $this->putOnPageAsOlderVersionsDid($copy, $page);
            // (as Craft's merge did, before 5.9.7)
            $draft = $test->getVariantEntry();
            Craft::$app->getElements()->duplicateElement($copy, [
                'canonicalId' => $copy->id,
                'primaryOwner' => $draft,
                'owner' => $draft,
                'propagating' => false,
            ]);
            $this->assertSame(['X', 'K', 'K (variant)'], $this->blockTitles($page, $matrix));
            $this->assertSame(['X', 'K (variant)', 'K (variant)'], $this->blockTitles($test->getVariantEntry(), $matrix));
            sleep(1);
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
            sleep(1);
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
        $elements = Craft::$app->getElements();
        $cases = [
            'title only' => ['X', 'K'],
            "the page's deleted" => ['X', 'K'],
            "the page's deleted, a copy left" => ['X', 'K'],
            "the variant's deleted" => ['X', 'K'],
            "the page's corrected" => ['X', 'K, corrected'],
        ];
        foreach ($cases as $edit => $expected) {
            ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'group' => $group] = $this->testOnAPageWithAGroup(2);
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
            } else {
                $takeOut($block);
                $this->recordAsChanged($own, $matrix);
                if ($edit === "the page's deleted, a copy left") {
                    // (as Craft's merge gave it one, before 5.9.7)
                    $takeOut($copy);
                    $elements->duplicateElement($copy, [
                        'canonicalId' => $copy->id,
                        'primaryOwner' => $own,
                        'owner' => $own,
                        'propagating' => false,
                    ]);
                }
                $this->assertSame(['X', 'K (variant)'], $this->blockTitles($own, $matrix));
            }

            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            $this->assertSame(['X', 'K'], $this->blockTitles($page, $matrix), "Repaired ($edit)");
            $this->assertSame($expected, $this->blockTitles($own, $matrix), "Not saved yet ($edit)");
            $this->saveEditorsDraft($own);
            $this->assertSame($expected, $this->blockTitles($page, $matrix), "Saved ($edit)");
            $this->assertSame(['X', 'K (variant)'], $this->blockTitles($variant('variant'), $matrix), $edit);
            $this->assertSame(['X'], $this->blockTitles($variant('variant2'), $matrix), "Without it ($edit)");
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
        sleep(1);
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
            'saved in the variant' => [null, true],
            // (Craft 5.8 leaves a gap when it gives the variant its copy of a new block)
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
                $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K', 'L', 'M'], [
                    'K' => $group('K (variant)', null),
                    'L' => $group('L (variant)', null),
                ]);
                $draft = $test->getVariantEntry();
                [, $k, $l] = $this->blocksOf($draft, $matrix);
                if ($since === 'both, after a gap') {
                    $key = ['elementId' => $l->id, 'ownerId' => $draft->id];
                    Db::update('{{%elements_owners}}', ['sortOrder' => 5], $key, updateTimestamp: false);
                }
                if ($state === 'damaged') {
                    foreach ([$l, $k] as $copy) {
                        $this->putOnPageAsOlderVersionsDid($copy, $page);
                        $this->assertTrue($elements->deleteElement($copy));
                    }
                    $this->assertSame(['X', 'M'], $this->blockTitles($draft, $matrix));
                }
                sleep(1);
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
                        sleep(1);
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
                sleep(1);
                $this->publishWinner($test);
                $this->assertSame($expected, $this->blockTitles($page, $matrix), "Published ($since, $state)");
            }
        }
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

        $dates = [(int) $x->id => $x->dateUpdated, (int) $page->id => $page->dateUpdated];
        $this->saveAs($ys[0], ['title' => 'Y1, corrected in its own tab']);
        foreach ($dates as $id => $date) {
            // (what it's in, as Craft before 5.12 leaves it)
            Db::update('{{%elements}}', ['dateUpdated' => Db::prepareDateForDb($date)], ['id' => $id], updateTimestamp: false);
        }
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

        $y1 = function (Entry $owner) use ($matrix, $inner, $text): array {
            $y = $this->blocksOf($this->blocksOf($owner, $matrix)[0], $inner)[0];

            return [$y->title, $y->getFieldValue($text)];
        };
        $expected = ['Y1, corrected in its own tab', 'As the variant has it'];
        $this->assertSame($expected, $y1($test->getVariantEntry()));
        sleep(1);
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
        $places = (new \craft\db\Query())->select(['o.sortOrder'])->from(['o' => \craft\db\Table::ELEMENTS_OWNERS])
            ->where(['o.ownerId' => $draft->getFieldValue($matrix)->status(null)->one()->id])
            ->orderBy(['o.sortOrder' => SORT_ASC])->column();
        $this->assertSame([1, 2, 3, 4], array_map('intval', $places));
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
        sleep(1);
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
        sleep(1);
        Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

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
            sleep(1);
        };
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        $names = fn(Entry $owner): array => array_map('strval', array_keys($blocks($owner)));

        sleep(1);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        sleep(1);
        $this->addBlock($on, $fresh(), 'Q');
        sleep(1);
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K']);
        $this->assertSame(['X', 'K'], $names($test->getVariantEntry()));
        // Before Craft 5.10 the variant got a copy of the page's block, and Craft itself keeps a deleted copy deleted
        $onPage = $fresh()->getFieldValue($matrix)->status(null)->all();
        $q = array_column(array_map(fn(Entry $b) => [$b->title, $b->id], $onPage), 1, 0)['Q'];
        $copyDeleted = (new Query())->from('{{%elements}}')->where(['canonicalId' => $q])
            ->andWhere(['not', ['dateDeleted' => null]])->exists();

        // The update came after that
        $where = ['track' => 'plugin:abtestcraft', 'name' => 'm261210_000001_orders_revenue_index'];
        $applied = (new Query())->select(['applyTime'])->from('{{%migrations}}')->where($where)->scalar();
        Db::update('{{%migrations}}', ['applyTime' => Db::prepareDateForDb(new \DateTime('+1 minute'))], $where, [], false);
        try {
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
            $this->assertSame($copyDeleted ? ['X', 'K'] : ['X', 'K', 'Q'], $names($fresh()));
        } finally {
            Db::update('{{%migrations}}', ['applyTime' => $applied], $where, [], false);
        }
    }

    /** @return Entry[] An entry's blocks as they are in the database, every one */
    private function blocksOf(Entry $owner, string $field): array
    {
        $owner = Entry::find()->id($owner->id)->siteId($owner->siteId)->status(null)
            ->drafts(null)->provisionalDrafts(null)->revisions(null)->one();

        return $owner->getFieldValue($field)->status(null)->all();
    }

    /** @return string[] */
    private function blockTitles(Entry $owner, string $field): array
    {
        return array_map(fn(Entry $block) => (string) $block->title, $this->blocksOf($owner, $field));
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

    /** What an editor changed in the entry form, saved */
    private function saveEditorsDraft(Entry $own): void
    {
        $own = Entry::find()->draftId($own->draftId)->provisionalDrafts()->siteId($own->siteId)->status(null)->one();
        Craft::$app->getDrafts()->applyDraft($own);
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
        sleep(1);
    }

    /** That a draft has changed its blocks, as the entry form records it when a card is saved or deleted */
    private function recordAsChanged(Entry $own, string $matrix): void
    {
        $field = $own->getFieldLayout()->getFieldByHandle($matrix);
        Db::upsert('{{%changedfields}}', [
            'elementId' => $own->id,
            'siteId' => $own->siteId,
            'fieldId' => $field->id,
            'layoutElementUid' => $field->layoutElement->uid,
            'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
            'propagated' => false,
        ], false, updateTimestamp: false);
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
        Db::upsert('{{%elements_owners}}', ['elementId' => $copy->id, 'ownerId' => $onPage->id, 'sortOrder' => $place]);
    }

    /** What Craft 5.5 to 5.12.5 records when a block's draft moves into the editor's draft of the page */
    private function recordAsMoved(int $blockId, int $siteId, string $when = 'now'): void
    {
        Db::upsert('{{%changedattributes}}', [
            'elementId' => $blockId,
            'siteId' => $siteId,
            'attribute' => 'primaryOwnerId',
            'dateUpdated' => Db::prepareDateForDb(new \DateTime($when)),
            'propagated' => false,
        ], updateTimestamp: false);
    }

    /** The page, or its variant, with block $title added at the end of the Matrix field (or in group X's own) */
    private function addBlock(array $on, Entry $entry, string $title, bool $inX = false): void
    {
        ['matrix' => $matrix, 'inner' => $inner, 'group' => $group, 'item' => $item] = $on;
        $ids = fn(array $blocks) => array_map(fn(Entry $b) => (string) $b->id, $blocks);
        $all = $entry->getFieldValue($matrix)->status(null)->all();
        if ($inX) {
            $x = array_values(array_filter($all, fn(Entry $b) => str_starts_with((string) $b->title, 'X')))[0];
            $entry->setFieldValue($matrix, ['sortOrder' => $ids($all), 'entries' => [(string) $x->id => $group($x->title, [
                'sortOrder' => [...$ids($x->getFieldValue($inner)->status(null)->all()), 'new1'],
                'entries' => ['new1' => $item($title)],
            ])]]);
        } else {
            $entry->setFieldValue($matrix, ['sortOrder' => [...$ids($all), 'new1'], 'entries' => ['new1' => $group($title, null)]]);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        sleep(1);
    }

    private function publishWinner(Test $test): void
    {
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            sleep(1);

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
        sleep(1);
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
                sleep(1);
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

        sleep(1);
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
            sleep(1);
        };
        $ids = fn(Entry $owner) => array_map(
            fn(Entry $b) => (string) $b->id,
            $owner->getFieldValue($panel)->getFieldValue($list)->status(null)->all()
        );
        $save($fresh(), ['new1', 'new2'], ['new1' => 'A', 'new2' => 'B']);
        $test = $this->createTest($fresh(), Test::STATUS_RUNNING);
        sleep(1);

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
        sleep(1);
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

        sleep(1);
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
        sleep(1);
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
                sleep(1);
                Craft::$app->getRevisions()->revertToRevision($revision, (int) $this->admin->id);
                Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
                sleep(1);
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
     * R22-R-3: Craft merges the page into an ended test's draft itself when someone opens it. A removed block came back
     */
    public function testABlockTheVariantRemovedStaysRemovedWhenTheEndedTestsDraftIsOpened(): void
    {
        $on = $this->testOnAPageWithAGroup();
        ['page' => $page, 'test' => $test, 'matrix' => $matrix, 'blocks' => $blocks] = $on;
        $fresh = fn(): Entry => Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
        sleep(1);
        $this->addBlock($on, $fresh(), 'Q');
        $this->saveBlocks($test->getVariantEntry(), $matrix, ['X', 'K']);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $edited = $fresh();
        $edited->title = 'Saved after the test';
        $this->assertTrue(Craft::$app->getElements()->saveElement($edited));
        sleep(1);

        Craft::$app->getElements()->mergeCanonicalChanges($test->getVariantEntry());
        $this->assertSame('Saved after the test', $test->getVariantEntry()->title);
        $this->assertSame(['X', 'K'], array_map('strval', array_keys($blocks($test->getVariantEntry()))));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

        $this->assertSame(['X, new price' => ['Y1 (variant)', 'Y2'], 'K' => []], $blocks($test->getVariantEntry()));
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT));
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test));
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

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
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
        $this->assertSame(['X (A)' => ['Y1', 'Y2', 'Y3'], 'K' => []], $onPage());
        $this->assertSame(['X (B)' => ['Y2', 'Y3'], 'K' => []], $blocks($test->getVariantEntry($b)));
        sleep(1);
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test, null, $b));
        Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
            sleep(1);
            $test = $this->createTest(Entry::find()->id($page->id)->siteId($siteId)->status(null)->one(), Test::STATUS_RUNNING);
            $draft = $test->getVariantEntry();
            $html = (string) $draft->getFieldValue($field->handle)->getRawContent();
            $draft->setFieldValue($field->handle, str_replace('Page', 'Variant', $html));
            $this->assertTrue(Craft::$app->getElements()->saveElement($draft), json_encode($draft->getErrors()));
            sleep(1);

            $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
            $page->setFieldValue($field->handle, '<p>Page</p>' . $tags[0]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));

            // (shown entries include deleted ones, until Craft deletes those for good)
            $deleted = fn(Entry $e) => array_column($e->getFieldValue($field->handle)->getEntries()->asArray()->all(), 'dateDeleted', 'title');
            $this->assertEquals(['C1' => null, 'C2' => null], $deleted($test->getVariantEntry()));
            $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, $end === 'publish' ? Test::VARIANT_VARIANT : Test::VARIANT_CONTROL));
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->$end($test));
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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
        sleep(1);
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
        sleep(1);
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
            sleep(1);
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
            sleep(1);

            $page = Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
            $provisional = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin->id, null, null, [], true);
            $ids = $of($provisional);
            $provisional->setFieldValueFromRequest($content, ['fields' => [$matrix => [
                'sortOrder' => array_values($ids),
                'entries' => [$ids['K1'] => $block('K1, typo fixed')],
            ]]]);
            $this->assertTrue(Craft::$app->getElements()->saveElement($provisional), json_encode($provisional->getErrors()));
            Craft::$app->getDrafts()->applyDraft(Entry::find()->draftId($provisional->draftId)->provisionalDrafts()->siteId($siteId)->status(null)->one());
            Craft::$app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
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

    /** @param array<string, mixed> $attributes */
    private function saveAs(Entry $entry, array $attributes): void
    {
        Craft::configure($entry, $attributes);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
    }

    private function makePage(?int $alsoOnSiteId = null): Entry
    {
        return $this->makePageIn($this->samplePage($alsoOnSiteId));
    }

    /**
     * A page in a section that keeps revisions, optionally of an entry type with a Matrix field (the CI site's
     * Articles; on other sites, the first that fits). Returns the page and the Matrix field's handle and block type.
     *
     * @return array{0: Entry, 1: string|null, 2: string|null}
     */
    private function makeVersionedPage(bool $withMatrix = false): array
    {
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $settings = $section->getSiteSettings()[$siteId] ?? null;
            if (!$section->enableVersioning || $section->type === \craft\models\Section::TYPE_SINGLE || !$settings?->hasUrls) {
                continue;
            }
            foreach ($section->getEntryTypes() as $type) {
                if (!$type->hasTitleField) {
                    continue;
                }
                $matrix = null;
                $blockType = null;
                foreach ($type->getFieldLayout()->getCustomFields() as $field) {
                    if ($field instanceof \craft\fields\Matrix) {
                        foreach ($field->getEntryTypes() as $candidate) {
                            if ($candidate->hasTitleField) {
                                [$matrix, $blockType] = [$field->handle, $candidate->handle];
                                break 2;
                            }
                        }
                    }
                }
                if ($withMatrix && !$matrix) {
                    continue;
                }
                $sample = new Entry(['sectionId' => $section->id, 'typeId' => $type->id, 'siteId' => $siteId]);
                try {
                    return [$this->makePageIn($sample), $matrix, $blockType];
                } catch (\PHPUnit\Framework\AssertionFailedError) {
                    // (required fields: try the next one)
                }
            }
        }
        $this->markTestSkipped($withMatrix
            ? 'Needs a section with revisions and an entry type with a Matrix field'
            : 'Needs a section that keeps revisions');
    }

    /**
     * A block type of the Matrix field with a Matrix field of its own, and that field's block type (the CI site's
     * Group block)
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function nestedMatrix(string $matrix): array
    {
        $field = Craft::$app->getFields()->getFieldByHandle($matrix);
        foreach ($field instanceof \craft\fields\Matrix ? $field->getEntryTypes() : [] as $type) {
            foreach ($type->getFieldLayout()->getCustomFields() as $inner) {
                if ($inner instanceof \craft\fields\Matrix && $type->hasTitleField) {
                    foreach ($inner->getEntryTypes() as $itemType) {
                        if ($itemType->hasTitleField) {
                            return [$type->handle, $inner->handle, $itemType->handle];
                        }
                    }
                }
            }
        }
        $this->markTestSkipped('Needs a block type with a Matrix field of its own (the CI site\'s Group block)');
    }

    /** A plain text field of the block type (the CI site's Summary) */
    private function textField(string $matrix, string $blockType): string
    {
        $field = Craft::$app->getFields()->getFieldByHandle($matrix);
        foreach ($field instanceof \craft\fields\Matrix ? $field->getEntryTypes() : [] as $type) {
            if ($type->handle !== $blockType) {
                continue;
            }
            foreach ($type->getFieldLayout()->getCustomFields() as $candidate) {
                if ($candidate instanceof \craft\fields\PlainText) {
                    return $candidate->handle;
                }
            }
        }
        $this->markTestSkipped('Needs a block type with a plain text field (the CI site\'s Summary)');
    }

    private function samplePage(?int $alsoOnSiteId): Entry
    {
        $sample = null;
        $query = Entry::find()->uri(':notempty:')->status(null)->limit(50);
        if ($alsoOnSiteId) {
            $query->siteId($alsoOnSiteId);
        }
        foreach ($query->all() as $entry) {
            $section = $entry->getSection();
            if ($section && $section->type !== \craft\models\Section::TYPE_SINGLE && $entry->getType()->hasTitleField) {
                $sample = $entry;
                break;
            }
        }
        if (!$sample) {
            $this->markTestSkipped('Needs a channel or structure entry type with a title field and URLs');
        }

        return $sample;
    }

    /**
     * A new page in the same section, entry type and site as $sample
     */
    private function makePageIn(Entry $sample): Entry
    {
        $page = new Entry();
        $page->sectionId = $sample->sectionId;
        $page->typeId = $sample->typeId;
        $page->siteId = $sample->siteId;
        $page->title = 'Variant drafts page ' . StringHelper::randomString(6);
        $page->slug = 'variant-drafts-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $this->admin->id]);
        $page->enabled = true;
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
    }

    private function newTest(Entry $page): Test
    {
        $test = new Test();
        $test->siteId = (int) $page->siteId;
        $test->name = 'Same-page test ' . StringHelper::randomString(6);
        $test->handle = 'samePage' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $page->id;
        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        $test->createVariantDraft = true;
        $test->goalType = Goal::TYPE_PHONE;

        return $test;
    }

    private function createTest(Entry $page, string $status = Test::STATUS_DRAFT): Test
    {
        $test = $this->newTest($page);
        $test->status = $status;
        if ($status === Test::STATUS_RUNNING) {
            $test->startedAt = new \DateTime('-1 day');
        }
        if (!ABTestCraft::getInstance()->tests->saveTest($test)) {
            $this->fail('Couldn\'t save the test: ' . json_encode($test->getErrors()));
        }
        $this->testIds[] = (int) $test->id;

        return $test;
    }

    private function behavior(?Entry $draft): \craft\behaviors\DraftBehavior
    {
        $this->assertNotNull($draft);
        $behavior = VariantDraftsService::draftBehavior($draft);
        $this->assertNotNull($behavior);

        return $behavior;
    }
}
