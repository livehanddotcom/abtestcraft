<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\VisitorRecord;
use yii\db\Expression;

/**
 * Results by group: device, new or returning, campaign and source.
 *
 * A visitor's groups are worked out once, on the request that assigns them
 * (always a tested page, which never comes from a shared cache), and stored
 * on their visitor row. Later conversions are credited to those groups, so a
 * visitor who lands from a campaign on a phone and converts a week later on a
 * laptop still counts as "mobile, that campaign".
 *
 * Counts go into their own table, one row per day, version, group value and
 * goal, incremented atomically like the daily stats. The test's overall
 * results (daily stats) don't depend on any of this.
 */
class SegmentsService extends Component
{
    /** Plugin state key: the date results by group started (upgrades to 1.7.0) */
    public const SINCE_STATE_KEY = 'segmentsSince';

    /**
     * First-visit cookie: when the visitor first viewed a page of the site (a
     * Unix timestamp), set by the cache-safe page script. Holds no ID.
     */
    public const FIRST_VISIT_COOKIE = '_abtestcraft_first';

    /** Campaigns and sources shown individually; the rest are "Everything else" */
    public const TOP_VALUES = 10;

    /** Key of the "Everything else" row */
    public const OTHER_KEY = '__other__';

    private const TABLE = '{{%abtestcraft_segment_stats}}';

    /** @var array{device: string, visitorType: string, campaign: string, source: string}|null */
    private ?array $currentGroups = null;

    /**
     * The current visitor's groups, from this request
     *
     * @return array{device: string, visitorType: string, campaign: string, source: string}
     */
    public function getCurrentGroups(): array
    {
        if ($this->currentGroups !== null) {
            return $this->currentGroups;
        }

        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest()) {
            return [
                VisitorGroups::DIMENSION_DEVICE => VisitorGroups::DEVICE_DESKTOP,
                VisitorGroups::DIMENSION_VISITOR_TYPE => VisitorGroups::VISITOR_NEW,
                VisitorGroups::DIMENSION_CAMPAIGN => '',
                VisitorGroups::DIMENSION_SOURCE => '',
            ];
        }

        $firstVisit = $_COOKIE[self::FIRST_VISIT_COOKIE] ?? null;

