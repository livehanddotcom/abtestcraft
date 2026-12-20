<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\models\Settings;

final class EdgeProtocolTest extends Unit
{
    public function testOptInAndLimits(): void
    {
        $settings = new Settings();
        self::assertFalse($settings->edgeMode);
        self::assertSame(30, $settings->edgeMinutes);
        foreach ([0 => false, 1 => true, 120 => true, 121 => false] as $minutes => $valid) {
            $settings->edgeMinutes = $minutes;
            self::assertSame($valid, $settings->validate(['edgeMinutes']));
        }
    }

    public function testCanonicalEncoding(): void
    {
        self::assertSame('-_8', EdgeProtocol::encode("\xfb\xff"));
        self::assertSame(43, strlen(EdgeProtocol::encode(str_repeat('x', 32))));
    }
}
