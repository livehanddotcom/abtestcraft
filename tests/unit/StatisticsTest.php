<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\Statistics;

/**
 * Statistics helper, checked against published reference values
 */
class StatisticsTest extends Unit
{
    /**
     * Chi-squared critical values for 1 degree of freedom (NIST tables)
     */
    public function testChiSquaredPValueMatchesCriticalValues(): void
    {
        $this->assertEqualsWithDelta(0.50, Statistics::chiSquaredPValue(0.455), 0.001);
        $this->assertEqualsWithDelta(0.10, Statistics::chiSquaredPValue(2.706), 0.0005);
        $this->assertEqualsWithDelta(0.05, Statistics::chiSquaredPValue(3.841), 0.0002);
        $this->assertEqualsWithDelta(0.01, Statistics::chiSquaredPValue(6.635), 0.0001);
        $this->assertEqualsWithDelta(0.001, Statistics::chiSquaredPValue(10.828), 0.00002);
        $this->assertSame(1.0, Statistics::chiSquaredPValue(0.0));
    }

    public function testNormalQuantile(): void
    {
        $this->assertEqualsWithDelta(1.959964, Statistics::normalQuantile(0.975), 1e-5);
        $this->assertEqualsWithDelta(0.841621, Statistics::normalQuantile(0.80), 1e-5);
        $this->assertEqualsWithDelta(2.575829, Statistics::normalQuantile(0.995), 1e-5);
        $this->assertEqualsWithDelta(-2.326348, Statistics::normalQuantile(0.01), 1e-5);
        $this->assertEqualsWithDelta(0.0, Statistics::normalQuantile(0.5), 1e-9);
    }

    public function testChiSquared2x2(): void
    {
        // 5% vs 10% of 1,000 visitors each. Expected counts are 75 converted and
        // 925 not in each group: 2 x 25²/75 + 2 x 25²/925 = 18.018
        $chiSquared = Statistics::chiSquared2x2(1000, 50, 1000, 100);
        $this->assertEqualsWithDelta(18.018, $chiSquared, 0.001);
        $this->assertLessThan(0.001, Statistics::chiSquaredPValue($chiSquared));

        // Identical rates: no difference at all
        $this->assertEqualsWithDelta(0.0, Statistics::chiSquared2x2(1000, 50, 1000, 50), 1e-9);

        // Undefined without both conversions and non-conversions
        $this->assertNull(Statistics::chiSquared2x2(100, 0, 100, 0));
        $this->assertNull(Statistics::chiSquared2x2(100, 100, 100, 100));
        $this->assertNull(Statistics::chiSquared2x2(0, 0, 100, 5));
    }

    /**
     * Two-proportion sample sizes, as given by standard calculators
     * (e.g. Evan Miller's, two-sided, 80% power)
     */
    /**
     * R21-R-C: with a handful of conversions the exact test decides (values summed exactly, from binomials)
     */
    public function testAHandfulOfConversionsUsesTheExactTest(): void
    {
        $this->assertEqualsWithDelta(0.05, Statistics::rateDifferencePValue(19000, 0, 1000, 1), 1e-9);
        $this->assertEqualsWithDelta(0.00836173416818578, Statistics::fisherPValue(20, 1, 20, 9), 1e-9);
        $this->assertEqualsWithDelta(0.00999099909990999, Statistics::fisherPValue(9000, 0, 1000, 2), 1e-9);
        // Fisher's own tea tasting: 3 of 4 right
        $this->assertEqualsWithDelta(0.4857142857, Statistics::fisherPValue(4, 3, 4, 1), 1e-9);
        $this->assertSame(1.0, round(Statistics::fisherPValue(1000, 2, 1000, 2), 9));
        // The same whichever way round, and far in the tail
        $this->assertEqualsWithDelta(Statistics::fisherPValue(1000, 1, 19000, 60), Statistics::fisherPValue(19000, 60, 1000, 1), 1e-9);
        $this->assertGreaterThan(0.0, Statistics::fisherPValue(100000, 0, 1000, 90));
        // Enough conversions: chi-squared, as before
        $this->assertSame(Statistics::chiSquaredPValue((float) Statistics::chiSquared2x2(1000, 50, 1000, 100)), Statistics::rateDifferencePValue(1000, 50, 1000, 100));
        $this->assertNull(Statistics::rateDifferencePValue(1000, 0, 1000, 0));
    }

