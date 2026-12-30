<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\helpers\Db;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;

/**
 * Rules that act on tests by themselves:
 *
 * - scheduled starts and ends
 * - the safety guardrail (pause or end a test whose variant is clearly
 *   doing much worse)
 * - "When a winner is found" (end the test, optionally serving the winner)
 *   and the "has a winner" email
 * - the weekly summary
 *
 * They're checked after a conversion (for that test, at most once a minute)
 * and by a check that runs at most once a minute during normal requests, or from cron with
 * `./craft abtestcraft/tests/run-scheduled`.
 */
class TestRulesService extends Component
{
    private const TICK_CACHE_KEY = 'abtestcraft_rules_tick';
    /** The same time in the plugin's state table, for a cache that keeps nothing */
    public const TICK_STATE_KEY = 'rulesTickAt';
    /** Follows that time from 1.11.1 on. (Older versions still read it as that time, see recordTick()) */
    public const TICK_MARK = '.1';
    private const TICK_INTERVAL = 60;
    /**
     * Seconds of test checks a page view's check spends (at least one test):
     * it runs before the response goes, so a visitor waits for it. With 150
     * running tests and a million orders the full check took 1.5 s (R10); the
     * next one carries on from where this stopped. Cron checks every test.
     */
    public const REQUEST_BUDGET = 0.3;
    /** The last test a budgeted check got to */
    public const CURSOR_STATE_KEY = 'rulesTickCursor';

    /** When a scheduled start first failed because the test or the database was busy (then the test's ID) */
    public const START_RETRY_STATE_KEY = 'scheduledStartRetry.';

    /** How long such a start is tried again */
    private const START_RETRY_SECONDS = 3600;

