<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * Which variants clearly differ from the original, once a test has its planned sample.
 *
 * Results are looked at again and again after that (every conversion, every page view of the results). Held to the
 * significance threshold each time, two identical versions got a "winner" in 16% of tests by twice the planned sample
 * and 25% by five times, not the 5% the threshold promises (R19-N1). So most of that 5% is spent on the first look,
 * and a little on all the later ones together: a winner needs 96% at the planned sample (with the default 95%
 * threshold), and 99.9% after it. Two identical versions then get one in under 5% of tests up to ten times the
 * planned sample.
 *
 * What was called stays called while that variant is still on the same side of the original with 80% confidence:
 * otherwise a winner called at 97% would be gone at the next visitor, when 99.9% is needed. (Below 80% it has faded too
 * far to act on. Taking a result back can only make false winners rarer.)
 *
 * Looks are kept as p-values, not as verdicts, so changing the threshold applies to them too.
 */
final class WinnerRule
{
    /** The share of the threshold's chance of a false winner spent on the first look... */
    private const FIRST = 0.8;

    /** ...and the level of each later look, as a share of the same */
    private const LATER = 0.02;

    /** The p-value a result that was called needs to stay so */
    private const HOLD = 0.2;

    /**
     * The p-value a variant needs
     *
     * @param float $alpha The chance of a false winner the threshold allows (0.05 for 95%)
     */
    public static function level(float $alpha, bool $isFirstLook): float
    {
        return $alpha * ($isFirstLook ? self::FIRST : self::LATER);
    }

    /**
     * @param array<string, mixed>|null $looks What was seen before (the `looks` this returned); null at the first look
     * @param array<string, array{p: float, better: bool}> $now Per variant still in the test: its p-value, corrected
     *     for the number of variants, and whether it's ahead of the original
     * @param string $at The time now
     * @return array{called: array, past: array, looks: array<string, mixed>, isFirstLook: bool, isChanged: bool}
     *     `called`: the variants that clearly differ, with the p-value (`p`) and time (`at`) of the look that called
     *     them; `past`: the same for those that were ahead then, and have faded too far since
     */
    public static function judge(?array $looks, array $now, float $alpha, string $at): array
    {
        $isFirstLook = $looks === null;
        $isChanged = $isFirstLook;
        $looks ??= ['at' => $at, 'first' => $now, 'later' => []];

        $called = $past = [];
        foreach ($now as $key => $current) {
            $first = $looks['first'][$key] ?? null;
            if ($first !== null && $first['better'] && $first['p'] <= self::level($alpha, true)) {
                $past[$key] = ['p' => $first['p'], 'at' => $looks['at']];
            }
            if (self::stands($first, $current, self::level($alpha, true))) {
                $called[$key] = ['p' => $first['p'], 'at' => $looks['at']];
                continue;
            }
            $level = self::level($alpha, false);
            $later = $looks['later'][$key] ?? null;
            if (!$isFirstLook && $current['p'] <= $level && !self::stands($later, $current, $level)) {
                $later = $looks['later'][$key] = $current + ['at' => $at];
                $isChanged = true;
            }
            if ($later !== null && $later['better'] && $later['p'] <= $level) {
                $past[$key] = ['p' => $later['p'], 'at' => $later['at']];
            }
            if (self::stands($later, $current, $level)) {
                $called[$key] = ['p' => $later['p'], 'at' => $later['at']];
            }
        }

        return [
            'called' => $called,
            'past' => array_diff_key($past, $called),
            'looks' => $looks,
            'isFirstLook' => $isFirstLook,
            'isChanged' => $isChanged,
        ];
    }

    /**
     * @param array{p: float, better: bool}|null $look
     * @param array{p: float, better: bool} $now
     */
    private static function stands(?array $look, array $now, float $level): bool
    {
        return $look !== null && $look['p'] <= $level && $look['better'] === $now['better']
            && $now['p'] <= max(self::HOLD, $level);
    }
}
