<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\helpers\WinnerRule;

class WinnerRuleTest extends Unit
{
    private const AT = '2026-12-12T10:00:00+00:00';
    private const LATER = '2026-12-20T10:00:00+00:00';

    public function testTheFirstLookNeeds96Percent(): void
    {
        $this->assertSame(['variant'], $this->called(null, ['variant' => [0.039, true]]));
        $this->assertSame([], $this->called(null, ['variant' => [0.041, true]]), 'Past 95%, but not 96%');
        $this->assertSame(['variant'], $this->called(null, ['variant' => [0.039, false]]), 'Clearly worse');
    }

    public function testALaterLookNeedsFarMore(): void
    {
        $first = $this->judge(null, ['variant' => [0.2, true]]);
        $this->assertTrue($first['isFirstLook']);
        $this->assertTrue($first['isChanged']);

        $this->assertSame([], $this->called($first['looks'], ['variant' => [0.0011, true]]));
        $later = $this->judge($first['looks'], ['variant' => [0.0009, true]], at: self::LATER);
        $this->assertSame(['variant' => ['p' => 0.0009, 'at' => self::LATER]], $later['called']);
        $this->assertFalse($later['isFirstLook']);
        $this->assertTrue($later['isChanged'], 'To be written down');

        // The same again changes nothing
        $this->assertFalse($this->judge($later['looks'], ['variant' => [0.0005, true]])['isChanged']);
        $this->assertFalse($this->judge($first['looks'], ['variant' => [0.03, true]])['isChanged']);
    }

    public function testWhatWasCalledStaysCalledUntilItFades(): void
    {
        $looks = $this->judge(null, ['variant' => [0.03, true]])['looks'];
        $still = $this->judge($looks, ['variant' => [0.15, true]], at: self::LATER);
        $this->assertSame(['variant' => ['p' => 0.03, 'at' => self::AT]], $still['called'], 'With when it was called');

        $this->assertSame([], $this->called($looks, ['variant' => [0.25, true]]), 'Under 80% confidence');
        $this->assertSame([], $this->called($looks, ['variant' => [0.15, false]]), 'Behind now');
        $this->assertSame(['variant'], $this->called($looks, ['variant' => [0.0005, false]]), 'Clearly worse now');

        $looks = $this->judge($looks, ['variant' => [0.0005, false]])['looks'];
        $this->assertSame(['variant'], $this->called($looks, ['variant' => [0.1, false]]), 'And that stays too');
    }

    /** R20-W3: a winner people had an email about, that has faded since */
    public function testAPastWinnerIsRemembered(): void
    {
        $looks = $this->judge(null, ['variant' => [0.03, true], 'variant2' => [0.03, false]])['looks'];
        $still = $this->judge($looks, ['variant' => [0.15, true], 'variant2' => [0.15, false]]);
        $this->assertSame([], $still['past'], 'Not while it still is one');
        $faded = $this->judge($looks, ['variant' => [0.5, true], 'variant2' => [0.5, false]]);
        $this->assertSame([], $faded['called']);
        $this->assertSame(['variant' => ['p' => 0.03, 'at' => self::AT]], $faded['past'], 'Not one that was worse');

        // Called at a later look
        $looks = $this->judge(null, ['variant' => [0.3, true]])['looks'];
        $looks = $this->judge($looks, ['variant' => [0.0005, true]], at: self::LATER)['looks'];
        $past = $this->judge($looks, ['variant' => [0.5, true]])['past'];
        $this->assertSame(['variant' => ['p' => 0.0005, 'at' => self::LATER]], $past);
    }

    public function testEachVariantIsRememberedOnItsOwn(): void
    {
        $looks = $this->judge(null, ['variant' => [0.03, true], 'variant2' => [0.3, true]])['looks'];
        $this->assertSame(
            ['variant'],
            $this->called($looks, ['variant' => [0.05, true], 'variant2' => [0.01, true]])
        );
        $this->assertSame(
            ['variant', 'variant2'],
            $this->called($looks, ['variant' => [0.05, true], 'variant2' => [0.001, true]])
        );
        // One that wasn't in the test at the first look (the guardrail had switched it off, say)
        $this->assertSame(['variant3'], $this->called($looks, ['variant3' => [0.0009, true]]));
        $this->assertSame([], $this->called($looks, ['variant3' => [0.03, true]]));
    }

    public function testAChangedThresholdAppliesToWhatWasSeen(): void
    {
        $looks = $this->judge(null, ['variant' => [0.03, true]])['looks'];
        $this->assertSame([], $this->called($looks, ['variant' => [0.03, true]], 0.01), '99%');
        $looks = $this->judge(null, ['variant' => [0.07, true]])['looks'];
        $this->assertSame([], $this->called($looks, ['variant' => [0.07, true]]));
        $this->assertSame(['variant'], $this->called($looks, ['variant' => [0.07, true]], 0.1), '90%');
    }

    /**
     * R19-N1: two identical versions, looked at from the planned sample to five times it. At the threshold itself
     * every time, about 1 test in 4 got a "winner".
     */
    public function testIdenticalVersionsRarelyGetAWinnerHoweverOftenTheyAreLookedAt(): void
    {
        mt_srand(19);
        $runs = 4000;
        $winners = $plain = 0;
        for ($run = 0; $run < $runs; $run++) {
            $looks = null;
            $hasWinner = $isPlainWinner = false;
            $sum = self::normal();
            $sample = 1.0;
            while (true) {
                $z = $sum / sqrt($sample);
                $now = ['variant' => ['p' => Statistics::chiSquaredPValue($z * $z), 'better' => $z > 0]];
                $result = WinnerRule::judge($looks, $now, 0.05, self::AT);
                $looks = $result['looks'];
                $hasWinner = $hasWinner || $result['called'] !== [];
                $isPlainWinner = $isPlainWinner || $now['variant']['p'] <= 0.05;
                if ($sample >= 5) {
                    break;
                }
                $more = $sample * 0.02;
                $sum += self::normal() * sqrt($more);
                $sample += $more;
            }
            $winners += (int) $hasWinner;
            $plain += (int) $isPlainWinner;
        }

        $this->assertLessThan(0.055, $winners / $runs, "{$winners} of {$runs}");
        $this->assertGreaterThan(0.15, $plain / $runs, "At 95% every time: {$plain} of {$runs}");
    }

    private static function normal(): float
    {
        $u = max(1e-12, mt_rand() / mt_getrandmax());

        return sqrt(-2 * log($u)) * cos(2 * M_PI * mt_rand() / mt_getrandmax());
    }

    /**
     * @param array<string, array{float, bool}> $variants p-value and whether it's ahead, per variant
     */
    private function judge(?array $looks, array $variants, float $alpha = 0.05, string $at = self::AT): array
    {
        $now = array_map(fn(array $variant) => ['p' => $variant[0], 'better' => $variant[1]], $variants);
        $result = WinnerRule::judge($looks, $now, $alpha, $at);
        // As it's stored
        $result['looks'] = json_decode((string) json_encode($result['looks']), true);

        return $result;
    }

    private function called(?array $looks, array $variants, float $alpha = 0.05): array
    {
        return array_keys($this->judge($looks, $variants, $alpha)['called']);
    }
}
