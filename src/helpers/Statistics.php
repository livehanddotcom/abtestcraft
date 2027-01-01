<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * Pure statistics functions used for test results.
 *
 * No Craft dependencies, so they can be unit tested directly.
 */
final class Statistics
{
    /**
     * Complementary error function, erfc(x) = 1 - erf(x).
     *
     * Chebyshev approximation from Numerical Recipes (erfcc), with a
     * fractional error below 1.2e-7 everywhere: far more precise than the
     * percentages shown to people.
     */
    public static function erfc(float $x): float
    {
        $z = abs($x);
        $t = 1 / (1 + 0.5 * $z);
        $poly = -1.26551223 + $t * (1.00002368 + $t * (0.37409196 + $t * (0.09678418
            + $t * (-0.18628806 + $t * (0.27886807 + $t * (-1.13520398 + $t * (1.48851587
            + $t * (-0.82215223 + $t * 0.17087277))))))));
        $result = $t * exp(-$z * $z + $poly);

        return $x >= 0 ? $result : 2 - $result;
    }

    /**
     * Two-sided p-value of a chi-squared statistic with 1 degree of freedom.
     *
     * With 1 degree of freedom, chi-squared is the square of a standard normal
     * variable, so p = P(|Z| >= sqrt(chi2)) = erfc(sqrt(chi2 / 2)).
     */
    public static function chiSquaredPValue(float $chiSquared): float
    {
        if ($chiSquared <= 0) {
            return 1.0;
        }

        return max(0.0, min(1.0, self::erfc(sqrt($chiSquared / 2))));
    }

    /**
     * Pearson's chi-squared statistic for a 2x2 table of converted / not
     * converted visitors in two groups. Null when a cell's expected count is
     * zero (no conversions, or everyone converted), where the test is undefined.
     */
    public static function chiSquared2x2(int $visitorsA, int $convertedA, int $visitorsB, int $convertedB): ?float
    {
        $total = $visitorsA + $visitorsB;
        $converted = $convertedA + $convertedB;
        $notConverted = $total - $converted;

        if ($visitorsA <= 0 || $visitorsB <= 0 || $converted <= 0 || $notConverted <= 0) {
            return null;
        }

        $observed = [
            [$convertedA, $visitorsA - $convertedA],
            [$convertedB, $visitorsB - $convertedB],
        ];
        $rowTotals = [$visitorsA, $visitorsB];
        $columnTotals = [$converted, $notConverted];

        $chiSquared = 0.0;
        foreach ($observed as $row => $cells) {
            foreach ($cells as $column => $count) {
                $expected = $rowTotals[$row] * $columnTotals[$column] / $total;
                $chiSquared += ($count - $expected) ** 2 / $expected;
            }
        }

        return $chiSquared;
    }

    /**
     * The p-value of the difference between two versions' conversion rates: the chi-squared test's, or Fisher's exact
     * test's with fewer than 5 conversions expected in a cell (the usual rule). Chi-squared is far too sure of itself
     * there: 1 of 1,000 against 0 of 19,000 was "99.9%", where the exact chance is 1 in 20 (R21-R-C). Null where
     * there's nothing to test (see chiSquared2x2()).
     */
    public static function rateDifferencePValue(
        int $visitorsA,
        int $convertedA,
        int $visitorsB,
        int $convertedB,
    ): ?float {
        $chiSquared = self::chiSquared2x2($visitorsA, $convertedA, $visitorsB, $convertedB);
        if ($chiSquared === null) {
            return null;
        }
        $converted = $convertedA + $convertedB;
        $total = $visitorsA + $visitorsB;
        $leastExpected = min($visitorsA, $visitorsB) * min($converted, $total - $converted) / $total;

        return $leastExpected < 5
            ? self::fisherPValue($visitorsA, $convertedA, $visitorsB, $convertedB)
            : self::chiSquaredPValue($chiSquared);
    }

    /**
     * Fisher's exact test on a 2x2 table, two-sided: the chance, if both versions were the same, of a split of the
     * conversions as unlikely as this one or more
     */
    public static function fisherPValue(int $visitorsA, int $convertedA, int $visitorsB, int $convertedB): float
    {
        $converted = $convertedA + $convertedB;
        $lowest = max(0, $converted - $visitorsB);
        $highest = min($converted, $visitorsA);

        // Each possible number of A's conversions: the logarithm of how likely it is, relative to the lowest
        $log = [$lowest => 0.0];
        for ($k = $lowest; $k < $highest; $k++) {
            $log[$k + 1] = $log[$k] + log(($converted - $k) * ($visitorsA - $k))
                - log(($k + 1) * ($visitorsB - $converted + $k + 1));
        }
        $top = max($log);
        $all = $extreme = 0.0;
        foreach ($log as $value) {
            $weight = exp($value - $top);
            $all += $weight;
            // (with room for rounding: the other side's equally unlikely split counts)
            if ($value <= $log[$convertedA] + 1e-7) {
                $extreme += $weight;
            }
        }

        return max(0.0, min(1.0, $extreme / $all));
    }

