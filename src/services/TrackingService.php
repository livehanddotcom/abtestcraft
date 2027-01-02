<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use yii\db\Expression;
use yii\db\IntegrityException;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\jobs\CheckTestRulesJob;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\ABTestCraft;
use DateTime;

/**
 * Tracking service - handles impressions and conversions
 */
class TrackingService extends Component
{
    /** When a conversion last had the test's rules checked, in the plugin's state (then the test's ID) */
    public const RULES_CHECKED_KEY = 'rulesAfterConversion.';

    /** Visitor goal slot for a visitor's first conversion of any goal type */
    public const ANY_GOAL = '*';

    /**
     * Where others have a goal's type: in a daily stats row, its visitors were missed when they came; in a visitor's
     * goals, this one was (recordMissedVisitor())
     */
    public const MISSED = 'missed';

    private const COUNTER_COLUMNS = ['impressions', 'conversions', 'visitors', 'convertedVisitors'];

    /**
     * Record an impression for a test
     */
    public function recordImpression(Test $test, string $variant): bool
    {
        try {
            if (!ABTestCraft::getInstance()->cloudflareCopies->isReported()) {
                $this->incrementDailyStat((int) $test->id, $variant, null, 'impressions');
            }
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to save impression record for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
            return false;
        }

        return true;
    }

    /**
     * Count a newly assigned visitor in today's stats. Visitor counts live in
     * the daily stats (not just the visitor records), so results don't change
     * when old visitor records are cleaned up.
     */
    public function recordNewVisitor(Test $test, string $variant): bool
    {
        try {
            $this->incrementDailyStat((int) $test->id, $variant, null, 'visitors');
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to count new visitor for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
            return false;
        }

        return true;
    }

