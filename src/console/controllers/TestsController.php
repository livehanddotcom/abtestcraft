<?php

declare(strict_types=1);

namespace livehand\abtestcraft\console\controllers;

use Craft;
use craft\console\Controller;
use craft\db\Query;
use craft\helpers\Db;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\SiteTime;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Console commands for ABTestCraft tests: ./craft abtestcraft/tests/<command>
 *
 * Before 1.0.2 these were only reachable as abtestcraft/a-b-test-craft/<command>;
 * that route still works (see ABTestCraft::init()).
 */
class TestsController extends Controller
{
    /**
     * @var bool Whether to force the operation without confirmation
     */
    public bool $force = false;

    /**
     * @var int Number of days to keep visitor data (for cleanup command)
     */
    public int $days = 90;

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);

        switch ($actionID) {
            case 'cleanup':
                $options[] = 'days';
                $options[] = 'force';
                break;
            case 'recalculate-stats':
                $options[] = 'force';
                break;
        }

        return $options;
    }

    /**
     * List all A/B tests with their status
     *
     * Usage: ./craft abtestcraft/tests/list
     */
    public function actionList(): int
    {
        $tests = ABTestCraft::getInstance()->tests->getAllTests();

        if (empty($tests)) {
            $this->stdout("No A/B tests found.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        // As wide as the longest handle, so a long one doesn't run into the name (R16-J1-F5)
        $handleWidth = max(30, ...array_map(fn(Test $test) => mb_strlen((string) $test->handle) + 2, $tests));
        $this->stdout("\n");
        $heading = str_pad('ID', 6) . str_pad('Status', 12) . str_pad('Handle', $handleWidth) . "Name\n";
        $this->stdout($heading, Console::BOLD);
        $this->stdout(str_repeat('-', 80) . "\n");

        foreach ($tests as $test) {
            $statusColor = match ($test->status) {
                Test::STATUS_RUNNING => Console::FG_GREEN,
                Test::STATUS_PAUSED => Console::FG_YELLOW,
                Test::STATUS_COMPLETED => Console::FG_CYAN,
                default => Console::FG_GREY,
            };

            $this->stdout(str_pad((string)$test->id, 6));
            $this->stdout(str_pad($test->status, 12), $statusColor);
            $this->stdout(str_pad((string) $test->handle, $handleWidth));
            $this->stdout($test->name . "\n");
        }

        $this->stdout("\n");
        $this->stdout("Total: " . count($tests) . " tests\n", Console::BOLD);

        return ExitCode::OK;
    }

    /**
     * The winner as the results page shows it: an ended test's recorded winner, if any (picked when it was ended,
     * or the original when the guardrail ended it), otherwise the one the results call
     */
    private static function winner(Test $test, array $stats): ?string
    {
        return $test->isCompleted() ? $test->winnerVariant : $stats['winner'];
    }

    /**
     * The winner the numbers give, when an ended test's recorded one is another (or none)
     */
    private static function otherWinnerByNumbers(Test $test, array $stats): ?string
    {
        if (!$test->isCompleted() || $stats['winner'] === null || $stats['winner'] === $test->winnerVariant) {
            return null;
        }

        return $stats['versionLabels'][$stats['winner']] . ' ('
            . number_format($stats['headlineConfidencePercent'], 1) . '% confidence)';
    }

    /**
     * Why the results can't be trusted, if there's a reason
     */
    private static function trustWarning(Test $test, array $stats): ?string
    {
        if ($stats['unevenGoalSince'] !== null) {
            return "These results can't be trusted: a goal was added or changed and the traffic split changed during "
                . 'the test.';
        }

        if (!isset($stats['doubt'])) {
            return null;
        }
        $advice = $test->isCompleted() ? null : $stats['doubt']['advice'] ?? null;

        return "Don't rely on these results" . ($test->isCompleted() ? '' : ' yet') . ". {$stats['doubt']['text']}"
            . ($advice !== null ? " $advice" : '');
    }

    /**
     * Show detailed stats for a specific test
     *
     * Usage: ./craft abtestcraft/tests/stats <testId or handle>
     *
     * @param string $test The test's ID or handle
     */
    public function actionStats(string $test): int
    {
        $model = $this->findTest($test);
        if (!$model) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $stats = ABTestCraft::getInstance()->stats->getTestStats($model);

        $this->stdout("\n");
        $this->stdout("ABTestCraft: {$model->name}\n", Console::BOLD);
        $this->stdout("Handle: {$model->handle}\n");
        $this->stdout("Status: {$model->status}\n");
        $this->stdout("Primary goal: {$stats['primaryGoalLabel']}\n");
        if ($model->isTargeted()) {
            $this->stdout('Who\'s in the test: ' . $model->getTargetingDescription() . "\n");
        }
        $this->stdout(str_repeat('-', 50) . "\n\n");

        foreach ($stats['versionLabels'] as $variant => $label) {
            $this->stdout("{$label}:\n", Console::BOLD);
            $this->stdout("  Visitors: {$stats['visitors'][$variant]}\n");
            $this->stdout("  Converted: {$stats['convertedVisitors'][$variant]}\n");
            $this->stdout("  Conversion rate: {$stats['conversionRates'][$variant]}%\n");
            $this->stdout("  Page views: {$stats['pageViews'][$variant]}\n");
            $this->stdout("  Conversions (all events): {$stats['conversions'][$variant]}\n");
            $revenue = $stats['revenue']['versions'][$variant] ?? null;
            if ($revenue !== null) {
                $money = fn(?float $value) => self::money($value, $stats['revenue']['currency']);
                $this->stdout("  Buyers: {$revenue['buyers']} ({$revenue['purchaseRate']}%)"
                    . ", orders: {$revenue['orders']}\n");
                $this->stdout('  Revenue: ' . $money($revenue['revenue'])
                    . ', average order: ' . $money($revenue['averageOrder']) . "\n");
                $this->stdout('  Revenue per visitor: ' . $money($revenue['revenuePerVisitor']) . "\n");
            }
            $this->stdout("\n");
        }
        if (($stats['revenue']['cap'] ?? null) !== null) {
            $this->stdout('Revenue per visitor counts each visitor\'s spend up to '
                . self::money($stats['revenue']['cap'], $stats['revenue']['currency'])
                . " (the 99th percentile of buyer spend)\n\n");
        }

        $this->stdout("Statistical Significance:\n", Console::BOLD);
        if ($stats['judgedOn'] === 'revenue') {
            $this->stdout("  Judged on: revenue per visitor\n");
        }
        $confidence = number_format($stats['confidencePercent'] ?? min($stats['confidence'] * 100, 99.9), 1);
        $significanceColor = $stats['isSignificant'] ? Console::FG_GREEN : Console::FG_YELLOW;
        $provisional = $stats['verdictReady'] ? '' : ' (provisional)';
        $this->stdout("  Confidence: {$confidence}%{$provisional}\n", $significanceColor);
        $this->stdout("  Significant: " . ($stats['isSignificant'] ? 'Yes' : 'No') . "\n", $significanceColor);
        if ($stats['winnerCalledAt'] !== null) {
            $this->stdout('  Called on: ' . SiteTime::at($stats['winnerCalledAt'])->format('M j, Y')
                . ', at ' . number_format($stats['winnerCalledPercent'], 1) . "%\n");
        } elseif ($stats['winner'] === null) {
            $this->stdout('  A winner needs: ' . ($stats['needsOver999'] ? 'over ' : '')
                . $stats['neededPercent'] . "%\n");
        }
        $this->stdout('  Planned sample: ' . ($stats['waitingForBaseline']
            ? 'not known until the original has conversions'
            : "{$stats['sampleSizeNeeded']} visitors per version" . ($stats['sampleReached'] ? ' (reached)' : ''))
            . "\n");
        $this->stdout("  Days running: {$stats['daysRunning']} of at least {$stats['minimumDays']}\n");

        $winner = self::winner($model, $stats);
        if ($winner) {
            $this->stdout("  Winner: " . $stats["versionLabels"][$winner] . "\n", Console::FG_GREEN);
        }

        // Ended with another winner than the numbers give: the confidence above is the recorded one's (R21-S9)
        $byNumbers = self::otherWinnerByNumbers($model, $stats);
        if ($byNumbers !== null) {
            $this->stdout("  Winner by the numbers: {$byNumbers}\n", Console::FG_YELLOW);
        }

        $improvement = $stats['reportedImprovement'] ?? $stats['improvement'];
        if ($improvement !== null) {
            $improvementStr = ($improvement >= 0 ? '+' : '') . $improvement . '%';
            $improvementColor = $improvement >= 0 ? Console::FG_GREEN : Console::FG_RED;
            $this->stdout("  Improvement: {$improvementStr}\n", $improvementColor);
        }

        $warning = self::trustWarning($model, $stats);
        if ($warning !== null) {
            $this->stdout("  Warning: {$warning}\n", Console::FG_RED);
        }

        $this->stdout("\n");

        return ExitCode::OK;
    }

    /**
     * Recalculate and clear cached stats for a test
     *
     * Usage: ./craft abtestcraft/tests/recalculate-stats <testId or handle>
     *
     * @param string $test The test's ID or handle
     */
    public function actionRecalculateStats(string $test): int
    {
        $testModel = $this->findTest($test);
        if (!$testModel) {
            return ExitCode::UNSPECIFIED_ERROR;
        }
        $test = $testModel;
        $testId = (int) $test->id;

        if (!$this->force) {
            $confirm = $this->confirm("Recalculate stats for test '{$test->name}'?");
            if (!$confirm) {
                $this->stdout("Aborted.\n");
                return ExitCode::OK;
            }
        }

        // Clear the stats cache
        ABTestCraft::getInstance()->stats->invalidateStatsCache($testId);

        // Force recalculation by fetching stats
        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->stdout("Stats cache cleared and recalculated for test: {$test->name}\n", Console::FG_GREEN);
        $visitors = $stats['visitors'];
        $rates = $stats['conversionRates'];
        $labels = $stats['versionLabels'];
        $this->stdout('  Visitors: ' . implode(' / ', array_map(
            fn($v) => "{$visitors[$v]} (" . lcfirst($labels[$v]) . ')',
            $stats['versions']
        )) . "\n");
        $this->stdout('  Conversion rate: ' . implode(' / ', array_map(
            fn($v) => "{$rates[$v]}% (" . lcfirst($labels[$v]) . ')',
            $stats['versions']
        )) . "\n");

        return ExitCode::OK;
    }

    /**
     * Clean up old visitor data for completed tests
     *
     * Usage: ./craft abtestcraft/tests/cleanup --days=90
     *
     * @return int
     */
    public function actionCleanup(): int
    {
        $this->stdout("\n");
        $this->stdout("ABTestCraft Cleanup\n", Console::BOLD);
        $this->stdout(str_repeat('-', 50) . "\n");
        // (text or nothing becomes 0, which deleted every visitor record, and so did a date in the future: R20-P4)
        if ($this->days < 1) {
            $this->stderr("--days must be a whole number of days, 1 or more.\n", Console::FG_RED);
            return ExitCode::USAGE;
        }
        $this->stdout("Cleaning visitor records older than {$this->days} days for completed tests...\n\n");

        // Find completed tests, in the plugin's trash too: nothing else deletes those (R22-JT-6)
        $completedTests = array_filter(
            ABTestCraft::getInstance()->tests->getAllTests(includeTrashed: true),
            fn($test) => $test->isCompleted()
        );

        if (empty($completedTests)) {
            $this->stdout("No completed tests found.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        $this->stdout("Found " . count($completedTests) . " completed test(s).\n");

        if (!$this->force) {
            $confirm = $this->confirm("Proceed with cleanup?");
            if (!$confirm) {
                $this->stdout("Aborted.\n");
                return ExitCode::OK;
            }
        }

        // Stored dates are UTC
        $cutoffDate = Db::prepareDateForDb((new \DateTime())->modify("-{$this->days} days"));
        $totalDeleted = 0;

        $db = Craft::$app->getDb();
        foreach ($completedTests as $test) {
            // Their goal slots first (they're keyed by visitor ID), then the visitors, 5,000 at a time:
            // one delete with a subquery took 333 s for 617,000 visitors (R10).
            // Results come from the daily stats, so they don't change.
            $deleted = 0;
            do {
                $batch = (new Query())
                    ->select(['id', 'visitorId'])
                    ->from('{{%abtestcraft_visitors}}')
                    ->where(['and', ['testId' => $test->id], ['<', 'dateCreated', $cutoffDate]])
                    ->limit(5000)
                    ->all();
                if ($batch === []) {
                    break;
                }
                if ($deleted === 0) {
                    ABTestCraft::getInstance()->stats->rememberPageChanges($test);
                    ABTestCraft::getInstance()->stats->rememberCrossChecks($test);
                }
                $db->createCommand()
                    ->delete('{{%abtestcraft_visitor_goals}}', [
                        'testId' => $test->id,
                        'visitorId' => array_column($batch, 'visitorId'),
                    ])
                    ->execute();
                $deleted += $db->createCommand()
                    ->delete('{{%abtestcraft_visitors}}', ['id' => array_column($batch, 'id')])
                    ->execute();
            } while (count($batch) === 5000);

            if ($deleted > 0) {
                $this->stdout("  {$test->name}: Deleted {$deleted} visitor records\n");
                $totalDeleted += $deleted;
            }
        }

        $this->stdout("\n");
        if ($totalDeleted > 0) {
            $this->stdout("Total deleted: {$totalDeleted} visitor records\n", Console::FG_GREEN);
        } else {
            $this->stdout("No records needed cleanup.\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }

    /**
     * Export test results to CSV
     *
     * Usage: ./craft abtestcraft/tests/export <testId or handle> > results.csv
     * (only the CSV goes to standard output)
     *
     * @param string $test The test's ID or handle
     */
    public function actionExport(string $test): int
    {
        $model = $this->findTest($test);
        if (!$model) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $stats = ABTestCraft::getInstance()->stats->getTestStats($model);

        $versions = $stats['versions'];
        $each = fn(string $metric) => array_map(fn($v) => $stats[$metric][$v], $versions);
        $rows = [
            ['Metric', ...array_map(fn($v) => $stats['versionLabels'][$v], $versions)],
            ['Visitors', ...$each('visitors')],
            ['Converted visitors', ...$each('convertedVisitors')],
            ['Conversion rate (%)', ...$each('conversionRates')],
            ['Page views', ...$each('pageViews')],
            ['Conversions (all events)', ...$each('conversions')],
        ];
        foreach ($stats['goalStats'] as $goalType => $goal) {
            $converted = array_map(fn($v) => $goal[$v]['convertedVisitors'], $versions);
            $rows[] = ["Converted visitors: {$goalType}", ...$converted];
        }
        // Purchases (1.9.0): plain numbers in the store's currency
        $revenue = $stats['revenue'] ?? null;
        $decimals = self::currencyDecimals($revenue['currency'] ?? null);
        if ($revenue !== null) {
            $field = fn(string $key) => array_map(fn($v) => $revenue['versions'][$v][$key], $versions);
            $amount = fn(string $key) => array_map(
                fn($v) => $revenue['versions'][$v][$key] !== null
                    ? round((float) $revenue['versions'][$v][$key], $decimals)
                    : '',
                $versions
            );
            $currency = $revenue['currency'] ?? '';
            $rows[] = ['Buyers', ...$field('buyers')];
            $rows[] = ['Orders', ...$field('orders')];
            $rows[] = ['Purchase rate (%)', ...$field('purchaseRate')];
            $rows[] = ["Revenue ({$currency})", ...$amount('revenue')];
            $rows[] = ["Average order ({$currency})", ...$amount('averageOrder')];
            $rows[] = ["Revenue per visitor ({$currency}, capped)", ...$amount('revenuePerVisitor')];
            $rows[] = [
                'Change in revenue per visitor (%)',
                ...array_map(fn($v) => $revenue['comparisons'][$v]['lift'] ?? '', $versions),
            ];
        }
        $rows[] = [];
        // Which test this is, so one month's file can be told from another's (R21-JP-5)
        $rows[] = ['Test', $model->name];
        $rows[] = ['Site', Craft::$app->getSites()->getSiteById((int) $model->siteId)?->getName() ?? ''];
        $rows[] = ['Status', ucfirst((string) $model->status)];
        $rows[] = ['Started', $model->startedAt ? SiteTime::at($model->startedAt)->format('Y-m-d') : ''];
        $rows[] = ['Ended', $model->endedAt ? SiteTime::at($model->endedAt)->format('Y-m-d') : ''];
        $rows[] = ['Primary goal', $stats['primaryGoalLabel']];
        if ($revenue !== null) {
            $rows[] = ['Judged on', $stats['judgedOn'] === 'revenue' ? 'Revenue per visitor' : 'Purchase rate'];
            $rows[] = [
                'Revenue counts',
                $revenue['revenueCounts'] === 'total' ? 'Order total' : 'Products after discounts',
            ];
            $cap = $revenue['cap'] !== null ? round((float) $revenue['cap'], $decimals) : 'No cap';
            $rows[] = ['Spend capped at', $cap];
        }
        // As the results page shows it: rounded down, at most 99.9
        $rows[] = [
            'Confidence (%)',
            number_format($stats['confidencePercent'] ?? min($stats['confidence'] * 100, 99.9), 1),
        ];
        $rows[] = ['Provisional', $stats['verdictReady'] ? 'No' : 'Yes'];
        $rows[] = [
            'Planned sample per version',
            $stats['waitingForBaseline'] ? 'Not known until the original has conversions' : $stats['sampleSizeNeeded'],
        ];
        $rows[] = ['Days running', $stats['daysRunning']];
        $rows[] = ['Significant', $stats['isSignificant'] ? 'Yes' : 'No'];
        $winner = self::winner($model, $stats);
        $rows[] = ['Winner', $winner ? $stats['versionLabels'][$winner] : 'None'];
        $byNumbers = self::otherWinnerByNumbers($model, $stats);
        if ($byNumbers !== null) {
            $rows[] = ['Winner by the numbers', $byNumbers];
        }
        $warning = self::trustWarning($model, $stats);
        if ($warning !== null) {
            $rows[] = ['Warning', $warning];
        }
        $rows[] = ['Improvement (%)', $stats['reportedImprovement'] ?? $stats['improvement'] ?? 'N/A'];
        $rows[] = ['Who\'s in the test', $model->getTargetingDescription() ?? 'Everyone'];

        // Results by group: each group's numbers on the primary goal, for every version
        $verdicts = [
            'better' => 'likely better',
            'worse' => 'likely worse',
            'noDifference' => 'No clear difference',
            'notCompared' => 'Not compared',
            'tooFew' => $stats['judgedOn'] === 'revenue'
                ? 'Too few visitors or buyers to tell'
                : 'Too few visitors to tell',
        ];
        $versions = $stats['versions'];
        $labels = $stats['versionLabels'];
        $variants = array_values(array_diff($versions, ['control']));
        $rows[] = [];
        $header = ['Group', 'Value'];
        $byRevenue = $stats['judgedOn'] === 'revenue';
        foreach ($versions as $version) {
            $header[] = "Visitors ({$labels[$version]})";
            $header[] = "Converted ({$labels[$version]})";
            $header[] = "Conversion rate ({$labels[$version]}, %)";
            if ($byRevenue) {
                $header[] = "Buyers ({$labels[$version]})";
                $header[] = "Revenue per visitor ({$labels[$version]})";
            }
        }
        foreach ($variants as $version) {
            $header[] = "Difference ({$labels[$version]}, %)";
        }
        $header[] = 'What it means';
        $rows[] = $header;
        if ($stats['breakdownSince'] instanceof \DateTime) {
            $rows[] = ['Groups counted from', $stats['breakdownSince']->format('Y-m-d')];
        }
        if ($stats['breakdownDoubt'] !== null) {
            $rows[] = ['Groups not compared', $stats['breakdownDoubt']];
        }
        foreach ($stats['breakdown'] as $dimension => $breakdown) {
            foreach ([...$breakdown['rows'], $breakdown['total']] as $row) {
                $line = [$dimension, $row['label']];
                foreach ($versions as $version) {
                    $line[] = $row['visitors'][$version];
                    $line[] = $row['converted'][$version];
                    $line[] = $row['rates'][$version];
                    if ($byRevenue) {
                        $line[] = $row['buyers'][$version] ?? '';
                        $line[] = isset($row['revenuePerVisitor'])
                            ? round($row['revenuePerVisitor'][$version], $decimals)
                            : '';
                    }
                }
                foreach ($variants as $version) {
                    $line[] = $row['differences'][$version] ?? '';
                }
                $meaning = $verdicts[$row['verdict']] ?? '';
                if (in_array($row['verdict'], ['better', 'worse'], true)) {
                    $meaning = ($row['verdictLabel'] ?? 'Variant') . ' ' . $meaning;
                }
                $line[] = $meaning;
                $rows[] = $line;
            }
        }

        $stream = fopen('php://output', 'w');
        foreach ($rows as $row) {
            fputcsv($stream, \livehand\abtestcraft\helpers\Csv::row($row), ',', '"', '');
        }
        fclose($stream);

        return ExitCode::OK;
    }

    /**
     * Run scheduled starts and ends, safety guardrails, "When a winner is
     * found" and the weekly summary now. They also run during normal site
     * traffic (at most once a minute); run this from cron every few minutes
     * so they happen on time on quiet sites.
     *
     * Usage: ./craft abtestcraft/tests/run-scheduled
     */
    public function actionRunScheduled(): int
    {
        $log = ABTestCraft::getInstance()->rules->tickNow();
        if ($log === null) {
            $this->stderr("Another check is still running (from site traffic). Try again shortly.\n");
            return ExitCode::TEMPFAIL;
        }

        if ($log === []) {
            $this->stdout("Nothing to do.\n");
        }
        foreach ($log as $line) {
            $this->stdout("{$line}\n");
        }

        return ExitCode::OK;
    }

    /**
     * Decimals an amount is exported with: the currency's, such as three for the Kuwaiti dinar, and at least two
     * (averages of whole yen aren't whole)
     */
    private static function currencyDecimals(?string $currency): int
    {
        if (!$currency) {
            return 2;
        }
        $money = new \Money\Currency($currency);
        $currencies = new \Money\Currencies\ISOCurrencies();

        return $currencies->contains($money) ? max(2, $currencies->subunitFor($money)) : 2;
    }

    /**
     * An amount in a currency, for the console (plain number without one)
     */
    private static function money(?float $value, ?string $currency): string
    {
        if ($value === null) {
            return '-';
        }

        return $currency ? Craft::$app->getFormatter()->asCurrency($value, $currency) : number_format($value, 2);
    }

    /**
     * Find a test by ID or handle, printing an error when there's none
     */
    private function findTest(string $idOrHandle): ?Test
    {
        $tests = ABTestCraft::getInstance()->tests;
        $test = match (true) {
            !ctype_digit($idOrHandle) => $tests->getTestByHandle($idOrHandle),
            // (an ID the column can't hold is an error on Postgres)
            (int) $idOrHandle > 2147483647 => null,
            default => $tests->getTestById((int) $idOrHandle),
        };

        if (!$test) {
            $this->stderr("Test not found: {$idOrHandle}\n", Console::FG_RED);
        }

        return $test;
    }
}
