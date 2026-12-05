<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

/**
 * Stats service - calculates test results and statistical significance.
 *
 * Results are per visitor: the conversion rate is the share of visitors
 * assigned to a version who converted on the test's primary goal (any goal
 * when none is set). Each visitor is one trial, which is what the
 * chi-squared test assumes. Page views and raw conversion totals are
 * reported alongside but don't drive the result.
 *
 * A winner is only called once each version has reached the planned sample
 * size and the test has run the minimum number of days. Until then the
 * confidence shown is provisional: checking a result over and over and
 * stopping the first time it looks significant produces false winners.
 */
class StatsService extends Component
{
    /** Below this many visitors in a version, significance isn't calculated */
    private const MIN_VISITORS = 10;

    /** Sample ratio mismatch is flagged below this p-value... */
    private const SRM_P_VALUE = 0.001;

    /** ...once at least this many visitors are in the test */
    private const SRM_MIN_VISITORS = 100;

    /** Planned visitors per version when there's no baseline rate yet */
    private const DEFAULT_SAMPLE_SIZE = 1000;

    private const CACHE_PREFIX = 'abtestcraft_stats_v4_';


    /**
     * Summary stats for several tests from one query (Tests index page)
     *
     * @param Test[] $tests
     * @return array<int, array> Keyed by test ID
     */
    public function getBatchTestStats(array $tests): array
    {
        if (empty($tests)) {
            return [];
        }

        $ids = array_map(fn(Test $test) => (int) $test->id, $tests);
        ABTestCraft::getInstance()->variants->preload($ids);
        $totals = $this->loadTotals($ids);

        $result = [];
        foreach ($tests as $test) {
            $result[$test->id] = $this->buildStats($test, $totals[$test->id] ?? []);
        }

        return $result;
    }

    /**
     * Full stats for a test (results page, console, notifications).
     * Cached for completed tests, whose numbers no longer change.
     */
    public function getTestStats(Test $test): array
    {
        $cacheKey = self::CACHE_PREFIX . $test->id;
        $fingerprint = $this->getFingerprint($test);

        if ($test->isCompleted() && $test->id !== null) {
            $cached = Craft::$app->getCache()->get($cacheKey);
            if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint) {
                return $cached['stats'];
            }
        }

        $totals = $this->loadTotals([(int) $test->id]);
        $stats = $this->buildStats($test, $totals[$test->id] ?? []);
        $stats['dailyStats'] = $this->getDailyStats($test);
        // Results by group (see SegmentsService)
        $stats['breakdown'] = ABTestCraft::getInstance()->segments->getBreakdown($test);
        $stats['breakdownSince'] = ABTestCraft::getInstance()->segments->getBreakdownSince($test);

        if ($test->isCompleted() && $test->id !== null) {
            Craft::$app->getCache()->set($cacheKey, ['fingerprint' => $fingerprint, 'stats' => $stats], 0);
        }

