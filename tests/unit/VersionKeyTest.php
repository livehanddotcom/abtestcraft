<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\versioncache\VersionGuard;
use livehand\abtestcraft\versioncache\VersionKey;
use livehand\abtestcraft\versioncache\VersionSupport;

final class VersionKeyTest extends Unit
{
    public function testOnlyFinalDecisionsHaveKeys(): void
    {
        $test = new Test([
            'id' => 42, 'siteId' => 1, 'uid' => '6B713D02-B1C0-4607-8888-fdc35943b474', 'status' => 'running',
            'dateUpdated' => new \DateTime('@1700000000'),
        ]);
        $g = str_repeat('1', 32);
        $neutral = new Decision(Decision::EXCLUDED, $test);
        $key = VersionKey::fromDecision($neutral, 1, 'abc?x=1', $g);
        self::assertSame("abc/__abtestcraft-42-control-u-6b713d02b1c0-g$g-6553f100?x=1", $key->uri);
        // A test saved while nothing rotated its generation (the switch off in a config file) gets new addresses
        $test->dateUpdated = new \DateTime('@1700000001');
        self::assertNotSame($key->uri, VersionKey::fromDecision($neutral, 1, 'abc?x=1', $g)->uri);
        $test->dateUpdated = null;
        self::assertNull(VersionKey::fromDecision($neutral, 1, 'abc?x=1', $g));
        $test->dateUpdated = new \DateTime('@1700000000');
        self::assertTrue($key->matches((object)['siteId' => 1, 'uri' => $key->uri]));
        self::assertFalse($key->matches((object)['siteId' => 1, 'uri' => $key->uri . '2']));
        self::assertFalse($key->matches((object)['siteId' => 2, 'uri' => $key->uri]));
        self::assertNull(VersionKey::fromDecision($neutral, 2, 'abc', $g));
        self::assertNull(VersionKey::fromDecision($neutral, 1, $key->uri, $g));
        self::assertNull(VersionKey::fromDecision($neutral, 1, '', ''));
        foreach ((new \ReflectionClass(Decision::class))->getConstants() as $kind) {
            $d = new Decision($kind, $test);
            $expected = in_array($kind, [Decision::EXCLUDED, Decision::NOT_JOINING, Decision::SWITCHED_OFF], true);
            self::assertSame($expected, VersionKey::fromDecision($d, 1, '', $g) !== null, $kind);
        }
        $test->uid = null;
        self::assertNull(VersionKey::fromDecision($neutral, 1, '', $g));
    }

    public function testSupportAndOutputBoundaries(): void
    {
        self::assertFalse((new Settings())->versionCache);
        foreach (['5.10.0', '5.10.1', '5.12.9', '6.0.0'] as $old) {
            self::assertFalse(VersionSupport::supports($old));
        }
        self::assertTrue(VersionSupport::supports('5.12.10'));
        self::assertTrue(VersionSupport::supports('5.17.1'));
        self::assertTrue(VersionKey::reserved('a/%5F_abtestcraft-x'));
        self::assertFalse(VersionKey::reserved('a?v=__abtestcraft-x'));
        self::assertTrue(VersionGuard::hasNonce('<style NONCE = "test">'));
        self::assertTrue(VersionGuard::hasNonce("<meta content=\"script-src 'nonce-xxx'\">"));
        self::assertTrue(VersionGuard::hasNonce('', ["script-src 'nonce-xxx'"]));
        self::assertFalse(VersionGuard::hasNonce('<p>nonce</p>'));
        self::assertFalse(VersionGuard::hasNonce('<script>s.nonce=me.nonce;</script>'));
    }
}
