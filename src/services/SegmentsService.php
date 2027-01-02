<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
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
    /** Campaigns or sources past the top ones, added up as they're read (never a real value: those are text) */
    private const REST_KEY = "\0rest";

    private const TABLE = '{{%abtestcraft_segment_stats}}';

    /** @var array{device: string, visitorType: string, campaign: string, source: string}|null */
    private ?array $currentGroups = null;

    /** @var array<array-key, mixed>|null The parameters of the address the visitor came to, if it's not this request's */
    private ?array $params = null;

    /**
     * The visitor came to this address: their page was a copy at Cloudflare, and this request only reports it
     */
    public function cameTo(string $url): void
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $this->params);
        $this->currentGroups = null;
    }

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
        $params = $this->params ?? $request->getQueryParams();

        return $this->currentGroups = [
            VisitorGroups::DIMENSION_DEVICE => VisitorGroups::device(
                $request->getUserAgent(),
                $request->getHeaders()->get('Sec-CH-UA-Mobile')
            ),
            VisitorGroups::DIMENSION_VISITOR_TYPE => VisitorGroups::visitorType(
                is_string($firstVisit) ? $firstVisit : null
            ),
            VisitorGroups::DIMENSION_CAMPAIGN => VisitorGroups::utmValue($params['utm_campaign'] ?? null),
            VisitorGroups::DIMENSION_SOURCE => VisitorGroups::utmValue($params['utm_source'] ?? null),
        ];
    }

    /**
     * The current visitor's groups as this database can store them. One that isn't utf8mb4 refuses an emoji, and the
     * visitor was left out of the test for the one in their campaign's name (R18-D5): it's stored as Craft stores one
     * there, such as ":tada:".
     *
     * @return array{device: string, visitorType: string, campaign: string, source: string}
     */
    public function getCurrentGroupsToStore(): array
    {
        $groups = $this->getCurrentGroups();
        foreach ([VisitorGroups::DIMENSION_CAMPAIGN, VisitorGroups::DIMENSION_SOURCE] as $dimension) {
            $value = $groups[$dimension];
            if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $value) === 1 && !$this->storesEmoji()) {
                $groups[$dimension] = self::utmValue(
                    StringHelper::encodeMb4(StringHelper::emojiToShortcodes($value))
                );
            }
        }

        return $groups;
    }

    private function storesEmoji(): bool
    {
        /** @var \craft\db\Connection $db */
        $db = Craft::$app->getDb();

        return $db->getIsPgsql() || (in_array($db->charset, [null, 'utf8mb4'], true) && $db->getSupportsMb4());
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
            $keys = [];
            foreach (VisitorGroups::DIMENSIONS as $dimension) {
                $keys[] = [$dimension, $groups[$dimension], TrackingService::ANY_GOAL];
            }
            $this->incrementMany($test, $variant, $keys, 'visitors');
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
            $keys = [];
            foreach (VisitorGroups::DIMENSIONS as $dimension) {
                if ($firstOfType) {
                    $keys[] = [$dimension, $groups[$dimension], $goalType];
                }
                if ($firstOfAny) {
                    $keys[] = [$dimension, $groups[$dimension], TrackingService::ANY_GOAL];
                }
            }
            $this->incrementMany($test, $variant, $keys, 'convertedVisitors', $date);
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

        foreach (VisitorGroups::DIMENSIONS as $dimension) {
            self::retried(fn() => Craft::$app->getDb()->createCommand()->update(self::TABLE, [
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
            ])->execute());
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
        // Campaigns and sources past the top ones are added up as they're read: a test can have
        // hundreds of thousands of campaigns (R10: 200,000 ran the page out of memory)
        $keep = [];
        foreach ([VisitorGroups::DIMENSION_CAMPAIGN, VisitorGroups::DIMENSION_SOURCE] as $dimension) {
            $keep[$dimension] = $this->topTagValues($test, $dimension);
        }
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
            ->groupBy(['dimension', 'value', 'variant', 'goalType']);

        /**
         * dimension => value => variant
         *
         * @var array<string, array<string, array<string, array{visitors: int, converted: int, spend?: float[]}>>>
         */
        $counts = [];
        foreach ($rows->each(10000) as $row) {
            $dimension = (string) $row['dimension'];
            $value = self::keptValue($keep, $dimension, (string) $row['value']);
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
            $shown = [];
            foreach ($keep as $dimension => $top) {
                $shown[$dimension] = array_keys($top ?? $counts[$dimension] ?? []);
            }
            $stored = $this->storedTagNames($test, $shown);
            foreach ($this->loadBuyerSpend($test, $revenue['cap'] ?? null) as [$variant, $groups, $amount]) {
                foreach ($groups as $dimension => $value) {
                    $value = self::keptValue($keep, $dimension, $stored[$dimension][$value] ?? $value);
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
        // The campaigns or sources getBreakdown() already added up (past the top ones)
        $rest = $groups[self::REST_KEY] ?? null;
        unset($groups[self::REST_KEY]);

        // Campaigns and sources: the ones with most visitors, then the rest together
        $other = null;
        if ($isTag) {
            uksort($groups, fn($a, $b) => self::compareTagValues(
                $a,
                self::visitorCount($groups[$a]),
                $b,
                self::visitorCount($groups[$b])
            ));
            if (count($groups) > self::TOP_VALUES || $rest !== null) {
                $other = $sum(array_merge(
                    array_values(array_slice($groups, self::TOP_VALUES, null, true)),
                    $rest !== null ? [$rest] : []
                ));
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
     * The breakdown with its numbers only, for a test whose versions can't be compared within a group
     * (StatsService::findBreakdownDoubt())
     *
     * @param array<string, array<string, mixed>> $breakdown As getBreakdown() gives it
     * @return array<string, array<string, mixed>>
     */
    public static function withoutVerdicts(array $breakdown): array
    {
        $unsaid = ['verdict' => 'notCompared', 'verdictVariant' => null, 'verdictLabel' => null];
        foreach ($breakdown as $dimension => ['rows' => $rows]) {
            $breakdown[$dimension]['rows'] = array_map(
                fn(array $row): array => in_array($row['verdict'], ['better', 'worse', 'noDifference'], true)
                    ? $unsaid + $row
                    : $row,
                $rows
            );
        }

        return $breakdown;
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
                ? round(($rate - $controlRate) / $controlRate * 100, 2)
                : null;
            // Which way the variant differs, also when the original has no conversions in the group
            $gaps[$version] = $rate - $controlRate;
            $enough[$version] = min($control['visitors'], $counts['visitors']) >= $sampleNeeded;
            $pValues[$version] = Statistics::rateDifferencePValue(
                $control['visitors'],
                $control['converted'],
                $counts['visitors'],
                $counts['converted']
            );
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
                ? round(($perVisitor[$version] - $control['mean']) / $control['mean'] * 100, 2)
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
     * The campaigns or sources the breakdown shows on their own: the
     * TOP_VALUES with most visitors, or null when there are no more than that
     * (nothing to add up). Read in batches, most visitors first, keeping only
     * the best so far, so the number of campaigns doesn't matter.
     *
     * @return array<string, true>|null
     */
    private function topTagValues(Test $test, string $dimension): ?array
    {
        $query = (new Query())
            ->select(['value', 'visitors' => 'SUM([[visitors]])'])
            ->from(self::TABLE)
            ->where(['testId' => $test->id, 'dimension' => $dimension, 'goalType' => TrackingService::ANY_GOAL])
            ->groupBy(['value'])
            ->orderBy(['visitors' => SORT_DESC]);

        $best = []; // value => visitors, at most TOP_VALUES
        $worst = null; // The last of them in the breakdown's order, once there are TOP_VALUES
        $seen = 0;
        foreach ($query->each(10000) as $row) {
            $seen++;
            $value = self::utmValue($row['value']);
            $visitors = (int) $row['visitors'];
            if ($worst === null) {
                $best[$value] = $visitors;
                if (count($best) === self::TOP_VALUES) {
                    $worst = (string) array_key_last(self::sortTagCounts($best));
                }
                continue;
            }
            if ($visitors < $best[$worst]) {
                break; // Most visitors first: no later value can make the top ones
            }
            // A tie with the last one kept: the same order as the breakdown's
            if (self::compareTagValues($value, $visitors, $worst, $best[$worst]) < 0) {
                unset($best[$worst]);
                $best[$value] = $visitors;
                $worst = (string) array_key_last(self::sortTagCounts($best));
            }
        }

        return $seen > self::TOP_VALUES ? array_fill_keys(array_map('strval', array_keys($best)), true) : null;
    }

    /**
     * A campaign or source as the breakdown keeps it: itself if it's one of
     * the top ones (or there are only a few), otherwise the rest
     *
     * @param array<string, array<string, true>|null> $keep From topTagValues(), by dimension
     */
    private static function keptValue(array $keep, string $dimension, string $value): string
    {
        $top = $keep[$dimension] ?? null;
        return $top === null || isset($top[$value]) ? $value : self::REST_KEY;
    }

    /**
     * The breakdown's order for campaigns and sources: most visitors first,
     * then "no campaign" last, then by name
     */
    private static function compareTagValues(string|int $a, int $aVisitors, string|int $b, int $bVisitors): int
    {
        return [$bVisitors, $a === '' ? 1 : 0, $a] <=> [$aVisitors, $b === '' ? 1 : 0, $b];
    }

    /**
     * @param array<string, int> $counts value => visitors
     * @return array<string, int> In the breakdown's order
     */
    private static function sortTagCounts(array $counts): array
    {
        uksort($counts, fn($a, $b) => self::compareTagValues($a, $counts[$a], $b, $counts[$b]));
        return $counts;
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
     * Buyers' campaigns and sources whose visitors are counted under another spelling. MySQL and MariaDB take names
     * that differ only by an accent (or, with some collations, an emoji) as the same, so "été" and "ete" share one
     * row of visitors, named as the first one seen; the buyers were matched exactly, in a row of their own without
     * visitors (R18-D4). Postgres keeps them apart everywhere.
     *
     * @param array<string, array<int|string>> $shownValues By dimension, the campaigns and sources shown
     * @return array<string, array<string, string>> By dimension, the buyer's spelling => the one that's counted
     */
    private function storedTagNames(Test $test, array $shownValues): array
    {
        if (Craft::$app->getDb()->getIsPgsql()) {
            return [];
        }
        $names = [];
        $columns = [
            VisitorGroups::DIMENSION_CAMPAIGN => 'utmCampaign',
            VisitorGroups::DIMENSION_SOURCE => 'utmSource',
        ];
        foreach ($columns as $dimension => $column) {
            $shown = array_map('strval', $shownValues[$dimension] ?? []);
            if ($shown === []) {
                continue;
            }
            // The database's own comparison finds every spelling of the ones shown (as bytes: the column alone would
            // give one of them)
            $spellings = (new Query())
                ->select(['name' => new Expression("CAST([[{$column}]] AS BINARY)")])
                ->distinct()
                ->from(CommerceService::ORDERS_TABLE)
                ->where(['testId' => $test->id, 'excluded' => false, $column => $shown])
                ->column();
            $spellings = array_map(static fn(mixed $spelling) => self::utmValue($spelling), $spellings);
            foreach (array_diff($spellings, $shown) as $spelling) {
                $value = (new Query())
                    ->select(['value'])
                    ->from(self::TABLE)
                    ->where(['testId' => $test->id, 'dimension' => $dimension, 'value' => $spelling])
                    ->scalar();
                if (is_string($value)) {
                    $names[$dimension][$spelling] = $value;
                }
            }
        }

        return $names;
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
     * Add 1 to one counter in several rows, creating any that are the day's
     * first: a single multi-row upsert, so simultaneous requests can't lose
     * counts, in one round trip rather than one per group. Values are bound,
     * never written into the SQL.
     *
     * @param array<array{0: string, 1: string, 2: string}> $keys Dimension, value and goal type of each row
     *   (all different)
     */
    private function incrementMany(
        Test $test,
        string $variant,
        array $keys,
        string $column,
        ?DateTime $date = null,
    ): void {
        if ($keys === []) {
            return;
        }

        $db = Craft::$app->getDb();
        $day = TrackingService::statsDate($date);
        $now = Db::prepareDateForDb(new DateTime());
        $columns = [
            'testId', 'date', 'variant', 'dimension', 'value', 'goalType', $column, 'dateCreated', 'dateUpdated', 'uid',
        ];
        // Each placeholder used once: PDO allows a repeated name only when it emulates prepares
        $params = [':updated' => $now];
        $values = [];
        foreach (array_values($keys) as $i => [$dimension, $value, $goalType]) {
            $value = mb_substr($value, 0, VisitorGroups::UTM_MAX_LENGTH);
            $row = [(int) $test->id, $day, $variant, $dimension, $value, $goalType, 1];
            $placeholders = [];
            foreach ($row as $j => $v) {
                $params[":r{$i}c{$j}"] = $v;
                $placeholders[] = ":r{$i}c{$j}";
            }
            $params[":r{$i}created"] = $now;
            $params[":r{$i}updated"] = $now;
            $params[":r{$i}uid"] = StringHelper::UUID();
            $placeholders[] = ":r{$i}created";
            $placeholders[] = ":r{$i}updated";
            $placeholders[] = ":r{$i}uid";
            $values[] = '(' . implode(', ', $placeholders) . ')';
        }

        $sql = 'INSERT INTO ' . self::TABLE
            . ' (' . implode(', ', array_map(fn($c) => "[[{$c}]]", $columns)) . ')'
            . ' VALUES ' . implode(', ', $values);
        if ($db->getIsPgsql()) {
            // Qualified: in Postgres's ON CONFLICT, a bare name is ambiguous with the proposed row
            $sql .= ' ON CONFLICT ([[testId]], [[date]], [[variant]], [[dimension]], [[value]], [[goalType]])'
                . " DO UPDATE SET [[{$column}]] = " . self::TABLE . ".[[{$column}]] + 1, [[dateUpdated]] = :updated";
        } else {
            $sql .= " ON DUPLICATE KEY UPDATE [[{$column}]] = [[{$column}]] + 1, [[dateUpdated]] = :updated";
        }

        // Two requests counting the same groups at once can deadlock on MySQL (R10: about 2% of new visitors at 200
        // at once, their group counts lost)
        self::retried(fn() => $db->createCommand($sql, $params)->execute());
    }

    /**
     * Run one statement, again if the database undid it for another request's (a deadlock, or on a database set to
     * repeatable read a conflict with a change made since: R18-D2). It undoes the statement that loses, so it's safe
     * to run again; not inside a transaction, which the database would have undone as a whole.
     *
     * @template T
     * @param callable(): T $statement
     * @return T
     */
    public static function retried(callable $statement): mixed
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $statement();
            } catch (\yii\db\Exception $e) {
                if ($attempt >= 5 || Craft::$app->getDb()->getTransaction() !== null || !self::isDeadlock($e)) {
                    throw $e;
                }
                usleep(random_int(2000, 20000) * $attempt);
            }
        }
    }

    /**
     * Whether the database chose this statement to undo because of another's: a deadlock (MySQL 1213, SQLSTATE 40001 or
     * Postgres's 40P01), or a row changed since a transaction first read (MariaDB 11.6+'s 1020)
     */
    public static function isDeadlock(\yii\db\Exception $e): bool
    {
        $info = is_array($e->errorInfo) ? $e->errorInfo : [];

        return in_array($info[0] ?? null, ['40001', '40P01'], true)
            || in_array($info[1] ?? null, [1213, 1020], true);
    }
}
