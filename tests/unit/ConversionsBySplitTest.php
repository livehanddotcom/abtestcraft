<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\ConversionsBySplit;
use livehand\abtestcraft\helpers\Statistics;

/**
 * One version against another by the conversions alone
 */
class ConversionsBySplitTest extends Unit
{
    /** With one split, it's how far the conversions are from it */
    public function testConversionsAreComparedWithTheSplit(): void
    {
        foreach ([[100, 125, 0.5], [4900, 5100, 0.5], [300, 120, 0.25], [20, 10, 0.5]] as [$first, $second, $share]) {
            $result = new ConversionsBySplit();
            $result->add($share, $first, $second, $first + $second);
            $expected = Statistics::goodnessOfFitPValue([$first, $second], [1 - $share, $share]);
            $this->assertEqualsWithDelta($expected, $result->pValue(), 1e-9, "$first and $second");
            $this->assertSame($second * (1 - $share) > $first * $share, $result->isBetter());
            $lift = $second * (1 - $share) / ($first * $share) - 1;
            $this->assertEqualsWithDelta($lift, $result->lift(), 1e-9);
        }
    }

    /**
     * Each part of the conversions goes by the split that its visitors came by. Together, 1,000 of the original's and
     * 600 of the variant's are far from either split. But each part is just as it was split.
     */
    public function testEachPartGoesByItsOwnSplit(): void
    {
        $result = new ConversionsBySplit();
        $result->add(0.1, 900, 100, 1000);
        $result->add(0.5, 500, 500, 1000);
        $this->assertEqualsWithDelta(1.0, $result->pValue(), 1e-9);
        $this->assertEqualsWithDelta(0.0, $result->lift(), 1e-9);

        // 30% better in each part
        $better = new ConversionsBySplit();
        $better->add(0.1, 900, 130, 1030);
        $better->add(0.5, 500, 650, 1150);
        $this->assertTrue($better->isBetter());
        $this->assertLessThan(1e-5, $better->pValue());
        $this->assertEqualsWithDelta(0.3, $better->lift(), 1e-9);
    }

    /** While one version got nobody, conversions say nothing about the other */
    public function testAPartWithOneVersionOnlySaysNothing(): void
    {
        $result = new ConversionsBySplit();
        $result->add(0.5, 100, 130, 230);
        [$pValue, $lift] = [$result->pValue(), $result->lift()];
        $result->add(0.0, 500, 3, 503);
        $result->add(1.0, 0, 800, 800);
        $this->assertSame([$pValue, $lift], [$result->pValue(), $result->lift()]);

        $nothing = new ConversionsBySplit();
        $nothing->add(0.5, 0, 0, 0);
        $this->assertSame([1.0, false, 0.0], [$nothing->pValue(), $nothing->isBetter(), $nothing->lift()]);
        $this->assertSame(0.0, $nothing->sequentialRatio(0.25));
        $nothing->add(0.5, 0, 12, 12);
        $this->assertSame(INF, $nothing->lift());
    }

    /** One large order is less sure than many small ones */
    public function testRevenueGoesByWhatEachBuyerSpent(): void
    {
        $spent = function (int $buyers, float $each): ConversionsBySplit {
            $result = new ConversionsBySplit();
            $result->add(0.5, 10000, 10000 + $buyers * $each, 200 * 100 ** 2 + $buyers * $each ** 2);

            return $result;
        };
        $this->assertEqualsWithDelta(0.3, $spent(30, 100)->lift(), 1e-9);
        $this->assertEqualsWithDelta(0.0477, $spent(30, 100)->pValue(), 0.001);
        $this->assertGreaterThan(0.25, $spent(1, 3000)->pValue());
    }

    /** A drop is as sure by the conversions as it is by the rates, if few convert */
    public function testASequentialRatioIsThatOfTheRates(): void
    {
        foreach ([[200, 120], [200, 150], [200, 200], [2000, 1700]] as [$original, $variant]) {
            $result = new ConversionsBySplit();
            $result->add(0.5, $original, $variant, $original + $variant);
            $visitors = 200000;
            $byRates = Statistics::mixtureSprtRatio(
                $visitors,
                $original,
                $visitors,
                $variant,
                0.25 * ($original + $variant) / 2 / $visitors,
            );
            $this->assertEqualsWithDelta(1.0, log($result->sequentialRatio(0.25)) / log($byRates), 0.02);
        }
    }

    /** Identical versions: as many seem to differ as the p-value says, whatever the splits were */
    public function testChanceAloneIsAsRareAsItSays(): void
    {
        mt_srand(5);
        $found = 0;
        for ($i = 0; $i < 2000; $i++) {
            $result = new ConversionsBySplit();
            foreach ([0.1, 0.5, 0.8] as $share) {
                $second = 0;
                for ($n = 0; $n < 100; $n++) {
                    $second += mt_rand() / mt_getrandmax() < $share ? 1 : 0;
                }
                $result->add($share, 100 - $second, $second, 100);
            }
            $found += $result->pValue() < 0.05 ? 1 : 0;
        }
        $this->assertEqualsWithDelta(0.05, $found / 2000, 0.012);
    }
}