    /**
     * The p-value of a difference between two versions if nobody knows how many visitors they had, only how those were
     * split. The split is chance, too: 50% of 10,000 can be 4,900. The more of them convert, the more of a difference
     * that alone can make. For rates, this is the p-value of the conversions alone against the split: its chi-squared
     * is exactly that much smaller. (For averages it's never too small, as only those who converted have a value.)
     *
     * @param float $pValue As if as many visitors as the split says had been counted
     * @param float $rate The share of both versions' visitors who converted
     */
    public static function pValueBySplit(float $pValue, float $rate): float
    {
        if ($pValue <= 0 || $pValue >= 1) {
            return $pValue;
        }

        return self::chiSquaredPValue(self::normalQuantile($pValue / 2) ** 2 * max(0.0, 1 - $rate));
    }

    /**
     * Inverse of the standard normal cumulative distribution function.
     *
     * Peter Acklam's rational approximation (relative error below 1.15e-9).
     *
     * @param float $p Probability, strictly between 0 and 1
     */
    public static function normalQuantile(float $p): float
    {
        if ($p <= 0 || $p >= 1) {
            throw new \InvalidArgumentException('Probability must be between 0 and 1.');
        }

        $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02,
            1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
        $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02,
            6.680131188771972e+01, -1.328068155288572e+01];
        $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00,
            -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
        $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00,
            3.754408661907416e+00];

        $low = 0.02425;
        $high = 1 - $low;

        if ($p < $low) {
            $q = sqrt(-2 * log($p));
            return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        if ($p > $high) {
            $q = sqrt(-2 * log(1 - $p));
            return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        $q = $p - 0.5;
        $r = $q * $q;
        return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q
            / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
    }

    /**
     * Visitors needed in each group to detect a relative change in a
     * conversion rate, with a two-sided test at the given confidence level and
     * power (standard two-proportion formula).
     *
     * @param float $baselineRate Control conversion rate as a proportion (0-1)
     * @param float $relativeEffect Smallest relative change to detect (0.10 = 10%)
     * @param float $confidence Confidence level (0.95 = 95%)
     * @param float $power Statistical power (0.80 = 80%)
     */
    public static function sampleSizePerGroup(
        float $baselineRate,
        float $relativeEffect,
        float $confidence,
        float $power = 0.80,
    ): int {
        $p1 = $baselineRate;
        $p2 = min(0.9999, $baselineRate * (1 + $relativeEffect));
        $delta = $p2 - $p1;

        if ($p1 <= 0 || $p1 >= 1 || $delta <= 0) {
            throw new \InvalidArgumentException('Baseline rate and effect must give two different rates.');
        }

        $zAlpha = self::normalQuantile(1 - (1 - $confidence) / 2);
        $zBeta = self::normalQuantile($power);
        $pooled = ($p1 + $p2) / 2;

        $numerator = $zAlpha * sqrt(2 * $pooled * (1 - $pooled))
            + $zBeta * sqrt($p1 * (1 - $p1) + $p2 * (1 - $p2));

        return (int) ceil(($numerator / $delta) ** 2);
    }

    /**
     * Mixture sequential probability ratio test (mSPRT) for a difference
     * between two conversion rates, with the normal approximation used for
     * continuously monitored experiments.
     *
     * Unlike a fixed-sample test, it can be checked after every visitor:
     * declaring a difference whenever the ratio reaches 1/alpha keeps the
     * chance of ever raising a false alarm at or below alpha, however often
     * it's checked. Used by the safety guardrail, which only acts when the
     * variant is the worse one, so its false-alarm rate is at most alpha.
     *
     * @param float $tau Spread of the mixing distribution: the size of
     *     difference (as a proportion) the test is most sensitive to
     * @param bool $isBySplit Whether the visitors weren't counted, but are
     *     as many as the split says (see pValueBySplit())
     * @return float|null The likelihood ratio, or null when there's no
     *     variance yet (no conversions in either group, or all converted)
     */
    public static function mixtureSprtRatio(
        int $visitorsA,
        int $convertedA,
        int $visitorsB,
        int $convertedB,
        float $tau,
        bool $isBySplit = false,
    ): ?float {
        if ($visitorsA <= 0 || $visitorsB <= 0 || $tau <= 0) {
            return null;
        }

        // The variance if there's no difference, from both groups together. With each group's own, a small one's
        // first visitors, with no conversions yet, had no variance at all: no evidence looked like certainty, and
        // harmless variants with a small share of the traffic were stopped (R19-N3)
        $rate = ($convertedA + $convertedB) / ($visitorsA + $visitorsB);
        $variance = $rate * ($isBySplit ? 1 : 1 - $rate) * (1 / $visitorsA + 1 / $visitorsB);
        if ($variance <= 0) {
            return null;
        }

        $difference = $convertedB / $visitorsB - $convertedA / $visitorsA;
        $tauSquared = $tau * $tau;
        $exponent = $difference ** 2 * $tauSquared / (2 * $variance * ($variance + $tauSquared));

        // Cap the exponent: past ~700 exp() overflows, and it's far beyond any threshold
        return sqrt($variance / ($variance + $tauSquared)) * exp(min($exponent, 700.0));
    }

    /**
     * Roughly how many visitors per group a one-sided test at the given
     * confidence needs to detect a relative drop, with 80% power. A lower
     * bound for the guardrail, whose continuously checked test needs more.
     *
     * @param float $baselineRate Control conversion rate as a proportion
     * @param float $relativeDrop Drop to detect (0.25 = 25% lower)
     * @param float $confidence One-sided confidence (0.99 = 99%)
     */
    public static function sampleSizeForDrop(float $baselineRate, float $relativeDrop, float $confidence): ?int
    {
        if ($baselineRate <= 0 || $baselineRate >= 1 || $relativeDrop <= 0 || $relativeDrop >= 1) {
            return null;
        }

        // The same calculation as for an increase from the lower rate, at the
        // two-sided confidence with the same one-sided error
        try {
            return self::sampleSizePerGroup(
                $baselineRate * (1 - $relativeDrop),
                $relativeDrop / (1 - $relativeDrop),
                1 - 2 * (1 - $confidence)
            );
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Sample ratio mismatch: p-value of a chi-squared goodness-of-fit test of
     * the visitors in each group against the configured split. A tiny p-value
     * means the split itself is off (caching, redirects, bots), which makes the
     * comparison unreliable. Null when it can't be tested.
     *
     * @param int $variantPercent Share of visitors sent to the variant (0-100)
     */
    public static function sampleRatioMismatchPValue(
        int $controlVisitors,
        int $variantVisitors,
        int $variantPercent,
    ): ?float {
        $total = $controlVisitors + $variantVisitors;
        if ($total <= 0 || $variantPercent <= 0 || $variantPercent >= 100) {
            return null;
        }

        $expectedVariant = $total * $variantPercent / 100;
        $expectedControl = $total - $expectedVariant;

        $chiSquared = ($controlVisitors - $expectedControl) ** 2 / $expectedControl
            + ($variantVisitors - $expectedVariant) ** 2 / $expectedVariant;

        return self::chiSquaredPValue($chiSquared);
    }

    /**
     * Wilson score confidence interval for a proportion. Unlike the plain
     * normal approximation (rate ± z·√(rate(1−rate)/n)) it never collapses to
     * a single point at 0% or 100% (0 of 500 visitors is "0% to 0.77%", not
     * "0% to 0%"), and it keeps close to its stated coverage on small samples
     * and low rates.
     *
     * @return array{lower: float, upper: float, margin: float} As proportions (0-1); margin is half the
     *     range's width (the range isn't centred on the rate)
     */
    public static function proportionInterval(float $rate, int $n, float $confidence = 0.95): array
    {
        if ($n <= 0) {
            return ['lower' => 0.0, 'upper' => 0.0, 'margin' => 0.0];
        }

        $rate = max(0.0, min(1.0, $rate));
        $z = self::normalQuantile(1 - (1 - $confidence) / 2);
        $z2 = $z * $z;
        $denominator = 1 + $z2 / $n;
        $centre = ($rate + $z2 / (2 * $n)) / $denominator;
        $half = $z * sqrt($rate * (1 - $rate) / $n + $z2 / (4 * $n * $n)) / $denominator;
        // Exactly 0 and 1 at the ends (rounding error left 4e-19 there)
        $lower = $rate === 0.0 ? 0.0 : max(0.0, $centre - $half);
        $upper = $rate === 1.0 ? 1.0 : min(1.0, $centre + $half);

        return [
            'lower' => $lower,
            'upper' => $upper,
            'margin' => ($upper - $lower) / 2,
        ];
    }

    /**
     * Holm–Bonferroni: which of several p-values are still significant after
     * correcting for testing them all at once. Uniformly more powerful than
     * plain Bonferroni, with the same guarantee: the chance of any false
     * positive among them stays at most alpha.
     *
     * Sorted ascending, the k-th smallest p-value (from 0) must be at most
     * alpha / (m - k); the first one that isn't stops the run, and it and all
     * larger p-values are not significant.
     *
     * @param array<array-key, float> $pValues
     * @return array<array-key, bool> Same keys: whether each is significant
     */
    public static function holmBonferroni(array $pValues, float $alpha): array
    {
        $result = array_fill_keys(array_keys($pValues), false);
        $m = count($pValues);
        if ($m === 0) {
            return $result;
        }

        asort($pValues);
        $rank = 0;
        foreach ($pValues as $key => $pValue) {
            if ($pValue > $alpha / ($m - $rank)) {
                break;
            }
            $result[$key] = true;
            $rank++;
        }

        return $result;
    }

    /**
     * Holm-adjusted p-values: each one as large as it would need to be to
     * stay significant at a plain threshold after the Holm–Bonferroni
     * correction, so "adjusted p <= alpha" agrees with holmBonferroni().
     * With one p-value it's unchanged.
     *
     * @param array<array-key, float> $pValues
     * @return array<array-key, float> Same keys
     */
    public static function holmAdjusted(array $pValues): array
    {
        $m = count($pValues);
        $sorted = $pValues;
        asort($sorted);
        $adjusted = [];
        $running = 0.0;
        $rank = 0;
        foreach ($sorted as $key => $pValue) {
            $running = max($running, min(1.0, ($m - $rank) * $pValue));
            $adjusted[$key] = $running;
            $rank++;
        }

        $result = [];
        foreach (array_keys($pValues) as $key) {
            $result[$key] = $adjusted[$key];
        }

        return $result;
    }

    /**
     * Chi-squared goodness of fit: how likely counts this far from the
     * expected shares are by chance. Up to 4 groups (closed forms for 1 to 3
     * degrees of freedom). Null with too few observations.
     *
     * @param array<array-key, int> $observed
     * @param array<array-key, float|int> $shares Same keys, any scale
     */
    public static function goodnessOfFitPValue(array $observed, array $shares): ?float
    {
        $total = array_sum($observed);
        $shareTotal = array_sum($shares);
        if ($total <= 0 || $shareTotal <= 0) {
            return null;
        }

        $chiSquared = 0.0;
        $groups = 0;
        foreach ($observed as $key => $count) {
            $expected = $total * ($shares[$key] ?? 0) / $shareTotal;
            if ($expected <= 0) {
                continue;
            }
            $chiSquared += ($count - $expected) ** 2 / $expected;
            $groups++;
        }

        return match ($groups - 1) {
            0 => null,
            1 => self::chiSquaredPValue($chiSquared),
            2 => exp(-$chiSquared / 2),
            3 => self::erfc(sqrt($chiSquared / 2)) + sqrt(2 * $chiSquared / M_PI) * exp(-$chiSquared / 2),
            default => throw new \InvalidArgumentException('At most 4 groups'),
        };
    }

    // ========================================
    // Revenue (1.9.0): averages per visitor
    // ========================================

    /**
     * Natural log of the gamma function (Lanczos approximation, about 15
     * significant digits for x > 0)
     */
    public static function logGamma(float $x): float
    {
        $coefficients = [
            57.1562356658629235, -59.5979603554754912, 14.1360979747417471, -0.491913816097620199,
            0.339946499848118887e-4, 0.465236289270485756e-4, -0.983744753048795646e-4,
            0.158088703224912494e-3, -0.210264441724104883e-3, 0.217439618115212643e-3,
            -0.164318106536763890e-3, 0.844182239838527433e-4, -0.261908384015814087e-4,
            0.368991826595316234e-5,
        ];
        $y = $x;
        $tmp = $x + 5.24218750000000000;
        $tmp = ($x + 0.5) * log($tmp) - $tmp;
        $series = 0.999999999999997092;
        foreach ($coefficients as $coefficient) {
            $series += $coefficient / ++$y;
        }

        return $tmp + log(2.5066282746310005 * $series / $x);
    }

    /**
     * Regularized incomplete beta function I_x(a, b), by its continued
     * fraction (Numerical Recipes, betai/betacf)
     */
    public static function incompleteBeta(float $x, float $a, float $b): float
    {
        if ($x <= 0.0) {
            return 0.0;
        }
        if ($x >= 1.0) {
            return 1.0;
        }

        $front = exp(self::logGamma($a + $b) - self::logGamma($a) - self::logGamma($b)
            + $a * log($x) + $b * log(1 - $x));

        // The continued fraction converges fast below this point; use the symmetry above it
        if ($x < ($a + 1) / ($a + $b + 2)) {
            return $front * self::betaContinuedFraction($x, $a, $b) / $a;
        }

        return 1 - $front * self::betaContinuedFraction(1 - $x, $b, $a) / $b;
    }

    private static function betaContinuedFraction(float $x, float $a, float $b): float
    {
        $tiny = 1e-300;
        $qab = $a + $b;
        $qap = $a + 1;
        $qam = $a - 1;
        $c = 1.0;
        $d = 1 - $qab * $x / $qap;
        $d = abs($d) < $tiny ? $tiny : $d;
        $d = 1 / $d;
        $h = $d;
        for ($m = 1; $m <= 300; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d;
            $d = abs($d) < $tiny ? $tiny : $d;
            $c = 1 + $aa / $c;
            $c = abs($c) < $tiny ? $tiny : $c;
            $d = 1 / $d;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1) < 1e-12) {
                break;
            }
        }

        return $h;
    }

    /**
     * Two-sided p-value of a t statistic with (possibly fractional) degrees
     * of freedom
     */
    public static function studentTPValue(float $t, float $df): float
    {
        if (!is_finite($t)) {
            return 0.0;
        }
        if ($df <= 0) {
            return 1.0;
        }

        return min(1.0, max(0.0, self::incompleteBeta($df / ($df + $t * $t), $df / 2, 0.5)));
    }

    /**
     * Percentile of a list of numbers, interpolating between the two nearest
     * (the usual "type 7" definition: 0 = smallest, 1 = largest)
     *
     * @param float[]|int[] $values
     */
    public static function percentile(array $values, float $p): ?float
    {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $position = max(0.0, min(1.0, $p)) * ($n - 1);
        $lower = (int) floor($position);
        $upper = min($n - 1, $lower + 1);

        return (float) $values[$lower] + ($position - $lower) * ((float) $values[$upper] - (float) $values[$lower]);
    }

    /**
     * Mean and variance (sample, n − 1) of a group from its sums. Visitors
     * who bought nothing count as zeros: they're in n but add nothing to the
     * sums.
     *
     * @param array{n: int, sum: float, sumSq: float} $group
     * @return array{n: int, mean: float, variance: float}
     */
    public static function moments(array $group): array
    {
        $n = (int) $group['n'];
        if ($n <= 0) {
            return ['n' => 0, 'mean' => 0.0, 'variance' => 0.0];
        }
        $mean = $group['sum'] / $n;
        $variance = $n > 1 ? max(0.0, ($group['sumSq'] - $n * $mean * $mean) / ($n - 1)) : 0.0;

        return ['n' => $n, 'mean' => $mean, 'variance' => $variance];
    }

    /**
     * Welch's t-test for a difference between two averages (B − A), each
     * group given by its sums. Doesn't assume equal variances.
     *
     * @param array{n: int, sum: float, sumSq: float} $a
     * @param array{n: int, sum: float, sumSq: float} $b
     * @return array{meanA: float, meanB: float, difference: float, standardError: float, t: float,
     *     df: float, pValue: float}|null Null when either group has under 2 visitors or neither varies
     */
    public static function welchTest(array $a, array $b): ?array
    {
        $ma = self::moments($a);
        $mb = self::moments($b);
        if ($ma['n'] < 2 || $mb['n'] < 2) {
            return null;
        }
        $va = $ma['variance'] / $ma['n'];
        $vb = $mb['variance'] / $mb['n'];
        $se = sqrt($va + $vb);
        if ($se <= 0) {
            return null;
        }

        $difference = $mb['mean'] - $ma['mean'];
        $t = $difference / $se;
        // Welch–Satterthwaite
        $df = ($va + $vb) ** 2 / (
            ($va > 0 ? $va * $va / ($ma['n'] - 1) : 0) + ($vb > 0 ? $vb * $vb / ($mb['n'] - 1) : 0)
        );

        return [
            'meanA' => $ma['mean'],
            'meanB' => $mb['mean'],
            'difference' => $difference,
            'standardError' => $se,
            't' => $t,
            'df' => $df,
            'pValue' => self::studentTPValue($t, $df),
        ];
    }

    /**
     * Range for a relative change between two independent averages, B / A − 1
     * (Fieller's method): the changes r that a test of B against (1 + r) × A
     * doesn't rule out. It holds 0% only when a test of the difference between
     * the two doesn't find one, so a winner's range never includes a loss
     * (the delta method's could, R19-N5).
     *
     * When A isn't clearly above zero, the ratio has no finite upper limit.
     * A delta approximation here could show a certain loss on just two large orders.
     *
     * @return array{lift: float, lower: float, upper: float}|null As proportions (0.12 = 12%), null if unbounded
     */
    public static function liftInterval(
        float $meanA,
        float $standardErrorA,
        float $meanB,
        float $standardErrorB,
        float $confidence = 0.95,
    ): ?array {
        if ($meanA <= 0) {
            return null;
        }
        $ratio = $meanB / $meanA;
        $z = self::normalQuantile(1 - (1 - $confidence) / 2);

        $varianceA = ($z * $standardErrorA) ** 2;
        $varianceB = ($z * $standardErrorB) ** 2;
        $divisor = $meanA ** 2 - $varianceA;
        if ($divisor <= 0) {
            return null;
        }
        $spread = sqrt(max(0.0, $meanA ** 2 * $varianceB + $meanB ** 2 * $varianceA - $varianceA * $varianceB));
        $lower = ($meanA * $meanB - $spread) / $divisor - 1;
        $upper = ($meanA * $meanB + $spread) / $divisor - 1;

        // An average per visitor can't fall more than 100%
        return ['lift' => $ratio - 1, 'lower' => max(-1.0, $lower), 'upper' => $upper];
    }

    /**
     * Visitors needed in each group to detect a relative change in an
     * average per visitor, two-sided: (z(1 − α/2) + z(power))² × 2σ² / (MDE × mean)²
     */
    public static function sampleSizeForMean(
        float $mean,
        float $variance,
        float $relativeEffect,
        float $confidence,
        float $power = 0.80,
    ): ?int {
        if ($mean <= 0 || $variance <= 0 || $relativeEffect <= 0) {
            return null;
        }
        $z = self::normalQuantile(1 - (1 - $confidence) / 2) + self::normalQuantile($power);

        return (int) ceil($z * $z * 2 * $variance / ($relativeEffect * $mean) ** 2);
    }

    /**
     * A ratio of two averages over the same buyers (average order = revenue
     * ÷ orders) and its variance, by the delta method:
     * Var(R/O) ≈ (σR² − 2 r σRO + r² σO²) / (n μO²)
     *
     * @param array{n: int, sumR: float, sumRR: float, sumO: float, sumOO: float, sumRO: float} $buyers
     * @return array{ratio: float, variance: float}|null Null with fewer than 2 buyers
     */
    public static function ratioOfMeans(array $buyers): ?array
    {
        $n = (int) $buyers['n'];
        if ($n < 2 || $buyers['sumO'] <= 0) {
            return null;
        }
        $meanR = $buyers['sumR'] / $n;
        $meanO = $buyers['sumO'] / $n;
        $ratio = $meanR / $meanO;
        $varR = ($buyers['sumRR'] - $n * $meanR * $meanR) / ($n - 1);
        $varO = ($buyers['sumOO'] - $n * $meanO * $meanO) / ($n - 1);
        $covRO = ($buyers['sumRO'] - $n * $meanR * $meanO) / ($n - 1);
        $variance = max(0.0, ($varR - 2 * $ratio * $covRO + $ratio * $ratio * $varO) / ($n * $meanO * $meanO));

        return ['ratio' => $ratio, 'variance' => $variance];
    }

    /**
     * Range for a difference with a known standard error (normal)
     *
     * @return array{difference: float, lower: float, upper: float}
     */
    public static function differenceInterval(float $difference, float $standardError, float $confidence = 0.95): array
    {
        $z = self::normalQuantile(1 - (1 - $confidence) / 2);

        return [
            'difference' => $difference,
            'lower' => $difference - $z * $standardError,
            'upper' => $difference + $z * $standardError,
        ];
    }
}
