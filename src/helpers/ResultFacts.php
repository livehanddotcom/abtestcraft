<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\db\Query;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\services\ActivityService;
use livehand\abtestcraft\services\TrackingService;

/**
 * What a test's result depends on besides its numbers: its goals that are on, what was changed about it while it ran,
 * and each day's visitors if its traffic split was. Asked for in many places while a result is worked out, so they're
 * read once for that, and for all the tests of a list together (each test in the list took about six statements).
 */
final class ResultFacts
{
    /** @var int[]|null The tests whose results are being worked out now */
    private static ?array $testIds = null;

    /** @var array<int, Goal[]>|null By test ID */
    private static ?array $goals = null;

    /** @var array<int, array<array{at: string, changes: array<array<string, mixed>>}>>|null By test ID */
    private static ?array $changes = null;

    /** @var array<int, array<array{date: string, variant: string, goalType: ?string, visitors: int|string}>>|null */
    private static ?array $days = null;

    /**
     * Works out these tests' results: what's here is read once meanwhile, and forgotten afterwards
     *
     * @template T
     * @param array<int|null> $testIds
     * @param \Closure(): T $work
     * @return T
     */
    public static function during(array $testIds, \Closure $work): mixed
    {
        if (self::$testIds !== null) {
            return $work();
        }
        self::$testIds = array_values(array_unique(array_map('intval', array_filter($testIds))));
        try {
            return $work();
        } finally {
            self::$testIds = self::$goals = self::$changes = self::$days = null;
        }
    }

    /**
     * @return Goal[] The test's goals that are on
     */
    public static function goals(int $testId): array
    {
        $service = ABTestCraft::getInstance()->goals;
        if (!in_array($testId, self::$testIds ?? [], true)) {
            return $service->getEnabledGoalsByTestId($testId);
        }
        self::$goals ??= $service->getEnabledGoalsByTestIds(self::$testIds);

        return self::$goals[$testId] ?? [];
    }

    /**
     * What's in the test's history about its settings, the last first
     *
     * @return array<array{at: string, changes: array<array<string, mixed>>}> `at` as it's stored
     */
    public static function settingsChanges(int $testId): array
    {
        if (!in_array($testId, self::$testIds ?? [], true)) {
            return self::readChanges([$testId])[$testId] ?? [];
        }
        self::$changes ??= self::readChanges(self::$testIds);

        return self::$changes[$testId] ?? [];
    }

    /**
     * How many visitors each version had on each day, for a test whose traffic split was changed. Those who were missed
     * when they came are in rows of their own (TrackingService::MISSED) as well.
     *
     * @return array<array{date: string, variant: string, goalType: ?string, visitors: int|string}>
     */
    public static function days(int $testId): array
    {
        if (!in_array($testId, self::$testIds ?? [], true)) {
            return self::readDays([$testId])[$testId] ?? [];
        }
        $hasOtherSplit = fn(int $id): bool => in_array(
            ActivityService::TRAFFIC_SPLIT,
            array_column(array_merge(...array_column(self::settingsChanges($id), 'changes')), 'label'),
            true,
        );
        self::$days ??= self::readDays(array_filter(self::$testIds, $hasOtherSplit));

        return self::$days[$testId] ?? [];
    }

    /**
     * @param int[] $testIds
     * @return array<int, array<array{date: string, variant: string, goalType: ?string, visitors: int|string}>>
     */
    private static function readDays(array $testIds): array
    {
        $rows = (new Query())
            ->select(['testId', 'date', 'variant', 'goalType', 'visitors' => 'SUM([[visitors]])'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $testIds])
            ->andWhere(['or', ['goalType' => null], ['goalType' => TrackingService::MISSED]])
            ->groupBy(['testId', 'date', 'variant', 'goalType'])
            ->all();
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row['testId']][] = $row;
        }

        return $found;
    }

    /**
     * @param int[] $testIds
     * @return array<int, array<array{at: string, changes: array<array<string, mixed>>}>>
     */
    private static function readChanges(array $testIds): array
    {
        $rows = (new Query())
            ->select(['testId', 'eventAt', 'data'])
            ->from('{{%abtestcraft_activity}}')
            ->where(['testId' => $testIds, 'type' => Activity::TYPE_SETTINGS])
            ->orderBy(['eventAt' => SORT_DESC, 'id' => SORT_DESC])
            ->all();
        $found = [];
        foreach ($rows as $row) {
            $data = Json::decodeIfJson($row['data']);
            $changes = is_array($data) ? array_filter((array) ($data['changes'] ?? []), 'is_array') : [];
            $found[(int) $row['testId']][] = ['at' => (string) $row['eventAt'], 'changes' => $changes];
        }

        return $found;
    }
}
