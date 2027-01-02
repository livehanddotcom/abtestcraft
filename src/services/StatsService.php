<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\ConvertedVisitors;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\ResultFacts;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\helpers\WinnerRule;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use yii\db\Expression;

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
 * stopping the first time it looks significant produces false winners. For
 * the same reason it takes far more to call one after that (see WinnerRule).
 *
 * If visitors were missed, or the traffic split was changed, a winner also has
 * to be one when the versions are compared in ways that stay right then (see
 * ConvertedVisitors). Otherwise the result is in doubt.
 */
class StatsService extends Component
{
    /** Below this many visitors in a version, significance isn't calculated */
    private const MIN_VISITORS = 10;

    /** Sample ratio mismatch is flagged below this p-value... */
    private const SRM_P_VALUE = 0.001;

    /** ...once at least this many visitors are in the test */
    private const SRM_MIN_VISITORS = 100;

    /** Visitors who were missed are what's wrong with the split, if one version's share of them is this unlikely */
    private const MISSED_P_VALUE = 0.05;

    /** Conversions expected of a version with none, for it to be called unable to convert (see findMissingGoals()) */
    private const MISSING_GOAL_EXPECTED = 10;

    /** Planned visitors per version when there's no baseline rate yet */
    public const DEFAULT_SAMPLE_SIZE = 1000;

    private const CACHE_PREFIX = 'abtestcraft_stats_v11_';

    /** The same without the days and the groups, for the lists */
    private const SUMMARY_PREFIX = 'abtestcraft_stats_summary_';

    /** An ended test's results are kept from this many seconds after its end */
    private const FINAL_AFTER = 600;

    /** State key (plus the test's ID) of what was seen each time the test was judged: see WinnerRule */
    public const LOOKS_KEY = 'winnerLooks.';
    public const PAGE_CHANGES_KEY = 'pageChanges.';
    public const CROSS_CHECKS_KEY = 'crossChecks.';

    /** The other comparisons a result may have to hold in: see ConvertedVisitors */
    private const AMONG_COUNTED = 'counted';
    private const BY_SPLIT = 'split';

    /** The share of a test's visitors or conversions from before a change that makes its result doubtful */
    private const CHANGE_MATTERS = 0.05;

    /** Buyers needed in each version before a revenue verdict (a floor for the t-test) */
    public const MIN_BUYERS = 50;

    /**
     * Full stats already built in this web request, by test ID: the results
     * page's own and its Get help panel's (twice) would otherwise each read
     * every order and visitor group again
     *
     * @var array<int, array{fingerprint: string, stats: array<string, mixed>}>
     */
    private array $built = [];

    /** Whether orders couldn't be read: results without them aren't kept */
    private bool $isRevenueUnread = false;

    /**
     * Each visitor's revenue counts up to this percentile of buyers' revenue,
     * all versions together (blind to version). Null: no cap. Not a setting:
     * the simulation turns it off to compare.
     */
    public ?float $revenueCapPercentile = 0.99;

    /**
     * Summary stats for several tests from one query (Tests index page). An ended test's numbers no longer change:
     * they're worked out once.
     *
     * @param Test[] $tests
     * @return array<int, array> Keyed by test ID
     */
    public function getBatchTestStats(array $tests): array
    {
        if (empty($tests)) {
            return [];
        }

        ABTestCraft::getInstance()->variants->preload(array_map(fn(Test $test) => (int) $test->id, $tests));

        return ResultFacts::during(array_map(fn(Test $test) => $test->id, $tests), function () use ($tests): array {
            $kept = $this->keptSummaries($tests);
            $open = array_filter($tests, fn(Test $test) => !isset($kept[$test->id]));
            $worked = $open === [] ? [] : $this->workOutSummaries($open);
            foreach ($this->isRevenueUnread ? [] : $open as $test) {
                if ($this->isFinal($test)) {
                    $summary = ['fingerprint' => $this->getFingerprint($test), 'stats' => $worked[$test->id]];
                    Craft::$app->getCache()->set(self::SUMMARY_PREFIX . $test->id, $summary, 0);
                }
            }

            $result = [];
            foreach ($tests as $test) {
                $result[$test->id] = $kept[$test->id] ?? $worked[$test->id];
            }

            return $result;
        });
    }

    /**
     * @param Test[] $tests
     * @return array<int, array> The ended ones' summaries, as they were worked out before, by test ID
     */
    private function keptSummaries(array $tests): array
    {
        $ended = [];
        foreach ($tests as $test) {
            if ($this->isFinal($test)) {
                $ended[self::SUMMARY_PREFIX . $test->id] = $test;
            }
        }
        $kept = [];
        foreach ($ended === [] ? [] : Craft::$app->getCache()->multiGet(array_keys($ended)) as $key => $summary) {
            $test = $ended[$key];
            if (is_array($summary) && ($summary['fingerprint'] ?? null) === $this->getFingerprint($test)) {
                $kept[(int) $test->id] = $summary['stats'];
            }
        }

        return $kept;
    }

    /**
     * @param Test[] $tests
     * @return array<int, array> By test ID
     */
    private function workOutSummaries(array $tests): array
    {
        $this->isRevenueUnread = false;
        $ids = array_map(fn(Test $test) => (int) $test->id, $tests);
        $totals = $this->loadTotals($ids);
        $revenue = $this->loadRevenue(array_map(
            fn(Test $test) => (int) $test->id,
            array_filter($tests, fn(Test $test) => $this->mayHaveRevenue($test))
        ));

        $looks = ABTestCraft::getInstance()->state->getMany(array_map(fn(int $id) => self::LOOKS_KEY . $id, $ids));

        $result = [];
        foreach ($tests as $test) {
            $result[$test->id] = $this->buildStats(
                $test,
                $totals[$test->id] ?? [],
                $revenue[$test->id] ?? null,
                $looks[self::LOOKS_KEY . $test->id] ?? '',
            );
        }

        return $result;
    }

    /**
     * Full stats for a test (results page, console, notifications).
     * Cached for completed tests, whose numbers no longer change.
     */
    public function getTestStats(Test $test): array
    {
        return ResultFacts::during([$test->id], fn(): array => $this->workOutTestStats($test));
    }

    private function workOutTestStats(Test $test): array
    {
        $cacheKey = self::CACHE_PREFIX . $test->id;
        $fingerprint = $this->getFingerprint($test);

        // Only in web requests: a console process (a queue worker) can run for hours
        $remember = $test->id !== null && !Craft::$app->getRequest()->getIsConsoleRequest();
        // ...and only while the test's status and paused time are as they were
        $builtKey = implode('|', [$fingerprint, $test->status, $test->pausedAt?->getTimestamp(), $test->pausedSeconds]);
        if ($remember && ($this->built[$test->id]['fingerprint'] ?? null) === $builtKey) {
            return $this->built[$test->id]['stats'];
        }

        $isFinal = $this->isFinal($test);
        if ($isFinal) {
            $cached = Craft::$app->getCache()->get($cacheKey);
            if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint) {
                return $cached['stats'];
            }
        }

        $this->isRevenueUnread = false;
        $totals = $this->loadTotals([(int) $test->id]);
        $revenue = $this->mayHaveRevenue($test) ? $this->loadRevenue([(int) $test->id]) : [];
        $stats = $this->buildStats($test, $totals[$test->id] ?? [], $revenue[$test->id] ?? null);
        $stats['dailyStats'] = $this->getDailyStats(
            $test,
            $stats['judgedOn'] === Goal::JUDGE_REVENUE,
            $stats['revenue']['capExact'] ?? null
        );
        // Results by group (see SegmentsService)
        // Judged on revenue, groups are compared on revenue per visitor too, with the whole test's cap
        $stats['breakdown'] = ABTestCraft::getInstance()->segments->getBreakdown(
            $test,
            $stats['judgedOn'] === Goal::JUDGE_REVENUE ? ['cap' => $stats['revenue']['capExact'] ?? null] : null
        );
        $stats['breakdownSince'] = ABTestCraft::getInstance()->segments->getBreakdownSince($test);
        $stats['breakdownDoubt'] = $this->findBreakdownDoubt($test, $stats);
        if ($stats['breakdownDoubt'] !== null) {
            $stats['breakdown'] = SegmentsService::withoutVerdicts($stats['breakdown']);
        }

        if ($isFinal && !$this->isRevenueUnread) {
            Craft::$app->getCache()->set($cacheKey, ['fingerprint' => $fingerprint, 'stats' => $stats], 0);
        }
        if ($remember) {
            $this->built[(int) $test->id] = ['fingerprint' => $builtKey, 'stats' => $stats];
        }