    public function testSampleSizePerGroup(): void
    {
        // 5% baseline, +10% relative (5% -> 5.5%), 95% confidence: ~31,200 per group
        $this->assertEqualsWithDelta(31234, Statistics::sampleSizePerGroup(0.05, 0.10, 0.95), 150);
        // 10% baseline, +20% relative (10% -> 12%): ~3,840 per group
        $this->assertEqualsWithDelta(3841, Statistics::sampleSizePerGroup(0.10, 0.20, 0.95), 50);
        // A lower confidence level needs fewer visitors
        $this->assertLessThan(
            Statistics::sampleSizePerGroup(0.05, 0.10, 0.95),
            Statistics::sampleSizePerGroup(0.05, 0.10, 0.90)
        );
        // A lower baseline needs more
        $this->assertGreaterThan(
            Statistics::sampleSizePerGroup(0.10, 0.10, 0.95),
            Statistics::sampleSizePerGroup(0.02, 0.10, 0.95)
        );
    }

    public function testSampleRatioMismatch(): void
    {
        // Exactly as configured
        $this->assertEqualsWithDelta(1.0, Statistics::sampleRatioMismatchPValue(500, 500, 50), 1e-9);
        // 560/440 of 1,000 on a 50/50 split is very unlikely by chance
        $this->assertLessThan(0.001, Statistics::sampleRatioMismatchPValue(560, 440, 50));
        // A 30/70 split checked against its own configuration
        $this->assertGreaterThan(0.5, Statistics::sampleRatioMismatchPValue(298, 702, 70));
        // Can't be tested without visitors or with everyone in one group
        $this->assertNull(Statistics::sampleRatioMismatchPValue(0, 0, 50));
        $this->assertNull(Statistics::sampleRatioMismatchPValue(100, 0, 0));
        $this->assertNull(Statistics::sampleRatioMismatchPValue(0, 100, 100));
    }

    /**
     * R58-C3-2: if only the split says how many visitors each version had, a difference is as sure as the conversions
     * alone are far from that split
     */
    public function testPValueOfADifferenceIfOnlyTheSplitSaysHowManyVisitorsThereWere(): void
    {
        foreach ([[100, 125], [4900, 5100], [7800, 8000], [10, 20]] as [$original, $variant]) {
            $counted = Statistics::chiSquaredPValue(Statistics::chiSquared2x2(10000, $original, 10000, $variant));
            $bySplit = Statistics::pValueBySplit($counted, ($original + $variant) / 20000);

            $conversions = Statistics::goodnessOfFitPValue([$original, $variant], [1, 1]);
            $this->assertEqualsWithDelta($conversions, $bySplit, 1e-6, "$original and $variant");
            $this->assertGreaterThan($counted, $bySplit);
        }
        // 99.5% sure if 10,000 had been counted in each, but 5,100 against 4,900 are only 95.4%
        $counted = Statistics::chiSquaredPValue(Statistics::chiSquared2x2(10000, 4900, 10000, 5100));
        $this->assertEqualsWithDelta(0.0047, $counted, 1e-4);
        $this->assertEqualsWithDelta(0.0455, Statistics::pValueBySplit($counted, 0.5), 1e-4);

        // Nothing to allow for: no difference, no conversions, or nothing but chance as everyone converts
        $this->assertSame([1.0, 0.0], [Statistics::pValueBySplit(1.0, 0.5), Statistics::pValueBySplit(0.0, 0.5)]);
        $this->assertEqualsWithDelta(0.03, Statistics::pValueBySplit(0.03, 0.0), 1e-6);
        $this->assertSame(1.0, Statistics::pValueBySplit(0.03, 1.0));
        // As sure as can be stays so
        $this->assertLessThan(1e-50, Statistics::pValueBySplit(1e-200, 0.5));
    }

    public function testARatioAllowsForTheSplitsOwnChance(): void
    {
        $numbers = [1800, 1000, 1800, 850, 0.056];
        $this->assertGreaterThan(20000, Statistics::mixtureSprtRatio(...$numbers));
        $this->assertEqualsWithDelta(67, Statistics::mixtureSprtRatio(...[...$numbers, true]), 1);
        // Hardly any difference if few convert
        $few = [18000, 180, 18000, 120, 0.001];
        $ratio = Statistics::mixtureSprtRatio(...[...$few, true]) / Statistics::mixtureSprtRatio(...$few);
        $this->assertEqualsWithDelta(1, $ratio, 0.06);
    }

    public function testProportionInterval(): void
    {
        // Wilson score interval: not centred on the rate
        $interval = Statistics::proportionInterval(0.05, 1000);
        $this->assertEqualsWithDelta(0.0381, $interval['lower'], 0.0001);
        $this->assertEqualsWithDelta(0.0653, $interval['upper'], 0.0001);
        $this->assertEqualsWithDelta(0.0136, $interval['margin'], 0.0001, 'Half the width');

        $this->assertSame(['lower' => 0.0, 'upper' => 0.0, 'margin' => 0.0], Statistics::proportionInterval(0.05, 0));
    }

