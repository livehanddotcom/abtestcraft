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
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\migrations\m261126_000001_per_visitor_stats;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * 1.2.0: per-visitor results, the peeking guard, sample ratio mismatch,
 * overlapping tests, bot filtering and the stats backfill
 */
class PerVisitorStatsIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    private array $originalSettings = [];

    protected function _before(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        foreach (['minimumTestDays', 'significanceThreshold', 'minimumDetectableEffect', 'conversionCountingMode', 'excludeBots'] as $name) {
            $this->originalSettings[$name] = $settings->$name;
        }
        $settings->minimumTestDays = 7;
        $settings->significanceThreshold = 0.95;
        $settings->minimumDetectableEffect = 0.25;
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            DailyStatsRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_test_descendants}}', ['testId' => $id])->execute();
            TestRecord::deleteAll(['id' => $id]);
            ABTestCraft::getInstance()->stats->invalidateStatsCache($id);
        }
        $this->testIds = [];
        unset($_COOKIE['_abtestcraft_vid']);

        $settings = ABTestCraft::getInstance()->getSettings();
        foreach ($this->originalSettings as $name => $value) {
            $settings->$name = $value;
        }
    }

    // ========================================
    // Recording
    // ========================================

    /**
     * Whatever the counting mode, a visitor counts once per goal type and once
     * for "any goal"; the mode only changes the raw conversions total
     *
     * @dataProvider countingModes
     */
    public function testEachVisitorCountsOncePerGoalInEveryMode(string $mode, int $expectedConversions): void
    {
        ABTestCraft::getInstance()->getSettings()->conversionCountingMode = $mode;
        $test = $this->createTest();
        $visitorId = $this->assignVisitor($test, Test::VARIANT_VARIANT);
        $_COOKIE['_abtestcraft_vid'] = $visitorId;

        foreach (['phone', 'email', 'phone', 'email'] as $type) {
            $this->assertTrue(ABTestCraft::getInstance()->tracking->recordConversion($test, $type));
        }

        $this->assertSame(1, $this->sum($test, 'convertedVisitors', null));
        $this->assertSame(1, $this->sum($test, 'convertedVisitors', 'phone'));
        $this->assertSame(1, $this->sum($test, 'convertedVisitors', 'email'));
        $this->assertSame($expectedConversions, $this->sum($test, 'conversions', null));
    }

    public static function countingModes(): array
    {
        return [
            'per goal type' => [Settings::COUNTING_PER_GOAL_TYPE, 2],
            'first only' => [Settings::COUNTING_FIRST_ONLY, 1],
            'unlimited' => [Settings::COUNTING_UNLIMITED, 4],
        ];
    }

    public function testNewVisitorsAreCountedInDailyStats(): void
    {
        $test = $this->createTest();
        ABTestCraft::getInstance()->tracking->recordNewVisitor($test, Test::VARIANT_CONTROL);
        ABTestCraft::getInstance()->tracking->recordNewVisitor($test, Test::VARIANT_CONTROL);
        ABTestCraft::getInstance()->tracking->recordNewVisitor($test, Test::VARIANT_VARIANT);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(['control' => 2, 'variant' => 1], $stats['visitors']);
    }

    // ========================================
    // Results
    // ========================================

    /**
     * 10% vs 13% of 3,000 visitors each is significant; the planned sample at
     * a 10% baseline and 25% MDE is about 2,500 per version
     */
    public function testResultIsCalledOnceSampleAndDurationAreReached(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 300, pageViews: 9000);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 390, pageViews: 6000);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame(10.0, $stats['conversionRates']['control']);
        $this->assertSame(13.0, $stats['conversionRates']['variant']);
        $this->assertTrue($stats['sampleReached']);
        $this->assertTrue($stats['durationReached']);
        $this->assertTrue($stats['verdictReady']);
        $this->assertTrue($stats['isSignificant']);
        $this->assertSame(Test::VARIANT_VARIANT, $stats['winner']);
        $this->assertSame(['reached' => true, 'daysRemaining' => 0], $stats['timeEstimate']);
        // Page views don't affect the rate: the control's extra page views
        // used to drag its "conversion rate" down
        $this->assertSame(3.0, $stats['pagesPerVisitor']['control']);
        $this->assertSame(2.0, $stats['pagesPerVisitor']['variant']);
    }

    public function testSignificanceEmailUsesVisitorNumbers(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 300);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 390);
        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $body = (new \ReflectionMethod(ABTestCraft::getInstance()->notifications, 'buildSignificanceEmailBody'))
            ->invoke(ABTestCraft::getInstance()->notifications, $test, $stats, 'Variant');

        $this->assertStringContainsString('WINNER: Variant', $body);
        $this->assertStringContainsString('Primary goal: Any goal', $body);
        $this->assertStringContainsString('Original: 10% (300/3,000)', $body);
        $this->assertStringContainsString('Variant: 13% (390/3,000)', $body);
        $this->assertStringContainsString('Relative lift: +30%', $body);
        $this->assertStringContainsString("PERFORMANCE\n", $body, 'One variant, and it won: nothing to name');
        $this->assertStringContainsString('Confidence: 99.9%', $body);
        $this->assertStringContainsString('has run for 10 days', $body);
        $this->assertStringContainsString("abtestcraft/tests/{$test->id}/results", $body);
    }

    /**
     * R16-J1-F4: on its first day the email said "has run for 0 days" and the results page "after 1 day"
     */
    public function testATestDecidedOnItsFirstDaySaysLessThanADay(): void
    {
        $test = $this->createTest(['startedAt' => '-1 hour']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 300);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 390);
        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(0, (int) $stats['daysRunning']);

        $body = (new \ReflectionMethod(ABTestCraft::getInstance()->notifications, 'buildSignificanceEmailBody'))
            ->invoke(ABTestCraft::getInstance()->notifications, $test, $stats, 'Variant');
        $this->assertStringContainsString('has run for less than a day', $body);
    }

    /**
     * Low rates are compared unrounded: 0.125% against 0.129% is +3.2%, though
     * both show as 0.13% (it was +0%, and S19's 0.12% against 0.13% was +8.33%
     * for a true +3.25%)
     */
    public function testLowRatesAreComparedUnrounded(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 100000, converted: 125);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 100000, converted: 129);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame(0.13, $stats['conversionRates']['control']);
        $this->assertSame(0.13, $stats['conversionRates']['variant']);
        $this->assertSame(3.2, $stats['improvement']);
        // A range with two decimals, not "0.1% to 0.1%"
        $interval = $stats['confidenceIntervals']['control'];
        $this->assertSame(0.1, $interval['lower']);
        $this->assertSame(0.15, $interval['upper']);
        // Planned from 0.125%, not 0.13%
        $settings = ABTestCraft::getInstance()->getSettings();
        $this->assertSame(
            \livehand\abtestcraft\helpers\Statistics::sampleSizePerGroup(0.00125, $settings->minimumDetectableEffect, $settings->significanceThreshold),
            $stats['sampleSizeNeeded']
        );
        $this->assertTrue($stats['sampleSizeFromData']);
    }

    /**
     * With no conversions in the original there's no relative change and
     * nothing to plan the sample from: the result says so instead of "+0%"
     */
    public function testAnOriginalWithNoConversions(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 0);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 25);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertNull($stats['improvement']);
        $this->assertFalse($stats['sampleSizeFromData'], 'The placeholder sample');
        $this->assertSame(StatsService::DEFAULT_SAMPLE_SIZE, $stats['sampleSizeNeeded']);
        $this->assertTrue($stats['isSignificant']);
        $this->assertSame(Test::VARIANT_VARIANT, $stats['winner']);

        $body = (new \ReflectionMethod(ABTestCraft::getInstance()->notifications, 'buildSignificanceEmailBody'))
            ->invoke(ABTestCraft::getInstance()->notifications, $test, $stats, 'Variant');
        $this->assertStringContainsString('Relative lift: not available (the original had no conversions)', $body);
        $this->assertStringContainsString('+0.83 pp', $body);
        $this->assertStringContainsString('planned sample of 1,000 visitors per version', $body);
    }

    /**
     * p = 0.05004 isn't significant at 95%, so it can't show as "95.0%"
     */
    public function testJustShortOfTheThresholdReadsAsShortOfIt(): void
    {
        $test = $this->createTest(['startedAt' => '-30 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 16090, converted: 1609);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 16090, converted: 1716);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertTrue($stats['verdictReady']);
        $this->assertFalse($stats['isSignificant']);
        $this->assertGreaterThan(0.05, $stats['pValue']);
        $this->assertGreaterThan(0.9495, $stats['confidence'], 'Would round up to 95.0');
        $this->assertSame(94.9, $stats['confidencePercent']);
    }

    public function testNoWinnerBeforeTheMinimumDuration(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 300);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 390);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertGreaterThan(0.95, $stats['confidence'], 'Shown, but provisional');
        $this->assertFalse($stats['verdictReady']);
        $this->assertFalse($stats['isSignificant']);
        $this->assertNull($stats['winner']);
        $this->assertSame(5, $stats['timeEstimate']['daysRemaining']);
    }

    /**
     * R23-JW-4: after the split was changed from 5% to 50%, the days left were worked out as if 5% still went to the
     * variant: ten times too many
     */
    public function testTheDaysLeftFollowTheSplitAsItIsNow(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 9500, converted: 950);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 500, converted: 50);
        $stats = fn() => ABTestCraft::getInstance()->stats->getTestStats($test);
        $before = $stats();
        $needed = $before['sampleSizeNeeded'] - 500;
        $this->assertSame((int) ceil($needed / 50), $before['timeEstimate']['daysRemaining'], '50 a day so far');

        ABTestCraft::getInstance()->activity->record($test, \livehand\abtestcraft\models\Activity::TYPE_SETTINGS, [
            'changes' => [['label' => 'Traffic split', 'from' => '5%', 'to' => '50%']],
        ]);
        $this->assertSame((int) ceil($needed / 500), $stats()['timeEstimate']['daysRemaining'], '500 a day from now on');
    }

    public function testNoWinnerBeforeThePlannedSample(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 500, converted: 40);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 500, converted: 80);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertGreaterThan(0.99, $stats['confidence']);
        $this->assertFalse($stats['sampleReached']);
        $this->assertFalse($stats['isSignificant']);
        $this->assertLessThan(100, $stats['progressPercent']);
        $this->assertGreaterThan(0, $stats['timeEstimate']['daysRemaining']);
    }

    /**
     * Progress shows 100% only once the planned sample is reached: 997 of 1,000 is 99%, not a rounded 100%
     * next to "Too early to call"
     */
    /**
     * When the original wins, the lift shown is the variant's (below zero), and the email says whose it is
     */
    public function testTheWinnerEmailNamesTheLiftWhenTheOriginalWins(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 390);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 300);
        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(Test::VARIANT_CONTROL, $stats['winner']);

        $body = (new \ReflectionMethod(ABTestCraft::getInstance()->notifications, 'buildSignificanceEmailBody'))
            ->invoke(ABTestCraft::getInstance()->notifications, $test, $stats, 'Original');

        $this->assertStringContainsString("PERFORMANCE (Variant against the original)\nRelative lift: -23.08%", $body);
    }

    /**
     * An ended A/B/n test reports the change of the winner recorded when it ended (the person ending it can
     * pick another variant than the best), as its results page does: on the Tests list, in the CSV export and
     * the console
     */
    public function testAnEndedTestReportsItsRecordedWinnersChange(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        [, , $thirdId] = $this->entryIds();
        TestVariants::add($test->id, $thirdId, null, 33, 'variant2');
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 300);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 390);
        $this->addStats($test, 'variant2', visitors: 3000, converted: 360);
        \craft\helpers\Db::update('{{%abtestcraft_tests}}', [
            'status' => Test::STATUS_COMPLETED, 'winnerVariant' => 'variant2',
            'endedAt' => \craft\helpers\Db::prepareDateForDb(new DateTime()),
        ], ['id' => $test->id]);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertEquals(30, $stats['improvement'], 'The best variant');
        $this->assertEquals(20, $stats['reportedImprovement'], 'The recorded winner');
    }

    public function testProgressIsRoundedDown(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        // No conversions in the original yet: the planned sample is StatsService::DEFAULT_SAMPLE_SIZE (1,000)
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 997, converted: 0);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 997, converted: 0);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame(1000, $stats['sampleSizeNeeded']);
        $this->assertFalse($stats['sampleReached']);
        $this->assertSame(99, $stats['progressPercent']);
    }

    public function testPrimaryGoalDecidesTheRate(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 1000, converted: 120);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 1000, converted: 150);
        $this->addStats($test, Test::VARIANT_CONTROL, converted: 50, goalType: Goal::TYPE_FORM);
        $this->addStats($test, Test::VARIANT_VARIANT, converted: 30, goalType: Goal::TYPE_FORM);

        $anyGoal = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame('Any goal', $anyGoal['primaryGoalLabel']);
        $this->assertSame(12.0, $anyGoal['conversionRates']['control']);
        $this->assertSame(15.0, $anyGoal['conversionRates']['variant']);

        $test->primaryGoalType = Goal::TYPE_FORM;
        $formGoal = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(5.0, $formGoal['conversionRates']['control']);
        $this->assertSame(3.0, $formGoal['conversionRates']['variant']);
        $this->assertSame(['convertedVisitors' => 30, 'rate' => 3.0, 'conversions' => 0, 'lift' => -40.0], $formGoal['goalStats']['form']['variant']);
    }

    public function testSampleRatioMismatchIsFlagged(): void
    {
        $test = $this->createTest(['startedAt' => '-3 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 600, converted: 30);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 400, converted: 20);

        $srm = ABTestCraft::getInstance()->stats->getTestStats($test)['srm'];
        $this->assertTrue($srm['detected']);
        $this->assertSame(40.0, $srm['actualVariantPercent']);
        $this->assertSame(50.0, $srm['expectedVariantPercent']);

        // The same numbers match a 40% split
        $test->getFirstVariant()->trafficShare = 40;
        $this->assertFalse(ABTestCraft::getInstance()->stats->getTestStats($test)['srm']['detected']);

        // With a few visitors, nobody has to worry yet
        foreach ([[75, 24, false], [75, 25, true]] as [$original, $variant, $isFlagged]) {
            $small = $this->createTest(['startedAt' => '-3 days']);
            $this->addStats($small, Test::VARIANT_CONTROL, visitors: $original);
            $this->addStats($small, Test::VARIANT_VARIANT, visitors: $variant);
            $srm = ABTestCraft::getInstance()->stats->getTestStats($small)['srm'];
            $this->assertLessThan(0.001, $srm['pValue']);
            $this->assertSame($isFlagged, $srm['detected']);
        }
    }

    /**
     * R57-O3-1: with pages from Cloudflare, a visitor is counted when their browser reports the page. Something stopped
     * the reports of one version for a minute. Those who reached the goal were found there, and nobody knew of the
     * others: so that version won.
     *
     * @dataProvider visitorsWhoWereMissed
     * @param array<string, array{int, int, int}> $versions Visitors, converted ones, and how many were missed at first
     * @param string|null $lacks The version whose results can't be relied on, for the visitors it lacks
     */
    public function testAWinnerHasToBeOneWithTheVisitorsNobodyCounted(
        array $versions,
        ?string $winner,
        ?string $lacks,
        bool $isSplitOff = false,
    ): void {
        $test = $this->createTest(['startedAt' => '-10 days'], count($versions) - 1);
        foreach ($versions as $version => [$visitors, $converted, $missed]) {
            $this->addStats($test, $version, visitors: $visitors, converted: $converted);
            if ($missed > 0) {
                $this->addStats($test, $version, visitors: $missed, goalType: TrackingService::MISSED);
            }
        }

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame([$winner, $lacks], [$stats['winner'], $stats['lacksVisitors']]);
        $this->assertSame($isSplitOff, $stats['srm']['detected']);
        $this->assertSame(array_map(fn(array $numbers) => $numbers[2], $versions), $stats['missedVisitors']);
        $this->assertSame($lacks === null ? null : 'missingVisitors', $stats['doubt']['reason'] ?? null);
        // It isn't a goal, and they're already among the visitors
        $this->assertArrayNotHasKey(TrackingService::MISSED, $stats['goalStats']);
        $this->assertSame(array_map(fn(array $numbers) => $numbers[0], $versions), $stats['visitors']);
        foreach ($versions as $version => [$visitors]) {
            $this->assertSame($visitors, $stats['dailyStats'][0][$version]['visitors']);
        }
    }

    /** @return array<string, array<mixed>> */
    public static function visitorsWhoWereMissed(): array
    {
        return [
            // 180 came to each after the first 150. Of the variant's, 126 reached the goal
            'the variant lacks 54' => [
                ['control' => [330, 201, 0], 'variant' => [276, 201, 126]], 'variant', 'variant', true,
            ],
            'the variant lacks 30, which alone could be chance' => [
                ['control' => [400, 200, 0], 'variant' => [370, 215, 30]], 'variant', 'variant',
            ],
            'the original lacks them' => [
                ['control' => [370, 215, 30], 'variant' => [400, 200, 0]], 'control', 'control',
            ],
            'one of two variants lacks them' => [
                ['control' => [400, 200, 0], 'variant' => [400, 208, 0], 'variant2' => [350, 215, 50]],
                'variant2', 'variant2', true,
            ],
            'the one that wins has fewer visitors, but none of them were missed' => [
                ['control' => [2900, 335, 0], 'variant' => [3000, 290, 60]], 'control', null,
            ],
            'nobody was missed' => [['control' => [400, 200, 0], 'variant' => [370, 215, 0]], 'variant', null],
            'as many in each version, as with a blocker' => [
                ['control' => [400, 200, 14], 'variant' => [370, 215, 16]], 'variant', null,
            ],
            'it wins with them, too' => [
                ['control' => [3000, 300, 0], 'variant' => [2970, 390, 20]], 'variant', null,
            ],
            'the one that loses lacks them' => [
                ['control' => [400, 200, 0], 'variant' => [370, 150, 30]], 'control', null,
            ],
            'there\'s no winner' => [['control' => [3000, 300, 0], 'variant' => [2946, 312, 126]], null, null],
            // R58-C3-2: how many the split says is chance, too. With 400 in each this would be 98.7% sure, but the
            // variant's 235 against the original's 200 are only 90.7%
            'it seems to win with them, too' => [
                ['control' => [400, 200, 0], 'variant' => [370, 235, 30]], 'variant', 'variant',
            ],
            'it wins with them, too, though half of all convert' => [
                ['control' => [400, 200, 0], 'variant' => [370, 262, 30]], 'variant', null,
            ],
            'as uneven as chance can make them' => [
                ['control' => [400, 200, 5], 'variant' => [370, 215, 12]], 'variant', null,
            ],
            'just more uneven than that' => [
                ['control' => [400, 200, 4], 'variant' => [370, 215, 12]], 'variant', 'variant',
            ],
            'the winner lacks fewer than the other variant' => [
                ['control' => [400, 200, 0], 'variant' => [375, 238, 25], 'variant2' => [370, 205, 30]],
                'variant', 'variant2',
            ],
            'too few visitors for a winner, and the split is off' => [
                ['control' => [60, 30, 0], 'variant' => [50, 40, 40]], null, 'variant', true,
            ],
        ];
    }

    /**
     * R58-C3-2: results are looked at again and again, and this check asked for 95% each time. Identical versions got a
     * winner without any doubt in up to 22% of tests, instead of 5%.
     *
     * @dataProvider looksWithVisitorsWhoWereMissed
     * @param array<array{array{int, int, int}, array{int, int, int}, string|null, string|null}> $looks What there was of
     *     the original and the variant (visitors, converted ones, how many were missed at first), the winner then, and
     *     the version that lacks visitors
     */
    public function testAWinnerHasToBeOneWithTheVisitorsNobodyCountedAtEachLook(array $looks): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        foreach ($looks as $number => [$control, $variant, $winner, $lacks]) {
            $this->setStats($test, [$control[0], $control[1]], [$variant[0], $variant[1]]);
            $this->setStats($test, [$control[2], 0], [$variant[2], 0], TrackingService::MISSED);
            foreach ([$stats->getSummaryStats($test), $stats->getBatchTestStats([$test])[$test->id]] as $result) {
                $this->assertSame([$winner, $lacks], [$result['winner'], $result['lacksVisitors']], "Look $number");
            }
        }
        // Once ended it stays as it was
        $last = $result;
        ABTestCraft::getInstance()->tests->completeTest($test, $last['winner'], false);
        $ended = $stats->getSummaryStats(ABTestCraft::getInstance()->tests->getTestById($test->id));
        $this->assertSame([$winner, $lacks], [$ended['winner'], $ended['lacksVisitors']]);
    }

    /** @return array<string, array<mixed>> */
    public static function looksWithVisitorsWhoWereMissed(): array
    {
        return [
            // 98.4% at the first look, and 93.5% with them. Later 97.5%: a first look would take that, a later one doesn't
            'not sure enough with them at the first look' => [[
                [[3000, 300, 0], [2900, 347, 20], 'variant', 'variant'],
                [[6000, 600, 0], [5900, 680, 40], 'variant', 'variant'],
                // 99.98% with them
                [[6000, 600, 0], [5900, 735, 40], 'variant', null],
                // That stays, as a winner does
                [[6000, 600, 0], [5900, 690, 40], 'variant', null],
            ]],
            'called before anybody was missed' => [[
                [[3000, 300, 0], [3000, 357, 0], 'variant', null],
                // 93.2% with them: it's called already
                [[6000, 600, 0], [5900, 665, 40], 'variant', null],
                // 74.4%: too little to stay
                [[6000, 600, 0], [5900, 640, 40], 'variant', 'variant'],
            ]],
            'looked at before anybody was missed' => [[
                [[3000, 300, 0], [3000, 320, 0], null, null],
                // 99.91%, and 99.4% with them. The first look is over, so that's too little
                [[6000, 600, 0], [5880, 700, 60], 'variant', 'variant'],
            ]],
            'seen before the planned sample, which is no look' => [[
                [[300, 30, 0], [290, 40, 10], null, null],
                // 98.8% with them: enough at the first look only
                [[3000, 300, 0], [2950, 365, 20], 'variant', null],
            ]],
            // It was only called because it lacked visitors, and a winner stays one while it's 80% sure. Here it's 89.9%
            'the other version came to lack as many' => [[
                [[3000, 300, 0], [2900, 347, 20], 'variant', 'variant'],
                [[5900, 600, 20], [5900, 655, 20], 'variant', 'variant'],
                [[8900, 900, 30], [8900, 975, 22], 'variant', 'variant'],
                // 99.97%
                [[8900, 900, 30], [8900, 1060, 30], 'variant', null],
            ]],
            // (That the split is off isn't put down to them)
            'the other version came to lack as many, and lost some in another way' => [[
                [[3000, 300, 0], [2900, 347, 20], 'variant', 'variant'],
                [[6000, 600, 20], [5500, 560, 20], null, null],
            ]],
            // ... and if that's the one that was missed more often, it's still the winner that seems too good
            'the other version came to lack more' => [[
                [[3000, 300, 0], [2900, 347, 20], 'variant', 'variant'],
                [[5900, 600, 26], [5900, 655, 20], 'variant', 'variant'],
            ]],
            'it was called before, and both lack some by now' => [[
                [[3000, 300, 0], [3000, 357, 0], 'variant', null],
                [[6000, 600, 0], [5900, 665, 40], 'variant', null],
                [[11900, 1200, 40], [11900, 1290, 40], 'variant', null],
            ]],
            // What the first look saw counts, also if nothing could be said then
            'the split was off at the first look' => [[
                [[6000, 600, 0], [5500, 669, 80], 'variant', 'variant'],
                [[15000, 1500, 0], [14750, 1640, 120], 'variant', 'variant'],
            ]],
        ];
    }

    /** Who was missed before the split was changed is still missing */
    public function testAWinnerInDoubtStaysSoWhenTheSplitIsChanged(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['startedAt' => '-10 days']);
        $result = function () use ($plugin, $test): array {
            $stats = $plugin->stats->getSummaryStats($test);

            return [$stats['winner'], $stats['lacksVisitors'], $stats['doubt']['reason'] ?? null];
        };
        $this->setStats($test, [370, 298], [400, 346]);
        $this->setStats($test, [30, 0], [0, 0], TrackingService::MISSED);
        $this->assertSame([Test::VARIANT_VARIANT, Test::VARIANT_CONTROL, 'missingVisitors'], $result());

        $onDay = ['date' => SiteTime::date(new DateTime('-5 days'))];
        Db::update('{{%abtestcraft_daily_stats}}', $onDay, ['testId' => $test->id]);
        $this->changeSplit($test, 60, '-4 days');
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 80, converted: 64);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 120, converted: 103);
        $this->assertSame([Test::VARIANT_VARIANT, Test::VARIANT_CONTROL, 'missingVisitors'], $result());
    }

    /**
     * Once the split was changed, only the days since were filled up with the visitors who were never counted. A
     * version that had lacked them before was named the winner without any doubt.
     *
     * @dataProvider testsWhoseSplitWasChanged
     * @param array<string, array{array{int, int, int}, array{int, int, int}}> $days The original and the variant
     *     (visitors, converted ones, how many were missed at first) before the change, that day, and since
     */
    public function testWhoWasNeverCountedBeforeTheSplitWasChangedIsStillMissing(
        int $before,
        int $since,
        array $days,
        ?string $lacks,
    ): void {
        $test = $this->createTest(['startedAt' => '-14 days']);
        $test->getFirstVariant()->trafficShare = $before;
        $this->changeSplit($test, $since, '-6 days');
        foreach ($days as $day => $versions) {
            foreach ([Test::VARIANT_CONTROL, Test::VARIANT_VARIANT] as $i => $version) {
                [$visitors, $converted, $missed] = $versions[$i];
                $this->addStats($test, $version, visitors: $visitors, converted: $converted, on: $day);
                $this->addStats($test, $version, visitors: $missed, goalType: TrackingService::MISSED, on: $day);
            }
        }

        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

        $this->assertSame([Test::VARIANT_VARIANT, $lacks], [$stats['winner'], $stats['lacksVisitors']]);
        $this->assertSame($lacks === null ? null : 'missingVisitors', $stats['doubt']['reason'] ?? null);
    }

    /** @return array<string, array<mixed>> */
    public static function testsWhoseSplitWasChanged(): array
    {
        return [
            // 400 of the variant's 2,000. (More of the original's were missed, but it has three times as many visitors)
            'some were missing before' => [25, 50, [
                '-10 days' => [[6000, 600, 90], [1600, 200, 80]],
                '-2 days' => [[3000, 300, 30], [3000, 330, 30]],
            ], Test::VARIANT_VARIANT],
            // A blocker's in each version are as uneven as the split was. (By the one of now they'd be 130 to 70)
            'nobody was' => [25, 50, [
                '-10 days' => [[6000, 600, 90], [2000, 200, 30]],
                '-2 days' => [[3000, 300, 40], [3000, 360, 40]],
            ], null],
            // At noon, so each should have as many that day. 400 are missing
            'some were missing on the day it was changed' => [25, 75, [
                '-10 days' => [[4500, 450, 45], [1500, 150, 15]],
                '-6 days' => [[1000, 100, 10], [600, 95, 100]],
                '-2 days' => [[1000, 100, 10], [3000, 330, 30]],
            ], Test::VARIANT_VARIANT],
            'forty were missing before, and it wins with them, too' => [25, 75, [
                '-10 days' => [[4500, 450, 45], [1460, 160, 55]],
                '-6 days' => [[1000, 100, 10], [1000, 120, 10]],
                '-2 days' => [[1000, 100, 10], [3000, 390, 30]],
            ], null],
        ];
    }

    /**
     * A split that was off before it was changed (a page cache, say) was forgotten with the change, though the results
     * still have those days: one in doubt had a winner then
     *
     * @dataProvider splitsThatWereChanged
     * @param array<string, array{array{int, int}, array{int, int}}> $days The original and the variant (visitors,
     *     converted ones) before the change, that day, and since
     * @param string|null $split What's said of it
     */
    public function testEachDayIsComparedWithTheSplitItHad(int $before, int $since, array $days, ?string $split): void
    {
        $test = $this->createTest(['startedAt' => '-14 days']);
        $test->getFirstVariant()->trafficShare = $before;
        $this->changeSplit($test, $since, '-6 days');
        foreach ($days as $day => [$original, $variant]) {
            $this->addStats($test, Test::VARIANT_CONTROL, $original[0], $original[1], on: $day);
            $this->addStats($test, Test::VARIANT_VARIANT, $variant[0], $variant[1], on: $day);
        }

        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

        $this->assertSame(Test::VARIANT_VARIANT, $stats['winner']);
        $this->assertSame($split !== null, $stats['srm']['detected']);
        $this->assertSame($split === null ? null : 'split', $stats['doubt']['reason'] ?? null);
        $this->assertStringContainsString((string) $split, $stats['doubt']['text'] ?? '');
    }

    /** @return array<string, array<mixed>> */
    public static function splitsThatWereChanged(): array
    {
        return [
            'it was off before' => [50, 75, [
                '-10 days' => [[3000, 300], [2500, 330]],
                '-2 days' => [[1000, 100], [3000, 390]],
            ], 'the split is Original 42.1%, Variant 57.9%, but by the traffic split of each day it should be Original '
                . '39.5%, Variant 60.5%.'],
            'it was off before, as it is meant to be now' => [50, 40, [
                '-10 days' => [[3600, 360], [2400, 330]],
                '-2 days' => [[1800, 180], [1200, 165]],
            ], 'the split is Original 60%, Variant 40%, but by the traffic split of each day it should be Original '
                . '53.3%, Variant 46.7%.'],
            'it never was' => [50, 75, [
                '-10 days' => [[3000, 300], [3000, 390]],
                '-2 days' => [[1000, 100], [3000, 390]],
            ], null],
            'it was off long ago, and many have come since' => [50, 75, [
                '-10 days' => [[700, 70], [560, 73]],
                '-2 days' => [[5000, 500], [15000, 1950]],
            ], null],
            // By the clock, 62.5% were to get the variant that day. Nobody knows how many came before noon
            'most came in the morning of the day it was changed' => [50, 75, [
                '-10 days' => [[3000, 300], [3000, 390]],
                '-6 days' => [[2700, 270], [3300, 429]],
                '-2 days' => [[1000, 100], [3000, 390]],
            ], null],
        ];
    }

    /** A variant that the guardrail switched off is out of it, and so are those of its visitors who were missed */
    public function testWhoeverWasMissedInASwitchedOffVariantDoesntMatter(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['startedAt' => '-10 days'], 2);
        $this->setStats($test, [400, 200], [400, 240]);
        $this->addStats($test, 'variant2', visitors: 300, converted: 150);
        $this->addStats($test, 'variant2', visitors: 60, goalType: TrackingService::MISSED);
        $before = $plugin->stats->getSummaryStats($test);
        $this->assertSame([Test::VARIANT_VARIANT, 'variant2'], [$before['winner'], $before['lacksVisitors']]);
        $off = ['disabledAt' => Db::prepareDateForDb(new DateTime())];
        Db::update('{{%abtestcraft_variants}}', $off, ['testId' => $test->id, 'key' => 'variant2']);
        $plugin->variants->forget((int) $test->id);
        $test = $plugin->tests->getTestById((int) $test->id);

        $stats = $plugin->stats->getSummaryStats($test);
        $this->assertSame([Test::VARIANT_VARIANT, null], [$stats['winner'], $stats['lacksVisitors']]);

        // Nor once the others get another share
        $onDay = ['date' => SiteTime::date(new DateTime('-6 days'))];
        Db::update('{{%abtestcraft_daily_stats}}', $onDay, ['testId' => $test->id]);
        $this->changeSplit($test, 40, '-4 days');
        $stats = $plugin->stats->getSummaryStats($test);
        $this->assertSame([Test::VARIANT_VARIANT, null], [$stats['winner'], $stats['lacksVisitors']]);
        $this->assertSame([false, 50.7], [$stats['srm']['detected'], $stats['srm']['expected']['control']]);
    }

    /** It's judged once then, at the threshold itself, with the visitors nobody counted as well */
    public function testATestThatEndedUnseenIsJudgedOnceWithTheVisitorsNobodyCounted(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days', 'status' => Test::STATUS_COMPLETED]);
        // 95.4% with them, and 93.5%
        foreach ([[[2950, 351, 20], null], [[2900, 347, 20], 'variant']] as [$variant, $lacks]) {
            $this->setStats($test, [3000, 300], [$variant[0], $variant[1]]);
            $this->setStats($test, [0, 0], [$variant[2], 0], TrackingService::MISSED);
            $result = $stats->getSummaryStats($test);
            $this->assertSame([Test::VARIANT_VARIANT, $lacks], [$result['winner'], $result['lacksVisitors']]);
        }
        $this->assertNull(ABTestCraft::getInstance()->state->get('winnerLooks.' . $test->id), 'Nothing to remember');
    }

    /**
     * The same for the guardrail: a variant seems to do worse than an original that lacks those who didn't convert
     *
     * @dataProvider variantsThatSeemToDoWorse
     */
    public function testTheGuardrailWaitsIfTheOriginalLacksVisitors(int $original, int $variant, bool $isWorse): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $test->guardrail = ['enabled' => true, 'drop' => 10] + Test::GUARDRAIL_DEFAULTS;
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 1600, converted: $original);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 1800, converted: $variant);
        $triggers = fn(): bool => ABTestCraft::getInstance()->stats->getSummaryStats($test)['guardrail']['shouldTrigger'];
        $this->assertTrue($triggers(), 'It does worse');

        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 300, goalType: TrackingService::MISSED);
        $this->assertSame($isWorse, $triggers(), 'With the 200 more that the original should have');

        // (It goes by what's so now, unlike a winner)
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 300, goalType: TrackingService::MISSED);
        $this->assertTrue($triggers(), 'The variant came to lack as many');
    }

    /** @return array<string, array{int, int, bool}> Converted ones of both, and whether it does worse all the same */
    public static function variantsThatSeemToDoWorse(): array
    {
        return [
            'almost as well as an original with all its visitors' => [960, 900, false],
            // R58-C3-2: far less likely if 1,800 had been counted there, but that's only what the split says
            '15% worse, which the split\'s own chance can make' => [1000, 850, false],
            '16% worse' => [1000, 840, true],
        ];
    }

    /**
     * R19-N1: results are looked at again and again once the sample is reached, so after the first look it takes far
     * more to call a winner
     */
    public function testALaterLookNeedsFarMoreThanTheFirst(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->assertSame([96.0, false], $this->needed($stats->getSummaryStats($test)), 'Before the sample');
        $this->setStats($test, [3000, 300], [3000, 347]);

        // 94.9%: no winner at the first look, nor at 99.2% later
        $first = $stats->getSummaryStats($test);
        $this->assertSame([true, null, 96.0], [$first['verdictReady'], $first['winner'], $first['neededPercent']]);
        $this->setStats($test, [6000, 600], [6000, 690]);
        $later = $stats->getSummaryStats($test);
        $this->assertSame([null, 99.2, 99.9], [$later['winner'], $later['confidencePercent'], $later['neededPercent']]);
        $this->assertTrue($later['isNearMiss']);
        $this->assertNull($later['winnerCalledAt']);

        // 99.92% is
        $this->setStats($test, [6000, 600], [6000, 715]);
        $batch = $stats->getBatchTestStats([$test])[$test->id];
        $this->assertSame([Test::VARIANT_VARIANT, 99.9], [$batch['winner'], $batch['winnerCalledPercent']]);
        $this->assertFalse($batch['isNearMiss']);

        // And stays so when a little less sure, saying when it was called
        $this->setStats($test, [6000, 600], [6000, 665]);
        foreach ([$stats->getTestStats($test), $stats->getSummaryStats($test)] as $after) {
            $this->assertSame([Test::VARIANT_VARIANT, 99.9], [$after['winner'], $after['winnerCalledPercent']]);
            $this->assertSame([94.6, true], [$after['confidencePercent'], $after['winnerFaded']]);
        }
        // Until it has faded
        $this->setStats($test, [6000, 600], [6000, 640]);
        $this->assertNull($stats->getSummaryStats($test)['winner']);
    }

    public function testAWinnerCalledAtThePlannedSampleStays(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->setStats($test, [3000, 300], [3000, 353]);
        $this->assertSame(Test::VARIANT_VARIANT, $stats->getBatchTestStats([$test])[$test->id]['winner'], '97.1%');
        $this->setStats($test, [3000, 300], [3000, 350]);
        $this->assertSame(Test::VARIANT_VARIANT, $stats->getSummaryStats($test)['winner'], '96.2%');

        // Ended: the same verdict
        ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT, false);
        $ended = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $after = $stats->getTestStats($ended);
        $this->assertSame([Test::VARIANT_VARIANT, 97.1], [$after['winner'], $after['winnerCalledPercent']]);
    }

    public function testJudgingOnAnotherGoalStartsAfresh(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->setStats($test, [3000, 300], [3000, 347]);
        $this->setStats($test, [3000, 300], [3000, 353], Goal::TYPE_FORM);
        $this->assertNull($stats->getSummaryStats($test)['winner']);

        $test->primaryGoalType = Goal::TYPE_FORM;
        $this->assertSame(Test::VARIANT_VARIANT, $stats->getSummaryStats($test)['winner']);
    }

    /** R20-W4, R6: looking at another goal and coming back isn't a new first look, nor are the old looks lost */
    public function testGoingBackToAGoalKeepsWhatWasSeen(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->setStats($test, [3000, 300], [3000, 320]);
        $this->setStats($test, [3000, 300], [3000, 320], Goal::TYPE_FORM);
        $this->assertNull($stats->getSummaryStats($test)['winner']);
        $test->primaryGoalType = Goal::TYPE_FORM;
        $this->assertNull($stats->getSummaryStats($test)['winner']);

        // 97.1%: enough at the first look only
        $test->primaryGoalType = null;
        $this->setStats($test, [3000, 300], [3000, 353]);
        $this->setStats($test, [3000, 300], [3000, 353], Goal::TYPE_FORM);
        $back = $stats->getSummaryStats($test);
        $this->assertSame([null, 99.9], [$back['winner'], $back['neededPercent']]);
        $test->primaryGoalType = Goal::TYPE_FORM;
        $this->assertNull($stats->getSummaryStats($test)['winner']);
    }

    /**
     * R20-W1: a goal nobody had completed was judged at once ("no significant difference", 0 against 0), and the test's
     * first look, where a winner needs 96%, was gone
     */
    public function testNothingIsJudgedWhileTheOriginalHasNoConversions(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        foreach ([[[1500, 0], [1500, 0]], [[3000, 0], [3000, 9]]] as $numbers) {
            $this->setStats($test, ...$numbers);
            $waiting = $stats->getSummaryStats($test);
            $this->assertSame([true, false, false, 99, null], [
                $waiting['waitingForBaseline'], $waiting['verdictReady'], $waiting['sampleReached'],
                $waiting['progressPercent'], $waiting['timeEstimate'] ?? null,
            ]);
        }
        // Conversions came after all: this is the first look
        $this->setStats($test, [3000, 300], [3000, 353]);
        $first = $stats->getSummaryStats($test);
        $this->assertSame([false, Test::VARIANT_VARIANT], [$first['waitingForBaseline'], $first['winner']]);

        // Ten expected of the original: having none is a result (a form only the variant has, say)
        $only = $this->createTest(['startedAt' => '-10 days']);
        $this->setStats($only, [3000, 0], [3000, 10]);
        $result = $stats->getSummaryStats($only);
        $this->assertSame([false, true], [$result['waitingForBaseline'], $result['verdictReady']]);
        $this->assertSame(Test::VARIANT_VARIANT, $result['winner']);
    }

    /** R20-W3, W5: what a called winner leaves when the numbers move */
    public function testAWinnerStaysAResultWhenThePlannedSampleMovesAndIsToldWhenItFades(): void
    {
        $stats = ABTestCraft::getInstance()->stats;
        $test = $this->createTest(['startedAt' => '-10 days']);
        $needed = (int) (new \ReflectionMethod($stats, 'calculateSampleSizeNeeded'))->invoke($stats, 0.1);
        $visitors = (int) ceil($needed / 100) * 100;
        $this->setStats($test, [$visitors, $visitors / 10], [$visitors, $visitors / 8]);
        $called = $stats->getSummaryStats($test);
        $this->assertSame([true, Test::VARIANT_VARIANT], [$called['verdictReady'], $called['winner']]);
        $this->assertNull($called['pastWinner']);

        // The original converts less, so the plan is for more visitors than there are: it was "Too early to call"
        $less = [[$visitors, (int) ($visitors * 0.09)], [$visitors, (int) ($visitors * 0.113)]];
        $this->setStats($test, ...$less);
        $after = $stats->getTestStats($test);
        $this->assertSame([true, true, true, Test::VARIANT_VARIANT, 100], [
            $after['verdictReady'], $after['sampleReached'], $after['visitorsReached'], $after['winner'],
            $after['progressPercent'],
        ]);

        // Faded too far: said so, with when it was called and how sure it was
        $this->setStats($test, [6000, 600], [6000, 610]);
        $faded = $stats->getSummaryStats($test);
        $this->assertNull($faded['winner']);
        $this->assertSame(
            [Test::VARIANT_VARIANT, $called['confidencePercent']],
            [$faded['pastWinner']['variant'], $faded['pastWinner']['percent']]
        );
        $this->assertInstanceOf(DateTime::class, $faded['pastWinner']['at']);

        // A test that never had a winner can still be waiting for its sample
        $other = $this->createTest(['startedAt' => '-10 days']);
        $this->setStats($other, ...$less);
        $this->assertFalse($stats->getSummaryStats($other)['verdictReady']);
    }

    /** R20-R3: with every variant switched off there was "a first look" at nothing */
    public function testATestWithEveryVariantSwitchedOffIsntJudged(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->setStats($test, [3000, 300], [3000, 353]);
        $this->setStats($test, [30, 0], [0, 0], TrackingService::MISSED);
        $switch = function (?string $at) use ($plugin, $test): Test {
            Db::update('{{%abtestcraft_variants}}', ['disabledAt' => $at], ['testId' => $test->id]);
            $plugin->variants->forget((int) $test->id);

            return $plugin->tests->getTestById((int) $test->id);
        };
        $plugin->stats->getSummaryStats($switch(Db::prepareDateForDb(new DateTime())));
        $this->assertNull($plugin->state->get('winnerLooks.' . $test->id));
        $this->assertSame(Test::VARIANT_VARIANT, $plugin->stats->getSummaryStats($switch(null))['winner']);
    }

    /** Ended before 1.10.0, or never looked at while it ran: its numbers are final, so it's judged once, at 95% */
    public function testAnEndedTestKeepsTheVerdictItHad(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days', 'status' => Test::STATUS_COMPLETED]);
        $this->setStats($test, [3000, 300], [3000, 349]);

        foreach (range(1, 3) as $look) {
            $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);
            $this->assertSame([Test::VARIANT_VARIANT, 95.0], [$stats['winner'], $stats['neededPercent']], "Look {$look}");
            $this->assertNull($stats['winnerCalledAt']);
            $this->assertTrue($stats['isJudgedOnce']);
        }
        $this->assertNull(ABTestCraft::getInstance()->state->get('winnerLooks.' . $test->id), 'Nothing to remember');
    }

    /**
     * R19-N1 with the results' own code: identical versions, looked at from the planned sample to about four times it
     */
    public function testIdenticalVersionsRarelyGetAWinnerHoweverOftenTheyAreLookedAt(): void
    {
        $build = new \ReflectionMethod(\livehand\abtestcraft\services\StatsService::class, 'buildStats');
        $test = $this->createTest(['startedAt' => '-30 days']);
        mt_srand(19);
        $runs = 300;
        $winners = 0;
        for ($run = 0; $run < $runs; $run++) {
            ABTestCraft::getInstance()->state->delete('winnerLooks.' . $test->id);
            $visitors = 2400;
            $converted = ['control' => self::binomial($visitors), 'variant' => self::binomial($visitors)];
            for ($look = 0; $look < 24; $look++) {
                $totals = [];
                foreach ($converted as $version => $count) {
                    $totals[$version] = ['*' => ['impressions' => 0, 'conversions' => 0, 'visitors' => $visitors, 'convertedVisitors' => $count]];
                }
                if ($build->invoke(ABTestCraft::getInstance()->stats, $test, $totals)['winner'] !== null) {
                    $winners++;
                    break;
                }
                $visitors += 300;
                $converted = array_map(fn(int $count) => $count + self::binomial(300), $converted);
            }
        }
        $this->assertLessThan(0.08, $winners / $runs, "{$winners} of {$runs}");
    }

    /** Conversions of this many visitors at 10% */
    private static function binomial(int $visitors): int
    {
        $converted = 0;
        for ($i = 0; $i < $visitors; $i++) {
            $converted += (int) (mt_rand(1, 10) === 1);
        }

        return $converted;
    }

    /** @return array{float, bool} */
    private function needed(array $stats): array
    {
        return [$stats['neededPercent'], $stats['needsOver999']];
    }

    /**
     * The test's numbers so far, in place of what it had
     *
     * @param array{int, int} $control Visitors and converted
     * @param array{int, int} $variant
     */
    private function setStats(Test $test, array $control, array $variant, ?string $goalType = null): void
    {
        DailyStatsRecord::deleteAll(['testId' => $test->id, 'goalType' => $goalType]);
        $this->addStats($test, Test::VARIANT_CONTROL, $control[0], $control[1], goalType: $goalType);
        $this->addStats($test, Test::VARIANT_VARIANT, $variant[0], $variant[1], goalType: $goalType);
    }

    /**
     * An ended test's numbers no longer change: its results are worked out once, from ten minutes after its end (until
     * then a visit or a conversion can still be on its way). The Tests list worked them out again on every view.
     */
    public function testAnEndedTestsResultsAreKept(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['startedAt' => '-30 days']);
        $this->setStats($test, [3000, 300], [3000, 390]);
        $end = function (string $at) use ($plugin, $test): Test {
            TestRecord::updateAll([
                'status' => Test::STATUS_COMPLETED,
                'endedAt' => Db::prepareDateForDb(new DateTime($at)),
                'winnerVariant' => Test::VARIANT_VARIANT,
            ], ['id' => $test->id]);

            return $plugin->tests->getTestById((int) $test->id);
        };
        $visitors = fn(Test $test): array => [
            $plugin->stats->getBatchTestStats([$test])[$test->id]['totalVisitors'],
            $plugin->stats->getTestStats($test)['totalVisitors'],
        ];

        $justNow = $end('-5 minutes');
        $this->assertSame([6000, 6000], $visitors($justNow));
        $this->setStats($test, [3001, 300], [3000, 390]);
        $this->assertSame([6001, 6001], $visitors($justNow));

        $ended = $end('-20 minutes');
        $first = $plugin->stats->getBatchTestStats([$ended]);
        $this->assertSame([6001, 6001], $visitors($ended));
        $this->setStats($test, [4000, 400], [4000, 520]);
        $this->assertSame([6001, 6001], $visitors($ended));
        $this->assertEquals($first, $plugin->stats->getBatchTestStats([$ended]), 'As it was worked out');

        // Judged by another setting, it's worked out again. And when it's asked for
        $plugin->getSettings()->significanceThreshold = 0.9;
        $this->assertSame([8000, 8000], $visitors($ended));
        $this->setStats($test, [5000, 500], [5000, 650]);
        $this->assertSame([8000, 8000], $visitors($ended));
        $plugin->stats->invalidateStatsCache((int) $test->id);
        $this->assertSame([10000, 10000], $visitors($ended));
    }

    public function testBatchStatsMatchSingleTestStats(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 3000, converted: 300);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 3000, converted: 390);

        // (the first look at the planned sample is judged less strictly than the later ones)
        ABTestCraft::getInstance()->stats->getSummaryStats($test);
        $batch = ABTestCraft::getInstance()->stats->getBatchTestStats([$test])[$test->id];
        $single = ABTestCraft::getInstance()->stats->getTestStats($test);
        // Only on the results page: the per-day and per-group breakdowns
        unset($single['dailyStats'], $single['breakdown'], $single['breakdownSince']);

        $this->assertEquals($single['winnerCalledAt'], $batch['winnerCalledAt']);
        unset($single['winnerCalledAt'], $batch['winnerCalledAt']);
        $this->assertSame($single, $batch);
        $this->assertSame(100, $batch['progressPercent'], 'The index page used to show 0%');
    }

    // ========================================
    // Overlapping tests
    // ========================================

    public function testTwoRunningTestsCantShareAPage(): void
    {
        $running = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $second = $this->createTest(['status' => Test::STATUS_DRAFT, 'controlEntryId' => $running->controlEntryId]);
        $goal = new GoalRecord();
        $goal->testId = $second->id;
        $goal->goalType = Goal::TYPE_PHONE;
        $goal->isEnabled = true;
        $goal->save(false);

        $overlap = ABTestCraft::getInstance()->tests->getOverlappingRunningTest($second);
        $this->assertSame($running->id, $overlap?->id);
        $this->assertStringContainsString('already part of the running test', (string) ABTestCraft::getInstance()->tests->startTest($second));

        // Fine once the first test is paused
        ABTestCraft::getInstance()->tests->pauseTest($running);
        $this->assertNull(ABTestCraft::getInstance()->tests->getOverlappingRunningTest($second));
    }

    public function testAPageInsideARunningTestIsAnOverlap(): void
    {
        $running = $this->createTest(['status' => Test::STATUS_RUNNING]);
        [, , $childId] = $this->entryIds();
        Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_test_descendants}}', [
            'testId' => $running->id,
            'controlEntryId' => $running->controlEntryId,
            'descendantEntryId' => $childId,
            'variantAncestorId' => $running->getFirstVariant()->entryId,
            'depth' => 1,
            'siteId' => $running->siteId,
            'dateCreated' => Db::prepareDateForDb(new DateTime()),
            'dateUpdated' => Db::prepareDateForDb(new DateTime()),
            'uid' => StringHelper::UUID(),
        ])->execute();

        $child = $this->createTest(['status' => Test::STATUS_DRAFT, 'controlEntryId' => $childId]);
        $this->assertSame($running->id, ABTestCraft::getInstance()->tests->getOverlappingRunningTest($child)?->id);
    }

    // ========================================
    // Bots
    // ========================================

    public function testBotDetection(): void
    {
        $filter = ABTestCraft::getInstance()->visitorFilter;
        $bots = [
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
            'Mozilla/5.0 (compatible; GPTBot/1.0; +https://openai.com/gptbot)',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0 Safari/537.36',
            'curl/8.4.0',
            'python-requests/2.31.0',
            'Pingdom.com_bot_version_1.4_(http://www.pingdom.com/)',
            'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)',
            'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)',
            'Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07)',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 '
                . 'Google-Read-Aloud',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/49.0.2623.75 Safari/537.36 '
                . 'Google Favicon',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 '
                . 'Safari/537.36 SiteImprove.com',
            'ELB-HealthChecker/2.0',
            'GoogleHC/1.0',
            'Edge Health Probe',
            'Load Balancer Agent',
            'Envoy/HC',
            'kube-probe/1.30',
            '',
        ];
        foreach ($bots as $userAgent) {
            $this->assertTrue($filter->isBot($userAgent), "Bot: {$userAgent}");
        }

        $browsers = [
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_1) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/440.0]',
            'Mozilla/5.0 (Linux; Android 11; CUBOT X50) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/119.0 Mobile Safari/537.36',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [Pinterest/iOS]',
            // Search engines' own browsers and apps
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 '
                . 'Mobile/15E148 DuckDuckGo/7 Safari/605.1.15',
            'Mozilla/5.0 (Linux; Android 14; K) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 '
                . 'Mobile DuckDuckGo/5 Safari/537.36',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 '
                . 'baiduboxapp/13.62.0.10 (Baidu; P2 17.5)',
            'Mozilla/5.0 (Linux; Android 12; V2134A) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/86.0.4240.99 '
                . 'SogouMobileBrowser/5.38.6 Mobile Safari/537.36',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 '
                . 'YaBrowser/24.12.0.0 Safari/537.36',
        ];
        foreach ($browsers as $userAgent) {
            $this->assertFalse($filter->isBot($userAgent), "Browser: {$userAgent}");
        }

        ABTestCraft::getInstance()->getSettings()->excludeBots = false;
        $this->assertFalse($filter->isBot('curl/8.4.0'), 'Off when the setting is off');
    }

    // ========================================
    // Backfill
    // ========================================

    /**
     * The migration rebuilds visitor counts from the visitor records, and
     * fills in missing goal slots (first-only and unlimited modes didn't
     * record every goal type before 1.2.0)
     */
    public function testBackfillFromVisitorRecords(): void
    {
        $test = $this->createTest();
        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new DateTime());

        $insertVisitor = function (string $variant, ?string $conversionType) use ($test, $db, $now): string {
            $visitorId = StringHelper::UUID();
            $db->createCommand()->insert('{{%abtestcraft_visitors}}', [
                'testId' => $test->id,
                'visitorId' => $visitorId,
                'variant' => $variant,
                'converted' => $conversionType !== null,
                'conversionType' => $conversionType,
                'dateConverted' => $conversionType !== null ? $now : null,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
            return $visitorId;
        };

        $insertVisitor(Test::VARIANT_CONTROL, null);
        $insertVisitor(Test::VARIANT_CONTROL, 'phone'); // no slots at all (unlimited mode)
        $perType = $insertVisitor(Test::VARIANT_VARIANT, 'email'); // per goal type: no '*' slot
        foreach (['phone', 'email'] as $type) {
            $db->createCommand()->insert('{{%abtestcraft_visitor_goals}}', [
                'testId' => $test->id,
                'visitorId' => $perType,
                'goalType' => $type,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        $migration = new m261126_000001_per_visitor_stats();
        foreach (['utc' => 'UTC', 'siteZone' => Craft::$app->getTimeZone()] as $property => $zone) {
            $reflection = new \ReflectionProperty($migration, $property);
            $reflection->setValue($migration, new \DateTimeZone($zone));
        }
        (new \ReflectionMethod($migration, 'backfillTest'))->invoke($migration, (int) $test->id);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(['control' => 2, 'variant' => 1], $stats['visitors']);
        $this->assertSame(['control' => 1, 'variant' => 1], $stats['convertedVisitors']);
        $this->assertSame(1, $stats['goalStats']['phone']['control']['convertedVisitors']);
        $this->assertSame(1, $stats['goalStats']['phone']['variant']['convertedVisitors']);
        $this->assertSame(1, $stats['goalStats']['email']['variant']['convertedVisitors']);

        // Every converted visitor now has a '*' slot and a slot for its type
        $slots = (new Query())->from('{{%abtestcraft_visitor_goals}}')->where(['testId' => $test->id])->count();
        $this->assertSame(5, (int) $slots);

        // Running it again changes nothing
        (new \ReflectionMethod($migration, 'backfillTest'))->invoke($migration, (int) $test->id);
        $this->assertSame(['control' => 2, 'variant' => 1], ABTestCraft::getInstance()->stats->getTestStats($test)['visitors']);
    }

    /**
     * 1.0.0 kept one conversion type per visitor (the last) and no goal
     * slots, so a visitor who converted on two goals shows only the second.
     * Its daily per-goal conversion counts still have the first: the backfill
     * uses them, except in unlimited mode (which counted repeats) and where a
     * goal would count more visitors than converted at all.
     */
    public function testBackfillKeepsConversionsOnEarlierGoalsFrom100(): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $modeBefore = $projectConfig->get('plugins.abtestcraft.settings.conversionCountingMode');
        // $mode: the setting the site runs with; $configMode: the project config's (the file can differ)
        $backfill = function(Test $test, ?string $mode, array $phoneConversions, ?string $configMode = null) use (
            $projectConfig
        ): array {
            $db = Craft::$app->getDb();
            $now = Db::prepareDateForDb(new DateTime());
            $today = (new DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
            // Visitor 1: phone, then email (the row says email). Visitor 2: email. Visitor 3: nothing
            foreach (['email', 'email', null] as $type) {
                $db->createCommand()->insert('{{%abtestcraft_visitors}}', [
                    'testId' => $test->id, 'visitorId' => StringHelper::UUID(), 'variant' => Test::VARIANT_VARIANT,
                    'converted' => $type !== null, 'conversionType' => $type, 'dateConverted' => $type ? $now : null,
                    'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
                ])->execute();
            }
            foreach (['phone' => $phoneConversions['variant'], 'email' => 2] as $goalType => $conversions) {
                $db->createCommand()->insert('{{%abtestcraft_daily_stats}}', [
                    'testId' => $test->id, 'date' => $today, 'variant' => Test::VARIANT_VARIANT, 'goalType' => $goalType,
                    'impressions' => 0, 'conversions' => $conversions, 'dateCreated' => $now, 'dateUpdated' => $now,
                    'uid' => StringHelper::UUID(),
                ])->execute();
            }

            $projectConfig->set('plugins.abtestcraft.settings.conversionCountingMode', $configMode ?? $mode);
            ABTestCraft::getInstance()->getSettings()->conversionCountingMode = $mode ?? 'per_goal_type';
            $migration = new m261126_000001_per_visitor_stats();
            foreach (['utc' => 'UTC', 'siteZone' => Craft::$app->getTimeZone()] as $property => $zone) {
                (new \ReflectionProperty($migration, $property))->setValue($migration, new \DateTimeZone($zone));
            }
            (new \ReflectionMethod($migration, 'backfillTest'))->invoke($migration, (int) $test->id);
            ABTestCraft::getInstance()->stats->invalidateStatsCache((int) $test->id);

            return ABTestCraft::getInstance()->stats->getTestStats($test);
        };

        try {
            // Per goal type (the default): visitor 1's phone conversion is kept
            $stats = $backfill($this->createTest(), null, ['variant' => 1]);
            $this->assertSame(2, $stats['convertedVisitors']['variant']);
            $this->assertSame(1, $stats['goalStats']['phone']['variant']['convertedVisitors']);
            $this->assertSame(2, $stats['goalStats']['email']['variant']['convertedVisitors']);

            // Unlimited: the counts include repeats, so only the visitor records count
            $stats = $backfill($this->createTest(), 'unlimited', ['variant' => 1]);
            $this->assertSame(0, $stats['goalStats']['phone']['variant']['convertedVisitors'] ?? 0);

            // R16-U3: unlimited set in config/abtestcraft.php, not in the project config
            $stats = $backfill($this->createTest(), 'unlimited', ['variant' => 1], 'per_goal_type');
            $this->assertSame(0, $stats['goalStats']['phone']['variant']['convertedVisitors'] ?? 0);

            // More phone conversions than converted visitors: not used
            $stats = $backfill($this->createTest(), 'per_goal_type', ['variant' => 5]);
            $this->assertSame(0, $stats['goalStats']['phone']['variant']['convertedVisitors'] ?? 0);
            $this->assertSame(2, $stats['goalStats']['email']['variant']['convertedVisitors']);
        } finally {
            $projectConfig->set('plugins.abtestcraft.settings.conversionCountingMode', $modeBefore);
        }
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * R4: every place shows the change the way the results do. The goals table worked it out from rates
     * already rounded to 0.01% (+24.6% beside +24.69%), the winner email and dashboard widget rounded it
     * to 0.1%, and diagnostics showed the confidence as 100% where everything else says 99.9%
     */
    public function testTheChangeAndConfidenceAreTheSameEverywhere(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 40000, converted: 2000);
        $this->addStats($test, Test::VARIANT_VARIANT, visitors: 40100, converted: 2500);
        $this->addStats($test, Test::VARIANT_CONTROL, converted: 2000, goalType: Goal::TYPE_FORM);
        $this->addStats($test, Test::VARIANT_VARIANT, converted: 2500, goalType: Goal::TYPE_FORM);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(24.69, $stats['improvement']);
        $this->assertSame(24.69, $stats['goalStats'][Goal::TYPE_FORM]['variant']['lift']);
        $this->assertNull($stats['goalStats'][Goal::TYPE_FORM]['control']['lift']);

        $body = (new \ReflectionMethod(ABTestCraft::getInstance()->notifications, 'buildSignificanceEmailBody'))
            ->invoke(ABTestCraft::getInstance()->notifications, $test, $stats, 'Variant');
        $this->assertStringContainsString('Relative lift: +24.69%', $body);
        $this->assertStringContainsString('Confidence: 99.9%', $body);

        $diagnostics = ABTestCraft::getInstance()->diagnostics->build($test);
        $this->assertStringContainsString('confidence 99.9%', $diagnostics);

        $widget = Craft::$app->getView()->renderTemplate('abtestcraft/_widgets/tests', [
            'rows' => [['test' => $test, 'stats' => $stats]], 'more' => 0, 'showSite' => false, 'canManage' => false,
        ], \craft\web\View::TEMPLATE_MODE_CP);
        $this->assertStringContainsString('+24.69%', $widget);
    }

    /**
     * R4: a goal's change is blank for a variant without visitors (not -100%)
     */
    public function testNoGoalChangeForAVariantWithoutVisitors(): void
    {
        $test = $this->createTest(['startedAt' => '-1 day']);
        $this->addStats($test, Test::VARIANT_CONTROL, visitors: 40, converted: 6);
        $this->addStats($test, Test::VARIANT_CONTROL, converted: 6, goalType: Goal::TYPE_FORM);
        $this->addStats($test, Test::VARIANT_VARIANT, goalType: Goal::TYPE_FORM);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertNull($stats['goalStats'][Goal::TYPE_FORM]['variant']['lift']);
        $this->assertNull($stats['improvement']);
    }

    private function createTest(array $attributes = [], int $variants = 1): Test
    {
        [$controlId, $variantId] = $this->entryIds();

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Per visitor test';
        $record->handle = 'perVisitor' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $attributes['controlEntryId'] ?? $controlId;
        $record->goalType = Goal::TYPE_FORM;
        if (isset($attributes['startedAt'])) {
            $record->startedAt = Db::prepareDateForDb(new DateTime($attributes['startedAt']));
        }
        $record->save(false);
        foreach (array_slice(Variant::KEYS, 0, $variants) as $key) {
            TestVariants::add($record->id, $variantId, share: $variants === 1 ? 50 : 33, key: $key);
        }
        $this->testIds[] = (int) $record->id;

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    /** The variant gets another share of the traffic, from noon on a day */
    private function changeSplit(Test $test, int $share, string $on): void
    {
        $activity = ABTestCraft::getInstance()->activity;
        $split = fn(): string => $activity->describeSettings($test)['trafficSplit']['value'];
        $change = ['label' => 'Traffic split', 'from' => $split()];
        $test->getFirstVariant()->trafficShare = $share;
        $change['to'] = $split();
        $item = $activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [$change]]);
        $noon = SiteTime::at(new DateTime($on))->setTime(12, 0);
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb($noon)], ['id' => $item->id]);
    }

    /**
     * @return int[] Three distinct element IDs
     */
    private function entryIds(): array
    {
        return array_map('intval', (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(3)->column());
    }

    private function assignVisitor(Test $test, string $variant): string
    {
        $visitorId = StringHelper::UUID();
        $record = new VisitorRecord();
        $record->testId = $test->id;
        $record->visitorId = $visitorId;
        $record->variant = $variant;
        $record->converted = false;
        $record->save(false);
        ABTestCraft::getInstance()->tracking->recordNewVisitor($test, $variant);

        return $visitorId;
    }

    private function addStats(
        Test $test,
        string $variant,
        int $visitors = 0,
        int $converted = 0,
        int $pageViews = 0,
        ?string $goalType = null,
        string $on = 'now',
    ): void {
        $record = new DailyStatsRecord();
        $record->testId = $test->id;
        $record->date = SiteTime::date(new DateTime($on));
        $record->variant = $variant;
        $record->goalType = $goalType;
        $record->impressions = $pageViews;
        $record->conversions = 0;
        $record->visitors = $visitors;
        $record->convertedVisitors = $converted;
        $record->save(false);
    }

    private function sum(Test $test, string $column, ?string $goalType): int
    {
        return (int) (new Query())
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => $goalType])
            ->sum("[[{$column}]]");
    }
}
