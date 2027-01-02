<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * One version against another by their conversions alone. If both are the same, everyone who converted got the
 * second one with the chance the traffic split gave it when they came. So it has that share of them, give or take.
 *
 * It doesn't matter how many others there were: some may never have been counted, the split may have been changed, and
 * those who came last may have had less time to convert. A conversion rate needs all of that to be alike for both.
 *
 * For revenue, what each buyer spent takes the place of the 1 that a conversion counts.
 */
final class ConversionsBySplit
{
    /** What the second version has beyond its share (short of it: below 0), and the variance of that by chance alone */
    private float $excess = 0.0;
    private float $variance = 0.0;

    /** What each has, for the other's share of the visitors: one divided by the other is how their rates compare */
    private float $first = 0.0;
    private float $second = 0.0;

    /**
     * Those who came by one traffic split
     *
     * @param float $share The second version's part of the visitors these two got, from 0 to 1
     * @param float $first What the first one's converted visitors add up to: how many they are, or what they spent
     * @param float $second The same for the second one's
     * @param float $squares The squares of all that, added up. (For conversions as many as there are.)
     */
    public function add(float $share, float $first, float $second, float $squares): void
    {
        if ($share <= 0 || $share >= 1) {
            return; // all of them got the same one: nothing to compare
        }
        $this->excess += $second - $share * ($first + $second);
        $this->variance += $share * (1 - $share) * $squares;
        $this->first += $share * $first;
        $this->second += (1 - $share) * $second;
    }

    /** Two-sided */
    public function pValue(): float
    {
        return $this->variance > 0 ? Statistics::chiSquaredPValue($this->excess ** 2 / $this->variance) : 1.0;
    }

    public function isBetter(): bool
    {
        return $this->excess > 0;
    }

    /** How much better the second version does: 0.1 for 10%, below 0 if it does worse */
    public function lift(): float
    {
        return match (true) {
            $this->first > 0 => $this->second / $this->first - 1,
            $this->second > 0 => INF,
            default => 0.0,
        };
    }

    /**
     * What Statistics::mixtureSprtRatio() is for rates. (Here the difference is a relative one: a version that converts
     * 10% better has about that many more of its share.)
     *
     * @param float $tau The relative difference it's most sensitive to
     */
    public function sequentialRatio(float $tau): float
    {
        return $this->variance > 0
            ? Statistics::mixtureRatio($this->excess / $this->variance, 1 / $this->variance, $tau)
            : 0.0;
    }
}
