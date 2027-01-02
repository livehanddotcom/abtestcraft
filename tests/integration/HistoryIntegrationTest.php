<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\events\ModelEvent;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\TestRulesService;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Time paused not counting as running, and each test's history (events,
 * settings changes, page edits and notes)
 */
class HistoryIntegrationTest extends Unit
{
    private const HISTORY_JOB = 'Adding to an A/B test’s history';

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
        // (An hour more or less if the clocks changed meanwhile)
        $this->assertEqualsWithDelta(6 * 86400, $test->getActiveSeconds(), 3660, 'Running until the pause began');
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

    /** R21-JP-4: the Emails page still named them, the History didn't */
    public function testSomeoneWhoseAccountWasDeletedIsStillNamed(): void
    {
        $name = 'left' . StringHelper::randomString(8);
        $user = new User(['username' => $name, 'email' => "{$name}@example.com", 'fullName' => 'Marta Left', 'active' => true]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        try {
            $item = new Activity(['type' => Activity::TYPE_STARTED, 'userId' => $user->id, 'noteUserId' => $user->id]);
            $this->assertSame('Marta Left', $item->getActorName());
            $this->assertTrue(Craft::$app->getElements()->deleteElement($user));
            $this->assertSame('Marta Left', $item->getActorName());
            $this->assertSame('Marta Left', $item->getNoteUser()?->getName());
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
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

    /** Results across a changed split go by the one that each day's visitors came by */
    public function testTheSplitOfEachDayIsKnownAfterItWasChanged(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'startedAt' => '2026-11-08 12:00']);
        TestVariants::add((int) $test->id, $test->getFirstVariant()->entryId, share: 25, key: 'variant2');
        $test = $plugin->tests->getTestById((int) $test->id);
        $test->getFirstVariant()->trafficShare = 25;
        $change = function (Test $test, DateTime $at, string $from, string $to) use ($plugin): void {
            $changes = [['label' => 'Traffic split', 'from' => $from, 'to' => $to]];
            $item = $plugin->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => $changes]);
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb($at)], ['id' => $item->id]);
        };
        $at = fn(int $day, int $hour): DateTime => new DateTime("2026-11-$day $hour:00", SiteTime::zone());
        $test->endedAt = $at(20, 9);
        $splits = [
            '90% original, 5% variant A, 5% variant B', '70% original, 20% variant A, 10% variant B',
            '34% original, 33% variant A, 33% variant B', '40% original, 30% variant A, 30% variant B',
            '50% original, 25% variant A, 25% variant B',
        ];
        foreach ([$at(12, 6), $at(12, 18), $at(17, 12), $at(20, 3)] as $i => $when) {
            $change($test, $when, $splits[$i], $splits[$i + 1]);
        }
        $shares = fn(int ...$shares): array => array_combine(['control', 'variant', 'variant2'], $shares);
        // Each with the moment it was changed to, the one of now first
        $expected = [
            [$at(20, 3), $shares(50, 25, 25)], [$at(17, 12), $shares(40, 30, 30)], [$at(12, 18), $shares(34, 33, 33)],
            [$at(12, 6), $shares(70, 20, 10)], [null, $shares(90, 5, 5)],
        ];
        $times = [PHP_INT_MAX, ...array_map(fn(array $one): int => $one[0]?->getTimestamp() ?? 0, $expected)];
        foreach ($plugin->activity->splitsOf($test) as $i => $split) {
            $is = ['from' => $times[$i + 1], 'to' => $times[$i], 'shares' => $expected[$i][1]];
            $this->assertSame($is, $split, "Split $i");
        }
        $this->assertCount(5, $plugin->activity->splitsOf($test));

        // Days with more than one aren't compared with any
        $dates = array_map(fn(int $day): string => "2026-11-$day", range(11, 20));
        $days = $plugin->activity->splitsOn($test, $dates);
        $this->assertSame([
            '2026-11-11' => $shares(90, 5, 5), '2026-11-13' => $shares(34, 33, 33), '2026-11-14' => $shares(34, 33, 33),
            '2026-11-15' => $shares(34, 33, 33), '2026-11-16' => $shares(34, 33, 33),
            '2026-11-18' => $shares(40, 30, 30), '2026-11-19' => $shares(40, 30, 30),
        ], $days);

        // One that can't be read isn't guessed at
        $change($test, $at(10, 12), 'a', $splits[0]);
        $dates = ['2026-11-09', '2026-11-10', '2026-11-11'];
        $this->assertSame(['2026-11-11'], array_keys($plugin->activity->splitsOn($test, $dates)));
        $this->assertNull($plugin->activity->splitsOf($test)[5]['shares']);

        // Never changed: the same one all along
        $plain = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $always = ['from' => 0, 'to' => PHP_INT_MAX, 'shares' => ['control' => 50, 'variant' => 50]];
        $this->assertSame([$always], $plugin->activity->splitsOf($plain));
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
            'fromDrafts' => [101], 'toDrafts' => [102],
        ]], $activity->recordSettingsChanges($test, $before)?->getChanges());
    }

    /**
     * R23-R-F5: another entry with the same title (copies of a page keep it) is another page: it wasn't in the history,
     * and nothing said the results mixed two
     */
    public function testAnotherEntryWithTheSameTitleIsRecorded(): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $entry = Entry::find()->id($test->getFirstVariant()->entryId)->siteId($test->siteId)->status(null)->one();
        $copy = Craft::$app->getElements()->duplicateElement($entry);
        try {
            $before = $activity->describeSettings($test);
            $this->assertNull($activity->recordSettingsChanges($test, $before));
            $test->getFirstVariant()->entryId = (int) $copy->id;
            $change = $activity->recordSettingsChanges($test, $before)?->getChanges()[0] ?? [];
            $this->assertSame(
                ['Variant', "{$entry->title} (entry {$entry->id})", "{$copy->title} (entry {$copy->id})"],
                [$change['label'] ?? null, $change['from'] ?? null, $change['to'] ?? null]
            );
            $this->assertCount(1, $activity->otherPagesShown($test));
        } finally {
            Craft::$app->getElements()->deleteElement($copy, true);
        }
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

    // ========================================
    // A busy database
    // ========================================

    /**
     * R19-Q5: someone changing the test, or a locked table, at the minute a test was to start cancelled the start for
     * good. It's tried again at the next check, for an hour.
     */
    public function testAScheduledStartIsTriedAgainWhenTheTestIsBusy(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest([
            'status' => Test::STATUS_DRAFT,
            'startedAt' => null,
            'scheduledStartAt' => '-1 minute',
        ]);
        $stored = fn() => $plugin->tests->getTestById((int) $test->id);
        $lock = "abtestcraft-test-{$test->id}";
        $mutex = Craft::$app->getMutex();

        // Someone is changing it
        $this->assertTrue($mutex->acquire($lock));
        try {
            $plugin->rules->runSchedules();
            $this->assertSame(Test::STATUS_DRAFT, $stored()->status);
            $this->assertNotNull($stored()->scheduledStartAt, 'Still to start');
        } finally {
            $mutex->release($lock);
        }

        // Its row is locked
        $other = $this->holdLock('{{%abtestcraft_tests}}', "[[id]] = {$test->id}");
        try {
            LockWait::bounded(fn() => $plugin->rules->runSchedules());
        } finally {
            $other->rollBack();
        }
        $this->assertSame(Test::STATUS_DRAFT, $stored()->status);
        $this->assertNotNull($stored()->scheduledStartAt, 'Still to start');

        $plugin->rules->runSchedules();
        $this->assertSame(Test::STATUS_RUNNING, $stored()->status, 'Started at the next check');
        $this->assertNull($plugin->state->get(TestRulesService::START_RETRY_STATE_KEY . $test->id));
    }

    /** R20-R7: started by hand while its schedule was trying again: the next schedule had no tries left */
    public function testAStartByHandGivesALaterScheduleItsOwnHour(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $key = TestRulesService::START_RETRY_STATE_KEY . $test->id;
        $plugin->state->set($key, (string) (time() - 3000));
        $this->assertTrue($plugin->tests->startTest($test));
        $this->assertNull($plugin->state->get($key));
    }

    public function testAScheduledStartIsGivenUpAfterAnHourOrWhenItCantWork(): void
    {
        $plugin = ABTestCraft::getInstance();
        $draft = ['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-2 hours'];
        $busy = $this->createTest($draft);
        $plugin->state->set(TestRulesService::START_RETRY_STATE_KEY . $busy->id, (string) (time() - 3700));
        $goalless = $this->createTest($draft);
        GoalRecord::updateAll(['isEnabled' => false], ['testId' => $goalless->id]);

        $lock = "abtestcraft-test-{$busy->id}";
        $mutex = Craft::$app->getMutex();
        $this->assertTrue($mutex->acquire($lock));
        try {
            $plugin->rules->runSchedules();
        } finally {
            $mutex->release($lock);
        }
        $this->assertNull($plugin->tests->getTestById((int) $busy->id)->scheduledStartAt, 'An hour of trying is enough');
        $this->assertNull($plugin->tests->getTestById((int) $goalless->id)->scheduledStartAt, 'It would fail again');
    }

    /**
     * R19-Q6: with the history table locked, a scheduled end was made but the check stopped there: no history line and
     * no email about it, and the tests after it waited.
     */
    public function testALockedHistoryDoesntStopAChangeOrWhatComesAfterIt(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        TestRecord::updateAll(['scheduledEndAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $test->id]);
        Db::delete('{{%queue}}', ['description' => self::HISTORY_JOB]);

        $other = $this->holdLock('{{%abtestcraft_activity}}', "[[testId]] = {$test->id}");
        try {
            $log = LockWait::bounded(fn() => $plugin->rules->runSchedules());
        } finally {
            $other->rollBack();
        }
        $this->assertContains("'History test' ended on schedule.", $log, 'The check went on (its email comes just before this)');
        $this->assertTrue($plugin->tests->getTestById((int) $test->id)->isCompleted());
        $this->assertSame([], $this->history($test));

        $job = (new Query())->select(['job'])->from('{{%queue}}')->where(['description' => self::HISTORY_JOB])->scalar();
        $this->assertNotFalse($job, 'Left to the queue');
        Db::delete('{{%queue}}', ['description' => self::HISTORY_JOB]);
        $queue = Craft::$app->getQueue();
        $queue->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job)->execute($queue);
        $items = $plugin->activity->getForTest((int) $test->id);
        $this->assertCount(1, $items);
        $this->assertSame(Activity::TYPE_COMPLETED, $items[0]->type);
        $this->assertSame(Activity::BY_SCHEDULE, $items[0]->data['by'] ?? null);
    }

    /** R19-Q2: an edit made by a queue job was put down to whoever's browser ran the queue */
    public function testAQueueJobsEditIsNobodys(): void
    {
        $request = Craft::$app->getRequest();
        $wasConsole = $request->getIsConsoleRequest();
        $request->setIsConsoleRequest(false);
        $user = Craft::$app->getUser();
        $before = $user->getIdentity();
        $admin = \craft\elements\User::find()->admin()->status(null)->one();
        $user->setIdentity($admin);
        $queue = Craft::$app->getQueue();
        $event = new \yii\queue\ExecEvent(['id' => 'r19', 'ttr' => 300, 'attempt' => 1]);
        $activity = ABTestCraft::getInstance()->activity;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        try {
            $own = $activity->record($test, Activity::TYPE_PAGE_EDITED);
            $queue->trigger(\yii\queue\Queue::EVENT_BEFORE_EXEC, $event);
            try {
                $jobs = $activity->record($test, Activity::TYPE_PAGE_EDITED);
            } finally {
                $queue->trigger(\yii\queue\Queue::EVENT_AFTER_EXEC, $event);
            }
        } finally {
            $user->setIdentity($before);
            $request->setIsConsoleRequest($wasConsole);
        }
        $this->assertSame((int) $admin->id, $own->userId);
        $this->assertNull($jobs->userId);
    }

    /** R19-JG-7: what's remembered about a test went on being remembered after the test was deleted */
    public function testWhatsRememberedAboutATestGoesWithIt(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $keys = [
            "rulesAfterConversion.{$test->id}" => true,
            "rulesQueued.{$test->id}" => true,
            'rulesAfterConversion.999999991' => false,
            'rulesQueued.999999991' => false,
            "winnerLooks.{$test->id}" => true,
            'winnerLooks.999999991' => false,
            "crossChecks.{$test->id}" => true,
            'crossChecks.999999991' => false,
            'pageChanges.999999991' => false,
            'someoneElses.999999991' => true,
        ];
        foreach (array_keys($keys) as $key) {
            $state->set($key, '1');
        }
        $state->deleteForDeletedTests();
        foreach ($keys as $key => $kept) {
            $this->assertSame($kept ? '1' : null, $state->get($key), $key);
            $state->delete($key);
        }
    }

    /** Another connection holds rows of a table (on Postgres, the whole table) */
    private function holdLock(string $table, string $where): \PDO
    {
        $db = Craft::$app->getDb();
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $other->beginTransaction();
        $sql = $db->quoteSql($db->getIsPgsql()
            ? "LOCK TABLE $table IN EXCLUSIVE MODE"
            : "SELECT * FROM $table WHERE $where FOR UPDATE");
        $other->query(str_replace('%', '', $sql));

        return $other;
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