    /**
     * Run the checks if they haven't run in the last minute. Called during
     * normal requests; never throws.
     */
    public function maybeTick(): void
    {
        try {
            // (Almost always: then the database isn't asked anything)
            if (!$this->isRunNoted()) {
                LockWait::bounded(fn() => $this->tickIfDue());
            }
        } catch (\Throwable $e) {
            Craft::error('ABTestCraft scheduled check failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    private function tickIfDue(): void
    {
        // Not the cache's add(): Craft's database cache (used on Craft Cloud
        // without Valkey) keeps expired rows until its occasional clean-up,
        // and add() fails while one is there, so the check would almost
        // never run again. get() does respect the expiry; the mutex keeps
        // two requests from running the check at once.
        if ($this->ranRecently()) {
            return;
        }
        // While an update waits for `craft up` (Craft answers its own 503 then, but any request reaching it would
        // run this), the check would empty Blitz for a page script that's about to change, and the whole site
        // would then be served from Craft's 503 until the update ran (R17-S2). The first check after it runs.
        if (Craft::$app->getUpdates()->getIsUpdatePending()) {
            return;
        }
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::TICK_CACHE_KEY)) {
            return; // Another request is running it
        }
        try {
            if ($this->ranRecently()) {
                return; // It ran while this request waited
            }
            $this->recordTick();
            $this->tick(self::REQUEST_BUDGET);
        } finally {
            $mutex->release(self::TICK_CACHE_KEY);
        }
    }

    /**
     * Run the checks now, from the cron command: waits briefly for a check
     * already running during a request, so the two don't run at once
     *
     * @return string[]|null What happened, or null if another check kept running
     */
    public function tickNow(int $waitSeconds = 30): ?array
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::TICK_CACHE_KEY, $waitSeconds)) {
            return null;
        }
        try {
            $this->recordTick();
            return $this->tick();
        } finally {
            $mutex->release(self::TICK_CACHE_KEY);
        }
    }

    /**
     * Store that the check runs now. If the last one was run by a version before 1.11.1, the site was on that until a
     * moment ago: for the first time, or once more because the update was undone for a while. What it did to variants
     * is repaired then
     */
    private function recordTick(): void
    {
        $state = ABTestCraft::getInstance()->state;
        if (!str_ends_with((string) $state->get(self::TICK_STATE_KEY), self::TICK_MARK)) {
            $state->delete(VariantRepairsService::REPAIRED_KEY);
        }
        Craft::$app->getCache()->set(self::TICK_CACHE_KEY, time(), self::TICK_INTERVAL);
        $state->set(self::TICK_STATE_KEY, time() . self::TICK_MARK);
    }

    /**
     * Whether Craft's cache says that the check ran in the last minute
     *
     * @phpstan-impure Other requests change the cache
     */
    private function isRunNoted(): bool
    {
        $lastRun = Craft::$app->getCache()->get(self::TICK_CACHE_KEY);

        return is_int($lastRun) && $lastRun > time() - self::TICK_INTERVAL;
    }

    /**
     * Whether the check ran in the last minute (by the time stored when it ran)
     *
     * @phpstan-impure Other requests change the cache
     */
    private function ranRecently(): bool
    {
        if ($this->isRunNoted()) {
            return true;
        }

        // A cache that keeps nothing (a misconfigured or full cache server, yii\caching\DummyCache) would run the
        // whole check, about 20 queries, on every request (R10): the database has the time too. One small query,
        // and only when the cache doesn't have it.
        $stored = ABTestCraft::getInstance()->state->get(self::TICK_STATE_KEY);
        $left = is_numeric($stored) ? (int) $stored + self::TICK_INTERVAL - time() : 0;
        if ($left <= 0) {
            return false;
        }
        // (The cache was emptied since, or another server ran it that has a cache of its own)
        Craft::$app->getCache()->set(self::TICK_CACHE_KEY, (int) $stored, min($left, self::TICK_INTERVAL));

        return true;
    }

    /**
     * Run every check now: schedules, then each running test's rules, then
     * the weekly summary
     *
     * @param float|null $budget For the tests' rules, see checkRunningTests()
     * @return string[] What happened, for the console command
     */
    public function tick(?float $budget = null): array
    {
        // (a lock is waited for a moment, not for as long as it's held: the next check tries again)
        $log = LockWait::bounded(fn() => $this->runSchedules());
        array_push($log, ...$this->checkRunningTests($budget));

        if (ABTestCraft::getInstance()->notifications->sendWeeklySummaryIfDue()) {
            $log[] = 'Sent the weekly summary.';
        }

        // "Don't count orders with these statuses" changed in config/abtestcraft.php: no event says so (R17-R1)
        ABTestCraft::getInstance()->commerce->queueExcludedStatusesRecheck();

        // Not while an update waits for `craft up`, here too: cron runs this command whatever state the site is in,
        // and the emptied cache would fill with nothing but Craft's 503 (R17-S2, R18-X2)
        if (Craft::$app->getUpdates()->getIsUpdatePending()) {
            return $log;
        }

        // The script on every page changed (consent settings in config/abtestcraft.php,
        // or an update): refresh Blitz's cached pages
        if (ABTestCraft::getInstance()->pageCache->clearAllIfPageScriptChanged()) {
            $log[] = 'The script on every page changed, so Blitz\'s cache was cleared.';
        }

        if (ABTestCraft::getInstance()->pageCache->clearIfBlitzIsBackOn()) {
            $log[] = 'Blitz was switched back on, so the tests\' cached pages were cleared.';
        }

        // Once after an update: what 1.11.0 and earlier may have done to variants (R43-1)
        FailOpen::run(
            'Looking for variants to repair',
            fn() => ABTestCraft::getInstance()->variantRepairs->repairOnce()
        );

        // Switched back on by a deploy: pages cached while it was off. Or off without any event, which shows as a
        // running test's page in Blitz (R16-D1)
        ABTestCraft::getInstance()->pageCache->markSwitchedOffIfTestPagesCached();
        if (ABTestCraft::getInstance()->pageCache->wasSwitchedOff()) {
            // (first: it's not done again if clearing a large cache takes longer than this request may)
            ABTestCraft::getInstance()->variantDrafts->catchUpWithPages();
            ABTestCraft::getInstance()->pageCache->clearIfSwitchedBackOn();
            $log[] = 'ABTestCraft was switched back on, so its tests\' cached pages were cleared.';
        }

        return $log;
    }

    /**
     * Each running test's rules, in order of ID
     *
     * @param float|null $budget Seconds to spend (at least one test), carrying
     *     on next time after the last test checked; null for every test
     * @return string[] What happened
     */
    public function checkRunningTests(?float $budget = null): array
    {
        $tests = array_values(array_filter(
            ABTestCraft::getInstance()->tests->getTestsByStatus('active'),
            fn(Test $test) => $test->isRunning()
        ));
        usort($tests, fn(Test $a, Test $b) => $a->id <=> $b->id);
        if ($budget !== null) {
            // The tests after the last one checked first, then from the start
            $cursor = (int) ABTestCraft::getInstance()->state->get(self::CURSOR_STATE_KEY);
            $after = array_filter($tests, fn(Test $test) => $test->id > $cursor);
            $tests = array_merge($after, array_diff_key($tests, $after));
        }

        $log = [];
        $started = microtime(true);
        $last = null;
        foreach ($tests as $i => $test) {
            if ($budget !== null && $i > 0 && microtime(true) - $started >= $budget) {
                break;
            }
            if (($result = $this->checkTest($test)) !== null) {
                $log[] = $result;
            }
            $last = $test->id;
        }
        if ($budget !== null && $last !== null) {
            ABTestCraft::getInstance()->state->set(self::CURSOR_STATE_KEY, (string) $last);
        }

        return $log;
    }

    /**
     * Apply the guardrail and the "When a winner is found" rule to a running
     * test, and send its winner email
     *
     * @return string|null What happened, if anything
     */
    public function checkTest(Test $test): ?string
    {
        if (!$test->id) {
            return null;
        }

        // One check per test at a time (conversions can arrive together)
        $mutex = Craft::$app->getMutex();
        $lock = "abtestcraft-rules-{$test->id}";
        if (!$mutex->acquire($lock)) {
            return null;
        }

        try {
            $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
            if (!$test || !$test->isRunning()) {
                return null;
            }

            $choices = self::choices($test);
            $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

            // Safety first: with several variants, a losing one is switched off and the rest carry on
            if ($stats['guardrail']['triggered'] !== [] && $test->isMultiVariant()) {
                $switchedOff = $this->switchOffVariants($test, $stats, $choices);
                if ($test->getActiveVersionKeys() !== [Test::VARIANT_CONTROL]) {
                    return $switchedOff;
                }
                // The last variant went: stop the test as the guardrail is set to. (Whatever is changed from here
                // on: there's nothing left to test.)
                $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);
                return $this->triggerGuardrail($test, $stats, null, $switchedOff);
            }
            if ($stats['guardrail']['shouldTrigger']) {
                return $this->triggerGuardrail($test, $stats, $choices);
            }

            if (!$stats['isSignificant'] || $stats['winner'] === null) {
                return null;
            }

            // A result that can't be trusted isn't acted on: its owner is told why, once (R21-S1)
            if ($stats['doubt'] !== null && $test->whenWinnerFound !== Test::WINNER_NOTIFY) {
                ABTestCraft::getInstance()->notifications->sendWinnerHeld($test, $stats);
                return null;
            }

            if ($test->whenWinnerFound === Test::WINNER_NOTIFY) {
                ABTestCraft::getInstance()->notifications->checkAndNotifySignificance($test, $stats);
                return null;
            }

            $notShown = $this->whyNotShown($test, $stats['winner']);
            $serve = $test->whenWinnerFound === Test::WINNER_SERVE && $notShown === null;
            // (unless someone paused it while its results were worked out)
            $isStillSet = fn(Test $test) => $test->isRunning() && self::choices($test) === $choices;
            if (!$this->endByItself($test, Activity::BY_WINNER_RULE, $isStillSet, $stats['winner'], $serve)) {
                return null;
            }

            ABTestCraft::getInstance()->notifications->sendWinnerApplied($test, $stats, $notShown);

            return "'{$test->name}' ended automatically: " . $test->getVersionLabel((string) $stats['winner']) . ' won'
                . ($test->isServingWinner() ? ', variant shown to everyone.' : '.');
        } finally {
            $mutex->release($lock);
        }
    }

    /**
     * End and start tests whose scheduled time has come. Ends first: a test can be planned to start the moment
     * another one on its page ends.
     *
     * @return string[]
     */
    public function runSchedules(): array
    {
        return [...$this->endDueTests(), ...$this->startDueTests()];
    }

    /**
     * @return string[]
     */
    private function startDueTests(): array
    {
        $log = [];
        $tests = ABTestCraft::getInstance()->tests;
        $notifications = ABTestCraft::getInstance()->notifications;
        $activity = ABTestCraft::getInstance()->activity;
        $now = Db::prepareDateForDb(new DateTime());

        $dueStarts = TestRecord::find()
            ->where(['status' => [Test::STATUS_DRAFT, Test::STATUS_PAUSED], 'dateDeleted' => null])
            ->andWhere(['not', ['scheduledStartAt' => null]])
            ->andWhere(['<=', 'scheduledStartAt', $now])
            ->all();

        foreach ($dueStarts as $record) {
            $test = $tests->getTestById((int) $record->id);
            if (!$test) {
                continue;
            }

            // Checked again when it's this check's turn: someone may just have started it, or given it a later time
            $result = $tests->changeExclusively($test, fn(): bool|string => self::isDue($test->scheduledStartAt)
                ? $activity->by(Activity::BY_SCHEDULE, fn() => $tests->startTest($test))
                : false) ?? (string) $test->getFirstError('status');
            if ($result === false) {
                continue;
            }
            if ($result !== true && $tests->didStartFailForNow() && $this->triesStartAgain((int) $test->id)) {
                Craft::warning(
                    "Scheduled start of test '{$test->handle}' failed, trying again in a minute: {$result}",
                    __METHOD__
                );
                $log[] = "'{$test->name}' couldn't start yet: {$result}";
                continue;
            }
            ABTestCraft::getInstance()->state->delete(self::START_RETRY_STATE_KEY . $test->id);
            if ($result === true) {
                $notifications->sendScheduledStart($test);
                $log[] = "'{$test->name}' started on schedule.";
                continue;
            }

            // Don't retry every minute for something that stays wrong: clear the schedule and say why
            $test->scheduledStartAt = null;
            TestRecord::updateAll(['scheduledStartAt' => null], ['id' => $test->id]);
            $notifications->sendScheduledStartFailed($test, (string) $result);
            Craft::warning("Scheduled start of test '{$test->handle}' failed: {$result}", __METHOD__);
            $log[] = "'{$test->name}' couldn't start: {$result}";
        }

        return $log;
    }

    /**
     * @return string[]
     */
    private function endDueTests(): array
    {
        $log = [];
        $tests = ABTestCraft::getInstance()->tests;
        $now = Db::prepareDateForDb(new DateTime());

        $dueEnds = TestRecord::find()
            ->where(['status' => [Test::STATUS_RUNNING, Test::STATUS_PAUSED], 'dateDeleted' => null])
            ->andWhere(['not', ['scheduledEndAt' => null]])
            ->andWhere(['<=', 'scheduledEndAt', $now])
            ->all();

        foreach ($dueEnds as $record) {
            $test = $tests->getTestById((int) $record->id);
            if (!$test) {
                continue;
            }

            // A winner only if the result can be called and trusted; serve it if the test is set to
            $choices = self::choices($test);
            $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);
            $winner = $stats['isSignificant'] && $stats['doubt'] === null ? $stats['winner'] : null;
            $notShown = $this->whyNotShown($test, $winner);
            $serve = $test->whenWinnerFound === Test::WINNER_SERVE && $notShown === null;

            // (unless someone gave it a later end time while its results were worked out)
            $isStillDue = fn(Test $test) => self::isDue($test->scheduledEndAt) && self::choices($test) === $choices;
            if ($this->endByItself($test, Activity::BY_SCHEDULE, $isStillDue, $winner, $serve)) {
                ABTestCraft::getInstance()->notifications->sendScheduledEnd($test, $stats, $notShown);
                $log[] = "'{$test->name}' ended on schedule"
                    . ($winner ? ': ' . $test->getVersionLabel((string) $winner) . ' won.' : '.');
            }
        }

        return $log;
    }

    private static function isDue(?DateTime $time): bool
    {
        return $time !== null && $time <= new DateTime();
    }

    /**
     * What someone chose that a test is ended or stopped by without anyone asking. If any of it was changed while the
     * test's results were worked out, nothing happens yet: the next check goes by the new choice.
     *
     * @return array<int, mixed>
     */
    private static function choices(Test $test): array
    {
        return [$test->whenWinnerFound, $test->primaryGoalType, $test->getGuardrail()];
    }

    /**
     * End a test without anyone asking, if it's still set to: that's checked under its lock, on the test as it's
     * stored then. An ended test can't be started again.
     *
     * @param callable(Test): bool $isStillSet
     */
    private function endByItself(Test $test, string $by, callable $isStillSet, ?string $winner, bool $serve): bool
    {
        $tests = ABTestCraft::getInstance()->tests;

        return (bool) $tests->changeExclusively($test, fn(): bool => $isStillSet($test)
            && ABTestCraft::getInstance()->activity->by($by, fn() => $tests->completeTest($test, $winner, $serve)));
    }

    /**
     * Why the winner of a test that's set to show it can't be shown now, or null. A test that ends by itself ends
     * all the same, and its email says so.
     */
    private function whyNotShown(Test $test, ?string $winner): ?string
    {
        return $test->whenWinnerFound === Test::WINNER_SERVE && Variant::isVariantKey($winner)
            ? ABTestCraft::getInstance()->tests->getServeProblem($test, (string) $winner)
            : null;
    }

    /**
     * Whether a scheduled start that failed because the test or the database was busy is tried again at the next
     * check: for an hour after it first failed, not after its time (the checks may have stopped for a while). One
     * lock held for a few seconds used to cancel the start for good (R19-Q5).
     */
    private function triesStartAgain(int $testId): bool
    {
        $state = ABTestCraft::getInstance()->state;
        $since = (int) $state->get(self::START_RETRY_STATE_KEY . $testId);
        // (left from an earlier schedule of this test: a new one starts its own hour)
        if ($since === 0 || $since < time() - 2 * self::START_RETRY_SECONDS) {
            $state->set(self::START_RETRY_STATE_KEY . $testId, (string) time());

            return true;
        }

        return $since > time() - self::START_RETRY_SECONDS;
    }

    /**
     * Switch off the variants the guardrail caught (tests with several
     * variants): their visitors see the original from then on, their results
     * stay as they were, and the rest of the test carries on
     *
     * @param array<int, mixed> $choices choices() from before the results were worked out
     * @return string|null What happened, if anything
     */
    private function switchOffVariants(Test $test, array $stats, array $choices): ?string
    {
        $tests = ABTestCraft::getInstance()->tests;
        $keys = [];
        // Under the test's lock, on the test as it's stored now: someone may have saved its settings (another split),
        // or ended it, while its results were worked out
        $saved = $tests->changeExclusively($test, function () use ($test, $stats, $choices, $tests, &$keys): bool {
            foreach (self::guards($test, $choices) ? $stats['guardrail']['triggered'] : [] as $key) {
                $variant = $test->getVariant($key);
                if (!$variant || $variant->isDisabled()) {
                    continue;
                }
                $variant->disabledAt = new DateTime();
                $variant->disabledReason = $this->describeDrop(
                    $test->getVersionLabel($key),
                    $stats['guardrail']['variants'][$key]
                );
                $keys[] = $key;
            }

            return $keys === [] || ABTestCraft::getInstance()->activity->by(
                Activity::BY_GUARDRAIL,
                fn() => $tests->saveSettings($test),
            );
        });
        $labels = fn(array $keys) => array_map(fn(string $key) => $test->getVersionLabel($key), $keys);
        if (!$saved) {
            // Nothing changed: no history, emails or cache clearing (it's tried again next check)
            Craft::error(
                "The safety guardrail couldn't switch off variants in test '{$test->handle}': "
                    . json_encode($test->getErrors()),
                __METHOD__
            );
            return "'{$test->name}': the guardrail triggered but couldn't switch off "
                . implode(' and ', $labels($stats['guardrail']['triggered'])) . '.';
        }
        if ($keys === []) {
            return null;
        }

        // When no variant is left, the test pauses or ends next and that email covers every variant
        $carriesOn = $test->getActiveVersionKeys() !== [Test::VARIANT_CONTROL];
        foreach ($keys as $key) {
            ABTestCraft::getInstance()->activity->by(
                Activity::BY_GUARDRAIL,
                fn() => ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_VARIANT_SWITCHED_OFF, [
                    'variant' => $test->getVersionLabel($key),
                    'message' => $test->getVariant($key)?->disabledReason,
                ]),
            );
            if ($carriesOn) {
                ABTestCraft::getInstance()->notifications->sendVariantSwitchedOff($test, $key);
            }
        }
        // Its pages change for that variant's visitors
        ABTestCraft::getInstance()->pageCache->clearTestPages($test);

        Craft::warning(
            'Safety guardrail switched off ' . implode(', ', $labels($keys)) . " in test '{$test->handle}'",
            __METHOD__
        );

        return "'{$test->name}': the safety guardrail switched off " . implode(' and ', $labels($keys)) . '.';
    }

    /**
     * Whether the guardrail can still act on a test: it's running, and nobody has just switched the guardrail off, or
     * given it another limit or action
     *
     * @param array<int, mixed> $choices choices() from before the results were worked out
     */
    private static function guards(Test $test, array $choices): bool
    {
        return $test->isRunning() && $test->getGuardrail()['enabled'] && self::choices($test) === $choices;
    }

    /**
     * The guardrail's explanation of a drop, for History and emails
     */
    private function describeDrop(string $label, array $guardrail): string
    {
        $confidence = rtrim(rtrim(number_format($guardrail['confidence'] * 100, 1), '0'), '.');

        return sprintf(
            '%s converted %s%% worse than the original on %s (%s%% of %s visitors, against %s%% of %s), '
            . 'past the %d%% limit. A drop this large is very unlikely to be chance (%s%% confidence, on a test '
            . 'that stays reliable when checked continuously).',
            $label,
            $guardrail['observedDrop'],
            $guardrail['goalLabel'],
            $guardrail['variantRate'],
            number_format((int) $guardrail['visitors'][Test::VARIANT_VARIANT]),
            $guardrail['controlRate'],
            number_format((int) $guardrail['visitors'][Test::VARIANT_CONTROL]),
            $guardrail['drop'],
            $confidence
        );
    }

    /**
     * Pause or end a test whose variant is clearly doing much worse (with
     * several variants, once every one has been switched off)
     *
     * @param array<int, mixed>|null $choices choices() from before the results were worked out. Null: whatever they
     *                                        are by now.
     */
    private function triggerGuardrail(Test $test, array $stats, ?array $choices, ?string $switchedOff = null): ?string
    {
        $guardrail = $stats['guardrail'];
        $tests = ABTestCraft::getInstance()->tests;

        // Under the test's lock, on the test as it's stored now: paused or ended by someone meanwhile, there's
        // nothing left to stop (and their pause keeps its own history)
        $isLeft = false;
        $done = $tests->changeExclusively($test, function () use ($test, $guardrail, $choices, $tests, &$isLeft): bool {
            if ($choices === null ? !$test->isRunning() : !self::guards($test, $choices)) {
                return $isLeft = true;
            }
            $test->guardrailTriggeredAt = new DateTime();
            $test->guardrailMessage = $test->isMultiVariant()
                ? 'Every variant was switched off by the safety guardrail. '
                    . implode(' ', array_filter(array_map(fn($v) => $v->disabledReason, $test->getVariants())))
                : $this->describeDrop('The variant', $guardrail);

            return ABTestCraft::getInstance()->activity->by(
                Activity::BY_GUARDRAIL,
                fn() => $test->getGuardrail()['action'] === Test::GUARDRAIL_END
                    ? $tests->completeTest($test, Test::VARIANT_CONTROL)
                    : $tests->pauseTest($test),
            );
        });
        if ($isLeft) {
            return $switchedOff;
        }

        if (!$done) {
            Craft::error("The safety guardrail couldn't stop test '{$test->handle}'", __METHOD__);
            return "'{$test->name}': the guardrail triggered but couldn't stop the test.";
        }

        Craft::warning("Safety guardrail stopped test '{$test->handle}': {$test->guardrailMessage}", __METHOD__);
        ABTestCraft::getInstance()->notifications->sendGuardrailTriggered($test);

        return trim(($switchedOff ? $switchedOff . ' ' : '') . "'{$test->name}' was "
            . ($test->status === Test::STATUS_PAUSED ? 'paused' : 'ended') . ' by its safety guardrail.');
    }
}
