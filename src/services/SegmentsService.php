<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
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
                    $this->increment($test, $variant, $dimension, $value, $goalType, 'convertedVisitors');
                }
                if ($firstOfAny) {
                    $any = TrackingService::ANY_GOAL;
                    $this->increment($test, $variant, $dimension, $value, $any, 'convertedVisitors');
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
     * The date the breakdown starts from, when it's later than the test's
     * start (tests that were running when the site upgraded to 1.7.0)
     */
    public function getBreakdownSince(Test $test): ?DateTime
    {
        $since = ABTestCraft::getInstance()->state->get(self::SINCE_STATE_KEY);
        if ($since === null || $test->startedAt === null) {
            return null;
        }

        $sinceDate = DateTime::createFromFormat('!Y-m-d', $since) ?: null;

        return $sinceDate !== null && $test->startedAt < $sinceDate ? $sinceDate : null;
    }

    /**
     * The breakdown shown on the results page: for each group, both versions'
     * visitors and conversion rates on the primary goal, and what it means.
     *
     * A row says "Too few visitors to tell" until both versions in that group
     * reach the planned sample size for the group's own rate (the same
     * calculation the whole test uses). Rows with enough visitors are
     * compared, and a difference only counts when it holds after correcting
     * for the number of rows compared (Holm–Bonferroni), so with many groups
     * one doesn't look like a winner by chance. Rows never say "winner": the
     * test is decided on its overall result.
     *
     * @return array<string, array{dimension: string, rows: array, total: array, hasData: bool, hasTags: bool}>
     */
    public function getBreakdown(Test $test): array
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

        /** @var array<string, array<string, array<string, array{visitors: int, converted: int}>>> $counts dimension => value => variant */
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

        $breakdown = [];
        foreach (VisitorGroups::DIMENSIONS as $dimension) {
            $breakdown[$dimension] = $this->buildDimension($dimension, $counts[$dimension] ?? []);
        }

        return $breakdown;
    }

    /**
     * @param array<string, array<string, array{visitors: int, converted: int}>> $values
     */
    private function buildDimension(string $dimension, array $values): array
    {
        $empty = ['visitors' => 0, 'converted' => 0];
        $isTag = in_array($dimension, [VisitorGroups::DIMENSION_CAMPAIGN, VisitorGroups::DIMENSION_SOURCE], true);

        // Fixed groups always appear, in a fixed order
        if ($dimension === VisitorGroups::DIMENSION_DEVICE) {
            $values += [VisitorGroups::DEVICE_MOBILE => [], VisitorGroups::DEVICE_DESKTOP => []];
            $values = array_merge(array_flip([VisitorGroups::DEVICE_MOBILE, VisitorGroups::DEVICE_DESKTOP]), $values);
        } elseif ($dimension === VisitorGroups::DIMENSION_VISITOR_TYPE) {
            $values += [VisitorGroups::VISITOR_NEW => [], VisitorGroups::VISITOR_RETURNING => []];
            $values = array_merge(array_flip([VisitorGroups::VISITOR_NEW, VisitorGroups::VISITOR_RETURNING]), $values);
        }

        $groups = [];
        foreach ($values as $value => $byVariant) {
            $byVariant = is_array($byVariant) ? $byVariant : [];
            $groups[(string) $value] = [
                Test::VARIANT_CONTROL => ($byVariant[Test::VARIANT_CONTROL] ?? []) + $empty,
                Test::VARIANT_VARIANT => ($byVariant[Test::VARIANT_VARIANT] ?? []) + $empty,
            ];
        }

        $total = [Test::VARIANT_CONTROL => $empty, Test::VARIANT_VARIANT => $empty];
        foreach ($groups as $group) {
            foreach ([Test::VARIANT_CONTROL, Test::VARIANT_VARIANT] as $variant) {
                $total[$variant]['visitors'] += $group[$variant]['visitors'];
                $total[$variant]['converted'] += $group[$variant]['converted'];
            }
        }

        // Campaigns and sources: the ones with most visitors, then the rest together
        $other = null;
        if ($isTag) {
            uksort($groups, function ($a, $b) use ($groups) {
                $visitors = fn($key) => self::visitorCount($groups[$key]);
                return [$visitors($b), $a === '' ? 1 : 0, $a] <=> [$visitors($a), $b === '' ? 1 : 0, $b];
            });
            if (count($groups) > self::TOP_VALUES) {
                $rest = array_slice($groups, self::TOP_VALUES, null, true);
                $groups = array_slice($groups, 0, self::TOP_VALUES, true);
                $other = [Test::VARIANT_CONTROL => $empty, Test::VARIANT_VARIANT => $empty];
                foreach ($rest as $group) {
                    foreach ([Test::VARIANT_CONTROL, Test::VARIANT_VARIANT] as $variant) {
                        $other[$variant]['visitors'] += $group[$variant]['visitors'];
                        $other[$variant]['converted'] += $group[$variant]['converted'];
                    }
                }
            }
        }

        $settings = ABTestCraft::getInstance()->getSettings();
        $result = [];
        $pValues = [];
        foreach ($groups as $value => $group) {
            $row = $this->describeRow($group);
            $row['value'] = $value;
            $row['label'] = VisitorGroups::valueLabel($dimension, $value);
            $result[$value] = $row;
            if ($row['enoughVisitors'] && $row['pValue'] !== null) {
                $pValues[$value] = $row['pValue'];
            }
        }

        // Holm–Bonferroni across the rows with enough visitors to compare
        $significant = Statistics::holmBonferroni($pValues, 1 - $settings->significanceThreshold);
        foreach ($result as $value => $row) {
            $result[$value]['verdict'] = match (true) {
                !$row['enoughVisitors'] => 'tooFew',
                !empty($significant[$value]) && $row['difference'] > 0 => 'better',
                !empty($significant[$value]) && $row['difference'] < 0 => 'worse',
                default => 'noDifference',
            };
        }

        $rowsOut = array_values($result);
        if ($other !== null) {
            $otherRow = $this->describeRow($other);
            $otherRow['value'] = self::OTHER_KEY;
            $otherRow['label'] = 'Everything else';
            // A mix of unrelated groups: numbers only, no verdict
            $otherRow['verdict'] = 'mixed';
            $rowsOut[] = $otherRow;
        }

        $totalRow = $this->describeRow($total);
        $totalRow['value'] = '';
        $totalRow['label'] = 'All visitors';
        $totalRow['verdict'] = 'total';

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
            'hasData' => $total[Test::VARIANT_CONTROL]['visitors'] + $total[Test::VARIANT_VARIANT]['visitors'] > 0,
            // Campaign and source tabs are hidden when no visitor arrived with the tag
            'hasTags' => !$isTag || $visitorsWithTag > 0,
        ];
    }

    /**
     * Numbers for one row: visitors, conversion rates, relative difference,
     * planned sample for the group's own rate, and the uncorrected p-value
     *
     * @param array<string, array{visitors: int, converted: int}> $group
     */
    private function describeRow(array $group): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $control = $group[Test::VARIANT_CONTROL];
        $variant = $group[Test::VARIANT_VARIANT];

        $controlRate = $control['visitors'] > 0 ? $control['converted'] / $control['visitors'] : 0.0;
        $variantRate = $variant['visitors'] > 0 ? $variant['converted'] / $variant['visitors'] : 0.0;

        $sampleNeeded = 1000;
        if ($controlRate > 0) {
            try {
                $sampleNeeded = Statistics::sampleSizePerGroup(
                    $controlRate,
                    $settings->minimumDetectableEffect,
                    $settings->significanceThreshold
                );
            } catch (\InvalidArgumentException) {
                // A rate too close to 100% to measure a change: keep the default
            }
        }

        $enough = min($control['visitors'], $variant['visitors']) >= $sampleNeeded;
        $chiSquared = Statistics::chiSquared2x2(
            $control['visitors'],
            $control['converted'],
            $variant['visitors'],
            $variant['converted']
        );

        return [
            'visitors' => [
                Test::VARIANT_CONTROL => $control['visitors'],
                Test::VARIANT_VARIANT => $variant['visitors'],
            ],
            'converted' => [
                Test::VARIANT_CONTROL => $control['converted'],
                Test::VARIANT_VARIANT => $variant['converted'],
            ],
            'rates' => [
                Test::VARIANT_CONTROL => round($controlRate * 100, 2),
                Test::VARIANT_VARIANT => round($variantRate * 100, 2),
            ],
            'difference' => $controlRate > 0 ? round(($variantRate - $controlRate) / $controlRate * 100, 1) : null,
            'sampleNeeded' => $sampleNeeded,
            'enoughVisitors' => $enough,
            'pValue' => $chiSquared !== null ? Statistics::chiSquaredPValue($chiSquared) : null,
        ];
    }

    /**
     * Visitors in both versions of a group
     *
     * @param array<string, array{visitors: int, converted: int}> $group
     */
    private static function visitorCount(array $group): int
    {
        return $group[Test::VARIANT_CONTROL]['visitors'] + $group[Test::VARIANT_VARIANT]['visitors'];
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
    ): void {
        Db::upsert(self::TABLE, [
            'testId' => (int) $test->id,
            'date' => (new DateTime())->format('Y-m-d'),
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
