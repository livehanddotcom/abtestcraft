<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\events\ModelEvent;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Time paused not counting as running, and each test's history (events,
 * settings changes, page edits and notes)
 */
class HistoryIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            TestRecord::deleteAll(['id' => $id]);
        }
    }

    // ========================================
    // Time paused
    // ========================================

    public function testTimePausedDoesNotCountAsRunning(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest(['status' => Test::STATUS_PAUSED, 'startedAt' => '-10 days', 'pausedAt' => '-4 days']);
        $this->assertSame(6, intdiv((int) $test->getActiveSeconds(), 86400), 'Running until the pause began');
        $this->assertSame(6, $this->daysRunning($test), 'The pause so far doesn\'t count');

        $this->assertTrue($tests->startTest($test));
        $test = $tests->getTestById((int) $test->id);
        $this->assertNull($test->pausedAt);
        $this->assertEqualsWithDelta(4 * 86400, $test->pausedSeconds, 60, 'The pause is added to the time paused');
        $this->assertEqualsWithDelta((new DateTime('-10 days'))->getTimestamp(), $test->startedAt?->getTimestamp(), 60, 'First start kept');
        $this->assertSame(6, $this->daysRunning($test));
        $this->assertSame('4 days', $test->getPausedLabel());

        // Paused again for a day, then ended while paused: that day counts as paused too
        $this->assertTrue($tests->pauseTest($test));
        TestRecord::updateAll(['pausedAt' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $test->id]);
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->completeTest($test));
        $test = $tests->getTestById((int) $test->id);
        $this->assertNull($test->pausedAt);
        $this->assertEqualsWithDelta(5 * 86400, $test->pausedSeconds, 120);
        $this->assertSame(5, $test->getDurationDays(), 'Ran 5 of the 10 days');
    }

    public function testTimeInTheTrashCountsAsPaused(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING, 'startedAt' => '-5 days']);

        $this->assertTrue($tests->deleteTest($test));
        $this->assertNotNull($tests->getTestById((int) $test->id)?->pausedAt, 'Stops running in the trash');

        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->restoreTest($test));
        $test = $tests->getTestById((int) $test->id);
        $this->assertSame(Test::STATUS_PAUSED, $test->status);
        $this->assertNotNull($test->pausedAt, 'Still paused until started again');
    }

    // ========================================
    // Events
    // ========================================

    public function testStartsPausesAndEndsAreRecorded(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);

        $this->assertTrue($tests->startTest($test));
        $this->assertTrue($tests->pauseTest($test));
        $this->assertTrue($tests->startTest($test));
        $this->assertTrue($tests->completeTest($test, Test::VARIANT_VARIANT, true));
        $this->assertTrue($tests->setServeWinner($test, false));

        $history = $this->history($test);
        $this->assertSame(
            [Activity::TYPE_STARTED, Activity::TYPE_PAUSED, Activity::TYPE_RESUMED, Activity::TYPE_COMPLETED, Activity::TYPE_WINNER_SHOWN],
            array_reverse(array_map(fn(Activity $item) => $item->type, $history)),
            'Oldest last, newest first',
        );
        $this->assertSame('Ended: the variant won, shown to everyone', $history[1]->getSummary());
        $this->assertSame('Stopped showing the variant to everyone', $history[0]->getSummary());
        $this->assertStringStartsWith('Resumed after', $history[2]->getSummary());
    }

    public function testRulesAreCreditedRatherThanTheCurrentUser(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);

        // As the guardrail does it: its reason set on the test as it's stored now, under the test's lock
        $this->assertTrue($tests->changeExclusively($test, function () use ($test, $tests) {
            $test->guardrailTriggeredAt = new DateTime();
            $test->guardrailMessage = 'The variant converted 40% worse.';
            return ABTestCraft::getInstance()->activity->by(Activity::BY_GUARDRAIL, fn() => $tests->pauseTest($test));
        }));

        $paused = $this->history($test)[0];
        $this->assertSame(Activity::TYPE_PAUSED, $paused->type);
        $this->assertSame('the safety guardrail', $paused->getActorName());
        $this->assertSame('The variant converted 40% worse.', $paused->data['message']);
        $this->assertNull($paused->userId);

        // A scheduled start
        $draft = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-1 minute']);
        ABTestCraft::getInstance()->rules->runSchedules();
        $started = $this->history($draft)[0];
        $this->assertSame(Activity::TYPE_STARTED, $started->type);
        $this->assertSame('the schedule', $started->getActorName());
    }

    // ========================================
    // Settings changes
    // ========================================

    public function testSettingsChangesAreRecordedWithBeforeAndAfter(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING, 'goals' => [Goal::TYPE_FORM, Goal::TYPE_PHONE]]);

        $before = $activity->describeSettings($test);
        $this->assertNull($activity->recordSettingsChanges($test, $before), 'Nothing changed, nothing recorded');

        // The same goals stored in another order aren't a change
        GoalRecord::updateAll(['sortOrder' => 5], ['testId' => $test->id, 'goalType' => Goal::TYPE_FORM]);
        $this->assertNull($activity->recordSettingsChanges($test, $before), 'Goal order is not a change');

        $test->getFirstVariant()->trafficShare = 70;
        $test->name .= ' (bigger button)';
        $test->guardrail = ['enabled' => true];
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $item = $activity->recordSettingsChanges($test, $before);

        $this->assertNotNull($item);
        $changes = [];
        foreach ($item->getChanges() as $change) {
            $changes[$change['label']] = $change['from'] . ' → ' . $change['to'];
        }
        $this->assertSame('50% original, 50% variant → 30% original, 70% variant', $changes['Traffic split']);
        $this->assertStringEndsWith('(bigger button)', $changes['Name']);
        $this->assertStringStartsWith('Off → Pause if the variant converts 25% worse', $changes['Safety guardrail']);
        $this->assertCount(3, $changes);
    }

    public function testAddingOrRemovingAGoalIsOnlyTheGoalsLine(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING, 'goals' => [Goal::TYPE_FORM]]);
        $before = $activity->describeSettings($test);

        // Add a goal: the Goals line changes, but no goal that was kept has new settings
        $goal = new GoalRecord();
        $goal->testId = $test->id;
        $goal->goalType = Goal::TYPE_PHONE;
        $goal->isEnabled = true;
        $goal->config = [];
        $goal->sortOrder = 1;
        $goal->save(false);
        $item = $activity->recordSettingsChanges($tests->getTestById((int) $test->id), $before);
        $this->assertNotNull($item);
        $this->assertSame(['Goals'], array_column($item->getChanges(), 'label'));

        // Remove it again
        $before = $activity->describeSettings($tests->getTestById((int) $test->id));
        GoalRecord::deleteAll(['testId' => $test->id, 'goalType' => Goal::TYPE_PHONE]);
        $item = $activity->recordSettingsChanges($tests->getTestById((int) $test->id), $before);
        $this->assertNotNull($item);
        $this->assertSame(['Goals'], array_column($item->getChanges(), 'label'));

        // Changing a kept goal's settings is a "Goal settings" change
        $before = $activity->describeSettings($tests->getTestById((int) $test->id));
        $form = GoalRecord::findOne(['testId' => $test->id, 'goalType' => Goal::TYPE_FORM]);
        $form->config = ['mode' => 'specific'];
        $form->save(false);
        $item = $activity->recordSettingsChanges($tests->getTestById((int) $test->id), $before);
        $this->assertNotNull($item);
        $this->assertSame(['Goal settings'], array_column($item->getChanges(), 'label'));
    }

    // ========================================
    // Page edits
    // ========================================

    public function testEditsToATestsPagesAreRecorded(): void
    {
        $running = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $entry = Entry::find()->id($running->controlEntryId)->siteId($running->siteId)->status(null)->one();
        $this->assertNotNull($entry);

        $this->fireSaved($entry);

        $edits = array_values(array_filter($this->history($running), fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED));
        $this->assertCount(1, $edits, 'One save, one entry in the history');
        $this->assertSame(Test::VARIANT_CONTROL, $edits[0]->data['role']);
        $this->assertSame((int) $entry->id, $edits[0]->data['entryId']);
        $this->assertSame('Original page edited', $edits[0]->getSummary());

        // Not edits to the live page: drafts, revisions, propagating to other sites, resaves, new entries
        $variations = [
            'draft' => fn(Entry $e) => $e->draftId = 1,
            'revision' => fn(Entry $e) => $e->revisionId = 1,
            'propagating' => fn(Entry $e) => $e->propagating = true,
            'resaving' => fn(Entry $e) => $e->resaving = true,
        ];
        foreach ($variations as $what => $change) {
            $copy = clone $entry;
            $change($copy);
            $copy->dateUpdated = new DateTime('+1 minute');
            $this->fireSaved($copy);
        }
        $fresh = clone $entry;
        $fresh->dateUpdated = new DateTime('+2 minutes');
        $this->fireSaved($fresh, true);
        $this->assertCount(
            1,
            array_filter($this->history($running), fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED),
            'Drafts, revisions, propagation, resaves and new entries aren\'t page edits',
        );
    }

    public function testEditsAreNotRecordedForTestsThatArentRunningOrPaused(): void
    {
        $draft = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $entry = Entry::find()->id($draft->getFirstVariant()->entryId)->siteId($draft->siteId)->status(null)->one();
        $this->assertNotNull($entry);

        $this->fireSaved($entry);

        $this->assertSame([], array_filter($this->history($draft), fn(Activity $item) => $item->type === Activity::TYPE_PAGE_EDITED));
    }

    // ========================================
    // Notes
    // ========================================

    /**
     * R18-JF-2: giving a variant another draft of the page changes what's compared, and wasn't in the history (every
     * draft reads "A draft of the original page")
     */
    public function testGivingAVariantAnotherDraftIsRecorded(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        $variant = $test->getFirstVariant();
        $variant->entryId = null;
        $variant->draftId = 101;
        $before = $activity->describeSettings($test);
        $this->assertNull($activity->recordSettingsChanges($test, $before));

        $variant->draftId = 102;
        $this->assertSame([[
            'label' => 'Variant', 'from' => 'A draft of the original page', 'to' => 'Another draft of the original page',
        ]], $activity->recordSettingsChanges($test, $before)?->getChanges());
    }

    /**
     * R18-JD-3: a changed start time was stored as text in the editor's time zone, and read as if it were the reader's
     */
    public function testAChangedTimeIsShownInTheReadersTimeZone(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $before = $activity->describeSettings($test);
        $test->scheduledStartAt = new DateTime('2099-03-02 14:00', new \DateTimeZone('UTC'));
        $item = $activity->recordSettingsChanges($test, $before);
        $this->assertNotNull($item);
        $item = $activity->getById((int) $item->id);

        $formatter = Craft::$app->getFormatter();
        $zone = $formatter->timeZone;
        $shown = [];
        try {
            foreach (['UTC', 'America/Los_Angeles'] as $formatter->timeZone) {
                $shown[] = $item?->getChangesFor(null)[0]['to'];
                $this->assertSame($formatter->asDatetime($test->scheduledStartAt, 'short'), end($shown));
            }
        } finally {
            $formatter->timeZone = $zone;
        }
        $this->assertNotSame($shown[0], $shown[1]);
    }

    /**
     * R18-JD-4: a note for a day was shown as the day before to people further west
     */
    public function testANoteForADayKeepsItsDay(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $note = $activity->addNote($test, 'Sent the newsletter', new DateTime('2026-03-10 00:00', new \DateTimeZone('Europe/Berlin')));
        $this->assertSame('2026-03-10', $activity->getById((int) $note?->id)?->getDay());
        $this->assertNull($activity->addNote($test, 'Now')?->getDay());
    }

    public function testNotes(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);

        $this->assertNull($activity->addNote($test, '   '), 'An empty note isn\'t added');

        $dated = $activity->addNote($test, 'Sent the newsletter', new DateTime('-3 days'));
        $this->assertNotNull($dated);
        $this->assertTrue($dated->isNote());
        $this->assertTrue($dated->data['dateOnly']);
        $this->assertEqualsWithDelta((new DateTime('-3 days'))->getTimestamp(), $dated->eventAt?->getTimestamp(), 60);

        $future = $activity->addNote($test, 'Not yet', new DateTime('+3 days'));
        $this->assertLessThanOrEqual(time() + 5, $future?->eventAt?->getTimestamp(), 'Not in the future');

        // A note on an event, changed, then removed (the event stays)
        ABTestCraft::getInstance()->tests->pauseTest($test);
        $paused = $this->history($test)[0];
        $this->assertSame(Activity::TYPE_PAUSED, $paused->type);
        $this->assertTrue($activity->saveNote($paused, 'Pausing while the ticket system is down'));
        $this->assertSame('Pausing while the ticket system is down', $activity->getById((int) $paused->id)?->note);
        $this->assertTrue($activity->saveNote($paused, ''));
        $this->assertNull($activity->getById((int) $paused->id)?->note);
        $this->assertNotNull($activity->getById((int) $paused->id), 'Removing the note keeps the event');

        // Clearing a note of its own deletes it
        $this->assertTrue($activity->saveNote($dated, ''));
        $this->assertNull($activity->getById((int) $dated->id));
    }

    public function testHistoryIsDeletedWithItsTest(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        ABTestCraft::getInstance()->activity->addNote($test, 'A note');

        TestRecord::deleteAll(['id' => $test->id]);

        $this->assertSame(0, (int) (new Query())->from('{{%abtestcraft_activity}}')->where(['testId' => $test->id])->count());
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * @return Activity[]
     */
    private function history(Test $test): array
    {
        return ABTestCraft::getInstance()->activity->getForTest((int) $test->id);
    }

    /**
     * Fire Craft's "entry saved" event, as saving it would (saving content in
     * the test environment isn't needed to check what's recorded)
     */
    private function fireSaved(Entry $entry, bool $isNew = false): void
    {
        $entry->trigger(Element::EVENT_AFTER_SAVE, new ModelEvent(['isNew' => $isNew]));
    }

    private function daysRunning(Test $test): int
    {
        return (int) ABTestCraft::getInstance()->stats->getSummaryStats($test)['daysRunning'];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createTest(array $attributes): Test
    {
        $entries = Entry::find()->status(null)->uri(':notempty:')->limit(2)->all();
        if (count($entries) < 2) {
            $this->markTestSkipped('Needs two entries with URLs');
        }

        $record = new TestRecord();
        $record->siteId = (int) $entries[0]->siteId;
        $record->name = 'History test';
        $record->handle = 'history' . StringHelper::randomString(8);
        $record->status = $attributes['status'];
        $record->controlEntryId = (int) $entries[0]->id;
        $goals = $attributes['goals'] ?? [Goal::TYPE_FORM];
        $record->goalType = $goals[0];
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        foreach (['startedAt' => '-10 days', 'pausedAt' => null, 'scheduledStartAt' => null] as $field => $default) {
            $value = array_key_exists($field, $attributes) ? $attributes[$field] : $default;
            $record->$field = $value !== null ? Db::prepareDateForDb(new DateTime($value)) : null;
        }
        $record->save(false);
        TestVariants::add($record->id, (int) $entries[1]->id);
        $this->testIds[] = (int) $record->id;

        foreach ($goals as $i => $goalType) {
            $goal = new GoalRecord();
            $goal->testId = $record->id;
            $goal->goalType = $goalType;
            $goal->isEnabled = true;
            $goal->config = $goalType === Goal::TYPE_FORM ? ['mode' => 'smart'] : [];
            $goal->sortOrder = $i;
            $goal->save(false);
        }

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
        $this->assertNotNull($test);

        return $test;
    }
}