        return $stats;
    }

    /**
     * Whether a test's numbers no longer change, so its results can be kept: it has ended, and what was on its way to
     * be counted then has been (another server can take a few minutes to know that a test has ended)
     */
    private function isFinal(Test $test): bool
    {
        return $test->id !== null && $test->isCompleted()
            && ($test->endedAt === null || $test->endedAt->getTimestamp() < time() - self::FINAL_AFTER);
    }

    /**
     * Stats without the per-day breakdown (one query): used after each
     * conversion and by the scheduled check
     */
    public function getSummaryStats(Test $test): array
    {
        return ResultFacts::during([$test->id], function () use ($test): array {
            $totals = $this->loadTotals([(int) $test->id]);
            $revenue = $this->mayHaveRevenue($test) ? $this->loadRevenue([(int) $test->id]) : [];

            return $this->buildStats($test, $totals[$test->id] ?? [], $revenue[$test->id] ?? null);
        });
    }

    /**
     * Invalidate cached stats for a test
     */
    public function invalidateStatsCache(int $testId): void
    {
        Craft::$app->getCache()->delete(self::CACHE_PREFIX . $testId);
        Craft::$app->getCache()->delete(self::SUMMARY_PREFIX . $testId);
        unset($this->built[$testId]);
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
     * all-goals row, which also has the visitors who were missed when they
     * came)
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

        $totals = $missed = [];
        foreach ($rows as $row) {
            if ($row['goalType'] === TrackingService::MISSED) {
                $missed[] = $row;
                continue;
            }
            $totals[(int) $row['testId']][$row['variant']][$row['goalType'] ?? TrackingService::ANY_GOAL] = [
                'impressions' => (int) $row['impressions'],
                'conversions' => (int) $row['conversions'],
                'visitors' => (int) $row['visitors'],
                'convertedVisitors' => (int) $row['convertedVisitors'],
            ];
        }
        foreach ($missed as ['testId' => $testId, 'variant' => $version, 'visitors' => $count]) {
            $totals[(int) $testId][$version][TrackingService::ANY_GOAL]['missed'] = (int) $count;
        }

        return $totals;
    }

    /**
     * Each test's buyers from its Commerce orders: per version, each buyer's
     * revenue (after refunds, in the "Revenue counts" setting's terms) and
     * number of orders. Orders with an excluded status aren't counted.
     * Visitors who bought nothing aren't here: they're the version's visitors
     * minus its buyers.
     *
     * Kept as flat lists (one buyer's revenue and orders at the same index),
     * read in batches: a test can have hundreds of thousands of buyers.
     *
     * @param int[] $testIds
     * @return array<int, array{currency: ?string, revenue: array<string, float[]>, orders: array<string, int[]>}>
     */
    private function loadRevenue(array $testIds): array
    {
        if ($testIds === []) {
            return [];
        }
        [$amount, $refunded] = CommerceService::amountColumns();
        $revenue = [];
        try {
            $query = (new Query())
                ->select([
                    'testId',
                    'variant',
                    'currency' => 'MAX([[currency]])',
                    'revenue' => "SUM([[{$amount}]] - [[{$refunded}]])",
                    'orders' => 'COUNT(*)',
                ])
                ->from(CommerceService::ORDERS_TABLE)
                ->where(['testId' => $testIds, 'excluded' => false])
                ->groupBy(['testId', 'variant', 'visitorId']);
            foreach ($query->each(10000) as $row) {
                $testId = (int) $row['testId'];
                $revenue[$testId]['currency'] ??= $row['currency'];
                $revenue[$testId]['revenue'][$row['variant']][] = max(0.0, (float) $row['revenue']);
                $revenue[$testId]['orders'][$row['variant']][] = (int) $row['orders'];
            }
        } catch (\Throwable $e) {
            // Before the 1.9.0 migration has run
            Craft::warning('Loading revenue failed: ' . $e->getMessage(), __METHOD__);
            $this->isRevenueUnread = true;
            return [];
        }

        return $revenue;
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
     *
     * @param string|null $storedLooks What was seen when the test was judged before, as stored ('' for nothing); null
     * to load it if it's needed
     */
    private function buildStats(Test $test, array $totals, ?array $revenue = null, ?string $storedLooks = null): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $primaryKey = $test->primaryGoalType ?? TrackingService::ANY_GOAL;
        $versions = $test->getVersionKeys();
        $active = $test->getActiveVersionKeys();
        $activeVariants = array_values(array_diff($active, [Test::VARIANT_CONTROL]));

        $visitors = $pageViews = $conversions = $converted = $conversionRates = $pagesPerVisitor = $intervals = [];
        $missed = [];
        // Unrounded rates (proportions): comparisons, ranges and the planned sample use these, as rates
        // rounded to 0.01% would be far off on low-rate tests (0.123% against 0.127% shows as 0.12% and 0.13%)
        $rates = [];
        foreach ($versions as $version) {
            $all = $totals[$version][TrackingService::ANY_GOAL] ?? [];
            $visitors[$version] = $all['visitors'] ?? 0;
            $missed[$version] = $all['missed'] ?? 0;
            $pageViews[$version] = $all['impressions'] ?? 0;
            $conversions[$version] = $all['conversions'] ?? 0;
            $converted[$version] = $totals[$version][$primaryKey]['convertedVisitors'] ?? 0;
            $rates[$version] = $visitors[$version] > 0 ? $converted[$version] / $visitors[$version] : 0.0;
            $conversionRates[$version] = $this->calculateConversionRate($visitors[$version], $converted[$version]);
            $pagesPerVisitor[$version] = $visitors[$version] > 0
                ? round($pageViews[$version] / $visitors[$version], 1)
                : 0;
            $intervals[$version] = $this->calculateConfidenceInterval($rates[$version], $visitors[$version]);
        }

        // Revenue, for tests with a Purchases goal (judged on it when that's the goal judged on revenue)
        $revenueStats = $revenue !== null || $this->hasPurchaseGoal($test)
            ? $this->buildRevenue($test, $visitors, $revenue ?? [], $activeVariants)
            : null;
        $judgeOnRevenue = $revenueStats !== null && $this->judgesOnRevenue($test);
        $judgedRevenue = $judgeOnRevenue ? $revenueStats : null;
        // What "better" means: the conversion rate, or revenue per visitor
        $metric = self::metricOf($rates, $judgedRevenue);

        $comparisons = $this->compareWithOriginal($test, $visitors, $converted, $judgedRevenue, $activeVariants);
        $adjusted = self::adjustedPValues($comparisons, $activeVariants);
        // A switched-off variant's confidence, for display: corrected across every variant (it can't win)
        $adjustedAll = Statistics::holmAdjusted(
            array_map(fn(array $comparison) => $comparison['pValue'], $comparisons)
        );

        // The planned sample, at the level corrected for the number of comparisons
        $comparisonsCount = max(1, count($activeVariants));
        // Worked out from the original's numbers, or DEFAULT_SAMPLE_SIZE when it can't be (no conversions or
        // revenue in the original yet, or a rate too close to 100% to plan for)
        $plannedSample = $judgeOnRevenue
            ? $revenueStats['sampleSizeFromData']
            : $this->calculateSampleSizeNeeded(
                $rates[Test::VARIANT_CONTROL],
                1 - (1 - $settings->significanceThreshold) / $comparisonsCount
            );
        $sampleSizeNeeded = $plannedSample ?? self::DEFAULT_SAMPLE_SIZE;
        $daysRunning = $this->getDaysRunning($test);
        $minimumDays = $settings->minimumTestDays;
        $activeVisitors = array_intersect_key($visitors, array_flip($active));
        // The visitors part of the planned sample; judged on revenue, the buyers are needed too
        $visitorsReached = min($activeVisitors) >= $sampleSizeNeeded;
        $waitingForBaseline = $plannedSample === null && !$judgeOnRevenue
            && $this->waitsForConversions($visitors, $converted, $activeVariants);
        $visitorsReached = $visitorsReached && !$waitingForBaseline;
        $sampleReached = $visitorsReached && (!$judgeOnRevenue || $revenueStats['buyersReached']);
        $durationReached = $daysRunning >= $minimumDays;
        $verdictReady = $sampleReached && $durationReached;

        $alpha = 1 - $settings->significanceThreshold;
        foreach ($comparisons as $key => $comparison) {
            $comparisons[$key]['adjustedPValue'] = $adjusted[$key] ?? 1.0;
            $comparisons[$key]['confidence'] = round(1 - ($adjusted[$key] ?? $adjustedAll[$key] ?? 1.0), 4);
            $comparisons[$key]['confidencePercent'] = self::confidencePercent(
                $adjusted[$key] ?? $adjustedAll[$key] ?? 1.0
            );
            $comparisons[$key]['significant'] = false;
            $comparisons[$key]['better'] = $metric[$key] > $metric[Test::VARIANT_CONTROL];
        }
        $now = [];
        foreach ($adjusted as $key => $pValue) {
            $now[$key] = ['p' => $pValue, 'better' => $comparisons[$key]['better']];
        }
        $called = $past = [];
        // What the test is judged on: another goal is another question, judged afresh
        $question = self::questionOf($test, $judgeOnRevenue);
        $storedLooks ??= $test->id ? (string) ABTestCraft::getInstance()->state->get(self::LOOKS_KEY . $test->id) : '';
        $looks = self::readLooks($storedLooks, $question);
        // The planned sample follows the original's numbers, and can move past the visitors again just after a winner
        // was called: that stays a result ("Too early to call" right after the email, R20-W5)
        $isStillCalled = !$verdictReady && $durationReached && $looks !== null && array_filter(
            WinnerRule::judge($looks, $now, $alpha, '')['called'],
            fn(array $look) => $look['at'] !== '', // called by an earlier look, not by this one
        ) !== [];
        if ($isStillCalled) {
            $verdictReady = $sampleReached = $visitorsReached = true;
            $sampleSizeNeeded = min($sampleSizeNeeded, min($activeVisitors));
        }
        // No verdict on numbers that don't compare the same visitors. Said as soon as there's something to compare: it
        // came only at the planned sample, weeks after the change, when all of it had been for nothing (R23-JW-2)
        $unevenGoalSince = $verdictReady || min($activeVisitors) >= self::MIN_VISITORS
            ? $this->unevenGoalSince($test, $activeVisitors, $test->primaryGoalType)
            : null;
        $verdictReady = $verdictReady && $unevenGoalSince === null;
        // The p-value a winner needs
        // (ended at its first look, by its schedule: what that look needed, as the email about it says: R21-S8)
        $hasOneLook = $looks !== null && ($looks['later'] ?? []) === []
            && $test->isCompleted() && $test->endedAt !== null
            && (int) strtotime((string) ($looks['at'] ?? '')) >= $test->endedAt->getTimestamp() - 60;
        $levelNeeded = WinnerRule::level($alpha, $looks === null || $hasOneLook);
        $isJudgedOnce = $looks === null && $test->isCompleted();
        if ($isJudgedOnce) {
            // Ended without having been judged while it ran (before 1.10.0, say): its numbers are final, so this is
            // the only look there is, at the threshold itself
            $levelNeeded = $alpha;
            foreach ($verdictReady ? $adjusted : [] as $key => $pValue) {
                if ($pValue <= $alpha) {
                    $called[$key] = ['p' => $pValue, 'at' => null];
                }
            }
        } elseif ($verdictReady && $now !== []) {
            // (With every variant switched off there's nothing to judge: that used up the first look, R20-R3)
            $judged = $this->judge($test, $now, $alpha, $question, $storedLooks);
            $called = $judged['called'];
            $past = $judged['past'];
            $storedLooks = $judged['stored'];
            $levelNeeded = WinnerRule::level($alpha, $judged['isFirstLook'] || $hasOneLook);
        } elseif ($looks !== null && $now !== []) {
            $past = WinnerRule::judge($looks, $now, $alpha, '')['past'];
        }
        foreach (array_keys($called) as $key) {
            $comparisons[$key]['significant'] = true;
        }

        // The best variant (highest rate among those still in the test), and the winner
        $bestVariant = null;
        foreach ($activeVariants as $key) {
            if ($bestVariant === null || $metric[$key] > $metric[$bestVariant]) {
                $bestVariant = $key;
            }
        }
        // Those that did clearly worse: never "a reasonable choice", whatever the others did (R19-N2). The ones the
        // guardrail switched off too, which aren't judged any more: their numbers stay as they were (R24-M-1)
        $switchedOff = array_values(array_diff($test->getVariantKeys(), $activeVariants));
        $clearlyWorse = array_values(array_filter(
            $test->getVariantKeys(),
            fn(string $key) => !$comparisons[$key]['better'] && (in_array($key, $switchedOff, true)
                ? ($adjustedAll[$key] ?? 1.0) <= $alpha
                : $comparisons[$key]['significant'])
        ));
        $winner = self::pickWinner(array_values(array_filter(
            $activeVariants,
            fn(string $key) => $comparisons[$key]['significant']
        )), $activeVariants, $metric);
        $srm = $this->checkSampleRatio($test, $activeVisitors, $missed);
        // Where there's a reason for it, the result has to hold in other comparisons, too. Each is judged as the result
        // is, by looks of its own.
        $claims = Variant::isVariantKey($winner)
            ? [$winner => true]
            : array_fill_keys(array_intersect($clearlyWorse, $activeVariants), false);
        // What it says of the variants beside the winner is only said if it's clear there, too
        $beside = array_diff(array_keys($called), array_keys($claims));
        $crossChecks = $unconfirmed = [];
        $others = $verdictReady
            ? $this->otherComparisons(
                $test,
                $primaryKey,
                $judgedRevenue,
                $activeVisitors,
                $missed,
                $storedLooks,
                $question
            )
            : [];
        foreach ($others as $check => $compare) {
            $theirs = self::eachAgainstOriginal($compare, $activeVariants);
            if ($isJudgedOnce) {
                $differing = array_filter($theirs, fn(array $look) => $look['p'] <= $alpha);
            } else {
                $before = $check === self::BY_SPLIT ? $this->looksBeforeSplit($test, $looks) : $looks;
                $judged = $this->judge($test, $theirs, $alpha, "$question|$check", $storedLooks, $before);
                [$differing, $storedLooks] = [$judged['called'], $judged['stored']];
            }
            $crossChecks[$check] = self::holds($claims, $theirs, array_keys($differing), $compare, $alpha);
            foreach ($beside as $key) {
                if (!isset($differing[$key]) || $theirs[$key]['better'] !== $comparisons[$key]['better']) {
                    $unconfirmed[] = $key;
                }
            }
        }
        if ($test->isCompleted() && $others !== []) {
            // (Read last: cleanup writes it before it removes what these are worked out from)
            [$crossChecks, $unconfirmed] = $this->keptCrossChecks($test, $question) ?? [$crossChecks, $unconfirmed];
        }
        foreach ($unconfirmed as $key) {
            $comparisons[$key]['significant'] = false;
        }
        // (Once visitors were missed unevenly, that's what a result that doesn't hold is put down to)
        $isMissing = (isset($crossChecks[self::AMONG_COUNTED]) && in_array(false, $crossChecks, true))
            || (($srm['detected'] ?? false) && self::isMissedUnevenly($activeVisitors, $missed));
        $lacksVisitors = $isMissing ? self::versionThatLacks($activeVisitors, $missed, $winner) : null;

        // A variant that was called the winner and has faded too far since: told, as people had its email (R20-W3)
        $pastWinner = null;
        foreach ($winner === null ? $past : [] as $key => $look) {
            if ($pastWinner === null || $metric[$key] > $metric[$pastWinner['variant']]) {
                $pastWinner = [
                    'variant' => $key,
                    'at' => DateTimeHelper::toDateTime($look['at']) ?: null,
                    'percent' => self::confidencePercent($look['p']),
                ];
            }
        }
        // Variants ahead of the original past the threshold itself, but short of what a winner needs now
        $nearMisses = array_values(array_filter(
            $verdictReady ? $activeVariants : [],
            fn(string $key) => !$comparisons[$key]['significant'] && $comparisons[$key]['better']
                && ($adjusted[$key] ?? 1.0) <= $alpha && !in_array($key, $unconfirmed, true)
        ));

        // When a variant won, whether another one also beat the original without a clear gap between them
        $runnerUp = null;
        if (Variant::isVariantKey($winner)) {
            foreach ($activeVariants as $key) {
                $c = $comparisons[$key];
                if ($key === $winner || !$c['significant'] || !$c['better']) {
                    continue;
                }
                $between = $judgeOnRevenue
                    ? ['pValue' => $revenueStats['between'][$key][$winner] ?? 1.0]
                    : $this->calculateSignificance(
                        $visitors[$key],
                        $converted[$key],
                        $visitors[$winner],
                        $converted[$winner],
                    );
                $beatsRunnerUp = $runnerUp === null || $metric[$key] > $metric[$runnerUp];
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
                if ($headline === null || $metric[$key] > $metric[$headline]) {
                    $headline = $key;
                }
            }
        }
        $headlineComparison = $headline !== null ? $comparisons[$headline] : null;
        // When the winner was called and how sure it was then (null for a test ended without having been judged)
        $winnerCalled = $winner !== null && $headline !== null ? ($called[$headline] ?? null) : null;
        $winnerCalledAt = ($winnerCalled['at'] ?? null) !== null
            ? (DateTimeHelper::toDateTime($winnerCalled['at']) ?: null)
            : null;
        // Its p-value: corrected across the variants still in the test, or, once every variant has been switched
        // off, across all of them as each switched-off variant's own confidence is (it showed 0.0% beside a
        // variant converting 50% worse)
        $headlinePValue = $headline !== null ? ($adjusted[$headline] ?? $adjustedAll[$headline] ?? 1.0) : 1.0;
        $totalVisitors = array_sum($visitors);

        // An ended test's confidence and change are its recorded winner's, as its results page names it: the
        // person ending it can pick another variant than the best (R19-N4)
        $reported = $headline;
        $reportedPValue = $headlinePValue;
        if (
            $test->isCompleted()
            && Variant::isVariantKey($test->winnerVariant)
            && isset($comparisons[$test->winnerVariant])
        ) {
            $reported = $test->winnerVariant;
            $reportedPValue = $adjusted[$reported] ?? $adjustedAll[$reported] ?? 1.0;
        }
        $reportedComparison = $reported !== null ? $comparisons[$reported] : null;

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
            // The variant the confidence is about: an ended test's recorded winner, else the headline's
            'reportedVariant' => $reported,
            'confidence' => $reportedComparison['confidence'] ?? 0.0,
            // For display: a percentage rounded down to 0.1 (never up to the threshold) and at most 99.9
            'confidencePercent' => self::confidencePercent($reportedPValue),
            'headlineConfidencePercent' => self::confidencePercent($headlinePValue),
            'threshold' => $settings->significanceThreshold,
            'pValue' => $reportedPValue,
            'chiSquared' => $reportedComparison['chiSquared'] ?? 0.0,
            'isSignificant' => $winner !== null,
            'improvement' => $headlineComparison['improvement'] ?? null,
            // The same for the change
            'reportedImprovement' => $reportedComparison['improvement'] ?? null,
            'winner' => $winner,
            'runnerUp' => $runnerUp,
            'clearlyWorse' => $clearlyWorse,
            // Switched off by the guardrail, for converting much worse on the goal it watches
            'switchedOff' => $switchedOff,
            'verdictReady' => $verdictReady,
            // The confidence a winner needs now, as shown (rounded up to 0.1), and whether that's more than 99.9%
            'neededPercent' => min(99.9, ceil(round((1 - $levelNeeded) * 1000, 4)) / 10),
            'needsOver999' => $levelNeeded < 0.00099,
            // Near miss: past the threshold itself, but not what a winner needs now
            'isNearMiss' => $verdictReady && $winner === null && $headline !== null
                && ($adjusted[$headline] ?? 1.0) <= $alpha && !$comparisons[$headline]['significant'],
            'winnerCalledAt' => $winnerCalledAt,
            'winnerCalledPercent' => $winnerCalledAt !== null ? self::confidencePercent($winnerCalled['p']) : null,
            // The winner's confidence has dropped since, below what any winner needs
            'winnerFaded' => $winnerCalledAt !== null
                && ($adjusted[$headline] ?? 1.0) > WinnerRule::level($alpha, true),
            // The variant called the winner before, when nothing is now: its key, when, and how sure it was then
            'pastWinner' => $pastWinner,
            'nearMisses' => $nearMisses,
            // Ended without having been judged while it ran: judged once, at the threshold itself
            'isJudgedOnce' => $isJudgedOnce,
            // When the goal was added, if one version has more visitors from before it: no verdict then
            'unevenGoalSince' => $unevenGoalSince,
            'sampleReached' => $sampleReached,
            'durationReached' => $durationReached,
            'sampleSizeNeeded' => $sampleSizeNeeded,
            // False while the planned sample is the fallback (DEFAULT_SAMPLE_SIZE): nothing to plan from yet
            'sampleSizeFromData' => $plannedSample !== null,
            // The original has no conversions yet, and too few are expected of it: nothing to judge (or plan from)
            'waitingForBaseline' => $waitingForBaseline,
            // Every version still in the test has the planned visitors (judged on revenue, buyers are needed too)
            'visitorsReached' => $visitorsReached,
            'daysRunning' => $daysRunning,
            'minimumDays' => $minimumDays,
            // Rounded down: 100% only once the planned sample is reached (99.65% isn't)
            'progressPercent' => $sampleSizeNeeded > 0
                ? (int) min($waitingForBaseline ? 99 : 100, floor(min($activeVisitors) / $sampleSizeNeeded * 100))
                : 0,
            'srm' => $srm,
            // Whether the result holds in the other comparisons that were asked for it (otherComparisons())
            'crossChecks' => $crossChecks,
            // Variants beside the winner that differ from the original by the results' own numbers, but not there
            'unconfirmed' => array_values(array_unique($unconfirmed)),
            // The version some of whose visitors were never counted, if that matters
            'lacksVisitors' => $lacksVisitors,
            // Of each version's visitors, those who were missed at first (TrackingService::recordMissedVisitor())
            'missedVisitors' => $missed,
            // 'rate' or 'revenue': what the verdict is about
            'judgedOn' => $judgeOnRevenue ? Goal::JUDGE_REVENUE : Goal::JUDGE_RATE,
            // Money, for tests with a Purchases goal (null otherwise)
            'revenue' => $revenueStats,
            'goalStats' => $this->getGoalStats($totals, $visitors, $versions),
        ];

        $stats['missingGoals'] = $this->findMissingGoals($stats['goalStats'], $activeVisitors);
        // Why the result shouldn't be acted on as it is, if there's a reason
        $stats['doubt'] = $this->findDoubt($test, $stats, $activeVisitors);

        $stats['guardrail'] = $this->evaluateGuardrail($test, $totals, $visitors, $missed);

        $stats['timeEstimate'] = $this->estimateTime($test, $stats, $activeVisitors);

        return $stats;
    }

    /**
     * What a test is judged on, per version
     *
     * @param array<string, float> $rates
     * @param array<string, mixed>|null $revenue As buildRevenue() has it, if it's judged on that
     * @return array<string, float>
     */
    private static function metricOf(array $rates, ?array $revenue): array
    {
        return $revenue === null ? $rates : array_map(fn(array $v) => $v['revenuePerVisitor'], $revenue['versions']);
    }

    /**
     * Each variant against the original
     *
     * @param array<string, int> $visitors
     * @param array<string, int> $converted
     * @param array<string, mixed>|null $revenue As buildRevenue() has it, if the test is judged on that
     * @param string[] $activeVariants
     * @return array<string, array<string, mixed>>
     */
    private function compareWithOriginal(
        Test $test,
        array $visitors,
        array $converted,
        ?array $revenue,
        array $activeVariants,
    ): array {
        $control = Test::VARIANT_CONTROL;
        $rate = fn(string $key): float => $visitors[$key] > 0 ? $converted[$key] / $visitors[$key] : 0.0;
        $comparisons = [];
        foreach ($test->getVariantKeys() as $key) {
            $byRevenue = $revenue['comparisons'][$key] ?? null;
            $comparisons[$key] = ($byRevenue !== null ? [
                'confidence' => round(1 - $byRevenue['pValue'], 4),
                'chiSquared' => 0.0,
                'pValue' => $byRevenue['pValue'],
                'improvement' => $byRevenue['lift'],
            ] : $this->calculateSignificance(
                $visitors[$control],
                $converted[$control],
                $visitors[$key],
                $converted[$key]
            ) + [
                'improvement' => $this->calculateImprovement($rate($control), $rate($key), $visitors[$key]),
            ]) + ['active' => in_array($key, $activeVariants, true)];
        }

        return $comparisons;
    }

    /**
     * The p-values of the variants still in the test, corrected for how many there are
     *
     * @param array<string, array<string, mixed>> $comparisons
     * @param string[] $activeVariants
     * @return array<string, float>
     */
    private static function adjustedPValues(array $comparisons, array $activeVariants): array
    {
        return Statistics::holmAdjusted(array_map(
            fn(array $comparison) => $comparison['pValue'],
            array_intersect_key($comparisons, array_flip($activeVariants))
        ));
    }

    /**
     * The best of the variants that clearly beat the original, or the original if it clearly beats them all
     *
     * @param string[] $differing Those that clearly differ from it
     * @param string[] $variants All that are still in the test
     * @param array<string, float> $metric
     */
    private static function pickWinner(array $differing, array $variants, array $metric): ?string
    {
        $original = $metric[Test::VARIANT_CONTROL];
        $winner = null;
        foreach ($differing as $key) {
            if ($metric[$key] > $original && ($winner === null || $metric[$key] > $metric[$winner])) {
                $winner = $key;
            }
        }
        $worse = array_filter($differing, fn(string $key) => $metric[$key] < $original);

        return $winner ?? ($variants !== [] && count($worse) === count($variants) ? Test::VARIANT_CONTROL : null);
    }

    /**
     * The other ways to compare a test's versions that there's a reason for. Each is right where the results' own
     * numbers can be wrong (ConvertedVisitors):
     *
     * - If visitors were missed more often in one version than in another: those who were counted when they came, and
     *   the conversions alone
     * - If the traffic split was changed: the conversions alone. (However few of them are from before. If a wave of
     *   visitors came then who hardly ever convert, most of them got the same version.)
     *
     * Once visitors were missed, it's asked from then on. What made a winner can be gone by now, and the winner still
     * be called. And an ended test is asked like any other: a version that didn't know of this can have judged it, or
     * none did while it ran.
     *
     * @param array<string, mixed>|null $revenue As buildRevenue() has it, if the test is judged on that
     * @param array<string, int> $visitors Versions still taking new visitors
     * @param array<string, int> $missed How many of them were missed
     * @param string $storedLooks What was seen when the test was judged before
     * @return array<string, callable(string, string): array{p: float, better: bool}> Each compares the second version
     *     it's given with the first
     */
    private function otherComparisons(
        Test $test,
        string $goal,
        ?array $revenue,
        array $visitors,
        array $missed,
        string $storedLooks,
        string $question,
    ): array {
        $wasAsked = self::readLooks($storedLooks, $question . '|' . self::AMONG_COUNTED) !== null;
        // (The report of each can have come after all)
        $isMissed = array_sum($missed) > 0 && ($wasAsked || self::isMissedUnevenly($visitors, $missed));
        if (!$isMissed && !ABTestCraft::getInstance()->activity->hasSplitChanged($test)) {
            return [];
        }
        $converted = $revenue === null
            ? ConvertedVisitors::onGoal($test, $goal, $visitors, $missed)
            : ConvertedVisitors::whoBought($test, $revenue['capExact'], $visitors, $missed);

        $comparisons = [];
        if ($isMissed) {
            $comparisons[self::AMONG_COUNTED] =
                fn(string $first, string $second): array => $converted->amongCounted($first, $second);
        }
        $comparisons[self::BY_SPLIT] = function (string $first, string $second) use ($converted): array {
            $result = $converted->bySplit($first, $second);

            return ['p' => $result->pValue(), 'better' => $result->isBetter()];
        };

        return $comparisons;
    }

    /**
     * @param callable(string, string): array{p: float, better: bool} $compare
     * @param string[] $variants
     * @return array<string, array{p: float, better: bool}> Each variant against the original, the p-values corrected
     *     for how many there are
     */
    private static function eachAgainstOriginal(callable $compare, array $variants): array
    {
        $results = [];
        foreach ($variants as $key) {
            $results[$key] = $compare(Test::VARIANT_CONTROL, $key);
        }
        foreach (Statistics::holmAdjusted(array_map(fn(array $result) => $result['p'], $results)) as $key => $pValue) {
            $results[$key]['p'] = $pValue;
        }

        return $results;
    }

    /**
     * Whether a result holds in another comparison:
     *
     * - What it says of a variant is clear there, too. If that's the winner, no other variant is clearly better than it
     *   there. (Another can be ahead of it by chance: of two that are equally good, each comparison can have another
     *   first.)
     * - Without a winner, it says that the others don't clearly differ from the original. They don't there, either: one
     *   that's 20% better can look the same as the original while its visitors are newer.
     *
     * @param array<string, bool> $claims The winner, or those that do worse: whether the result says it does better
     * @param array<string, array{p: float, better: bool}> $theirs Each variant against the original there
     * @param string[] $differing Those of them that clearly differ from it
     * @param callable(string, string): array{p: float, better: bool} $compare
     */
    private static function holds(
        array $claims,
        array $theirs,
        array $differing,
        callable $compare,
        float $alpha,
    ): bool {
        foreach ($claims as $key => $isBetter) {
            if (!in_array($key, $differing, true) || $theirs[$key]['better'] !== $isBetter) {
                return false;
            }
            foreach ($isBetter ? array_diff(array_keys($theirs), [$key]) : [] as $other) {
                $result = $compare($key, $other);
                if ($result['better'] && $result['p'] <= $alpha) {
                    return false;
                }
            }
        }

        return in_array(true, $claims, true) || array_diff($differing, array_keys($claims)) === [];
    }

    /**
     * What was seen of a test before its traffic split was last changed: after that, its own numbers can be what's
     * wrong
     *
     * @param array<string, mixed>|null $looks
     * @return array<string, mixed>|null
     */
    private function looksBeforeSplit(Test $test, ?array $looks): ?array
    {
        $changedAt = ABTestCraft::getInstance()->activity->splitChangedAt($test)?->getTimestamp() ?? PHP_INT_MAX;
        $isBefore = fn(array $look): bool => (int) strtotime((string) ($look['at'] ?? '')) < $changedAt;

        return $looks === null || !$isBefore($looks)
            ? null
            : ['later' => array_filter($looks['later'] ?? [], $isBefore)] + $looks;
    }

    /**
     * Before cleanup removes an ended test's visitors, keep what the comparisons that need them say of its result
     */
    public function rememberCrossChecks(Test $test): void
    {
        $stats = $this->getSummaryStats($test);
        $question = self::questionOf($test, $stats['judgedOn'] === Goal::JUDGE_REVENUE);
        if ($stats['crossChecks'] !== []) {
            ABTestCraft::getInstance()->state->add(
                self::CROSS_CHECKS_KEY . $test->id,
                (string) json_encode([self::keptFor($question) => [$stats['crossChecks'], $stats['unconfirmed']]])
            );
        }
    }

    /**
     * @return array{array<string, bool>, string[]}|null Whether its result holds in each, and the variants beside the
     *     winner that aren't clear. Null if nothing was kept, or only for another goal or threshold.
     */
    private function keptCrossChecks(Test $test, string $question): ?array
    {
        $kept = ABTestCraft::getInstance()->state->get(self::CROSS_CHECKS_KEY . $test->id);
        $said = json_decode((string) $kept, true)[self::keptFor($question)] ?? null;

        return is_array($said) && isset($said[0], $said[1]) ? $said : null;
    }

    /** What's kept tells of no other result than the one there was: at another threshold, another variant can win */
    private static function keptFor(string $question): string
    {
        return "$question|" . ABTestCraft::getInstance()->getSettings()->significanceThreshold;
    }

    /**
     * Whether visitors were missed more often in one version than in another, more than chance explains. (A blocker
     * stops the reports of each version alike.)
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     * @param array<string, int> $missed How many of them were missed
     */
    private static function isMissedUnevenly(array $visitors, array $missed): bool
    {
        $pValue = Statistics::goodnessOfFitPValue(array_intersect_key($missed, $visitors), $visitors);

        return $pValue !== null && $pValue < self::MISSED_P_VALUE;
    }

    /**
     * The version to name when visitors were missed unevenly: the one that was missed most often. But if the winner is
     * missing many, too, that's what can have made it win.
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     * @param array<string, int> $missed How many of them were missed
     */
    private static function versionThatLacks(array $visitors, array $missed, ?string $winner): string
    {
        $shares = [];
        foreach ($visitors as $version => $count) {
            $shares[$version] = $missed[$version] / max(1, $count);
        }
        $most = max($shares);

        return $winner !== null && $shares[$winner] >= $most / 2
            ? $winner
            : (string) array_search($most, $shares, true);
    }

    /** What a test is judged on, as its looks are stored by */
    private static function questionOf(Test $test, bool $isOnRevenue): string
    {
        return ($test->primaryGoalType ?? TrackingService::ANY_GOAL) . ($isOnRevenue ? '|revenue' : '');
    }

    /**
     * Which variants clearly differ from the original, by WinnerRule, remembering what was seen
     *
     * @param array<string, array{p: float, better: bool}> $now
     * @param string $question What the test is judged on
     * @param string $stored What was seen before, per question: going back to a goal it was judged on before isn't a
     *     new first look (R20-W4). '' when the test was never judged.
     * @param array<string, mixed>|null $before What counts as seen before if this question is a new one
     * @return array{called: array<string, array>, past: array<string, array>, isFirstLook: bool, stored: string}
     *     `stored`: what's stored now
     */
    private function judge(
        Test $test,
        array $now,
        float $alpha,
        string $question,
        string $stored,
        ?array $before = null,
    ): array {
        $state = ABTestCraft::getInstance()->state;
        $key = self::LOOKS_KEY . $test->id;
        $at = (new DateTime())->format(DATE_ATOM);
        $isStored = $test->id && ($test->isRunning() || $test->status === Test::STATUS_PAUSED);
        for ($try = 1; $try <= 3; $try++) {
            $looks = self::readLooks($stored, $question);
            $result = WinnerRule::judge($looks ?? $before, $now, $alpha, $at);
            if (!$isStored || ($looks !== null && !$result['isChanged'])) {
                break;
            }
            $all = json_decode($stored, true);
            $value = (string) json_encode([$question => $result['looks']] + (is_array($all) ? $all : []));
            // Not being able to write it down is no reason not to show the results
            $isSaved = FailOpen::run(
                "Recording how test #{$test->id} was judged",
                fn(): bool => $stored === '' ? $state->add($key, $value) : $state->replace($key, $stored, $value),
                true,
            );
            if ($isSaved) {
                $stored = $value;
                break;
            }
            // Another request judged it a moment ago: once more, by what it saw
            $stored = (string) $state->get($key);
        }

        return $result + ['stored' => $stored];
    }

    /**
     * @return array<string, mixed>|null Null when the test wasn't judged before, or on another goal
     */
    private static function readLooks(string $stored, string $question): ?array
    {
        $looks = json_decode($stored, true)[$question] ?? null;

        return is_array($looks) ? $looks : null;
    }

    /**
     * Whether the original's lack of conversions says nothing yet. A goal nobody had completed was judged at once, "no
     * significant difference" on 0 against 0, which used up the first look: after that a winner needs 99.9% (R20-W1).
     * With 10 expected from the variants' rate, none is a result of its own (a form only the variant has, say).
     *
     * @param array<string, int> $visitors
     * @param array<string, int> $converted
     * @param string[] $variants
     */
    private function waitsForConversions(array $visitors, array $converted, array $variants): bool
    {
        $control = Test::VARIANT_CONTROL;
        if ($converted[$control] > 0) {
            return false;
        }
        foreach ($variants as $key) {
            if ($visitors[$key] > 0 && $converted[$key] / $visitors[$key] * $visitors[$control] >= 10) {
                return false;
            }
        }

        return true;
    }

    /**
     * Revenue results: per version, revenue per visitor (with each visitor's
     * revenue capped, see $revenueCapPercentile), orders per visitor, average
     * order and purchase rate; per variant, Welch's t-test on capped revenue
     * per visitor against the original, the range on the change (delta
     * method), and ranges for the differences in revenue per visitor, orders
     * per visitor and average order. Plus the planned sample for revenue, at
     * the level corrected for the number of comparisons, and whether every
     * version still in the test has the minimum number of buyers.
     *
     * @param array<string, int> $visitors
     * @param array{currency?: ?string, revenue?: array<string, float[]>, orders?: array<string, int[]>} $revenue
     * @param string[] $activeVariants
     */
    private function buildRevenue(Test $test, array $visitors, array $revenue, array $activeVariants): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $revenueByVersion = $revenue['revenue'] ?? [];
        $ordersByVersion = $revenue['orders'] ?? [];
        $versions = $test->getVersionKeys();

        // The cap: blind to version, from every buyer
        $all = $revenueByVersion !== [] ? array_merge(...array_values($revenueByVersion)) : [];
        $cap = $this->revenueCapPercentile !== null && $all !== []
            ? Statistics::percentile($all, $this->revenueCapPercentile)
            : null;
        unset($all);

        $groups = $orderGroups = $buyerSums = $perVersion = [];
        $cappedCount = 0;
        foreach ($versions as $version) {
            $n = $visitors[$version] ?? 0;
            $g = ['n' => $n, 'sum' => 0.0, 'sumSq' => 0.0];
            $o = ['n' => $n, 'sum' => 0.0, 'sumSq' => 0.0];
            $b = ['n' => 0, 'sumR' => 0.0, 'sumRR' => 0.0, 'sumO' => 0.0, 'sumOO' => 0.0, 'sumRO' => 0.0];
            $total = 0.0;
            $orderCounts = $ordersByVersion[$version] ?? [];
            foreach ($revenueByVersion[$version] ?? [] as $i => $amount) {
                $orders = $orderCounts[$i];
                $capped = $cap !== null ? min($amount, $cap) : $amount;
                $cappedCount += $capped < $amount ? 1 : 0;
                $g['sum'] += $capped;
                $g['sumSq'] += $capped * $capped;
                $o['sum'] += $orders;
                $o['sumSq'] += $orders * $orders;
                $b['n']++;
                $b['sumR'] += $amount;
                $b['sumRR'] += $amount * $amount;
                $b['sumO'] += $orders;
                $b['sumOO'] += $orders * $orders;
                $b['sumRO'] += $amount * $orders;
                $total += $amount;
            }
            $groups[$version] = $g;
            $orderGroups[$version] = $o;
            $buyerSums[$version] = $b;
            // The 95% range on the version's (capped) revenue per visitor, for the results' bars
            $moments = Statistics::moments($g);
            $margin = $n > 1 ? 1.959964 * sqrt($moments['variance'] / $n) : 0.0;
            $perVersion[$version] = [
                'visitors' => $n,
                'buyers' => $b['n'],
                'orders' => (int) $b['sumO'],
                // Every counted order's revenue, uncapped
                // (four decimals: some currencies have three)
                'revenue' => round($total, 4),
                // Judged: capped, per visitor (including those who bought nothing)
                'revenuePerVisitor' => $n > 0 ? $g['sum'] / $n : 0.0,
                'range' => [
                    'lower' => max(0.0, $moments['mean'] - $margin),
                    'upper' => $moments['mean'] + $margin,
                    'margin' => $margin,
                ],
                'revenuePerVisitorUncapped' => $n > 0 ? $total / $n : 0.0,
                'ordersPerVisitor' => $n > 0 ? $o['sum'] / $n : 0.0,
                'averageOrder' => $b['sumO'] > 0 ? $total / $b['sumO'] : null,
                'purchaseRate' => $n > 0 ? round($b['n'] / $n * 100, 2) : 0.0,
            ];
        }

        $control = Test::VARIANT_CONTROL;
        $comparisons = [];
        foreach ($test->getVariantKeys() as $key) {
            $welch = Statistics::welchTest($groups[$control], $groups[$key]);
            $lift = $welch !== null ? Statistics::liftInterval(
                $welch['meanA'],
                sqrt(Statistics::moments($groups[$control])['variance'] / max(1, $groups[$control]['n'])),
                $welch['meanB'],
                sqrt(Statistics::moments($groups[$key])['variance'] / max(1, $groups[$key]['n']))
            ) : null;
            $orders = Statistics::welchTest($orderGroups[$control], $orderGroups[$key]);
            $aovA = Statistics::ratioOfMeans($buyerSums[$control]);
            $aovB = Statistics::ratioOfMeans($buyerSums[$key]);

            // As for rates: no confidence (or range) below MIN_VISITORS in either version
            $tooFew = min($groups[$control]['n'], $groups[$key]['n']) < self::MIN_VISITORS;

            $comparisons[$key] = [
                'pValue' => $tooFew ? 1.0 : ($welch['pValue'] ?? 1.0),
                // Percent, like the rate comparison's improvement
                'lift' => $welch !== null && $welch['meanA'] > 0
                    ? round(($welch['meanB'] / $welch['meanA'] - 1) * 100, 2)
                    : null,
                'liftRange' => $lift !== null && !$tooFew
                    ? ['lower' => round($lift['lower'] * 100, 2), 'upper' => round($lift['upper'] * 100, 2)]
                    : null,
                'revenuePerVisitor' => $welch !== null
                    ? Statistics::differenceInterval($welch['difference'], $welch['standardError'])
                    : null,
                'ordersPerVisitor' => $orders !== null
                    ? Statistics::differenceInterval($orders['difference'], $orders['standardError'])
                    : null,
                'averageOrder' => $aovA !== null && $aovB !== null
                    ? Statistics::differenceInterval(
                        $aovB['ratio'] - $aovA['ratio'],
                        sqrt($aovA['variance'] + $aovB['variance'])
                    )
                    : null,
            ];
        }

        // Between variants, for "no clear gap between the two best"
        $between = [];
        foreach ($activeVariants as $a) {
            foreach ($activeVariants as $b) {
                if ($a !== $b) {
                    $between[$a][$b] = Statistics::welchTest($groups[$a], $groups[$b])['pValue'] ?? 1.0;
                }
            }
        }

        // Planned sample from the original's capped revenue per visitor
        $controlMoments = Statistics::moments($groups[$control]);
        $sampleSize = Statistics::sampleSizeForMean(
            $controlMoments['mean'],
            $controlMoments['variance'],
            $settings->minimumDetectableEffect,
            1 - (1 - $settings->significanceThreshold) / max(1, count($activeVariants))
        );

        $buyersReached = true;
        foreach (array_merge([$control], $activeVariants) as $version) {
            $buyersReached = $buyersReached && $perVersion[$version]['buyers'] >= self::MIN_BUYERS;
        }

        return [
            // The orders' currency, or before any order the store's
            'currency' => $revenue['currency']
                ?? ABTestCraft::getInstance()->commerce->getSiteCurrency((int) $test->siteId),
            'revenueCounts' => $settings->revenueCounts,
            'cap' => $cap !== null ? round($cap, 4) : null,
            // Unrounded, so the chart and breakdown cap exactly as the verdict does
            'capExact' => $cap,
            'cappedBuyers' => $cappedCount,
            'versions' => $perVersion,
            'comparisons' => $comparisons,
            'between' => $between,
            'sampleSizeNeeded' => $sampleSize ?? self::DEFAULT_SAMPLE_SIZE,
            // Null when the original has no spread to plan from yet (no revenue)
            'sampleSizeFromData' => $sampleSize,
            'minBuyers' => self::MIN_BUYERS,
            'buyersReached' => $buyersReached,
        ];
    }

    /**
     * Whether a test's orders need reading: with Commerce, or with a Purchases
     * goal (kept, with its results, after Commerce is removed). Saves the
     * query on every conversion on sites without Commerce.
     */
    private function mayHaveRevenue(Test $test): bool
    {
        return ABTestCraft::getInstance()->commerce->isCommerceInstalled() || $this->hasPurchaseGoal($test);
    }

    private function hasPurchaseGoal(Test $test): bool
    {
        return $test->id !== null && $this->getPurchaseGoal($test) !== null;
    }

    /**
     * Whether the verdict is about revenue: the goal judged on is Purchases,
     * set to judge on revenue per visitor
     */
    public function judgesOnRevenue(Test $test): bool
    {
        return $test->primaryGoalType === Goal::TYPE_PURCHASE
            && $this->getPurchaseGoal($test)?->getJudgeOn() === Goal::JUDGE_REVENUE;
    }

    /**
     * @var array<int, array{0: int, 1: Goal|false}> Purchases goal per test,
     * with when it was read: kept for a minute, so a queue worker running for
     * days sees a changed "judge on"
     */
    private array $purchaseGoals = [];

    private function getPurchaseGoal(Test $test): ?Goal
    {
        if ($test->id === null) {
            return null;
        }
        $id = (int) $test->id;
        if (!isset($this->purchaseGoals[$id]) || $this->purchaseGoals[$id][0] < time() - 60) {
            $found = false;
            foreach (ResultFacts::goals($id) as $goal) {
                if ($goal->goalType === Goal::TYPE_PURCHASE) {
                    $found = $goal;
                }
            }
            $this->purchaseGoals[$id] = [time(), $found];
        }

        return $this->purchaseGoals[$id][1] ?: null;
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
                if ($expected >= self::MISSING_GOAL_EXPECTED) {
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
     * Why a result shouldn't be acted on as it is, whatever its confidence: visitors aren't split as the test is set
     * to, or a version couldn't convert on what the test is judged on. "Safe to act on" used to stand beside the red
     * warning about it, and "When a winner is found" went ahead (R21-S1).
     *
     * @param array<string, int> $activeVisitors Visitors of the versions still in the test
     * @return array{reason: string, text: string, advice?: string}|null In full sentences, for the results page and the
     *     emails. `advice`: what to do about it, as long as the test hasn't ended
     */
    private function findDoubt(Test $test, array $stats, array $activeVisitors): ?array
    {
        $labels = $stats['versionLabels'];
        $name = fn(string $version) => $version === Test::VARIANT_CONTROL || $test->isMultiVariant()
            ? ($version === Test::VARIANT_CONTROL ? 'The original' : $labels[$version])
            : 'The variant';
        $goal = fn(string $type) => mb_strtolower(ActivityService::goalLabel($type));
        // On any goal, versions can be meant to lead to different ones
        $unlessMeant = $test->primaryGoalType === null
            ? ' If the versions are meant to lead to different goals, nothing is wrong.'
            : '';

        // Each without one another has (a phone link against an email link): made that way, not broken (R22-R-5)
        $isByDesign = $test->primaryGoalType === null
            && count(array_unique(array_column($stats['missingGoals'], 'version'))) === count($activeVisitors);

        foreach ($isByDesign ? [] : $stats['missingGoals'] as $missing) {
            if ($test->primaryGoalType === null || $missing['goal'] === $test->primaryGoalType) {
                return ['reason' => 'missingGoal', 'text' => $name($missing['version']) . ' has no '
                    . $goal($missing['goal']) . ', though about ' . number_format($missing['expected'])
                    . " were expected at the other versions' rate." . $unlessMeant];
            }
        }

        $version = $stats['lacksVisitors'];
        if ($version !== null) {
            return ['reason' => 'missingVisitors', 'text' => $name($version) . ' may be missing visitors: '
                . number_format($stats['missedVisitors'][$version]) . ' of its '
                . number_format($activeVisitors[$version]) . ' were only counted when they came back or reached a '
                . "goal, as their browser's report of the first page didn't arrive. Any who did neither were never "
                . "counted, so its results can look better than they are, or worse if its clicks weren't reported "
                . 'either.'];
        }
        $srm = $stats['srm'];
        if ($srm['detected'] ?? false) {
            $list = fn(array $shares) => implode(', ', array_map(
                fn(string $version, float $share) => "{$labels[$version]} {$share}%",
                array_keys($shares),
                $shares
            ));
            return ['reason' => 'split', 'text' => "Visitors aren't split as the test is set to: the split is "
                . $list($srm['actual']) . ', but ' . ($srm['isByDay'] ? 'by the traffic split of each day ' : '')
                . 'it should be ' . $list($srm['expected']) . '.'];
        }

        if ($stats['verdictReady'] && ($changedAt = $this->pagesChangedSince($test, $activeVisitors)) !== null) {
            return ['reason' => 'pageChanged', 'text' => 'The test was given another original page or variant on '
                . SiteTime::at($changedAt)->format('M j') . ', and many of its visitors saw the one before. To compare '
                . 'the new ones, start a new test.'];
        }

        $late = $stats['verdictReady'] ? $this->findLateGoal($test, $stats['goalStats'], $activeVisitors) : null;
        if ($late !== null) {
            return ['reason' => 'lateGoal', 'text' => $name($late['version']) . ' had no ' . $goal($late['goal'])
                . ' until ' . $late['until'] . ", though about {$late['expected']} were expected by then, so its "
                . 'earlier visitors count as not having converted.' . $unlessMeant,
                'advice' => 'To find out which version is better, end this test and start a new one.'];
        }

        if (($off = $this->findSwitchedOffGoal($test, $stats)) !== null) {
            return ['reason' => 'goalOff', 'text' => ActivityService::goalLabel($off) . ' is switched off, but '
                . 'visitors who converted on it before still count in "any goal". To judge the test on the goals it '
                . 'has now, choose one of them as its primary goal.'];
        }

        // (If visitors were missed unevenly, it's been put down to that above)
        if (in_array(false, $stats['crossChecks'], true)) {
            $changedAt = ABTestCraft::getInstance()->activity->splitChangedAt($test);

            return ['reason' => 'splitChanged', 'text' => 'The traffic split was changed'
                . ($changedAt !== null ? ' on ' . SiteTime::at($changedAt)->format('M j') : '') . ', so one version '
                . "has more of the latest visitors. They've had less time to convert, and can be different people from "
                . "the first ones. Comparing the visitors from before and after the change separately doesn't confirm "
                . 'the result.',
                'advice' => 'Let the test run on until it does, or start a new one.'];
        }

        return null;
    }

    /**
     * Why the versions can't be compared within groups of visitors, if they can't. What makes the whole test's numbers
     * misleading does so in every group, and only the whole test is also compared in other ways (otherComparisons()).
     */
    private function findBreakdownDoubt(Test $test, array $stats): ?string
    {
        $visitors = array_intersect_key($stats['visitors'], array_flip($stats['activeVersions']));
        // (The other comparisons are only asked once the test has enough visitors: a group can have them before)
        $isMissed = isset($stats['crossChecks'][self::AMONG_COUNTED])
            || self::isMissedUnevenly($visitors, $stats['missedVisitors']);
        $isChanged = isset($stats['crossChecks'][self::BY_SPLIT])
            || (!$stats['verdictReady'] && ABTestCraft::getInstance()->activity->hasSplitChanged($test));

        return match (true) {
            $isMissed => "Some of one version's visitors may never have been counted. Go by the whole test's result, "
                . 'which allows for that.',
            $isChanged => 'The traffic split was changed, so in every group one version has more of the latest '
                . "visitors, who have had less time to convert. Go by the whole test's result, which allows for that.",
            $stats['doubt'] !== null => "First see why the test's result is in doubt.",
            default => null,
        };
    }

    /**
     * Judged on any goal: a goal switched off while the test ran, that a good part of the conversions are from. Nothing
     * tells which of those visitors converted on another goal too, so they can't be taken out (R22-F-2).
     *
     * @return string|null Its type
     */
    private function findSwitchedOffGoal(Test $test, array $stats): ?string
    {
        if ($test->primaryGoalType !== null || $test->id === null) {
            return null;
        }
        $types = array_map(fn(Goal $goal) => $goal->goalType, ResultFacts::goals((int) $test->id));
        $converted = array_sum($stats['convertedVisitors']);
        // (an ended test's goals can still be changed, which changes nothing about its result)
        $isOff = fn(string $type) => !in_array($type, $types, true) && (!$test->isCompleted()
            || ABTestCraft::getInstance()->activity->wasGoalSwitchedOff($test, $type));
        foreach ($types === [] ? [] : $stats['goalStats'] as $type => $byVersion) {
            $theirs = array_sum(array_column($byVersion, 'convertedVisitors'));
            if ($theirs >= max(1, $converted * self::CHANGE_MATTERS) && $isOff((string) $type)) {
                return (string) $type;
            }
        }

        return null;
    }

    /** Keep only a count before cleanup removes the join times, including zero for a brief correction. */
    public function rememberPageChanges(Test $test): void
    {
        $plugin = ABTestCraft::getInstance();
        $key = self::PAGE_CHANGES_KEY . $test->id;
        if ($plugin->state->get($key) !== null) {
            return;
        }
        $times = $plugin->activity->otherPagesShown($test);
        if ($times === []) {
            return;
        }
        $totals = $this->loadTotals([(int) $test->id]);
        $visitors = [];
        foreach ($test->getActiveVersionKeys() as $version) {
            $visitors[$version] = $totals[$test->id][$version][TrackingService::ANY_GOAL]['visitors'] ?? 0;
        }
        $plugin->state->add($key, (string) $this->joinsDuringChanges($test, $visitors, $times));
    }

    /** Check early advice only on individual reports, not on every row of the list. */
    public function hasEarlierPages(Test $test, array $stats): bool
    {
        if ($stats['verdictReady'] || !$stats['totalVisitors']) {
            return false;
        }
        $active = array_intersect_key($stats['visitors'], array_flip($stats['activeVersions']));

        return $this->pagesChangedSince($test, $active) !== null;
    }

    /**
     * When the test was given another page or variant, if a good part of its visitors are from before
     *
     * @param array<string, int> $activeVisitors
     */
    private function pagesChangedSince(Test $test, array $activeVisitors): ?DateTime
    {
        $times = ABTestCraft::getInstance()->activity->otherPagesShown($test);
        if ($times === []) {
            return null;
        }
        $saved = $test->isCompleted()
            ? ABTestCraft::getInstance()->state->get(self::PAGE_CHANGES_KEY . $test->id)
            : null;
        if ($saved !== null) {
            $joined = (int) $saved;
        } else {
            $joined = $this->joinsDuringChanges($test, $activeVisitors, $times);
            // Cleanup saves the count before deleting rows. It may have done both during this read.
            if ($test->isCompleted()) {
                $joined = (int) (ABTestCraft::getInstance()->state->get(self::PAGE_CHANGES_KEY . $test->id) ?? $joined);
            }
        }
        $matters = max(1, array_sum($activeVisitors) * self::CHANGE_MATTERS);

        return $joined >= $matters ? max(array_column($times, 1)) : null;
    }

    /**
     * @param array<string, int> $activeVisitors
     * @param array<array{DateTime, DateTime}> $times
     */
    private function joinsDuringChanges(Test $test, array $activeVisitors, array $times): int
    {
        $versions = array_map('strval', array_keys($activeVisitors));
        $rows = (new Query())
            ->from('{{%abtestcraft_visitors}}')
            ->where(['testId' => $test->id, 'variant' => $versions]);
        $joined = (int) (clone $rows)
            ->andWhere(['or', ...array_map(
                fn(array $time) => ['and',
                    ['>=', 'dateCreated', Db::prepareDateForDb($time[0])],
                    ['<', 'dateCreated', Db::prepareDateForDb($time[1])],
                ],
                $times
            )])
            ->count();
        // Visitors without a record any more (cleaned up, or deleted by hand): it isn't known when they joined
        $counts = $rows->select(['variant', 'COUNT(*)'])->groupBy(['variant'])->pairs();
        $missing = 0;
        foreach ($activeVisitors as $version => $visitors) {
            $missing += max(0, $visitors - (int) ($counts[$version] ?? 0));
        }
        if ($missing === 0) {
            return $joined;
        }
        // Any of them may have joined in between, but no more than joined on those days in all
        $day = fn(\DateTime $at) => SiteTime::at($at)->format('Y-m-d');
        $onDays = (int) (new Query())
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => null, 'variant' => $versions])
            ->andWhere(['or', ...array_map(
                fn(array $time) => ['and', ['>=', 'date', $day($time[0])], ['<', 'date', $day($time[1])]],
                $times
            )])
            ->sum('[[visitors]]');

        return max($joined, min($onDays, $joined + $missing));
    }

    /**
     * A version that couldn't reach a goal at first and can now (its form was added to the test's goals, say). The
     * warning about it goes with its first conversion, but the visitors from before still count against it.
     *
     * @param array<string, int> $activeVisitors Visitors of the versions still in the test
     * @return array{goal: string, version: string, until: string, expected: string}|null
     */
    private function findLateGoal(Test $test, array $goalStats, array $activeVisitors): ?array
    {
        $goals = $test->primaryGoalType !== null ? [$test->primaryGoalType] : array_keys($goalStats);
        $goals = array_map('strval', $goals);
        if ($test->id === null || $goals === []) {
            return null;
        }
        $rows = (new Query())
            ->select(['date', 'variant', 'goalType', 'visitors', 'convertedVisitors'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'variant' => array_map('strval', array_keys($activeVisitors))])
            ->andWhere(['or', ['goalType' => null], ['goalType' => $goals]])
            ->orderBy(['date' => SORT_ASC])
            ->all();
        $days = [];
        foreach ($rows as $row) {
            $day = substr((string) $row['date'], 0, 10);
            if ($row['goalType'] === null) {
                $days[$day]['visitors'][$row['variant']] = (int) $row['visitors'];
            } else {
                $days[$day]['converted'][$row['goalType']][$row['variant']] = (int) $row['convertedVisitors'];
            }
        }

        foreach ($goals as $goal) {
            foreach (array_keys($activeVisitors) as $version) {
                $own = $others = $othersConverted = 0;
                foreach ($days as $day => $counts) {
                    if (($counts['converted'][$goal][$version] ?? 0) > 0) {
                        $expected = $others > 0 ? $own * $othersConverted / $others : 0;
                        if ($expected >= self::MISSING_GOAL_EXPECTED) {
                            return [
                                'goal' => $goal,
                                'version' => (string) $version,
                                'until' => (new DateTime($day))->format('M j'),
                                'expected' => number_format($expected),
                            ];
                        }
                        break;
                    }
                    $own += $counts['visitors'][$version] ?? 0;
                    $others += array_sum(array_diff_key($counts['visitors'] ?? [], [$version => 0]));
                    $othersConverted += array_sum(array_diff_key($counts['converted'][$goal] ?? [], [$version => 0]));
                }
            }
        }

        return null;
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

        // Always in the same order, not the database's (R19-JG-4)
        $order = array_flip(array_keys(Goal::getGoalTypeOptions()));
        uksort($goalStats, fn($a, $b) => [$order[$a] ?? PHP_INT_MAX, $a] <=> [$order[$b] ?? PHP_INT_MAX, $b]);

        $empty = ['convertedVisitors' => 0, 'rate' => 0.0, 'conversions' => 0];
        $rate = fn(string $version, int $converted) => $visitors[$version] > 0 ? $converted / $visitors[$version] : 0.0;
        foreach ($goalStats as $goalKey => $byVersion) {
            $goalStats[$goalKey] += array_fill_keys($versions, $empty);
            // Each variant's change on this goal, from the unrounded rates and rounded as the results' (it was
            // worked out in the template from rates already rounded to 0.01%: +24.6% beside the result's +24.69%)
            $controlRate = $rate(
                Test::VARIANT_CONTROL,
                $goalStats[$goalKey][Test::VARIANT_CONTROL]['convertedVisitors']
            );
            foreach ($versions as $version) {
                $goalStats[$goalKey][$version]['lift'] = $version === Test::VARIANT_CONTROL
                    ? null
                    : $this->calculateImprovement(
                        $controlRate,
                        $rate($version, $goalStats[$goalKey][$version]['convertedVisitors']),
                        $visitors[$version],
                    );
            }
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
     * - all that's so in the other comparisons, too, where there's a reason to
     *   ask them (isDropConfirmed()): the original's missing visitors, or a
     *   split changed in a variant's favour, make every variant look worse
     *
     * @param array<string, int> $missed How many visitors were missed at first
     */
    private function evaluateGuardrail(Test $test, array $totals, array $visitors, array $missed = []): array
    {
        $variants = array_values(array_diff($test->getActiveVersionKeys(), [Test::VARIANT_CONTROL]));
        $watched = max(1, count($variants));
        $byVariant = [];
        foreach ($variants as $key) {
            $byVariant[$key] = $this->evaluateGuardrailFor($test, $totals, $visitors, $key, $watched);
            if ($byVariant[$key]['shouldTrigger']) {
                $byVariant[$key]['shouldTrigger'] = $this->isDropConfirmed($test, $visitors, $missed, $key, $watched);
            }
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
     * Whether a variant's drop is as large and as sure in the other comparisons that there's a reason for, by the same
     * reasons as a result's (otherComparisons()). Nothing is remembered: this is looked at from the first visitors on.
     *
     * @param array<string, int> $visitors
     * @param array<string, int> $missed How many of them were missed at first
     */
    private function isDropConfirmed(Test $test, array $visitors, array $missed, string $key, int $watched): bool
    {
        $isUneven = self::isMissedUnevenly(
            array_intersect_key($visitors, array_flip($test->getActiveVersionKeys())),
            $missed,
        );
        $isChanged = $test->id !== null && ABTestCraft::getInstance()->activity->hasSplitChanged($test);
        if (!$isUneven && !$isChanged) {
            return true;
        }
        $goal = $test->getGuardrailGoalType() ?? TrackingService::ANY_GOAL;
        $converted = ConvertedVisitors::onGoal($test, $goal, $visitors, $missed);
        if ($isUneven) {
            $counted = $totals = [];
            foreach ([Test::VARIANT_CONTROL, $key] as $version) {
                ['n' => $counted[$version], 'sum' => $count] = $converted->counted($version);
                $totals[$version][$goal]['convertedVisitors'] = (int) $count;
            }
            if (!$this->evaluateGuardrailFor($test, $totals, $counted, $key, $watched)['shouldTrigger']) {
                return false;
            }
        }
        $settings = $test->getGuardrail();
        $drop = $settings['drop'] / 100;
        $bySplit = $converted->bySplit(Test::VARIANT_CONTROL, $key);

        return $bySplit->lift() <= -$drop
            && $bySplit->sequentialRatio($drop) >= $watched / (1 - $settings['confidence']);
    }

    /**
     * The guardrail for one variant against the original
     */
    private function evaluateGuardrailFor(
        Test $test,
        array $totals,
        array $visitors,
        string $key,
        int $watched,
    ): array {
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
            $controlRate * $settings['drop'] / 100,
        );

        $result['shouldTrigger'] = $ratio !== null && $ratio >= 1 / (1 - $confidence);
        // Not when the drop can come from the visitors counted before the goal was added (R20-R1)
        $compared = [
            Test::VARIANT_CONTROL => $pair[Test::VARIANT_CONTROL],
            $key => $pair[Test::VARIANT_VARIANT],
        ];
        if ($result['shouldTrigger'] && $this->unevenGoalSince($test, $compared, $goalType) !== null) {
            $result['shouldTrigger'] = false;
        }

        return $result;
    }

    /**
     * A goal added to a running test counts from then on, so visitors from before haven't converted on it. That's
     * the same for every version, until the traffic split is changed too: then one version has more of those visitors
     * and looks worse than it is (R19-JH-1). When the goal was added, if the split was changed too and the versions'
     * shares of earlier visitors differ more than chance explains; null otherwise.
     *
     * @param array<string, int> $visitors The versions to compare
     * @param string|null $goalType The goal they're compared on; null: any goal
     */
    private function unevenGoalSince(Test $test, array $visitors, ?string $goalType): ?DateTime
    {
        if ($test->id === null) {
            return null;
        }
        $activity = ABTestCraft::getInstance()->activity;
        $addedAt = $activity->goalAddedAt($test, $goalType);
        if ($addedAt === null) {
            return null;
        }
        // (Looked at again and again, chance alone gets past 1 in 100 sooner or later: R20-R4. A split
        // changed by a script or before there was a history isn't in it, so without that far more is needed: R21-R-B)
        $level = $activity->hasSplitChanged($test) ? 0.01 : 0.000001;
        $before = (new Query())
            ->select(['variant', 'visitors' => 'SUM([[visitors]])'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => null])
            ->andWhere(['<', 'date', SiteTime::at($addedAt)->format('Y-m-d')])
            ->groupBy(['variant'])
            ->pairs();
        $control = Test::VARIANT_CONTROL;
        foreach (array_diff_key($visitors, [$control => 0]) as $key => $count) {
            $chiSquared = Statistics::chiSquared2x2(
                $visitors[$control],
                min($visitors[$control], (int) ($before[$control] ?? 0)),
                $count,
                min($count, (int) ($before[$key] ?? 0))
            );
            if ($chiSquared !== null && Statistics::chiSquaredPValue($chiSquared) < $level) {
                return $addedAt;
            }
        }

        return null;
    }

    /**
     * Sample ratio mismatch: visitors split noticeably differently from the
     * configured traffic split. Usually caching, redirects or bots, and it
     * makes the comparison unreliable.
     *
     * The split changed during the test: each day is compared with the one it had, without the day of the change. (By
     * the one of now alone, the whole test looked wrong for good, R21-S1. With only the days since, what was wrong
     * before was forgotten, though it's in the results still: a change of the split made a winner of it.)
     *
     * Without the visitors who were missed when they came. They're known only as they came back or reached a goal:
     * with them, a version whose browsers don't report seems to have nearly all of its visitors, and to convert better
     * (R57-O3-1: of 180 that the variant missed, 126 were found at the goal. 302 visitors against 360 looks like
     * chance, and it was named the winner).
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     * @param array<string, int> $missed How many of them were missed
     */
    private function checkSampleRatio(Test $test, array $visitors, array $missed): ?array
    {
        $found = $expected = array_fill_keys(array_keys($visitors), 0);
        $inTest = 0;
        foreach ($this->countsBySplit($test, $visitors, $missed) as [$shares, $counted, $missedThen]) {
            $inTest += array_sum($counted);
            $came = [];
            foreach ($counted as $version => $count) {
                $came[$version] = max(0, $count - ($missedThen[$version] ?? 0));
                $found[$version] += $came[$version];
            }
            foreach ($shares as $version => $share) {
                $expected[$version] += array_sum($came) * $share / max(1, array_sum($shares));
            }
        }
        $total = array_sum($found);
        $pValue = Statistics::goodnessOfFitPValue($found, $expected);
        if ($pValue === null || $total === 0) {
            return null;
        }
        $percent = fn(array $of): array => array_map(fn(int|float $part) => round($part / $total * 100, 1), $of);
        [$actual, $expected] = [$percent($found), $percent($expected)];
        $first = $test->getVariantKeys()[0] ?? Variant::KEY_FIRST;

        return [
            'detected' => $inTest >= self::SRM_MIN_VISITORS && $pValue < self::SRM_P_VALUE,
            'pValue' => $pValue,
            'expected' => $expected,
            'actual' => $actual,
            'isByDay' => ABTestCraft::getInstance()->activity->hasSplitChanged($test),
            // The first variant's, as before 1.8.0
            'expectedVariantPercent' => $expected[$first] ?? $test->getFirstVariant()->trafficShare,
            'actualVariantPercent' => $actual[$first] ?? 0.0,
        ];
    }

    /**
     * The visitors by the traffic split they came by, if that was changed: without the days it was changed on
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     * @param array<string, int> $missed How many of them were missed
     * @return array<array{array<string, float|int>, array<string, int>, array<string, int>}> Each split, the visitors
     *     and how many of them were missed
     */
    private function countsBySplit(Test $test, array $visitors, array $missed): array
    {
        $activity = ABTestCraft::getInstance()->activity;
        if (!$activity->hasSplitChanged($test)) {
            return [[array_intersect_key($test->getTrafficShares(), $visitors), $visitors, $missed]];
        }
        $rows = array_filter(ResultFacts::days((int) $test->id), fn(array $row) => isset($visitors[$row['variant']]));
        $splits = $activity->splitsOn($test, array_unique(array_column($rows, 'date')));
        $none = array_fill_keys(array_keys($visitors), 0);
        $counts = [];
        foreach ($rows as $row) {
            $shares = $splits[$row['date']] ?? null;
            if ($shares !== null) {
                $split = implode(' ', $shares);
                $counts[$split] ??= [array_intersect_key($shares, $visitors), $none, $none];
                $counts[$split][$row['goalType'] === null ? 1 : 2][$row['variant']] += (int) $row['visitors'];
            }
        }

        return array_values($counts);
    }

    /**
     * Days until a winner can be called: the longest of reaching the planned
     * sample at the current traffic, reaching the minimum duration and, judged
     * on revenue, every version reaching the minimum number of buyers
     *
     * @param array<string, int> $visitors Versions still taking new visitors
     */
    private function estimateTime(Test $test, array $stats, array $visitors): ?array
    {
        if ($stats['unevenGoalSince'] !== null || $stats['waitingForBaseline']) {
            return null;
        }
        if ($stats['verdictReady']) {
            return ['reached' => true, 'daysRemaining' => 0];
        }

        if ($stats['totalVisitors'] < self::MIN_VISITORS || $test->startedAt === null) {
            return null;
        }

        // Traffic per day while running: days paused had no visitors
        $elapsedDays = max(1.0, ($test->getActiveSeconds() ?? 0) / 86400);

        // Once the split was changed, visitors come by the new one, not as they did on average (R23-JW-4)
        $pace = array_map(fn(int $count) => $count / $elapsedDays, $visitors);
        if (ABTestCraft::getInstance()->activity->splitChangedAt($test) !== null) {
            $shares = array_intersect_key($test->getTrafficShares(), $visitors);
            foreach (array_keys($visitors) as $version) {
                $pace[$version] = array_sum($visitors) / $elapsedDays
                    * ($shares[$version] ?? 0) / max(1, array_sum($shares));
            }
        }

        $daysForSample = 0;
        foreach ($visitors as $version => $count) {
            $perDay = $pace[$version];
            if ($perDay <= 0) {
                return null;
            }
            $daysForSample = max($daysForSample, (int) ceil(max(0, $stats['sampleSizeNeeded'] - $count) / $perDay));
        }

        $daysForDuration = max(0, $stats['minimumDays'] - $stats['daysRunning']);

        // Buyers come at each version's own rate so far (none yet: can't tell)
        $daysForBuyers = 0;
        $revenue = $stats['revenue'] ?? null;
        if ($stats['judgedOn'] === Goal::JUDGE_REVENUE && $revenue !== null && !$revenue['buyersReached']) {
            foreach (array_keys($visitors) as $version) {
                $buyers = $revenue['versions'][$version]['buyers'] ?? 0;
                if ($buyers <= 0) {
                    return null;
                }
                $needed = max(0, $revenue['minBuyers'] - $buyers);
                $perDay = $buyers / $visitors[$version] * $pace[$version];
                $daysForBuyers = max($daysForBuyers, (int) ceil($needed / $perDay));
            }
        }

        return [
            'reached' => false,
            'daysRemaining' => max($daysForSample, $daysForDuration, $daysForBuyers),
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
        return $test->getActiveDays() ?? 0;
    }

    /**
     * Per-day visitors, page views and visitors converting on the primary
     * goal, with the cumulative conversion rate up to each day (daily rates
     * jump around, and conversions often happen days after the visit)
     */
    private function getDailyStats(Test $test, bool $withRevenue = false, ?float $cap = null): array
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

        // Judged on revenue: each day's spend (capped per visitor, as the results are), for the chart
        $spendByDay = $withRevenue ? $this->loadDailySpend($test, $cap) : [];
        // A day with orders but no new visitors still moves the line
        foreach (array_keys($spendByDay) as $date) {
            $days[$date] ??= ['date' => $date] + array_fill_keys($versions, $empty);
        }
        ksort($days);

        $cumulative = array_fill_keys($versions, ['visitors' => 0, 'converted' => 0, 'spend' => 0.0]);
        foreach ($days as $date => $day) {
            foreach ($versions as $variant) {
                $cumulative[$variant]['visitors'] += $day[$variant]['visitors'];
                $cumulative[$variant]['converted'] += $day[$variant]['converted'];
                $days[$date][$variant]['rate'] = $this->calculateConversionRate(
                    $cumulative[$variant]['visitors'],
                    $cumulative[$variant]['converted']
                );
                if ($withRevenue) {
                    $cumulative[$variant]['spend'] += $spendByDay[$date][$variant] ?? 0.0;
                    $visitors = $cumulative[$variant]['visitors'];
                    // Round only when formatting the currency, as in the headline.
                    $days[$date][$variant]['revenuePerVisitor'] = $visitors > 0
                        ? $cumulative[$variant]['spend'] / $visitors
                        : 0.0;
                }
            }
        }

        return array_values($days);
    }

    /**
     * Spend per day and version (site time), each visitor's running total
     * capped like the results: an order only adds what keeps the visitor
     * under the cap
     *
     * @return array<string, array<string, float>> date => variant => spend
     */
    private function loadDailySpend(Test $test, ?float $cap): array
    {
        [$amount, $refunded] = CommerceService::amountColumns();
        $query = (new Query())
            ->select([
                'visitorId',
                'variant',
                'dateOrdered',
                'spend' => new Expression("[[{$amount}]] - [[{$refunded}]]"),
            ])
            ->from(CommerceService::ORDERS_TABLE)
            ->where(['testId' => $test->id, 'excluded' => false])
            ->orderBy(['dateOrdered' => SORT_ASC, 'id' => SORT_ASC]);

        $byVisitor = $byDay = $dates = [];
        foreach ($query->each(10000) as $row) {
            $before = $byVisitor[$row['visitorId']] ?? 0.0;
            $after = max(0.0, $before + (float) $row['spend']);
            $byVisitor[$row['visitorId']] = $after;
            $added = $cap !== null ? min($after, $cap) - min($before, $cap) : $after - $before;
            // The site's date for each minute, worked out once (orders are stored in UTC)
            $minute = substr((string) $row['dateOrdered'], 0, 16);
            $date = $dates[$minute] ??= TrackingService::statsDate(
                DateTimeHelper::toDateTime($row['dateOrdered']) ?: null
            );
            $byDay[$date][$row['variant']] = ($byDay[$date][$row['variant']] ?? 0.0) + $added;
        }

        return $byDay;
    }

    /**
     * Conversion rate as a percentage
     */
    private function calculateConversionRate(int $visitors, int $converted): float
    {
        if ($visitors === 0) {
            return 0.0;
        }

        $rate = $converted / $visitors * 100;

        // Two decimals; four below 0.01%, which would show as "0%" (R19-N10)
        return round($rate, $rate < 0.01 ? 4 : 2);
    }

    /**
     * Pearson's chi-squared test on a 2x2 table of converted / not converted
     * visitors in each version, with an exact p-value (1 degree of freedom),
     * or Fisher's exact test with very few conversions. Each visitor is one
     * independent trial.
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

        $counts = [$controlVisitors, $controlConverted, $variantVisitors, $variantConverted];
        $pValue = Statistics::rateDifferencePValue(...$counts);
        if ($pValue === null) {
            return $none;
        }

        return [
            'confidence' => round(1 - $pValue, 4),
            'chiSquared' => round((float) Statistics::chiSquared2x2(...$counts), 4),
            'pValue' => $pValue,
        ];
    }

    /**
     * 95% confidence interval (Wilson) for a conversion rate (given as a proportion), in percent with the rates' two
     * decimals: with one, a low rate's range (0.12% ± 0.015%) showed as "0.1% to 0.1%" with no line
     */
    private function calculateConfidenceInterval(float $rate, int $n): array
    {
        $interval = Statistics::proportionInterval($rate, $n);
        $decimals = $rate > 0 && $rate < 0.0001 ? 4 : 2;

        return [
            'lower' => round($interval['lower'] * 100, $decimals),
            'upper' => round($interval['upper'] * 100, $decimals),
            'margin' => round($interval['margin'] * 100, $decimals),
        ];
    }

    /**
     * A confidence for display, from its p-value: a percentage rounded down to 0.1 and at most 99.9, so a
     * result just short of the threshold (p = 0.05004) never shows as "95.0%" beside "no significant difference"
     */
    public static function confidencePercent(float $pValue): float
    {
        return min(99.9, floor((1 - $pValue) * 1000 + 1e-9) / 10);
    }

    /**
     * Relative improvement of the variant over the control, in percent, from
     * the unrounded rates. Null when the control rate is 0 (no baseline to
     * compare with).
     */
    private function calculateImprovement(float $controlRate, float $variantRate, ?int $variantVisitors = null): ?float
    {
        // Nothing to compare until both have a rate: the original has none to be relative to, and a
        // variant without visitors yet has no rate at all (not 0%, which showed as "-100%")
        if ($controlRate === 0.0 || $variantVisitors === 0) {
            return null;
        }
        return round((($variantRate - $controlRate) / $controlRate) * 100, 2);
    }

    /**
     * Visitors needed in each version to detect the configured minimum
     * detectable effect at the configured confidence level, with 80% power.
     * Null when there's nothing to plan from (no conversions yet, or a rate
     * so close to 100% that the change can't be measured).
     *
     * @param float $baselineRate Control conversion rate as a proportion (0-1)
     */
    private function calculateSampleSizeNeeded(float $baselineRate, ?float $confidence = null): ?int
    {
        if ($baselineRate <= 0) {
            return null;
        }

        $settings = ABTestCraft::getInstance()->getSettings();

        try {
            return Statistics::sampleSizePerGroup(
                $baselineRate,
                $settings->minimumDetectableEffect,
                $confidence ?? $settings->significanceThreshold
            );
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * What a completed test's cached stats depend on besides its data
     */
    private function getFingerprint(Test $test): string
    {
        $settings = ABTestCraft::getInstance()->getSettings();

        return md5(implode('|', [
            // An update can work results out better
            ABTestCraft::getInstance()->getVersion(),
            $test->primaryGoalType ?? '*',
            $test->winnerVariant ?? '',
            json_encode($test->getTrafficShares()),
            json_encode($test->getActiveVersionKeys()),
            $test->endedAt?->getTimestamp() ?? '',
            $settings->significanceThreshold,
            $settings->minimumDetectableEffect,
            $settings->minimumTestDays,
            $settings->revenueCounts,
            $this->getPurchaseGoal($test)?->getJudgeOn() ?? '',
        ]));
    }
}