        return $this->currentGroups = [
            VisitorGroups::DIMENSION_DEVICE => VisitorGroups::device(
                $request->getUserAgent(),
                $request->getHeaders()->get('Sec-CH-UA-Mobile')
            ),
            VisitorGroups::DIMENSION_VISITOR_TYPE => VisitorGroups::visitorType(
                is_string($firstVisit) ? $firstVisit : null
            ),
            VisitorGroups::DIMENSION_CAMPAIGN => VisitorGroups::utmValue($request->getQueryParam('utm_campaign')),
            VisitorGroups::DIMENSION_SOURCE => VisitorGroups::utmValue($request->getQueryParam('utm_source')),
        ];
    }

    /**
     * Forget the cached groups (tests, and console scripts handling several
     * simulated requests)
     */
    public function resetCurrentGroups(): void
    {
        $this->currentGroups = null;
    }

    /**
     * Store a newly assigned visitor's groups on their visitor row (not saved
     * here: the caller saves the record)
     *
     * @param array{device: string, visitorType: string, campaign: string, source: string} $groups
     */
    public function applyToRecord(VisitorRecord $record, array $groups): void
    {
        $record->device = $groups[VisitorGroups::DIMENSION_DEVICE];
        $record->visitorType = $groups[VisitorGroups::DIMENSION_VISITOR_TYPE];
        $record->utmCampaign = $groups[VisitorGroups::DIMENSION_CAMPAIGN];
        $record->utmSource = $groups[VisitorGroups::DIMENSION_SOURCE];
    }

    /**
     * A visitor's stored groups, or null for visitors assigned before 1.7.0
     *
     * @return array{device: string, visitorType: string, campaign: string, source: string}|null
     */
    public function groupsFromRecord(VisitorRecord $record): ?array
    {
        if ($record->device === null || $record->visitorType === null) {
            return null;
        }

        return [
            VisitorGroups::DIMENSION_DEVICE => (string) $record->device,
            VisitorGroups::DIMENSION_VISITOR_TYPE => (string) $record->visitorType,
            VisitorGroups::DIMENSION_CAMPAIGN => (string) $record->utmCampaign,
            VisitorGroups::DIMENSION_SOURCE => (string) $record->utmSource,
        ];
    }

    /**
     * Count a newly assigned visitor in each of their groups
     *
     * @param array{device: string, visitorType: string, campaign: string, source: string} $groups
     */
    public function recordNewVisitor(Test $test, string $variant, array $groups): void
    {
        try {
            foreach (VisitorGroups::DIMENSIONS as $dimension) {
                $value = $groups[$dimension];
                $this->increment($test, $variant, $dimension, $value, TrackingService::ANY_GOAL, 'visitors');
            }
        } catch (\Throwable $e) {
            // The overall results are already counted; only the breakdown misses this visitor
            Craft::error(
                "Failed to count new visitor by group for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * Count a visitor's first conversion on a goal (and on any goal) in the
     * groups they were in when assigned
     */
    public function recordConversion(
        Test $test,
        VisitorRecord $visitor,
        string $goalType,
        bool $firstOfType,
        bool $firstOfAny,
        ?DateTime $date = null,
    ): void {
        $groups = $this->groupsFromRecord($visitor);
        if ($groups === null || (!$firstOfType && !$firstOfAny)) {
            return; // assigned before 1.7.0: not in the breakdown at all
        }

        $variant = (string) $visitor->variant;
        try {
            foreach (VisitorGroups::DIMENSIONS as $dimension) {
                $value = $groups[$dimension];
                if ($firstOfType) {
                    $this->increment($test, $variant, $dimension, $value, $goalType, 'convertedVisitors', $date);
                }
                if ($firstOfAny) {
                    $any = TrackingService::ANY_GOAL;
                    $this->increment($test, $variant, $dimension, $value, $any, 'convertedVisitors', $date);
                }
            }
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to count conversion by group for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * Take back a visitor's conversion of one goal type (or "any goal") in
     * every group they were in, on the day it counted (see
     * TrackingService::takeBackConversion)
     */
    public function takeBackConversion(Test $test, VisitorRecord $visitor, string $goalType, DateTime $date): void
    {
        $groups = $this->groupsFromRecord($visitor);
        if ($groups === null) {
            return;
        }

        try {
            foreach (VisitorGroups::DIMENSIONS as $dimension) {
                Craft::$app->getDb()->createCommand()->update(self::TABLE, [
                    'convertedVisitors' => new Expression('[[convertedVisitors]] - 1'),
                ], [
                    'and',
                    [
                        'testId' => (int) $test->id,
                        'date' => TrackingService::statsDate($date),
                        'variant' => (string) $visitor->variant,
                        'dimension' => $dimension,
                        'value' => mb_substr($groups[$dimension], 0, VisitorGroups::UTM_MAX_LENGTH),
                        'goalType' => $goalType,
                    ],
                    ['>', 'convertedVisitors', 0],
                ])->execute();
            }
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to take back a conversion by group for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }

    /**
     * The date the breakdown starts from, when it's later than the test's
     * start (tests that were running when the site upgraded to 1.7.0)
     */
    public function getBreakdownSince(Test $test): ?DateTime
    {
        $since = ABTestCraft::getInstance()->state->get(self::SINCE_STATE_KEY);
        if ($since === null || $test->startedAt === null) {
            return null;
        }

        // A date on the site's clock (see the migration), whoever is looking
        $sinceDate = DateTime::createFromFormat('!Y-m-d', $since, SiteTime::zone()) ?: null;

        return $sinceDate !== null && $test->startedAt < $sinceDate ? $sinceDate : null;
    }

    /**
     * The breakdown shown on the results page: for each group, every version's
     * visitors and conversion rates on the primary goal, and what it means.
     *
     * A row says "Too few visitors to tell" until every version in that group
     * reaches the planned sample size for the group's own rate (the same
     * calculation the whole test uses). Rows with enough visitors are
     * compared, and a difference only counts when it holds after correcting
     * for the number of rows compared (Holm–Bonferroni), so with many groups
     * one doesn't look like a winner by chance. Rows never say "winner": the
     * test is decided on its overall result.
     *
     * Judged on revenue per visitor (Purchases, 1.9.0), pass the test's cap
     * in $revenue: each row then compares capped revenue per visitor
     * (Welch's t-test), with its planned sample from the group's original and
     * at least StatsService::MIN_BUYERS buyers per version.
     *
     * @param array{cap: ?float}|null $revenue
     * @return array<string, array{dimension: string, rows: array, total: array, hasData: bool, hasTags: bool}>
     */
    public function getBreakdown(Test $test, ?array $revenue = null): array
    {
        $goalKey = $test->primaryGoalType ?? TrackingService::ANY_GOAL;
        $rows = (new Query())
            ->select([
                'dimension',
                'value',
                'variant',
                'goalType',
                'visitors' => 'SUM([[visitors]])',
                'convertedVisitors' => 'SUM([[convertedVisitors]])',
            ])
            ->from(self::TABLE)
            ->where(['testId' => $test->id, 'goalType' => array_unique([TrackingService::ANY_GOAL, $goalKey])])
            ->groupBy(['dimension', 'value', 'variant', 'goalType'])
            ->all();

        /**
         * dimension => value => variant
         *
         * @var array<string, array<string, array<string, array{visitors: int, converted: int, spend?: float[]}>>>
         */
        $counts = [];
        foreach ($rows as $row) {
            $dimension = (string) $row['dimension'];
            $value = (string) $row['value'];
            $variant = (string) $row['variant'];
            $cell = $counts[$dimension][$value][$variant] ?? ['visitors' => 0, 'converted' => 0];
            if ($row['goalType'] === TrackingService::ANY_GOAL) {
                $cell['visitors'] += (int) $row['visitors'];
            }
            if ($row['goalType'] === $goalKey) {
                $cell['converted'] += (int) $row['convertedVisitors'];
            }
            $counts[$dimension][$value][$variant] = $cell;
        }

        // Revenue: each buyer's capped spend, in their groups
        if ($revenue !== null) {
            foreach ($this->loadBuyerSpend($test, $revenue['cap'] ?? null) as [$variant, $groups, $amount]) {
                foreach ($groups as $dimension => $value) {
                    // Appended in place: copying the cell each time would copy its spend list too (quadratic)
                    $counts[$dimension][$value][$variant] ??= ['visitors' => 0, 'converted' => 0];
                    $counts[$dimension][$value][$variant]['spend'][] = $amount;
                }
            }
        }

        $breakdown = [];
        foreach (VisitorGroups::DIMENSIONS as $dimension) {
            $breakdown[$dimension] = $this->buildDimension(
                $dimension,
                $counts[$dimension] ?? [],
                $test->getVersionKeys(),
                $test->getVersionLabels(),
                $revenue !== null,
                $test->getActiveVersionKeys()
            );
        }

        return $breakdown;
    }

    /**
     * One tab of the breakdown: a row per group value, with every version's
     * numbers, and what each row means
     *
     * Like the whole test's result, only the variants still in it are
     * compared: a variant the guardrail switched off keeps its numbers in
     * each row, but isn't counted in the correction and gets no verdict.
     *
     * @param array<string, array<string, array{visitors: int, converted: int}>> $values
     * @param string[] $versions "control" first, then the variants
     * @param string[]|null $activeVersions The versions still in the test (default: all)
     */
    private function buildDimension(
        string $dimension,
        array $values,
        array $versions,
        array $labels,
        bool $byRevenue = false,
        ?array $activeVersions = null,
    ): array {
        $empty = ['visitors' => 0, 'converted' => 0, 'spend' => []];
        $isTag = in_array($dimension, [VisitorGroups::DIMENSION_CAMPAIGN, VisitorGroups::DIMENSION_SOURCE], true);
        $variants = array_values(array_intersect(
            array_diff($versions, [Test::VARIANT_CONTROL]),
            $activeVersions ?? $versions
        ));

        // Fixed groups always appear, in a fixed order
        if ($dimension === VisitorGroups::DIMENSION_DEVICE) {
            $values += [VisitorGroups::DEVICE_MOBILE => [], VisitorGroups::DEVICE_DESKTOP => []];
            $values = array_merge(array_flip([VisitorGroups::DEVICE_MOBILE, VisitorGroups::DEVICE_DESKTOP]), $values);
        } elseif ($dimension === VisitorGroups::DIMENSION_VISITOR_TYPE) {
            $values += [VisitorGroups::VISITOR_NEW => [], VisitorGroups::VISITOR_RETURNING => []];
            $values = array_merge(array_flip([VisitorGroups::VISITOR_NEW, VisitorGroups::VISITOR_RETURNING]), $values);
        }

        $groups = [];
        foreach ($values as $value => $byVersion) {
            $byVersion = is_array($byVersion) ? $byVersion : [];
            foreach ($versions as $version) {
                $groups[(string) $value][$version] = ($byVersion[$version] ?? []) + $empty;
            }
        }

        $sum = function (array $rows) use ($versions, $empty): array {
            $total = array_fill_keys($versions, $empty);
            foreach ($rows as $group) {
                foreach ($versions as $version) {
                    $total[$version]['visitors'] += $group[$version]['visitors'];
                    $total[$version]['converted'] += $group[$version]['converted'];
                    array_push($total[$version]['spend'], ...$group[$version]['spend']);
                }
            }
            return $total;
        };
        $total = $sum($groups);

        // Campaigns and sources: the ones with most visitors, then the rest together
        $other = null;
        if ($isTag) {
            uksort($groups, function ($a, $b) use ($groups) {
                $visitors = fn($key) => self::visitorCount($groups[$key]);
                return [$visitors($b), $a === '' ? 1 : 0, $a] <=> [$visitors($a), $b === '' ? 1 : 0, $b];
            });
            if (count($groups) > self::TOP_VALUES) {
                $other = $sum(array_slice($groups, self::TOP_VALUES, null, true));
                $groups = array_slice($groups, 0, self::TOP_VALUES, true);
            }
        }

        $settings = ABTestCraft::getInstance()->getSettings();
        $comparisons = max(1, count($variants));
        $result = [];
        $pValues = [];
        foreach ($groups as $value => $group) {
            $row = $this->describeRow($group, $versions, $comparisons, $byRevenue);
            $row['value'] = $value;
            $row['label'] = VisitorGroups::valueLabel($dimension, (string) $value);
            $result[$value] = $row;
            foreach ($variants as $key) {
                if ($row['enough'][$key] && $row['pValues'][$key] !== null) {
                    $pValues[$value . '|' . $key] = $row['pValues'][$key];
                }
            }
        }

        // Holm–Bonferroni across every row and variant with enough visitors to compare
        $significant = Statistics::holmBonferroni($pValues, 1 - $settings->significanceThreshold);
        foreach ($result as $value => $row) {
            $better = $worse = null;
            foreach ($variants as $key) {
                if (empty($significant[$value . '|' . $key])) {
                    continue;
                }
                // By the unrounded gap, not the relative difference: a group whose original has no
                // conversions has no relative difference, but a variant can still clearly be better there
                $gap = $row['gaps'][$key] ?? 0;
                if ($gap > 0 && ($better === null || $gap > $row['gaps'][$better])) {
                    $better = $key;
                } elseif ($gap < 0 && ($worse === null || $gap < $row['gaps'][$worse])) {
                    $worse = $key;
                }
            }
            $anyEnough = in_array(true, array_intersect_key($row['enough'], array_flip($variants)), true);
            $result[$value]['verdictVariant'] = $better ?? $worse;
            $result[$value]['verdictLabel'] = ($better ?? $worse) !== null ? $labels[$better ?? $worse] : null;
            $result[$value]['verdict'] = match (true) {
                $better !== null => 'better',
                $worse !== null => 'worse',
                !$anyEnough => 'tooFew',
                default => 'noDifference',
            };
        }

        $rowsOut = array_values($result);
        if ($other !== null) {
            $otherRow = $this->describeRow($other, $versions, $comparisons, $byRevenue);
            $otherRow['value'] = self::OTHER_KEY;
            $otherRow['label'] = 'Everything else';
            // A mix of unrelated groups: numbers only, no verdict
            $otherRow['verdict'] = 'mixed';
            $otherRow['verdictLabel'] = null;
            $otherRow['verdictVariant'] = null;
            $rowsOut[] = $otherRow;
        }

        $totalRow = $this->describeRow($total, $versions, $comparisons, $byRevenue);
        $totalRow['value'] = '';
        $totalRow['label'] = 'All visitors';
        $totalRow['verdict'] = 'total';
        $totalRow['verdictLabel'] = null;
        $totalRow['verdictVariant'] = null;

        $visitorsWithTag = 0;
        if ($isTag) {
            foreach ($groups as $value => $group) {
                if ($value !== '') {
                    $visitorsWithTag += self::visitorCount($group);
                }
            }
            if ($other !== null) {
                $visitorsWithTag += self::visitorCount($other);
            }
        }

        return [
            'dimension' => $dimension,
            'rows' => $rowsOut,
            'total' => $totalRow,
            'hasData' => self::visitorCount($total) > 0,
            // Campaign and source tabs are hidden when no visitor arrived with the tag
            'hasTags' => !$isTag || $visitorsWithTag > 0,
        ];
    }

    /**
     * Numbers for one row: each version's visitors and conversion rate, each
     * variant's relative difference from the original, whether it has the
     * planned sample for the group's own rate (at the level corrected for the
     * number of variants), and its uncorrected p-value.
     *
     * The single-variant keys from 1.7.0 (difference, sampleNeeded,
     * enoughVisitors, pValue) describe the first variant.
     *
     * Judged on revenue ($byRevenue), differences, enough and p-values are
     * about capped revenue per visitor instead, and the row also has each
     * version's revenue per visitor and buyers.
     *
     * @param array<string, array{visitors: int, converted: int, spend?: float[]}> $group
     * @param string[] $versions
     */
    private function describeRow(array $group, array $versions, int $comparisons = 1, bool $byRevenue = false): array
    {
        if ($byRevenue) {
            return $this->describeRevenueRow($group, $versions, $comparisons);
        }

        $settings = ABTestCraft::getInstance()->getSettings();
        $control = $group[Test::VARIANT_CONTROL];
        $controlRate = $control['visitors'] > 0 ? $control['converted'] / $control['visitors'] : 0.0;

        $sampleNeeded = 1000;
        if ($controlRate > 0) {
            try {
                $sampleNeeded = Statistics::sampleSizePerGroup(
                    $controlRate,
                    $settings->minimumDetectableEffect,
                    1 - (1 - $settings->significanceThreshold) / max(1, $comparisons)
                );
            } catch (\InvalidArgumentException) {
                // A rate too close to 100% to measure a change: keep the default
            }
        }

        $visitors = $converted = $rates = $differences = $gaps = $enough = $pValues = [];
        foreach ($versions as $version) {
            $counts = $group[$version];
            $rate = $counts['visitors'] > 0 ? $counts['converted'] / $counts['visitors'] : 0.0;
            $visitors[$version] = $counts['visitors'];
            $converted[$version] = $counts['converted'];
            $rates[$version] = round($rate * 100, 2);
            if ($version === Test::VARIANT_CONTROL) {
                continue;
            }
            // Relative to the original: none when it has no rate to be relative to, or the variant no visitors
            $differences[$version] = $controlRate > 0 && $counts['visitors'] > 0
                ? round(($rate - $controlRate) / $controlRate * 100, 1)
                : null;
            // Which way the variant differs, also when the original has no conversions in the group
            $gaps[$version] = $rate - $controlRate;
            $enough[$version] = min($control['visitors'], $counts['visitors']) >= $sampleNeeded;
            $chiSquared = Statistics::chiSquared2x2(
                $control['visitors'],
                $control['converted'],
                $counts['visitors'],
                $counts['converted']
            );
            $pValues[$version] = $chiSquared !== null ? Statistics::chiSquaredPValue($chiSquared) : null;
        }

        $first = array_key_first($differences);

        return [
            'visitors' => $visitors,
            'converted' => $converted,
            'rates' => $rates,
            'differences' => $differences,
            'gaps' => $gaps,
            'enough' => $enough,
            'pValues' => $pValues,
            'difference' => $first !== null ? $differences[$first] : null,
            'sampleNeeded' => $sampleNeeded,
            'enoughVisitors' => $first !== null && $enough[$first],
            'pValue' => $first !== null ? $pValues[$first] : null,
        ];
    }

    /**
     * describeRow() for a test judged on revenue per visitor
     *
     * @param array<string, array{visitors: int, converted: int, spend?: float[]}> $group
     * @param string[] $versions
     */
    private function describeRevenueRow(array $group, array $versions, int $comparisons): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $sums = [];
        foreach ($versions as $version) {
            $spend = $group[$version]['spend'] ?? [];
            // A group counted from a later date (breakdownSince) can have fewer visitors than buyers
            $sum = ['n' => max($group[$version]['visitors'], count($spend)), 'sum' => 0.0, 'sumSq' => 0.0];
            foreach ($spend as $amount) {
                $sum['sum'] += $amount;
                $sum['sumSq'] += $amount * $amount;
            }
            $sums[$version] = $sum;
        }

        $control = Statistics::moments($sums[Test::VARIANT_CONTROL]);
        $sampleNeeded = Statistics::sampleSizeForMean(
            $control['mean'],
            $control['variance'],
            $settings->minimumDetectableEffect,
            1 - (1 - $settings->significanceThreshold) / max(1, $comparisons)
        ) ?? StatsService::DEFAULT_SAMPLE_SIZE;

        $visitors = $converted = $rates = $perVisitor = $buyers = $differences = $gaps = $enough = $pValues = [];
        $tooFewBuyers = false;
        foreach ($versions as $version) {
            $visitors[$version] = $group[$version]['visitors'];
            $buyers[$version] = count($group[$version]['spend'] ?? []);
            $converted[$version] = $group[$version]['converted'];
            $rates[$version] = $visitors[$version] > 0 ? round($buyers[$version] / $visitors[$version] * 100, 2) : 0.0;
            $perVisitor[$version] = $sums[$version]['n'] > 0 ? $sums[$version]['sum'] / $sums[$version]['n'] : 0.0;
            if ($version === Test::VARIANT_CONTROL) {
                continue;
            }
            $differences[$version] = $control['mean'] > 0 && $sums[$version]['n'] > 0
                ? round(($perVisitor[$version] - $control['mean']) / $control['mean'] * 100, 1)
                : null;
            $gaps[$version] = $perVisitor[$version] - $control['mean'];
            $enoughVisitors = min($visitors[Test::VARIANT_CONTROL], $visitors[$version]) >= $sampleNeeded;
            $enoughBuyers = min($buyers[Test::VARIANT_CONTROL], $buyers[$version]) >= StatsService::MIN_BUYERS;
            $enough[$version] = $enoughVisitors && $enoughBuyers;
            $tooFewBuyers = $tooFewBuyers || ($enoughVisitors && !$enoughBuyers);
            $pValues[$version] = Statistics::welchTest($sums[Test::VARIANT_CONTROL], $sums[$version])['pValue'] ?? null;
        }

        $first = array_key_first($differences);

        return [
            'visitors' => $visitors,
            'converted' => $converted,
            // Purchase rates (buyers ÷ visitors)
            'rates' => $rates,
            'revenuePerVisitor' => $perVisitor,
            'buyers' => $buyers,
            'differences' => $differences,
            'gaps' => $gaps,
            'enough' => $enough,
            'pValues' => $pValues,
            'difference' => $first !== null ? $differences[$first] : null,
            'sampleNeeded' => $sampleNeeded,
            'minBuyers' => StatsService::MIN_BUYERS,
            // Enough visitors, but not yet enough buyers to compare
            'tooFewBuyers' => $tooFewBuyers,
            'enoughVisitors' => $first !== null && $enough[$first],
            'pValue' => $first !== null ? $pValues[$first] : null,
        ];
    }

    /**
     * Each buyer of the test: version, groups and spend (counted orders less
     * refunds, capped), read in batches and handed over one at a time (a
     * test can have hundreds of thousands of buyers)
     *
     * @return \Generator<int, array{string, array<string, string>, float}>
     */
    private function loadBuyerSpend(Test $test, ?float $cap): \Generator
    {
        [$amount, $refunded] = CommerceService::amountColumns();
        $query = (new Query())
            ->select([
                'variant' => 'MAX([[variant]])',
                'device' => 'MAX([[device]])',
                'visitorType' => 'MAX([[visitorType]])',
                'utmCampaign' => 'MAX([[utmCampaign]])',
                'utmSource' => 'MAX([[utmSource]])',
                'spend' => new Expression("SUM([[{$amount}]] - [[{$refunded}]])"),
            ])
            ->from(CommerceService::ORDERS_TABLE)
            ->where(['testId' => $test->id, 'excluded' => false])
            ->groupBy(['visitorId']);

        try {
            foreach ($query->each(10000) as $row) {
                $spend = max(0.0, (float) $row['spend']);
                yield [
                    (string) $row['variant'],
                    [
                        VisitorGroups::DIMENSION_DEVICE => (string) $row['device'],
                        VisitorGroups::DIMENSION_VISITOR_TYPE => (string) $row['visitorType'],
                        VisitorGroups::DIMENSION_CAMPAIGN => self::utmValue($row['utmCampaign']),
                        VisitorGroups::DIMENSION_SOURCE => self::utmValue($row['utmSource']),
                    ],
                    $cap !== null ? min($spend, $cap) : $spend,
                ];
            }
        } catch (\Throwable $e) {
            Craft::warning('Loading revenue for the breakdown failed: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * A campaign or source as the breakdown stores it
     */
    private static function utmValue(mixed $value): string
    {
        return mb_substr((string) $value, 0, VisitorGroups::UTM_MAX_LENGTH);
    }

    /**
     * Visitors in both versions of a group
     *
     * @param array<string, array{visitors: int, converted: int}> $group
     */
    private static function visitorCount(array $group): int
    {
        return array_sum(array_column($group, 'visitors'));
    }

    /**
     * Add 1 to one counter, creating the row if it's the first of the day.
     * A single upsert, so simultaneous requests can't lose counts.
     */
    private function increment(
        Test $test,
        string $variant,
        string $dimension,
        string $value,
        string $goalType,
        string $column,
        ?DateTime $date = null,
    ): void {
        Db::upsert(self::TABLE, [
            'testId' => (int) $test->id,
            'date' => TrackingService::statsDate($date),
            'variant' => $variant,
            'dimension' => $dimension,
            'value' => mb_substr($value, 0, VisitorGroups::UTM_MAX_LENGTH),
            'goalType' => $goalType,
            $column => 1,
        ], [
            // Qualified: in Postgres's ON CONFLICT, a bare name is ambiguous with the proposed row
            $column => new Expression(self::TABLE . ".[[{$column}]] + 1"),
        ]);
    }
}
