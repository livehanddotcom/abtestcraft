<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * Relative changes as the results page and the emails show them
 */
class Percent
{
    /**
     * A whole percentage with its sign ("+24%", "-3%"), or one decimal below 1% ("+0.3%"): rounded first, so a small
     * change never shows as "+0%" or "-0%"
     */
    public static function signed(float $percent): string
    {
        $rounded = round($percent, abs($percent) < 1 ? 1 : 0);

        return match (true) {
            $rounded > 0 => '+' . $rounded,
            $rounded < 0 => (string) $rounded,
            default => '0',
        } . '%';
    }

    /**
     * The two ends of a range, or null when they're the same as shown ("between -100% and -100%" says nothing)
     *
     * @param array{lower: float, upper: float}|null $range
     * @return array{0: string, 1: string}|null
     */
    public static function range(?array $range): ?array
    {
        if ($range === null) {
            return null;
        }
        $ends = [self::signed($range['lower']), self::signed($range['upper'])];

        return $ends[0] !== $ends[1] ? $ends : null;
    }
}