    /**
     * A visitor who has just been counted was missed when they came: their browser put them in the test, and its report
     * of that didn't get here. They're known only as they came back or reached a goal. Others who were missed did
     * neither, and nobody knows of them. So a version whose visitors are missed seems to convert better than it does,
     * unless those found later can be told from the others (ConvertedVisitors).
     */
    public function recordMissedVisitor(Test $test, string $variant, string $visitorId): void
    {
        $testId = (int) $test->id;
        try {
            if (!$this->claimConversionSlot($testId, $visitorId, self::MISSED)) {
                return;
            }
            try {
                $this->incrementDailyStat($testId, $variant, self::MISSED, 'visitors');
            } catch (\Throwable $e) {
                $this->releaseConversionSlot($testId, $visitorId, self::MISSED);
                throw $e;
            }
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to note a missed visitor for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * The report of someone who was missed has come after all. They had clicked on before it was through, so what they
     * did next got here first.
     */
    public function forgetMissedVisitor(Test $test, string $variant, string $visitorId): void
    {
        $slot = ['testId' => (int) $test->id, 'visitorId' => $visitorId, 'goalType' => self::MISSED];
        try {
            $marks = '{{%abtestcraft_visitor_goals}}';
            $noted = (new Query())->select(['dateCreated'])->from($marks)->where($slot)->scalar();
            $date = is_string($noted) ? DateTimeHelper::toDateTime($noted) : false;
            if ($date && Db::delete($marks, $slot) > 0) {
                $this->decrementDailyStat((int) $test->id, $variant, self::MISSED, 'visitors', $date);
            }
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to take back a missed visitor for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * Record a conversion for a test.
     *
     * Results are per visitor: each visitor counts once per goal type, and
     * once for "any goal" on their first conversion, whatever the counting
     * mode. The counting mode only decides what the raw "conversions" total
     * counts: one per goal type (default), the first conversion only, or every
     * conversion. Each claim is an atomic insert on a unique row, so
     * simultaneous requests can't count the same thing twice.
     */
    public function recordConversion(Test $test, string $conversionType, ?int $goalId = null): bool
    {
        // Get visitor record
        $visitorRecord = ABTestCraft::getInstance()->assignment->findVisitor($test);

        if (!$visitorRecord) {
            // Info: any request with a made-up visitor ID gets here (see TrackController)
            Craft::info(
                "ABTestCraft: Cannot record conversion - visitor not found for test '{$test->handle}'",
                __METHOD__
            );
            return false;
        }

        return $this->recordVisitorConversion($test, $visitorRecord, $conversionType, $goalId);
    }

    /**
     * Record a conversion for a given visitor, rather than the one whose
     * cookies are on the request. Commerce orders use this: an order can
     * complete in a payment provider's webhook, without the visitor.
     *
     * @param DateTime|null $date The day it counts on (today by default); an
     *                            order counted again after a status change counts
     *                            on the day it was placed
     * @param bool $checkLater Run the test's rules (guardrail, winner) in a
     *                         queue job instead of now, so checkout isn't slowed
     */
    public function recordVisitorConversion(
        Test $test,
        VisitorRecord $visitorRecord,
        string $conversionType,
        ?int $goalId = null,
        ?DateTime $date = null,
        bool $checkLater = false,
    ): bool {
        $testId = (int) $test->id;
        $visitorId = $visitorRecord->visitorId;
        $variant = $visitorRecord->variant;

        // A variant the safety guardrail switched off keeps the results it had then
        if (!$test->isVersionActive($variant)) {
            return false;
        }

        // Claimed together: if the second claim fails (its table locked), the first is let go, so a later attempt
        // counts both. Failing here returns false like a failed count, so an order's purchase isn't left marked as
        // counted (R16-L1)
        $firstOfType = false;
        try {
            $firstOfType = $this->claimConversionSlot($testId, $visitorId, $conversionType, $date);
            $firstOfAny = $this->claimConversionSlot($testId, $visitorId, self::ANY_GOAL, $date);
        } catch (\Throwable $e) {
            if ($firstOfType) {
                $this->releaseConversionSlot($testId, $visitorId, $conversionType);
            }
            Craft::error("Failed to record conversion for test '{$test->handle}': " . $e->getMessage(), __METHOD__);
            return false;
        }

        $mode = ABTestCraft::getInstance()->getSettings()->conversionCountingMode ?? Settings::COUNTING_PER_GOAL_TYPE;
        $countConversion = match ($mode) {
            Settings::COUNTING_FIRST_ONLY => $firstOfAny,
            Settings::COUNTING_UNLIMITED => true,
            default => $firstOfType,
        };

        if (!$countConversion && !$firstOfType && !$firstOfAny) {
            return true; // Already counted
        }

        // Atomic increments, deliberately not in a transaction: a row inserted
        // in an open transaction isn't visible to concurrent requests, which
        // would then insert duplicates
        try {
            // One update per row: the whole test's row and the goal type's row
            $anyColumns = array_keys(array_filter([
                'conversions' => $countConversion,
                'convertedVisitors' => $firstOfAny,
            ]));
            $typeColumns = array_keys(array_filter([
                'conversions' => $countConversion,
                'convertedVisitors' => $firstOfType,
            ]));
            if ($anyColumns !== []) {
                $this->incrementDailyStat($testId, $variant, null, $anyColumns, $date);
            }
            $anyCounted = true;
            if ($typeColumns !== []) {
                $this->incrementDailyStat($testId, $variant, $conversionType, $typeColumns, $date);
            }
        } catch (\Throwable $e) {
            // Not counted, so free the claims and let a later attempt count it: only the ones not counted (the
            // whole test's row counted and the goal type's failed: a later attempt counts the goal type only)
            if ($firstOfType) {
                $this->releaseConversionSlot($testId, $visitorId, $conversionType);
            }
            if ($firstOfAny && !($anyCounted ?? false)) {
                $this->releaseConversionSlot($testId, $visitorId, self::ANY_GOAL);
            }
            Craft::error(
                "Failed to record conversion for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
            return false;
        }

        // The same first conversions, by the groups the visitor was in when assigned
        ABTestCraft::getInstance()->segments->recordConversion(
            $test,
            $visitorRecord,
            $conversionType,
            $firstOfType,
            $firstOfAny,
            $date
        );

        // Visitor-level record (converted flag, latest conversion) last; the
        // conversion is already counted if this fails, so just log it
        $visitorRecord->converted = true;
        $visitorRecord->conversionType = $conversionType;
        $visitorRecord->goalId = $goalId;
        $visitorRecord->dateConverted = Db::prepareDateForDb(new DateTime());

        if (!$visitorRecord->save()) {
            Craft::warning(
                "Conversion counted for test '{$test->handle}' but visitor record not updated: " .
                json_encode($visitorRecord->getErrors()),
                __METHOD__
            );
        }

        // Check if test has reached significance (outside transaction)
        if ($checkLater) {
            $this->queueRulesCheck($test);
        } else {
            $this->checkSignificance($test);
        }

        return true;
    }

    /**
     * Take back a visitor's conversion of one goal type, as if it never
     * happened: an order that stopped counting (its status is now excluded)
     * and was the visitor's only counted one. The visitor is no longer a
     * converted visitor for that goal on the day it counted, nor for "any
     * goal" if it was their only goal. The raw "all events" total goes down
     * as it went up when the slot was claimed (counting per goal type, or
     * first conversion only), so counting the order again later doesn't
     * count it twice; counting every conversion, see takeBackEvent(). Each
     * counted on the day its slot was claimed (see claimConversionSlot).
     *
     * Run it in a transaction: an error is thrown, so that all of it happens or nothing (R19-Q7).
     */
    public function takeBackConversion(Test $test, VisitorRecord $visitorRecord, string $conversionType): void
    {
        $testId = (int) $test->id;
        $visitorId = $visitorRecord->visitorId;
        $variant = $visitorRecord->variant;
        $table = '{{%abtestcraft_visitor_goals}}';

        $slots = (new Query())
            ->select(['goalType', 'dateCreated'])
            ->from($table)
            ->where(['testId' => $testId, 'visitorId' => $visitorId])
            ->pairs();
        if (!array_key_exists($conversionType, $slots)) {
            return; // never counted, or already taken back
        }

        $date = DateTimeHelper::toDateTime($slots[$conversionType]) ?: new DateTime();

        // "Any goal" goes too when this was the visitor's only goal
        $others = array_diff(array_keys($slots), [$conversionType, self::ANY_GOAL, self::MISSED]);
        $anyDate = ($others === [] && isset($slots[self::ANY_GOAL]))
            ? DateTimeHelper::toDateTime($slots[self::ANY_GOAL])
            : null;

        $mode = ABTestCraft::getInstance()->getSettings()->conversionCountingMode ?? Settings::COUNTING_PER_GOAL_TYPE;
        $this->deleteConversionSlot($testId, $visitorId, $conversionType);
        $this->decrementDailyStat($testId, $variant, $conversionType, 'convertedVisitors', $date);
        $segments = ABTestCraft::getInstance()->segments;
        $segments->takeBackConversion($test, $visitorRecord, $conversionType, $date);
        if ($mode === Settings::COUNTING_PER_GOAL_TYPE) {
            $this->decrementDailyStat($testId, $variant, $conversionType, 'conversions', $date);
            $this->decrementDailyStat($testId, $variant, null, 'conversions', $date);
        }

        if ($anyDate instanceof DateTime) {
            $this->deleteConversionSlot($testId, $visitorId, self::ANY_GOAL);
            $this->decrementDailyStat($testId, $variant, null, 'convertedVisitors', $anyDate);
            $segments->takeBackConversion($test, $visitorRecord, self::ANY_GOAL, $anyDate);
            if ($mode === Settings::COUNTING_FIRST_ONLY) {
                $this->decrementDailyStat($testId, $variant, $conversionType, 'conversions', $anyDate);
                $this->decrementDailyStat($testId, $variant, null, 'conversions', $anyDate);
            }
            // (not the record's save(): run again after a deadlock, it would think it's saved)
            VisitorRecord::updateAll(['converted' => false], ['id' => $visitorRecord->id]);
            $visitorRecord->converted = false;
        }
    }

    /**
     * Take back one event from the raw "all events" total, when the counting
     * mode counts every conversion: an order that stopped counting (its
     * status is now excluded), on the day it was counted. Counting it again
     * later adds it back. (The other modes count only first conversions,
     * which takeBackConversion() handles.)
     */
    public function takeBackEvent(
        Test $test,
        VisitorRecord $visitorRecord,
        string $conversionType,
        DateTime $date,
    ): void {
        $mode = ABTestCraft::getInstance()->getSettings()->conversionCountingMode ?? Settings::COUNTING_PER_GOAL_TYPE;
        if ($mode !== Settings::COUNTING_UNLIMITED) {
            return;
        }

        $this->decrementDailyStat((int) $test->id, $visitorRecord->variant, $conversionType, 'conversions', $date);
        $this->decrementDailyStat((int) $test->id, $visitorRecord->variant, null, 'conversions', $date);
    }

    /**
     * Run a test's rules (guardrail, "When a winner is found", winner email)
     * in a queue job. One job per test at a time, however many orders come in.
     */
    public function queueRulesCheck(Test $test): void
    {
        try {
            $key = CheckTestRulesJob::cacheKey((int) $test->id);
            $cache = Craft::$app->getCache();
            if ($cache->get($key)) {
                return; // already queued
            }
            // With a cache that keeps nothing, the database says whether a check is waiting (R13 J4)
            $state = ABTestCraft::getInstance()->state;
            $queuedAt = $state->get(CheckTestRulesJob::stateKey((int) $test->id));
            if (is_numeric($queuedAt) && (int) $queuedAt > time() - 600) {
                return;
            }
            $cache->set($key, true, 600);
            $state->set(CheckTestRulesJob::stateKey((int) $test->id), (string) time());
            QueuedJobs::push(new CheckTestRulesJob(['testId' => (int) $test->id]));
        } catch (\Throwable $e) {
            Craft::error("Queueing the rules check for test '{$test->handle}' failed: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Claim a conversion slot for a visitor: a goal type, or '*' for any
     * goal. Returns false if it was already claimed. The unique index on
     * (testId, visitorId, goalType) makes this safe under concurrency.
     */
    private function claimConversionSlot(int $testId, string $visitorId, string $slot, ?DateTime $date = null): bool
    {
        $table = '{{%abtestcraft_visitor_goals}}';
        $key = ['testId' => $testId, 'visitorId' => $visitorId, 'goalType' => $slot];

        // Cheap check first, so the common duplicate case doesn't log a DB error
        if ((new Query())->from($table)->where($key)->exists()) {
            return false;
        }

        // Created on the day it counts on, which taking it back relies on
        $created = Db::prepareDateForDb($date ?? new DateTime());
        $now = Db::prepareDateForDb(new DateTime());
        try {
            Craft::$app->getDb()->createCommand()->insert($table, $key + [
                'dateCreated' => $created,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
        } catch (IntegrityException) {
            return false; // Another request claimed it at the same moment
        }

        return true;
    }

    private function releaseConversionSlot(int $testId, string $visitorId, string $slot): void
    {
        try {
            $this->deleteConversionSlot($testId, $visitorId, $slot);
        } catch (\Throwable $e) {
            Craft::error("Failed to release conversion slot: " . $e->getMessage(), __METHOD__);
        }
    }

    private function deleteConversionSlot(int $testId, string $visitorId, string $slot): void
    {
        Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_visitor_goals}}', [
            'testId' => $testId,
            'visitorId' => $visitorId,
            'goalType' => $slot,
        ])->execute();
    }

    /**
     * Atomically add 1 to one of today's counters for a variant.
     *
     * A read-modify-write through the ActiveRecord lost counts under
     * concurrent traffic (about 26-48% of impressions at 20 concurrent
     * requests). The increment is a single UPDATE; a missing row is created
     * under a mutex and re-checked, so simultaneous first hits of the day
     * don't create duplicate rows (the unique index can't prevent those when
     * goalType is NULL).
     *
     * @param string|string[] $column 'impressions', 'conversions', 'visitors' or 'convertedVisitors' (several
     *                               are added to together, in one statement)
     * @param DateTime|null $date The day (today by default)
     */
    private function incrementDailyStat(
        int $testId,
        string $variant,
        ?string $goalType,
        string|array $column,
        ?DateTime $date = null,
    ): void {
        $columns = (array) $column;
        foreach ($columns as $name) {
            if (!in_array($name, self::COUNTER_COLUMNS, true)) {
                throw new \InvalidArgumentException("Invalid stats column: {$name}");
            }
        }

        $condition = [
            'testId' => $testId,
            'date' => self::statsDate($date),
            'variant' => $variant,
            'goalType' => $goalType,
        ];

        if ($this->incrementExistingDailyStat($condition, $columns)) {
            return;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = 'abtestcraft-daily-stats-' . md5(json_encode($condition));

        if (!$mutex->acquire($lockName, 5)) {
            throw new \RuntimeException("Could not acquire stats lock for test {$testId}");
        }

        try {
            // Another request may have created the row while we waited
            if ($this->incrementExistingDailyStat($condition, $columns)) {
                return;
            }

            // Audit columns set explicitly so this doesn't depend on the
            // connection using Craft's command class
            $now = Db::prepareDateForDb(new DateTime());
            $counters = array_fill_keys(self::COUNTER_COLUMNS, 0);
            foreach ($columns as $name) {
                $counters[$name] = 1;
            }
            $row = $condition + $counters + [
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ];
            SegmentsService::retried(
                fn() => Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_daily_stats}}', $row)->execute()
            );
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Subtract 1 from one of a day's counters, never below zero
     */
    private function decrementDailyStat(
        int $testId,
        string $variant,
        ?string $goalType,
        string $column,
        DateTime $date,
    ): void {
        if (!in_array($column, self::COUNTER_COLUMNS, true)) {
            throw new \InvalidArgumentException("Invalid stats column: {$column}");
        }

        SegmentsService::retried(fn() => Craft::$app->getDb()->createCommand()
            ->update('{{%abtestcraft_daily_stats}}', [
                $column => new Expression("[[{$column}]] - 1"),
                'dateUpdated' => Db::prepareDateForDb(new DateTime()),
            ], [
                'and',
                ['testId' => $testId, 'date' => self::statsDate($date), 'variant' => $variant, 'goalType' => $goalType],
                ['>', $column, 0],
            ])
            ->execute());
    }

    /**
     * The stats day for a moment: its date in the site's time zone, like the
     * daily stats themselves
     */
    public static function statsDate(?DateTime $date = null): string
    {
        // Not Craft::$app->getTimeZone(): in the control panel that's the person's own time zone
        return SiteTime::date($date);
    }

    /**
     * Single-statement increment of an existing daily stats row.
     *
     * @phpstan-impure
     * @param string[] $columns
     * @return bool Whether a row existed (and was incremented)
     */
    private function incrementExistingDailyStat(array $condition, array $columns): bool
    {
        $set = [];
        foreach ($columns as $column) {
            $set[$column] = new Expression("[[{$column}]] + 1");
        }

        return SegmentsService::retried(fn() => Craft::$app->getDb()->createCommand()
            ->update('{{%abtestcraft_daily_stats}}', $set + [
                'dateUpdated' => Db::prepareDateForDb(new DateTime()),
            ], $condition)
            ->execute()) > 0;
    }

    /**
     * Record conversion by test handle (used by tracking endpoint)
     *
     * @param int|null $goalId The goal ID the page sent: no longer used (the goal's current ID is
     *                         recorded), kept so existing callers still work
     */
    public function recordConversionByHandle(string $testHandle, string $conversionType, ?int $goalId = null): bool
    {
        $test = ABTestCraft::getInstance()->tests->getTestByHandle($testHandle);

        if (!$test || !$test->isRunning()) {
            return false;
        }

        // Only a goal the test has, turned on, and counted in the browser: the
        // endpoint is open to anyone, so a made-up report of another type
        // mustn't count (towards "any goal", say, on a test whose goals are
        // all counted on the server).
        $goal = ABTestCraft::getInstance()->goals->getGoalByTestAndType((int) $test->id, $conversionType);
        if (!$goal || !$goal->isEnabled || $goal->isServerSide()) {
            return false;
        }

        // Smart-mode form goals are counted on the server when the form plugin
        // accepts the submission (FormSubmissionService). Refuse browser reports
        // of them, including from pages cached with an older tracking script,
        // so a submission is never counted twice.
        if ($conversionType === Goal::TYPE_FORM && $goal->isSmartMode()) {
            return false;
        }

        // The goal's current ID, not the posted one: saving a test recreates its
        // goals, so a page cached before then sends an older ID
        return $this->recordConversion($test, $conversionType, (int) $goal->id);
    }

    /**
     * Get total impressions for a test
     */
    public function getTotalImpressions(Test $test): array
    {
        $stats = (new Query())
            ->select(['variant', 'SUM(impressions) as total'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id])
            ->groupBy(['variant'])
            ->all();

        $result = ['control' => 0, 'variant' => 0];

        foreach ($stats as $stat) {
            $result[$stat['variant']] = (int) $stat['total'];
        }

        return $result;
    }

    /**
     * Get total conversions for a test
     */
    public function getTotalConversions(Test $test): array
    {
        $stats = (new Query())
            ->select(['variant', 'SUM(conversions) as total'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id])
            ->andWhere(['goalType' => null])
            ->groupBy(['variant'])
            ->all();

        $result = ['control' => 0, 'variant' => 0];

        foreach ($stats as $stat) {
            $result[$stat['variant']] = (int) $stat['total'];
        }

        return $result;
    }

    /**
     * Get unique visitors for a test
     */
    public function getUniqueVisitors(Test $test): array
    {
        $stats = (new Query())
            ->select(['variant', 'COUNT(*) as total'])
            ->from('{{%abtestcraft_visitors}}')
            ->where(['testId' => $test->id])
            ->groupBy(['variant'])
            ->all();

        $result = ['control' => 0, 'variant' => 0];

        foreach ($stats as $stat) {
            $result[$stat['variant']] = (int) $stat['total'];
        }

        return $result;
    }

    /**
     * After a conversion: the safety guardrail, "When a winner is found" and
     * the winner email (see TestRulesService). At most once a minute per
     * test: on a test with 400,000 buyers it took 0.6 s and 54 MB per
     * converting visitor (R10). The once-a-minute check covers the rest.
     */
    private function checkSignificance(Test $test): void
    {
        try {
            $cache = Craft::$app->getCache();
            $key = "abtestcraft-rules-after-conversion-{$test->id}";
            $last = $cache->get($key);
            if (is_int($last) && $last > time() - 60) {
                return;
            }
            // A cache that keeps nothing would check on every conversion (R13 J4): the database has the time too,
            // read only when the cache doesn't have it
            $state = ABTestCraft::getInstance()->state;
            $stateKey = self::RULES_CHECKED_KEY . $test->id;
            $stored = $last === false ? $state->get($stateKey) : null;
            if (is_numeric($stored) && (int) $stored > time() - 60) {
                return;
            }
            $cache->set($key, time(), 60);
            $state->set($stateKey, (string) time());
            ABTestCraft::getInstance()->rules->checkTest($test);
        } catch (\Throwable $e) {
            // The conversion is already counted
            Craft::error("Checking test '{$test->handle}' after a conversion failed: " . $e->getMessage(), __METHOD__);
        }
    }
}