    /**
     * R4-1: the plain normal approximation gave "0% to 0%" for 0 of 500 visitors and "100% to 100%" for
     * 3 of 3, as if the rate were known exactly, and drew no range at all
     */
    public function testProportionIntervalAtZeroAndOneHundredPercent(): void
    {
        $none = Statistics::proportionInterval(0.0, 500);
        $this->assertSame(0.0, $none['lower']);
        $this->assertEqualsWithDelta(0.0076, $none['upper'], 0.0001);
        $this->assertGreaterThan(0.0, $none['margin']);

        $all = Statistics::proportionInterval(1.0, 3);
        $this->assertEqualsWithDelta(0.4385, $all['lower'], 0.0001);
        $this->assertSame(1.0, $all['upper']);
    }

    /**
     * Small samples: 1 of 11 is "1.6% to 37.7%" (the normal approximation said 0% to 26.1%)
     */
    public function testProportionIntervalOnASmallSample(): void
    {
        $interval = Statistics::proportionInterval(1 / 11, 11);
        $this->assertEqualsWithDelta(0.0162, $interval['lower'], 0.0001);
        $this->assertEqualsWithDelta(0.3774, $interval['upper'], 0.0001);
    }

    /**
     * Holm–Bonferroni, against a worked example: four p-values at alpha 0.05
     * are compared with 0.0125, 0.0167, 0.025 and 0.05 in turn
     */
    public function testHolmBonferroni(): void
    {
        // Same keys and values, in the order given
        $this->assertSame(
            ['c' => false, 'a' => true, 'd' => false, 'b' => true],
            Statistics::holmBonferroni(['c' => 0.03, 'a' => 0.01, 'd' => 0.04, 'b' => 0.015], 0.05)
        );

        // Stops at the first failure, even if a later one would pass on its own
        $this->assertSame(
            ['x' => false, 'y' => false],
            Statistics::holmBonferroni(['x' => 0.03, 'y' => 0.04], 0.05)
        );

        // A single comparison is the plain test
        $this->assertSame(['only' => true], Statistics::holmBonferroni(['only' => 0.049], 0.05));
        $this->assertSame([], Statistics::holmBonferroni([], 0.05));
    }

    // ========================================
    // Revenue (1.9.0)
    // ========================================

    public function testIncompleteBetaAndTDistribution(): void
    {
        $this->assertEqualsWithDelta(0.6875, Statistics::incompleteBeta(0.5, 2, 3), 1e-10);
        $this->assertEqualsWithDelta(0.5, Statistics::studentTPValue(1.0, 1), 1e-9, 'Cauchy: P(|t| > 1) = 1/2');
        $this->assertEqualsWithDelta(0.073388, Statistics::studentTPValue(2.0, 10), 1e-5);
        $this->assertEqualsWithDelta(0.073388, Statistics::studentTPValue(-2.0, 10), 1e-5, 'Two-sided');
        $this->assertEqualsWithDelta(0.05, Statistics::studentTPValue(1.959964, 1e7), 1e-5, 'Normal for large df');
        $this->assertSame(1.0, Statistics::studentTPValue(0.0, 30));
        $this->assertEqualsWithDelta(log(24), Statistics::logGamma(5), 1e-12);
    }

    public function testPercentile(): void
    {
        $this->assertSame(2.5, Statistics::percentile([4, 1, 3, 2], 0.5));
        $this->assertEqualsWithDelta(3.97, Statistics::percentile([1, 2, 3, 4], 0.99), 1e-12);
        $this->assertSame(4.0, Statistics::percentile([1, 2, 3, 4], 1.0));
        $this->assertSame(7.0, Statistics::percentile([7], 0.99));
        $this->assertNull(Statistics::percentile([], 0.99));
    }

