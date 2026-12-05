<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\services\AssignmentService;

/**
 * Picking a version by the traffic split (AssignmentService::pickWeighted()).
 * Cookie validation needs Craft and is covered by the integration tests.
 */
class AssignmentServiceTest extends Unit
{
    public function testEachRollMapsToItsVersion(): void
    {
        $shares = ['control' => 50, 'variant' => 50];
        $this->assertSame('control', AssignmentService::pickWeighted($shares, 1));
        $this->assertSame('control', AssignmentService::pickWeighted($shares, 50));
        $this->assertSame('variant', AssignmentService::pickWeighted($shares, 51));
        $this->assertSame('variant', AssignmentService::pickWeighted($shares, 100));

        $three = ['control' => 34, 'variant' => 33, 'variant2' => 33];
        $this->assertSame('control', AssignmentService::pickWeighted($three, 34));
        $this->assertSame('variant', AssignmentService::pickWeighted($three, 35));
        $this->assertSame('variant', AssignmentService::pickWeighted($three, 67));
        $this->assertSame('variant2', AssignmentService::pickWeighted($three, 68));
    }

    public function testZeroAndFullShares(): void
    {
        for ($roll = 1; $roll <= 100; $roll++) {
            $this->assertSame('control', AssignmentService::pickWeighted(['control' => 100, 'variant' => 0], $roll));
            $this->assertSame('variant', AssignmentService::pickWeighted(['control' => 0, 'variant' => 100], $roll));
        }
    }

    /**
     * Over many random rolls, each version gets close to its share
     * (chi-squared goodness of fit, far beyond chance at p < 0.001). Seeded,
     * so it can't fail by chance (about 1 run in 250 would, unseeded)
     */
    public function testSplitsAreFollowed(): void
    {
        mt_srand(20261205);
        foreach ([
            ['control' => 50, 'variant' => 50],
            ['control' => 30, 'variant' => 70],
            ['control' => 25, 'variant' => 25, 'variant2' => 25, 'variant3' => 25],
            ['control' => 40, 'variant' => 20, 'variant2' => 40],
        ] as $shares) {
            $counts = array_fill_keys(array_keys($shares), 0);
            $trials = 20000;
            for ($i = 0; $i < $trials; $i++) {
                $counts[AssignmentService::pickWeighted($shares, mt_rand(1, array_sum($shares)))]++;
            }

            $chiSquared = 0.0;
            foreach ($shares as $key => $share) {
                $expected = $trials * $share / array_sum($shares);
                $chiSquared += ($counts[$key] - $expected) ** 2 / $expected;
            }
            // Critical values at p = 0.001 for 1, 2 and 3 degrees of freedom
            $critical = [1 => 10.83, 2 => 13.82, 3 => 16.27][count($shares) - 1];
            $this->assertLessThan($critical, $chiSquared, json_encode([$shares, $counts]));
        }
    }
}
