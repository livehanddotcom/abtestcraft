<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\ConvertedVisitors;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\CommerceService;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\tests\Support\StoredResults;

/**
 * Revenue results (1.9.0): revenue per visitor judged with Welch's t-test,
 * capping, refunds and excluded orders, the planned sample and the buyer
 * floor. Built from the orders table, so Commerce needn't be installed.
 */
class RevenueStatsIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    private string $originalRevenueCounts;

    protected function _before(): void
    {
        $this->originalRevenueCounts = ABTestCraft::getInstance()->getSettings()->revenueCounts;
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            foreach (['daily_stats', 'segment_stats', 'orders', 'goals', 'variants'] as $table) {
                Db::delete("{{%abtestcraft_{$table}}}", ['testId' => $id]);
            }
            TestRecord::deleteAll(['id' => $id]);
        }
        ABTestCraft::getInstance()->getSettings()->revenueCounts = $this->originalRevenueCounts;
    }

    public function testRevenuePerVisitorDecidesTheWinner(): void
    {
        $test = $this->createTest();
        // 40,000 visitors each; the original's 2,000 buyers spend $50, the variant's 2,000 spend $60
        $this->visitors($test, ['control' => 40000, 'variant' => 40000]);
        $this->buyers($test, 'control', array_fill(0, 2000, 50.0));
        $this->buyers($test, 'variant', array_fill(0, 2000, 60.0));

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame(Goal::JUDGE_REVENUE, $stats['judgedOn']);
        $revenue = $stats['revenue'];
        $this->assertEqualsWithDelta(2.5, $revenue['versions']['control']['revenuePerVisitor'], 1e-9);
        $this->assertEqualsWithDelta(3.0, $revenue['versions']['variant']['revenuePerVisitor'], 1e-9);
        $this->assertSame(100000.0, $revenue['versions']['control']['revenue']);
        $this->assertEqualsWithDelta(50.0, $revenue['versions']['control']['averageOrder'], 1e-9);
        $this->assertSame(5.0, $revenue['versions']['variant']['purchaseRate']);
        $this->assertSame(20.0, $stats['comparisons']['variant']['improvement']);

        // The same Welch test the helper gives
        $expected = Statistics::welchTest(
            ['n' => 40000, 'sum' => 100000.0, 'sumSq' => 2000 * 2500.0],
            ['n' => 40000, 'sum' => 120000.0, 'sumSq' => 2000 * 3600.0]
        );
        $this->assertEqualsWithDelta($expected['pValue'], $revenue['comparisons']['variant']['pValue'], 1e-12);

        // Planned sample from the original: (1.96 + 0.84)² × 2σ² / (10% × $2.50)²
        $variance = (2000 * 2500.0 - 40000 * 2.5 ** 2) / 39999;
        $this->assertSame(
            Statistics::sampleSizeForMean(2.5, $variance, 0.10, 0.95),
            $stats['sampleSizeNeeded']
        );
        $this->assertTrue($stats['verdictReady']);
        $this->assertSame('variant', $stats['winner']);

        // Ranges: +$0.50 per visitor; orders per visitor the same; average order +$10
        $this->assertEqualsWithDelta(0.5, $revenue['comparisons']['variant']['revenuePerVisitor']['difference'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $revenue['comparisons']['variant']['ordersPerVisitor']['difference'], 1e-9);
        $this->assertEqualsWithDelta(10.0, $revenue['comparisons']['variant']['averageOrder']['difference'], 1e-9);
        $this->assertLessThan(20.0, $revenue['comparisons']['variant']['liftRange']['lower']);
        $this->assertGreaterThan(20.0, $revenue['comparisons']['variant']['liftRange']['upper']);
    }

    /**
     * R57-O3-1, here for revenue: with pages from Cloudflare, something stopped the reports of 260 of the variant's
     * visitors. Those of them who bought were found by their orders, and nobody knew of the other 130. So the result
     * has to hold without them, and by what was spent alone (CrossChecksIntegrationTest).
     */
    public function testAWinnerByRevenueHasToBeOneWithoutThoseWhoWereMissed(): void
    {
        foreach ([['46.25', 'missingVisitors'], ['55', null]] as [$spent, $doubt]) {
            $test = $this->createTest();
            $this->visitors($test, ['control' => 4000, 'variant' => 3870], ['control' => 2000, 'variant' => 2200]);
            $this->buyers($test, 'control', array_fill(0, 2000, 50.0));
            $this->buyers($test, 'variant', array_fill(0, 2200, (float) $spent), missed: 130);
            $result = static function () use ($test): array {
                $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

                return [
                    $stats['judgedOn'], $stats['winner'], $stats['crossChecks'], $stats['doubt']['reason'] ?? null,
                ];
            };
            $this->assertSame([Goal::JUDGE_REVENUE, 'variant', [], null], $result());

            $now = Db::prepareDateForDb(new DateTime());
            Db::insert('{{%abtestcraft_daily_stats}}', [
                'testId' => $test->id, 'date' => (new DateTime('-1 day'))->format('Y-m-d'), 'variant' => 'variant',
                'goalType' => TrackingService::MISSED, 'visitors' => 130, 'dateCreated' => $now, 'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
            $holds = $doubt === null;
            $checks = ['counted' => $holds, 'split' => $holds];
            $this->assertSame([Goal::JUDGE_REVENUE, 'variant', $checks, $doubt], $result(), $spent);
        }
    }

    /** After the traffic split was changed, more of the original's visitors are new, and haven't bought again yet */
    public function testAWinnerByRevenueHasToBeOneByEachSplitThereWas(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach ([[60.0, 30.0, false], [75.0, 45.0, true]] as [$before, $since, $holds]) {
            $test = $this->createTest();
            StoredResults::changeSplit($test, 10, '-6 days');
            // (Visitors, those who bought, and what each of them spent)
            $came = [
                '-10 days' => ['control' => [2000, 1000, 60.0], 'variant' => [2000, 1000, $before]],
                '-2 days' => ['control' => [4500, 2250, 30.0], 'variant' => [500, 250, $since]],
            ];
            foreach ($came as $at => $versions) {
                foreach ($versions as $version => [$visitors, $buyers, $spent]) {
                    StoredResults::add($test, $version, [$visitors], $at);
                    $this->buyers($test, $version, array_fill(0, $buyers, $spent), at: $at);
                }
            }

            $stats = $plugin->stats->getTestStats($test);
            $this->assertSame([Goal::JUDGE_REVENUE, 'variant'], [$stats['judgedOn'], $stats['winner']]);
            $this->assertSame(['split' => $holds], $stats['crossChecks']);
            $this->assertSame($holds ? null : 'splitChanged', $stats['doubt']['reason'] ?? null);

            // Cleanup keeps that once it has ended
            TestRecord::updateAll(['status' => Test::STATUS_COMPLETED], ['id' => $test->id]);
            $test = $plugin->tests->getTestById((int) $test->id);
            $plugin->stats->rememberCrossChecks($test);
            Db::delete('{{%abtestcraft_visitors}}', ['testId' => $test->id]);
            $this->assertSame(['split' => $holds], $plugin->stats->getSummaryStats($test)['crossChecks']);
        }
    }

    /** What a buyer spent is the same in each comparison: all their orders that count, without refunds, and capped */
    public function testTheOtherComparisonsCountEachBuyerAsTheResultsDo(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 2000, 'variant' => 2000]);
        $this->buyers($test, 'control', [...array_fill(0, 148, 50.0), 20000.0, 25000.0]);
        $this->buyers($test, 'variant', array_fill(0, 149, 60.0));
        $twice = StoredResults::visitors($test, 'variant', 3, new DateTime());
        $this->order($test, 'variant', $twice[0], 20.0, 22.0);
        $this->order($test, 'variant', $twice[0], 100.0, 110.0, refundedNet: 70.0, refundedTotal: 77.0);
        $this->order($test, 'variant', $twice[1], 30.0, 33.0, excluded: true);
        $this->order($test, 'variant', $twice[1], 10.0, 11.0, refundedNet: 15.0, refundedTotal: 15.0);
        $this->order($test, 'variant', $twice[2], 15000.0, 15000.0);
        $this->order($test, 'variant', $twice[2], 15000.0, 15000.0);

        foreach ([Settings::REVENUE_NET, Settings::REVENUE_TOTAL] as $counts) {
            ABTestCraft::getInstance()->getSettings()->revenueCounts = $counts;
            $revenue = ABTestCraft::getInstance()->stats->getTestStats($test)['revenue'];
            $this->assertGreaterThan(0, $revenue['cappedBuyers']);
            $visitors = ['control' => 2000, 'variant' => 2000];
            $converted = ConvertedVisitors::whoBought($test, $revenue['capExact'], $visitors, []);
            foreach ($visitors as $version => $count) {
                $theirs = $converted->counted($version);
                $perVisitor = $revenue['versions'][$version]['revenuePerVisitor'];
                $this->assertEqualsWithDelta($perVisitor, $theirs['sum'] / $count, 1e-6, "$counts $version");
            }
            $this->assertEqualsWithDelta(
                $revenue['comparisons']['variant']['pValue'],
                $converted->amongCounted('control', 'variant')['p'],
                1e-6
            );
        }
    }

    public function testTwoLargeOrdersCanLeaveTheRevenueChangeWithoutAnUpperLimit(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 463, 'variant' => 547], ['control' => 9, 'variant' => 7]);
        $this->buyers($test, 'control', [35.0, 45.0, 45.0, 70.0, 90.87, 100.0, 148.85, 4800.0, 4800.0]);
        $this->buyers($test, 'variant', [35.0, 35.0, 45.0, 100.0, 100.0, 100.0, 148.85]);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $comparison = $stats['revenue']['comparisons']['variant'];
        $this->assertFalse($stats['verdictReady']);
        $this->assertGreaterThan(0.15, $comparison['pValue']);
        $this->assertEqualsWithDelta(-95.29, $comparison['lift'], 0.01);
        $this->assertNull($comparison['liftRange'], 'A finite interval would suggest a certain loss');
    }

    public function testOneHugeOrderIsCappedAtThe99thPercentileOfBuyers(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 10000, 'variant' => 10000]);
        $this->buyers($test, 'control', array_fill(0, 200, 50.0));
        $this->buyers($test, 'variant', [...array_fill(0, 199, 50.0), 25000.0]);

        $revenue = ABTestCraft::getInstance()->stats->getTestStats($test)['revenue'];

        $all = [...array_fill(0, 399, 50.0), 25000.0];
        $cap = Statistics::percentile($all, 0.99);
        $this->assertEqualsWithDelta(round($cap, 2), $revenue['cap'], 0.01);
        $this->assertSame(1, $revenue['cappedBuyers']);
        $this->assertEqualsWithDelta((199 * 50 + $cap) / 10000, $revenue['versions']['variant']['revenuePerVisitor'], 1e-9);
        $this->assertSame(34950.0, $revenue['versions']['variant']['revenue'], 'Totals stay uncapped');
    }

    public function testRefundsAndExcludedOrdersCount(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 1000, 'variant' => 1000]);
        $this->order($test, 'control', 'a', 100.0, 110.0, refundedNet: 40.0, refundedTotal: 44.0);
        $this->order($test, 'control', 'b', 30.0, 33.0, excluded: true);
        $this->order($test, 'variant', 'c', 20.0, 22.0);
        $this->order($test, 'variant', 'c', 30.0, 33.0);

        $revenue = ABTestCraft::getInstance()->stats->getTestStats($test)['revenue'];

        $this->assertSame(60.0, $revenue['versions']['control']['revenue'], 'Refund subtracted');
        $this->assertSame(1, $revenue['versions']['control']['buyers'], 'The excluded order\'s visitor isn\'t a buyer');
        $this->assertSame(50.0, $revenue['versions']['variant']['revenue']);
        $this->assertSame(1, $revenue['versions']['variant']['buyers']);
        $this->assertSame(2, $revenue['versions']['variant']['orders']);

        // "Order total" instead
        ABTestCraft::getInstance()->getSettings()->revenueCounts = Settings::REVENUE_TOTAL;
        $revenue = ABTestCraft::getInstance()->stats->getTestStats($test)['revenue'];
        $this->assertSame(66.0, $revenue['versions']['control']['revenue']);
        $this->assertSame(55.0, $revenue['versions']['variant']['revenue']);
        $this->assertSame(Settings::REVENUE_TOTAL, $revenue['revenueCounts']);
    }

    public function testNoVerdictBeforeEveryVersionHas50Buyers(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 400000, 'variant' => 400000]);
        $this->buyers($test, 'control', array_fill(0, StatsService::MIN_BUYERS - 1, 50.0));
        $this->buyers($test, 'variant', array_fill(0, 300, 60.0));

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertFalse($stats['revenue']['buyersReached']);
        $this->assertFalse($stats['verdictReady']);
        $this->assertNull($stats['winner']);
    }

    public function testTheTimeEstimateWaitsForTheBuyerFloor(): void
    {
        // The planned sample (about 29,800 per version) and the minimum duration are reached, but the
        // variant has 40 buyers in 30 days: 10 more at 4 every 3 days is 8 days
        $test = $this->createTest();
        $this->visitors($test, ['control' => 40000, 'variant' => 40000]);
        $this->buyers($test, 'control', array_fill(0, 2000, 50.0));
        $this->buyers($test, 'variant', array_fill(0, 40, 50.0));

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertGreaterThanOrEqual($stats['sampleSizeNeeded'], min($stats['visitors']));
        $this->assertTrue($stats['durationReached']);
        $this->assertFalse($stats['sampleReached'], 'Reached includes the buyer floor');
        $this->assertFalse($stats['verdictReady']);
        $this->assertFalse($stats['timeEstimate']['reached']);
        $this->assertSame(8, $stats['timeEstimate']['daysRemaining']);
    }

    /**
     * No buyers yet: nothing to plan the sample from, so it waits for the
     * placeholder's visitors (reached here) and the buyer floor (not)
     */
    public function testNoBuyersYetWaitsForBuyersNotVisitors(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 3000, 'variant' => 3000]);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertFalse($stats['sampleSizeFromData']);
        $this->assertSame(StatsService::DEFAULT_SAMPLE_SIZE, $stats['sampleSizeNeeded']);
        $this->assertTrue($stats['visitorsReached']);
        $this->assertFalse($stats['revenue']['buyersReached']);
        $this->assertFalse($stats['sampleReached']);
        $this->assertNull($stats['improvement']);
    }

    public function testTheChartAndBreakdownCapExactlyAsTheVerdict(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 1000, 'variant' => 1000]);
        $this->buyers($test, 'control', array_map(fn($i) => $i * 1.237, range(1, 100)));
        $this->buyers($test, 'variant', array_map(fn($i) => $i * 1.311, range(1, 100)));

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $all = [...array_map(fn($i) => $i * 1.237, range(1, 100)), ...array_map(fn($i) => $i * 1.311, range(1, 100))];
        $exact = Statistics::percentile($all, 0.99);
        $this->assertGreaterThan(1e-6, abs($exact - round($exact, 2)), 'A cap that rounding would change');
        // The exact cap is what the chart and breakdown get; the rounded one is for showing
        $this->assertSame($exact, $stats['revenue']['capExact']);
        $this->assertSame(round($exact, 4), $stats['revenue']['cap']);
        $day = end($stats['dailyStats']);
        foreach (['control', 'variant'] as $version) {
            $this->assertEqualsWithDelta(
                $stats['revenue']['versions'][$version]['revenuePerVisitor'],
                $day[$version]['revenuePerVisitor'],
                0.0001
            );
        }
    }

    public function testJudgedOnPurchaseRateStillShowsRevenue(): void
    {
        $test = $this->createTest(Goal::JUDGE_RATE);
        $this->visitors($test, ['control' => 1000, 'variant' => 1000], ['control' => 10, 'variant' => 20]);
        $this->buyers($test, 'control', array_fill(0, 10, 50.0));
        $this->buyers($test, 'variant', array_fill(0, 20, 50.0));

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame(Goal::JUDGE_RATE, $stats['judgedOn']);
        $this->assertSame(1.0, $stats['conversionRates']['control']);
        $this->assertNotNull($stats['revenue']);
        $this->assertSame(1000.0, $stats['revenue']['versions']['variant']['revenue']);
    }

    /** Judged on the other one, a test has its first look at that. (By the rate it's 98.5% sure: too little later on) */
    public function testRateAndRevenueAreTwoQuestions(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        $this->visitors($test, ['control' => 4000, 'variant' => 4000], ['control' => 2000, 'variant' => 2110]);
        $this->buyers($test, 'control', array_fill(0, 2000, 50.0));
        $this->buyers($test, 'variant', array_fill(0, 2110, 47.4));
        $stats = $plugin->stats->getSummaryStats($test);
        $this->assertSame([Goal::JUDGE_REVENUE, true, null], [
            $stats['judgedOn'], $stats['verdictReady'], $stats['winner'],
        ]);

        $config = (string) json_encode(['judgeOn' => Goal::JUDGE_RATE]);
        Db::update('{{%abtestcraft_goals}}', ['config' => $config], ['testId' => $test->id]);
        $plugin->stats->invalidateStatsCache((int) $test->id);
        // (For a minute each service keeps what a test is judged on)
        $stats = (new StatsService())->getSummaryStats($plugin->tests->getTestById((int) $test->id));
        $this->assertSame([Goal::JUDGE_RATE, 'variant', null], [
            $stats['judgedOn'], $stats['winner'], $stats['doubt'],
        ]);
    }

    public function testTestsWithoutAPurchasesGoalHaveNoRevenue(): void
    {
        $test = $this->createTest(null);
        $this->visitors($test, ['control' => 100, 'variant' => 100]);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertNull($stats['revenue']);
        $this->assertSame(Goal::JUDGE_RATE, $stats['judgedOn']);
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * A running test (30 days in) with one variant; Purchases judged on
     * revenue by default, or judged on rate, or no Purchases goal (null)
     */
    public function testBreakdownComparesGroupsOnRevenue(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 41000, 'variant' => 41000]);
        // Phones: 40,000 visitors each, 2,000 buyers spending $50 against $60. Computers: 1,000 each, 10 buyers.
        foreach (['control' => 50.0, 'variant' => 60.0] as $variant => $amount) {
            $this->segment($test, $variant, 'device', 'mobile', 40000);
            $this->segment($test, $variant, 'device', 'desktop', 1000);
            $this->buyers($test, $variant, array_fill(0, 2000, $amount), 'mobile');
            $this->buyers($test, $variant, array_fill(0, 10, $amount), 'desktop');
        }

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $rows = array_column($stats['breakdown']['device']['rows'], null, 'value');

        $this->assertEqualsWithDelta(2.5, $rows['mobile']['revenuePerVisitor']['control'], 1e-9);
        $this->assertEqualsWithDelta(3.0, $rows['mobile']['revenuePerVisitor']['variant'], 1e-9);
        $this->assertSame(2000, $rows['mobile']['buyers']['variant']);
        $this->assertSame(20.0, $rows['mobile']['difference']);
        $this->assertSame('better', $rows['mobile']['verdict']);

        // Too few visitors for the group's own planned sample (and too few buyers)
        $this->assertSame(10, $rows['desktop']['buyers']['control']);
        $this->assertSame('tooFew', $rows['desktop']['verdict']);
        $this->assertFalse($rows['desktop']['tooFewBuyers']);

        // The total row adds the groups up
        $this->assertSame(2010, $stats['breakdown']['device']['total']['buyers']['variant']);
    }

    /**
     * R18-D4: MySQL and MariaDB count visitors from "été" and "ete" in one row, and their buyers belong in it too
     */
    public function testBuyersAreCountedWithTheirCampaignsVisitorsHoweverItsSpelled(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 100, 'variant' => 100]);
        $this->segment($test, 'control', 'campaign', 'été', 100);
        $this->segment($test, 'control', 'campaign', 'plain', 50);
        $this->buyers($test, 'control', [10.0, 20.0], 'mobile');
        $this->buyers($test, 'control', [30.0, 40.0, 50.0], 'desktop');
        foreach (['mobile' => 'été', 'desktop' => 'ete'] as $device => $campaign) {
            Db::update(CommerceService::ORDERS_TABLE, ['utmCampaign' => $campaign], [
                'testId' => $test->id, 'device' => $device,
            ]);
        }

        $rows = array_column(
            ABTestCraft::getInstance()->segments->getBreakdown($test, ['cap' => null])['campaign']['rows'],
            null,
            'value'
        );
        $buyers = array_map(fn(array $row) => $row['buyers']['control'], $rows);
        if (Craft::$app->getDb()->getIsPgsql()) {
            $this->assertSame(['été' => 2, 'plain' => 0, 'ete' => 3], $buyers, 'Two names on Postgres');
        } else {
            $this->assertSame(['été' => 5, 'plain' => 0], $buyers);
        }
    }

    public function testBreakdownOnTheRateWhenJudgedOnTheRate(): void
    {
        $test = $this->createTest(Goal::JUDGE_RATE);
        $this->visitors($test, ['control' => 1000, 'variant' => 1000]);
        $this->segment($test, 'control', 'device', 'mobile', 1000);
        $this->segment($test, 'variant', 'device', 'mobile', 1000);
        $this->buyers($test, 'control', [50.0], 'mobile');

        $rows = array_column(ABTestCraft::getInstance()->stats->getTestStats($test)['breakdown']['device']['rows'], null, 'value');
        $this->assertArrayNotHasKey('revenuePerVisitor', $rows['mobile']);
    }

    /**
     * As for rates, a revenue comparison shows no confidence until each version has 10 visitors
     */
    public function testNoRevenueConfidenceBelowTenVisitors(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 9, 'variant' => 9], ['control' => 1, 'variant' => 8]);
        $this->buyers($test, 'control', [5.0]);
        $this->buyers($test, 'variant', array_fill(0, 8, 500.0));

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $comparison = $stats['revenue']['comparisons']['variant'];

        $this->assertSame(1.0, $comparison['pValue']);
        $this->assertNull($comparison['liftRange']);
        $this->assertEquals(0, $stats['confidence']);
    }

    /**
     * A variant with visitors but no buyers: its change is -100%, with no "between -100% and -100%"
     */
    public function testNoRangeInEmailsWhenItsEndsAreTheSame(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 3000, 'variant' => 3000], ['control' => 60, 'variant' => 0]);
        $this->buyers($test, 'control', array_fill(0, 60, 50.0));
        $notifications = ABTestCraft::getInstance()->notifications;
        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $body = (new \ReflectionMethod($notifications, 'buildSignificanceEmailBody'))
            ->invoke($notifications, $test, $stats, 'Original');
        $this->assertStringContainsString('Relative lift: -100%', $body);
        $this->assertDoesNotMatchRegularExpression('/between ([+-]?\d+)% and \1%/', $body);
    }

    public function testEmailsAndDiagnosticsTalkAboutRevenue(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 40000, 'variant' => 40000], ['control' => 2000, 'variant' => 2000]);
        $this->buyers($test, 'control', array_fill(0, 2000, 50.0));
        $this->buyers($test, 'variant', array_fill(0, 2000, 60.0));
        $plugin = ABTestCraft::getInstance();
        $stats = $plugin->stats->getTestStats($test);

        $notifications = $plugin->notifications;
        $body = (new \ReflectionMethod($notifications, 'buildSignificanceEmailBody'))
            ->invoke($notifications, $test, $stats, 'Variant');
        $this->assertStringContainsString('judged on revenue per visitor', $body);
        $this->assertStringContainsString('Relative lift: +20% (likely between', $body);
        $this->assertMatchesRegularExpression('/Absolute lift: \+\D*0\.50 per visitor/', $body);
        $this->assertStringContainsString('REVENUE (revenue per visitor, buyers, orders, revenue)', $body);
        // R22-JV-3, JV-4
        $this->assertStringContainsString('let it run until most returns are in', $body);
        $judged = (new \ReflectionMethod($notifications, 'judgedOn'))->invoke($notifications, $stats);
        $this->assertSame("Judged on: Purchases, by revenue per visitor (Variant: +20% against the original)\n", $judged);
        $this->assertMatchesRegularExpression('/Variant: \D*3\.00 per visitor \(2,000 buyers, 2,000 orders/', $body);

        $line = (new \ReflectionMethod($notifications, 'summariseTest'))->invoke($notifications, $test, $stats);
        $this->assertStringContainsString('per visitor from 40,000 visitors', $line);
        $this->assertStringContainsString('on revenue per visitor', $line);

        $diagnostics = $plugin->diagnostics->build($test);
        $this->assertStringContainsString('## Craft Commerce', $diagnostics);
        $this->assertStringContainsString(
            $plugin->commerce->isCommerceInstalled() ? '- Orders counted: ' : '- not installed',
            $diagnostics
        );
        $this->assertStringContainsString('judged on revenue', $diagnostics);
        $this->assertStringContainsString('2000 buyers, 2000 orders, revenue 120000', $diagnostics);
    }

    public function testTheChartKeepsPrecisionUntilCurrencyFormatting(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 3254, 'variant' => 3254]);
        $this->buyers($test, 'variant', [862.34]);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $day = end($stats['dailyStats']);
        $this->assertEqualsWithDelta(862.34 / 3254, $day['variant']['revenuePerVisitor'], 1e-9);
    }

    public function testDailyRevenuePerVisitorForTheChart(): void
    {
        $test = $this->createTest();
        $this->visitors($test, ['control' => 100, 'variant' => 100]);
        $this->buyers($test, 'control', [20.0]);
        $this->buyers($test, 'variant', [30.0, 30.0]);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $day = end($stats['dailyStats']);
        // Running totals per visitor: $20 / 100 visitors, $60 / 100
        $this->assertEqualsWithDelta(0.2, $day['control']['revenuePerVisitor'], 1e-9);
        $this->assertEqualsWithDelta(0.6, $day['variant']['revenuePerVisitor'], 1e-9);

        // Judged on the rate: no revenue in the daily numbers
        $rateTest = $this->createTest(Goal::JUDGE_RATE);
        $this->visitors($rateTest, ['control' => 100, 'variant' => 100]);
        $day = end(ABTestCraft::getInstance()->stats->getTestStats($rateTest)['dailyStats']);
        $this->assertArrayNotHasKey('revenuePerVisitor', $day['control']);
    }

    /**
     * Orders that can't be read for a moment (their table is locked, or lost in a partial restore): an ended test's
     * results were kept without them, and showed no revenue from then on
     */
    public function testResultsWithoutTheirOrdersArentKept(): void
    {
        $test = $this->createTest(Goal::JUDGE_RATE);
        $this->visitors($test, ['control' => 100, 'variant' => 100]);
        $this->buyers($test, 'variant', [30.0, 30.0]);
        TestRecord::updateAll([
            'status' => Test::STATUS_COMPLETED,
            'endedAt' => Db::prepareDateForDb(new DateTime('-1 hour')),
        ], ['id' => $test->id]);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $revenue = fn(): array => array_map(
            fn(array $stats): float => (float) $stats['revenue']['versions']['variant']['revenue'],
            [
                ABTestCraft::getInstance()->stats->getBatchTestStats([$test])[$test->id],
                ABTestCraft::getInstance()->stats->getTestStats($test),
            ]
        );

        $db = Craft::$app->getDb();
        $before = $db->commandClass;
        $db->commandClass = OrdersUnreadCommand::class;
        try {
            $this->assertSame([0.0, 0.0], $revenue());
        } finally {
            $db->commandClass = $before;
        }
        $this->assertSame([60.0, 60.0], $revenue());
    }

    private function createTest(?string $judgeOn = Goal::JUDGE_REVENUE): Test
    {
        $entryId = (int) (new Query())->select(['id'])->from('{{%entries}}')->scalar();
        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Revenue stats';
        $record->handle = 'revenue' . StringHelper::randomString(8);
        $record->status = Test::STATUS_RUNNING;
        $record->controlEntryId = $entryId;
        $record->goalType = Goal::TYPE_PHONE;
        $record->goalScope = Test::GOAL_SCOPE_ANY;
        $record->primaryGoalType = $judgeOn !== null ? Goal::TYPE_PURCHASE : Goal::TYPE_PHONE;
        $record->startedAt = Db::prepareDateForDb(new DateTime('-30 days'));
        $record->save(false);
        $this->testIds[] = (int) $record->id;

        $now = Db::prepareDateForDb(new DateTime());
        Db::insert('{{%abtestcraft_variants}}', [
            'testId' => $record->id, 'key' => 'variant', 'sortOrder' => 0, 'entryId' => $entryId,
            'trafficShare' => 50, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ]);
        (new GoalRecord([
            'testId' => $record->id,
            'goalType' => $judgeOn !== null ? Goal::TYPE_PURCHASE : Goal::TYPE_PHONE,
            'isEnabled' => true,
            'config' => $judgeOn !== null ? ['judgeOn' => $judgeOn] : [],
            'sortOrder' => 0,
        ]))->save(false);

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    /**
     * @param array<string, int> $visitors
     * @param array<string, int> $buyers Visitors who bought (the Purchases goal's converted visitors)
     */
    private function visitors(Test $test, array $visitors, array $buyers = []): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        foreach ($visitors as $variant => $count) {
            foreach ([null, Goal::TYPE_PURCHASE] as $goalType) {
                Db::insert('{{%abtestcraft_daily_stats}}', [
                    'testId' => $test->id, 'date' => (new DateTime('-1 day'))->format('Y-m-d'),
                    'variant' => $variant, 'goalType' => $goalType,
                    'impressions' => $goalType === null ? $count : 0,
                    'conversions' => $buyers[$variant] ?? 0,
                    'visitors' => $goalType === null ? $count : 0,
                    'convertedVisitors' => $buyers[$variant] ?? 0,
                    'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
                ]);
            }
        }
    }

    /**
     * One order per buyer, each with this revenue
     *
     * @param float[] $amounts
     * @param string $at When they came
     * @param int $missed How many of them were missed then
     */
    private function buyers(
        Test $test,
        string $variant,
        array $amounts,
        ?string $device = null,
        string $at = 'now',
        int $missed = 0,
    ): void {
        $now = Db::prepareDateForDb(new DateTime());
        $visitors = StoredResults::visitors($test, $variant, count($amounts), new DateTime($at), $missed);
        $rows = [];
        foreach ($amounts as $i => $amount) {
            $rows[] = [
                $test->id, null, $visitors[$i], $variant, 'USD', $now, $amount, $amount, 0, 0, false, true,
                $device, $now, $now, StringHelper::UUID(),
            ];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            Db::batchInsert(CommerceService::ORDERS_TABLE, [
                'testId', 'orderId', 'visitorId', 'variant', 'currency', 'dateOrdered', 'amountNet', 'amountTotal',
                'refundedNet', 'refundedTotal', 'excluded', 'countsAsPurchase', 'device', 'dateCreated',
                'dateUpdated', 'uid',
            ], $chunk);
        }
    }

    /**
     * Visitors in one group of the breakdown
     */
    private function segment(Test $test, string $variant, string $dimension, string $value, int $visitors): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert('{{%abtestcraft_segment_stats}}', [
            'testId' => $test->id, 'date' => (new DateTime('-1 day'))->format('Y-m-d'), 'variant' => $variant,
            'dimension' => $dimension, 'value' => $value, 'goalType' => '*', 'visitors' => $visitors,
            'convertedVisitors' => 0, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
        ]);
    }

    private function order(
        Test $test,
        string $variant,
        string $visitor,
        float $net,
        float $total,
        float $refundedNet = 0,
        float $refundedTotal = 0,
        bool $excluded = false,
    ): void {
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert(CommerceService::ORDERS_TABLE, [
            'testId' => $test->id, 'visitorId' => str_pad($visitor, 36, '0'), 'variant' => $variant,
            'currency' => 'USD', 'dateOrdered' => $now, 'amountNet' => $net, 'amountTotal' => $total,
            'refundedNet' => $refundedNet, 'refundedTotal' => $refundedTotal, 'excluded' => $excluded,
            'countsAsPurchase' => !$excluded, 'dateCreated' => $now, 'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
    }
}

/**
 * A database that can't read the orders just now
 */
class OrdersUnreadCommand extends \craft\db\Command
{
    protected function queryInternal($method, $fetchMode = null)
    {
        if (str_contains((string) $this->getSql(), 'abtestcraft_orders')) {
            throw new \yii\db\Exception('Lock wait timeout exceeded');
        }

        return parent::queryInternal($method, $fetchMode);
    }
}