    /**
     * Welch's t-test, worked example 1 from Wikipedia ("Welch's t-test")
     */
    public function testWelchTest(): void
    {
        $a = [27.5, 21.0, 19.0, 23.6, 17.0, 17.9, 16.9, 20.1, 21.9, 22.6, 23.1, 19.6, 19.0, 21.7, 21.4];
        $b = [27.1, 22.0, 20.8, 23.4, 23.4, 23.5, 25.8, 22.0, 24.8, 20.2, 21.9, 22.1, 22.9, 20.5, 24.4];

        $result = Statistics::welchTest($this->sums($a), $this->sums($b));

        $this->assertEqualsWithDelta(2.46, $result['t'], 0.005, 'B − A, so positive');
        $this->assertEqualsWithDelta(24.99, $result['df'], 0.005, 'Wikipedia truncates it to 24.9');
        $this->assertEqualsWithDelta(0.021, $result['pValue'], 0.0005);

        // Zeros for the visitors who bought nothing are just part of n
        $withZeros = Statistics::welchTest(
            ['n' => 1000, 'sum' => 300.0, 'sumSq' => 9000.0],
            ['n' => 1000, 'sum' => 360.0, 'sumSq' => 10800.0]
        );
        $this->assertEqualsWithDelta(0.06, $withZeros['difference'], 1e-12);

        $this->assertNull(Statistics::welchTest(['n' => 1, 'sum' => 5.0, 'sumSq' => 25.0], $this->sums($b)));
        $this->assertNull(Statistics::welchTest(['n' => 10, 'sum' => 0.0, 'sumSq' => 0.0], ['n' => 10, 'sum' => 0.0, 'sumSq' => 0.0]));
    }

    public function testLiftInterval(): void
    {
        // Fieller: (110 ± sqrt(100 × 0.9604 + 121 × 0.9604 − 0.9604²)) / (100 − 0.9604) − 1
        $range = Statistics::liftInterval(10.0, 0.5, 11.0, 0.5);

        $this->assertEqualsWithDelta(0.1, $range['lift'], 1e-12);
        $this->assertEqualsWithDelta(-0.0361, $range['lower'], 0.0001);
        $this->assertEqualsWithDelta(0.2574, $range['upper'], 0.0001);
        $this->assertNull(Statistics::liftInterval(0.0, 0.1, 1.0, 0.1));

        // With an unbounded ratio there is no finite interval to show.
        $this->assertNull(Statistics::liftInterval(1.0, 0.6, 0.8, 0.4));

        // A wide but bounded range can never show a fall of more than 100%.
        $wide = Statistics::liftInterval(1.0, 0.3, 0.8, 0.5);
        $this->assertSame(-1.0, $wide['lower']);
        $this->assertGreaterThan(0, $wide['upper']);
        $this->assertEqualsWithDelta(-0.2, $wide['lift'], 1e-12);
    }

    /**
     * R19-N5: the range includes "no change" exactly when a test of the difference finds none, so a winner's never
     * says it may have lost
     */
    public function testTheLiftIntervalAgreesWithTheTestOfTheDifference(): void
    {
        foreach ([[1.0, 0.05], [1.0, 0.2], [1.0, 0.35], [25.0, 4.0]] as [$mean, $error]) {
            foreach ([0.2, 0.5, 0.9, 1.1, 1.4, 1.7, 2.0, 3.0] as $ratio) {
                foreach ([0.1, 1.0, 3.0] as $spread) {
                    $range = Statistics::liftInterval($mean, $error, $mean * $ratio, $error * $spread);
                    $z = abs($ratio - 1) * $mean / ($error * sqrt(1 + $spread ** 2));
                    $noChange = $range['lower'] <= 0 && $range['upper'] >= 0;
                    $this->assertSame($z <= 1.959964, $noChange, json_encode([$mean, $error, $ratio, $spread, $range]));
                }
            }
        }
    }

    public function testSampleSizeForMean(): void
    {
        // (1.95996 + 0.84162)² × 2 × 100 / (0.1 × 2)²
        $this->assertSame(39245, Statistics::sampleSizeForMean(2.0, 100.0, 0.10, 0.95));
        $this->assertNull(Statistics::sampleSizeForMean(0.0, 100.0, 0.10, 0.95));
    }

    public function testRatioOfMeansForAverageOrder(): void
    {
        // Three buyers: $10 in 1 order, $20 in 1, $30 in 2
        $result = Statistics::ratioOfMeans([
            'n' => 3, 'sumR' => 60.0, 'sumRR' => 1400.0, 'sumO' => 4.0, 'sumOO' => 6.0, 'sumRO' => 90.0,
        ]);

        $this->assertEqualsWithDelta(15.0, $result['ratio'], 1e-12);
        $this->assertEqualsWithDelta(4.6875, $result['variance'], 1e-9);
    }

    /**
     * @param float[] $values
     * @return array{n: int, sum: float, sumSq: float}
     */
    private function sums(array $values): array
    {
        return [
            'n' => count($values),
            'sum' => array_sum($values),
            'sumSq' => array_sum(array_map(fn($v) => $v * $v, $values)),
        ];
    }
}