        return $stats;
    }

    /**
     * Stats without the per-day breakdown (one query): used after each
     * conversion and by the scheduled check
     */
    public function getSummaryStats(Test $test): array
    {
        $totals = $this->loadTotals([(int) $test->id]);

        return $this->buildStats($test, $totals[$test->id] ?? []);
    }

    /**
     * Invalidate cached stats for a test
     */
    public function invalidateStatsCache(int $testId): void
    {
        Craft::$app->getCache()->delete(self::CACHE_PREFIX . $testId);
    }

    /**
     * Estimate of how long until a winner can be called (null when there's
     * too little data to estimate)
     */
    public function getTimeEstimate(Test $test): ?array
    {
        return $this->getTestStats($test)['timeEstimate'];
    }

    /**
     * Sums of the daily stats per test, version and goal type ('*' for the
     * all-goals row)
     *
     * @param int[] $testIds
     * @return array<int, array<string, array<string, array<string, int>>>> testId => variant => goal => counts
     */
    private function loadTotals(array $testIds): array
    {
        $rows = (new Query())
            ->select([
                'testId',
                'variant',
                'goalType',
                'impressions' => 'SUM([[impressions]])',
                'conversions' => 'SUM([[conversions]])',
                'visitors' => 'SUM([[visitors]])',
                'convertedVisitors' => 'SUM([[convertedVisitors]])',
            ])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $testIds])
            ->groupBy(['testId', 'variant', 'goalType'])
            ->all();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row['testId']][$row['variant']][$row['goalType'] ?? TrackingService::ANY_GOAL] = [
                'impressions' => (int) $row['impressions'],
                'conversions' => (int) $row['conversions'],
                'visitors' => (int) $row['visitors'],
                'convertedVisitors' => (int) $row['convertedVisitors'],
            ];
        }

        return $totals;
    }

    /**
     * Results for a test from its daily stats totals.
     *
     * Every variant is compared with the original. With several variants the
     * comparisons are corrected together (Holm–Bonferroni), so the chance of
     * any false winner stays at the significance setting, and the planned
     * sample is worked out at the corrected level. The winner is the variant
     * with the highest rate among those that beat the original; the original
     * wins when every variant does significantly worse. A variant the
     * guardrail switched off keeps its numbers but leaves the verdict.
     *
     * Keys from before 1.8.0 (visitors, conversionRates, improvement,
     * confidence...) keep their meaning: per version, and for the best
     * variant where there's one number.
     */
    private function buildStats(Test $test, array $totals): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $primaryKey = $test->primaryGoalType ?? TrackingService::ANY_GOAL;
        $versions = $test->getVersionKeys();
        $active = $test->getActiveVersionKeys();
        $activeVariants = array_values(array_diff($active, [Test::VARIANT_CONTROL]));

        $visitors = $pageViews = $conversions = $converted = $conversionRates = $pagesPerVisitor = $intervals = [];
        foreach ($versions as $version) {
            $all = $totals[$version][TrackingService::ANY_GOAL] ?? [];
            $visitors[$version] = $all['visitors'] ?? 0;
            $pageViews[$version] = $all['impressions'] ?? 0;
            $conversions[$version] = $all['conversions'] ?? 0;
            $converted[$version] = $totals[$version][$primaryKey]['convertedVisitors'] ?? 0;
            $conversionRates[$version] = $this->calculateConversionRate($visitors[$version], $converted[$version]);
            $pagesPerVisitor[$version] = $visitors[$version] > 0
                ? round($pageViews[$version] / $visitors[$version], 1)
                : 0;
            $intervals[$version] = $this->calculateConfidenceInterval(
                $conversionRates[$version] / 100,
                $visitors[$version]
            );
        }

        // Each variant against the original
        $comparisons = [];
        foreach ($test->getVariantKeys() as $key) {
            $significance = $this->calculateSignificance(
                $visitors[Test::VARIANT_CONTROL],
                $converted[Test::VARIANT_CONTROL],
                $visitors[$key],
                $converted[$key]
            );
            $comparisons[$key] = $significance + [
                'improvement' => $this->calculateImprovement(
                    $conversionRates[Test::VARIANT_CONTROL],
                    $conversionRates[$key]
                ),
                'active' => in_array($key, $activeVariants, true),
            ];
        }
        $adjusted = Statistics::holmAdjusted(array_map(
            fn(array $comparison) => $comparison['pValue'],
            array_intersect_key($comparisons, array_flip($activeVariants))
        ));
        // A switched-off variant's confidence, for display: corrected across every variant (it can't win)
        $adjustedAll = Statistics::holmAdjusted(
            array_map(fn(array $comparison) => $comparison['pValue'], $comparisons)
        );

        // The planned sample, at the level corrected for the number of comparisons
        $comparisonsCount = max(1, count($activeVariants));
        $sampleSizeNeeded = $this->calculateSampleSizeNeeded(
            $conversionRates[Test::VARIANT_CONTROL],
            1 - (1 - $settings->significanceThreshold) / $comparisonsCount
        );
        $daysRunning = $this->getDaysRunning($test);
        $minimumDays = $settings->minimumTestDays;
        $activeVisitors = array_intersect_key($visitors, array_flip($active));
        $sampleReached = min($activeVisitors) >= $sampleSizeNeeded;
        $durationReached = $daysRunning >= $minimumDays;
        $verdictReady = $sampleReached && $durationReached;

        $alpha = 1 - $settings->significanceThreshold;
        foreach ($comparisons as $key => $comparison) {
            $comparisons[$key]['adjustedPValue'] = $adjusted[$key] ?? 1.0;
            $comparisons[$key]['confidence'] = round(1 - ($adjusted[$key] ?? $adjustedAll[$key] ?? 1.0), 4);
            $comparisons[$key]['significant'] = $verdictReady && isset($adjusted[$key]) && $adjusted[$key] <= $alpha;
            $comparisons[$key]['better'] = $conversionRates[$key] > $conversionRates[Test::VARIANT_CONTROL];
        }

        // The best variant (highest rate among those still in the test), and the winner
        $bestVariant = null;
        foreach ($activeVariants as $key) {
            if ($bestVariant === null || $conversionRates[$key] > $conversionRates[$bestVariant]) {
                $bestVariant = $key;
            }
        }
        $winner = null;
        foreach ($activeVariants as $key) {
            $c = $comparisons[$key];
            $beatsWinner = $winner === null || $conversionRates[$key] > $conversionRates[$winner];
            if ($c['significant'] && $c['better'] && $beatsWinner) {
                $winner = $key;
            }
        }
        if ($winner === null && $activeVariants !== []) {
            $allWorse = true;
            foreach ($activeVariants as $key) {
                $allWorse = $allWorse && $comparisons[$key]['significant'] && !$comparisons[$key]['better']
                    && $conversionRates[$key] < $conversionRates[Test::VARIANT_CONTROL];
            }
            $winner = $allWorse ? Test::VARIANT_CONTROL : null;
        }

        // When a variant won, whether another one also beat the original without a clear gap between them
        $runnerUp = null;
        if (Variant::isVariantKey($winner)) {
            foreach ($activeVariants as $key) {
                $c = $comparisons[$key];
                if ($key === $winner || !$c['significant'] || !$c['better']) {
                    continue;
                }
                $between = $this->calculateSignificance(
                    $visitors[$key],
                    $converted[$key],
                    $visitors[$winner],
                    $converted[$winner]
                );
                $beatsRunnerUp = $runnerUp === null || $conversionRates[$key] > $conversionRates[$runnerUp];
                if ($between['pValue'] > $alpha && $beatsRunnerUp) {
                    $runnerUp = $key;
                }
            }
        }

        // The headline numbers: the winner's comparison, or the best variant's (of them all, once every one
        // has been switched off)
        $headline = $winner !== null && $winner !== Test::VARIANT_CONTROL ? $winner : $bestVariant;
        if ($headline === null) {
            foreach ($test->getVariantKeys() as $key) {
                if ($headline === null || $conversionRates[$key] > $conversionRates[$headline]) {
                    $headline = $key;
                }
            }
        }
        $headlineComparison = $headline !== null ? $comparisons[$headline] : null;
        $totalVisitors = array_sum($visitors);

        $stats = [
            'primaryGoalType' => $test->primaryGoalType,
            'primaryGoalLabel' => $test->getPrimaryGoalLabel(),
            'versions' => $versions,
            'versionLabels' => $test->getVersionLabels(),
            'activeVersions' => $active,
            'visitors' => $visitors,
            'totalVisitors' => $totalVisitors,
            'convertedVisitors' => $converted,
            'conversionRates' => $conversionRates,
            'confidenceIntervals' => $intervals,
            // Every render of a tested page (and its child pages)
            'pageViews' => $pageViews,
            'pagesPerVisitor' => $pagesPerVisitor,
            // Raw conversion events, as the counting mode counts them
            'conversions' => $conversions,
            'comparisons' => $comparisons,
            'bestVariant' => $bestVariant,
            // The variant the headline numbers (improvement, confidence) are about
            'headlineVariant' => $headline,
            'confidence' => $headlineComparison['confidence'] ?? 0.0,
            'threshold' => $settings->significanceThreshold,
            'pValue' => $headlineComparison['adjustedPValue'] ?? 1.0,
            'chiSquared' => $headlineComparison['chiSquared'] ?? 0.0,
            'isSignificant' => $winner !== null,
            'improvement' => $headlineComparison['improvement'] ?? null,
            'winner' => $winner,
            'runnerUp' => $runnerUp,
            'verdictReady' => $verdictReady,
            'sampleReached' => $sampleReached,
            'durationReached' => $durationReached,
            'sampleSizeNeeded' => $sampleSizeNeeded,
            'daysRunning' => $daysRunning,
            'minimumDays' => $minimumDays,
            'progressPercent' => $sampleSizeNeeded > 0
                ? (int) min(100, round(min($activeVisitors) / $sampleSizeNeeded * 100))
                : 0,
            'srm' => $this->checkSampleRatio($test, $activeVisitors),
            'goalStats' => $this->getGoalStats($totals, $visitors, $versions),
        ];

        $stats['missingGoals'] = $this->findMissingGoals($stats['goalStats'], $activeVisitors);

        $stats['guardrail'] = $this->evaluateGuardrail($test, $totals, $visitors);

        $stats['timeEstimate'] = $this->estimateTime($test, $stats, $activeVisitors);

        return $stats;
    }

    /**
     * Goals a version never reaches while the others do, often enough that it
     * can't be chance: usually a variant without the tracked form, phone
     * number or custom event (a different form that isn't selected, say).
     * Flagged when at least 10 conversions were expected from the other
     * versions' rate; the chance of none by luck is then under 1 in 20,000.
     *
     * @param array<string, int> $activeVisitors Visitors of the versions still in the test
     * @return array<int, array{goal: string, version: string, expected: int}>
     */
    private function findMissingGoals(array $goalStats, array $activeVisitors): array
    {
        $missing = [];
        foreach ($goalStats as $goalKey => $byVersion) {
            foreach ($activeVisitors as $version => $visitors) {
                if (($byVersion[$version]['convertedVisitors'] ?? 0) > 0 || $visitors <= 0) {
                    continue;
                }
                $otherVisitors = 0;
                $otherConverted = 0;
                foreach ($activeVisitors as $other => $count) {
                    if ($other !== $version) {
                        $otherVisitors += $count;
                        $otherConverted += $byVersion[$other]['convertedVisitors'] ?? 0;
                    }
                }
                $expected = $otherVisitors > 0 ? $visitors * $otherConverted / $otherVisitors : 0;
                if ($expected >= 10) {
                    $missing[] = [
                        'goal' => (string) $goalKey,
                        'version' => (string) $version,
                        'expected' => (int) round($expected),
                    ];
                }
            }
        }

        return $missing;
    }

    /**
     * Per goal type: visitors who converted on it, their rate, and the raw
     * conversion count, for each version
     *
     * @param string[] $versions
     */
    private function getGoalStats(array $totals, array $visitors, array $versions): array
    {
        $goalStats = [];
        foreach ($versions as $version) {
            foreach ($totals[$version] ?? [] as $goalKey => $values) {
                if ($goalKey === TrackingService::ANY_GOAL) {
                    continue;
                }
                $goalStats[$goalKey][$version] = [
                    'convertedVisitors' => $values['convertedVisitors'],
                    'rate' => $this->calculateConversionRate($visitors[$version], $values['convertedVisitors']),
                    'conversions' => $values['conversions'],
                ];
            }
        }

        $empty = ['convertedVisitors' => 0, 'rate' => 0.0, 'conversions' => 0];
        foreach ($goalStats as $goalKey => $byVersion) {
            $goalStats[$goalKey] += array_fill_keys($versions, $empty);
        }

        return $goalStats;
    }

    /**
     * The safety guardrail's state for a test: each variant still in the test
     * is watched against the original. The top-level keys describe the
     * variant closest to triggering (with one variant, the variant), and
     * 'triggered' lists the variants that should be switched off now.
     *
     * It triggers only when all of these hold, so it doesn't raise false
     * alarms (especially on low-traffic sites, where it simply waits):
     * - each version has the minimum number of visitors, and the control the
     *   minimum number of conversions on the guardrail goal
     * - the variant's conversion rate is at least the chosen percentage lower
     * - the drop is significant on a sequential test that stays valid when
     *   checked continuously (mSPRT) at the chosen confidence (corrected for
     *   the number of variants watched)
     */
    private function evaluateGuardrail(Test $test, array $totals, array $visitors): array
    {
        $variants = array_values(array_diff($test->getActiveVersionKeys(), [Test::VARIANT_CONTROL]));
        $byVariant = [];
        foreach ($variants as $key) {
            $byVariant[$key] = $this->evaluateGuardrailFor($test, $totals, $visitors, $key, max(1, count($variants)));
        }

        $triggered = array_keys(array_filter($byVariant, fn(array $result) => $result['shouldTrigger']));

        // The one to describe: a triggering variant, else the one with the biggest drop
        $pick = $triggered[0] ?? null;
        if ($pick === null) {
            foreach ($byVariant as $key => $result) {
                if ($pick === null || ($result['observedDrop'] ?? -INF) > ($byVariant[$pick]['observedDrop'] ?? -INF)) {
                    $pick = $key;
                }
            }
        }
        $result = $pick !== null
            ? $byVariant[$pick]
            : $this->evaluateGuardrailFor(
                $test,
                $totals,
                $visitors,
                $test->getVariantKeys()[0] ?? Variant::KEY_FIRST,
                1
            );
        $result['variant'] = $pick;
        $result['variants'] = $byVariant;
        $result['triggered'] = $triggered;

        return $result;
    }

    /**
     * The guardrail for one variant against the original
     */
    private function evaluateGuardrailFor(Test $test, array $totals, array $visitors, string $key, int $watched): array
    {
        $settings = $test->getGuardrail();
        $goalType = $test->getGuardrailGoalType();
        $goalKey = $goalType ?? TrackingService::ANY_GOAL;
        $pair = [
            Test::VARIANT_CONTROL => $visitors[Test::VARIANT_CONTROL] ?? 0,
            Test::VARIANT_VARIANT => $visitors[$key] ?? 0,
        ];

        $converted = [
            Test::VARIANT_CONTROL => $totals[Test::VARIANT_CONTROL][$goalKey]['convertedVisitors'] ?? 0,
            Test::VARIANT_VARIANT => $totals[$key][$goalKey]['convertedVisitors'] ?? 0,
        ];

        $controlRate = $pair[Test::VARIANT_CONTROL] > 0
            ? $converted[Test::VARIANT_CONTROL] / $pair[Test::VARIANT_CONTROL]
            : 0.0;
        $variantRate = $pair[Test::VARIANT_VARIANT] > 0
            ? $converted[Test::VARIANT_VARIANT] / $pair[Test::VARIANT_VARIANT]
            : 0.0;
        $observedDrop = $controlRate > 0 ? ($controlRate - $variantRate) / $controlRate : null;
        $confidence = 1 - (1 - $settings['confidence']) / $watched;

        $result = [
            'status' => 'off',
            'shouldTrigger' => false,
            'goalLabel' => $goalType === null
                ? 'any goal'
                : strtolower(Goal::getGoalTypeOptions()[$goalType]['label'] ?? $goalType),
            'drop' => $settings['drop'],
            'confidence' => $settings['confidence'],
            'action' => $settings['action'],
            'minVisitors' => $settings['minVisitors'],
            'minConversions' => $settings['minConversions'],
            // As control / variant: the variant being watched
            'visitors' => $pair,
            'converted' => $converted,
            'controlRate' => round($controlRate * 100, 2),
            'variantRate' => round($variantRate * 100, 2),
            'observedDrop' => $observedDrop !== null ? round($observedDrop * 100, 1) : null,
            'typicalVisitorsNeeded' => $controlRate > 0
                ? Statistics::sampleSizeForDrop($controlRate, $settings['drop'] / 100, $confidence)
                : null,
        ];

        if (!$settings['enabled']) {
            return $result;
        }

        if ($test->guardrailTriggeredAt !== null && !$test->isMultiVariant()) {
            $result['status'] = 'triggered';
            return $result;
        }

        if (
            min($pair) < $settings['minVisitors']
            || $converted[Test::VARIANT_CONTROL] < $settings['minConversions']
        ) {
            $result['status'] = 'waiting';
            return $result;
        }

        $result['status'] = 'watching';

        if ($observedDrop === null || $observedDrop * 100 < $settings['drop']) {
            return $result;
        }

        // Most sensitive to a drop of the chosen size
        $ratio = Statistics::mixtureSprtRatio(
            $pair[Test::VARIANT_CONTROL],
            $converted[Test::VARIANT_CONTROL],
            $pair[Test::VARIANT_VARIANT],
            $converted[Test::VARIANT_VARIANT],
            $controlRate * $settings['drop'] / 100
        );

        $result['shouldTrigger'] = $ratio !== null && $ratio >= 1 / (1 - $confidence);

        return $result;
    }

    /**
     * Sample ratio mismatch: visitors split noticeably differently from the
     * configured traffic split. Usually caching, redirects or bots, and it
     * makes the comparison unreliable.
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     */
    private function checkSampleRatio(Test $test, array $visitors): ?array
    {
        $total = array_sum($visitors);
        $shares = array_intersect_key($test->getTrafficShares(), $visitors);
        $pValue = Statistics::goodnessOfFitPValue($visitors, $shares);

        if ($pValue === null || $total === 0) {
            return null;
        }

        $shareTotal = max(1, array_sum($shares));
        $expected = $actual = [];
        foreach ($visitors as $key => $count) {
            $expected[$key] = round(($shares[$key] ?? 0) / $shareTotal * 100, 1);
            $actual[$key] = round($count / $total * 100, 1);
        }
        $first = $test->getVariantKeys()[0] ?? Variant::KEY_FIRST;

        return [
            'detected' => $total >= self::SRM_MIN_VISITORS && $pValue < self::SRM_P_VALUE,
            'pValue' => $pValue,
            'expected' => $expected,
            'actual' => $actual,
            // The first variant's, as before 1.8.0
            'expectedVariantPercent' => $shares[$first] ?? $test->trafficSplit,
            'actualVariantPercent' => $actual[$first] ?? 0.0,
        ];
    }

    /**
     * Days until a winner can be called: the longer of reaching the planned
     * sample at the current traffic and reaching the minimum duration
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     */
    private function estimateTime(Test $test, array $stats, array $visitors): ?array
    {
        if ($stats['verdictReady']) {
            return ['reached' => true, 'daysRemaining' => 0];
        }

        if ($stats['totalVisitors'] < self::MIN_VISITORS || $test->startedAt === null) {
            return null;
        }

        // Traffic per day while running: days paused had no visitors
        $elapsedDays = max(1.0, ($test->getActiveSeconds() ?? 0) / 86400);

        $daysForSample = 0;
        foreach ($visitors as $count) {
            $perDay = $count / $elapsedDays;
            if ($perDay <= 0) {
                return null;
            }
            $daysForSample = max($daysForSample, (int) ceil(max(0, $stats['sampleSizeNeeded'] - $count) / $perDay));
        }

        $daysForDuration = max(0, $stats['minimumDays'] - $stats['daysRunning']);

        return [
            'reached' => false,
            'daysRemaining' => max($daysForSample, $daysForDuration),
            'visitorsNeeded' => $stats['sampleSizeNeeded'] * count($visitors),
            'currentVisitors' => $stats['totalVisitors'],
            'sampleSizePerVariant' => $stats['sampleSizeNeeded'],
            'dailyVisitors' => (int) round($stats['totalVisitors'] / $elapsedDays),
        ];
    }

    /**
     * Whole days since the test started (to its end, if completed)
     */
    private function getDaysRunning(Test $test): int
    {
        // Days actually running: time paused doesn't count toward the minimum duration
        return intdiv($test->getActiveSeconds() ?? 0, 86400);
    }

    /**
     * Per-day visitors, page views and visitors converting on the primary
     * goal, with the cumulative conversion rate up to each day (daily rates
     * jump around, and conversions often happen days after the visit)
     */
    private function getDailyStats(Test $test): array
    {
        $primaryType = $test->primaryGoalType;
        $versions = $test->getVersionKeys();

        $rows = (new Query())
            ->select(['date', 'variant', 'goalType', 'impressions', 'visitors', 'convertedVisitors'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id])
            ->andWhere($primaryType === null
                ? ['goalType' => null]
                : ['or', ['goalType' => null], ['goalType' => $primaryType]])
            ->orderBy(['date' => SORT_ASC])
            ->all();

        $empty = ['visitors' => 0, 'pageViews' => 0, 'converted' => 0, 'rate' => 0.0];
        $days = [];
        foreach ($rows as $row) {
            $date = $row['date'];
            $days[$date] ??= ['date' => $date] + array_fill_keys($versions, $empty);
            $variant = $row['variant'];
            if (!isset($days[$date][$variant])) {
                continue;
            }

            if ($row['goalType'] === null) {
                $days[$date][$variant]['visitors'] += (int) $row['visitors'];
                $days[$date][$variant]['pageViews'] += (int) $row['impressions'];
            }
            if ($row['goalType'] === $primaryType) {
                $days[$date][$variant]['converted'] += (int) $row['convertedVisitors'];
            }
        }

        $cumulative = array_fill_keys($versions, ['visitors' => 0, 'converted' => 0]);
        foreach ($days as $date => $day) {
            foreach ($versions as $variant) {
                $cumulative[$variant]['visitors'] += $day[$variant]['visitors'];
                $cumulative[$variant]['converted'] += $day[$variant]['converted'];
                $days[$date][$variant]['rate'] = $this->calculateConversionRate(
                    $cumulative[$variant]['visitors'],
                    $cumulative[$variant]['converted']
                );
            }
        }

        return array_values($days);
    }

    /**
     * Conversion rate as a percentage
     */
    private function calculateConversionRate(int $visitors, int $converted): float
    {
        if ($visitors === 0) {
            return 0.0;
        }

        return round(($converted / $visitors) * 100, 2);
    }

    /**
     * Pearson's chi-squared test on a 2x2 table of converted / not converted
     * visitors in each version, with an exact p-value (1 degree of freedom).
     * Each visitor is one independent trial.
     *
     * @return array{confidence: float, chiSquared: float, pValue: float}
     */
    private function calculateSignificance(
        int $controlVisitors,
        int $controlConverted,
        int $variantVisitors,
        int $variantConverted
    ): array {
        $none = ['confidence' => 0.0, 'chiSquared' => 0.0, 'pValue' => 1.0];

        if ($controlVisitors < self::MIN_VISITORS || $variantVisitors < self::MIN_VISITORS) {
            return $none;
        }

        $chiSquared = Statistics::chiSquared2x2(
            $controlVisitors,
            $controlConverted,
            $variantVisitors,
            $variantConverted
        );
        if ($chiSquared === null) {
            return $none;
        }

        $confidence = $this->chiSquaredToConfidence($chiSquared);
        $pValue = 1 - $confidence;

        return [
            'confidence' => round($confidence, 4),
            'chiSquared' => round($chiSquared, 4),
            'pValue' => $pValue,
        ];
    }

    /**
     * Confidence level (1 - p) for a chi-squared statistic with 1 degree of
     * freedom
     */
    private function chiSquaredToConfidence(float $chiSquared): float
    {
        return 1 - Statistics::chiSquaredPValue($chiSquared);
    }

    /**
     * 95% confidence interval for a conversion rate, in percent
     */
    private function calculateConfidenceInterval(float $rate, int $n): array
    {
        $interval = Statistics::proportionInterval($rate, $n);

        return [
            'lower' => round($interval['lower'] * 100, 1),
            'upper' => round($interval['upper'] * 100, 1),
            'margin' => round($interval['margin'] * 100, 1),
        ];
    }

    /**
     * Relative improvement of the variant over the control, in percent.
     * Null when the control rate is 0 (no baseline to compare with).
     */
    private function calculateImprovement(float $controlRate, float $variantRate): ?float
    {
        if ($controlRate === 0.0) {
            return null;
        }
        return round((($variantRate - $controlRate) / $controlRate) * 100, 2);
    }

    /**
     * Visitors needed in each version to detect the configured minimum
     * detectable effect at the configured confidence level, with 80% power
     *
     * @param float $baselineRate Control conversion rate in percent
     */
    private function calculateSampleSizeNeeded(float $baselineRate, ?float $confidence = null): int
    {
        if ($baselineRate <= 0) {
            return self::DEFAULT_SAMPLE_SIZE;
        }

        $settings = ABTestCraft::getInstance()->getSettings();

        try {
            return Statistics::sampleSizePerGroup(
                $baselineRate / 100,
                $settings->minimumDetectableEffect,
                $confidence ?? $settings->significanceThreshold
            );
        } catch (\InvalidArgumentException) {
            // A rate so close to 100% that the effect can't be measured
            return self::DEFAULT_SAMPLE_SIZE;
        }
    }

    /**
     * What a completed test's cached stats depend on besides its data
     */
    private function getFingerprint(Test $test): string
    {
        $settings = ABTestCraft::getInstance()->getSettings();

        return md5(implode('|', [
            $test->primaryGoalType ?? '*',
            json_encode($test->getTrafficShares()),
            json_encode($test->getActiveVersionKeys()),
            $test->endedAt?->getTimestamp() ?? '',
            $settings->significanceThreshold,
            $settings->minimumDetectableEffect,
            $settings->minimumTestDays,
        ]));
    }
}
