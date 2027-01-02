<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\services\TrackingService;

/**
 * A test's results as the plugin stores them: the numbers of each day, and the visitors behind the conversions
 */
final class StoredResults
{
    /**
     * Some of a version's visitors who came at the same time
     *
     * @param array{0: int, 1?: int, 2?: int, 3?: int} $numbers How many, how many of them converted, how many were
     *     missed when they came, and how many of those converted
     * @param string|null $goal What they converted on, if that's asked for
     */
    public static function add(
        Test $test,
        string $version,
        array $numbers,
        string $at = 'now',
        ?string $goal = null,
    ): void {
        [$visitors, $converted, $missed, $missedConverted] = $numbers + [1 => 0, 0, 0];
        $at = new DateTime($at);
        self::addToDay($test, $version, null, $at, $visitors, $converted);
        if ($goal !== null) {
            self::addToDay($test, $version, $goal, $at, 0, $converted);
        }
        if ($missed > 0) {
            self::addToDay($test, $version, TrackingService::MISSED, $at, $missed, 0);
        }
        $ids = self::visitors($test, $version, $converted, $at, $missedConverted);
        foreach (array_filter([TrackingService::ANY_GOAL, $goal]) as $type) {
            self::goals($test, $ids, $type, $at);
        }
    }

    /**
     * Visitors of a version
     *
     * @param int $missed How many of them were missed when they came
     * @return string[] Their IDs
     */
    public static function visitors(Test $test, string $version, int $count, DateTime $at, int $missed = 0): array
    {
        $date = Db::prepareDateForDb($at);
        $ids = array_map(fn() => StringHelper::UUID(), range(1, max(1, $count)));
        $ids = array_slice($ids, 0, $count);
        self::insert('{{%abtestcraft_visitors}}', [
            'testId', 'visitorId', 'variant', 'converted', 'dateCreated', 'dateUpdated', 'uid',
        ], array_map(fn(string $id) => [$test->id, $id, $version, true, $date, $date, StringHelper::UUID()], $ids));
        self::goals($test, array_slice($ids, 0, $missed), TrackingService::MISSED, $at);

        return $ids;
    }

    /**
     * What the breakdown has of a group of visitors
     *
     * @param array<string, array{int, int}> $versions How many of them there are of each version, and how many converted
     */
    public static function addGroup(Test $test, string $dimension, string $value, array $versions): void
    {
        $any = TrackingService::ANY_GOAL;
        $of = ['testId' => $test->id, 'date' => SiteTime::date(new DateTime()), 'dimension' => $dimension, 'value' => $value];
        foreach ($versions as $version => [$visitors, $converted]) {
            foreach (array_filter([$any, $test->primaryGoalType]) as $goal) {
                $numbers = ['visitors' => $goal === $any ? $visitors : 0, 'convertedVisitors' => $converted];
                $row = $of + ['variant' => $version, 'goalType' => $goal] + $numbers;
                // (The table has no dates of its own, which Db::insert() would add)
                Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_segment_stats}}', $row)->execute();
            }
        }
    }

    /**
     * The variants get other shares of the traffic, from noon on a day
     *
     * @param int|array<string, int> $shares The first one's, or each one's
     */
    public static function changeSplit(Test $test, int|array $shares, string $on): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $split = fn(): string => $activity->describeSettings($test)['trafficSplit']['value'];
        $change = ['label' => 'Traffic split', 'from' => $split()];
        $shares = is_array($shares) ? $shares : [Variant::KEY_FIRST => $shares];
        foreach ($test->getVariants() as $variant) {
            $variant->trafficShare = $shares[$variant->key] ?? $variant->trafficShare;
            $row = ['testId' => $test->id, 'key' => $variant->key];
            Db::update('{{%abtestcraft_variants}}', ['trafficShare' => $variant->trafficShare], $row);
        }
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
        $change['to'] = $split();
        $item = $activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [$change]]);
        $noon = SiteTime::at(new DateTime($on))->setTime(12, 0);
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb($noon)], ['id' => $item->id]);
    }

    /** Takes all of it away again */
    public static function remove(Test $test): void
    {
        foreach (['daily_stats', 'segment_stats', 'visitors', 'visitor_goals'] as $table) {
            Db::delete("{{%abtestcraft_$table}}", ['testId' => $test->id]);
        }
    }

    /**
     * @param string[] $visitorIds
     */
    private static function goals(Test $test, array $visitorIds, string $type, DateTime $at): void
    {
        $date = Db::prepareDateForDb($at);
        self::insert('{{%abtestcraft_visitor_goals}}', [
            'testId', 'visitorId', 'goalType', 'dateCreated', 'dateUpdated', 'uid',
        ], array_map(fn(string $id) => [$test->id, $id, $type, $date, $date, StringHelper::UUID()], $visitorIds));
    }

    private static function addToDay(
        Test $test,
        string $version,
        ?string $goal,
        DateTime $at,
        int $visitors,
        int $converted,
    ): void {
        $day = ['testId' => $test->id, 'date' => SiteTime::date($at), 'variant' => $version, 'goalType' => $goal];
        $record = DailyStatsRecord::findOne($day) ?? new DailyStatsRecord($day);
        $record->impressions ??= 0;
        $record->conversions += $converted;
        $record->visitors += $visitors;
        $record->convertedVisitors += $converted;
        $record->save(false);
    }

    /**
     * @param string[] $columns
     * @param array<array<mixed>> $rows
     */
    private static function insert(string $table, array $columns, array $rows): void
    {
        foreach (array_chunk($rows, 1000) as $chunk) {
            Db::batchInsert($table, $columns, $chunk);
        }
    }
}
