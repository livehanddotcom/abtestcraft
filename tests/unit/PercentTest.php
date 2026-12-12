<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\Percent;

class PercentTest extends Unit
{
    public function testSigned(): void
    {
        $shown = ['24.69' => '+25%', '1.2' => '+1%', '0.34' => '+0.3%', '0.02' => '0%', '0' => '0%', '-0.02' => '0%', '-0.6' => '-0.6%', '-12.5' => '-13%', '-100' => '-100%'];
        foreach ($shown as $percent => $expected) {
            $this->assertSame($expected, Percent::signed((float) $percent), (string) $percent);
        }
    }

    public function testRange(): void
    {
        $this->assertSame(['+0.3%', '+31%'], Percent::range(['lower' => 0.3, 'upper' => 31.2]));
        $this->assertNull(Percent::range(['lower' => -100.0, 'upper' => -99.8]), 'Both ends the same as shown');
        $this->assertNull(Percent::range(null));
    }
}
