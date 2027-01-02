<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\CommonHeaders;
use yii\caching\ArrayCache;

/**
 * A header with something in it that looks like a visitor's ID: is it, or do many of them come with the same?
 */
final class CommonHeadersTest extends Unit
{
    private const SECRET = '8f3b21c9d0e1f2a3';
    private const HEADER = 'x-origin-verify';

    private ArrayCache $cache;

    protected function _before(): void
    {
        $this->cache = new ArrayCache();
    }

    /** Whether what a visitor comes with is something several have */
    private function has(string $visitor, string $value = self::SECRET, string $name = self::HEADER): bool
    {
        return (new CommonHeaders($this->cache, 'salt', $visitor))->has($name, $value);
    }

    private function makeCommon(string $value = self::SECRET, string $name = self::HEADER): void
    {
        $came = array_map(fn(string $visitor) => $this->has($visitor, $value, $name), ['Ann', 'Ben', 'Cleo']);
        $this->assertSame([false, false, true], $came, "$name: $value");
    }

    /** What's in the cache about headers, as it's stored */
    private function stored(): string
    {
        return serialize($this->cache->get('abtestcraft.commonHeaders'));
    }

    public function testWhatThreeVisitorsCameWithIsCommon(): void
    {
        $this->makeCommon();
        foreach (['Ann', 'Dan'] as $visitor) {
            $this->assertTrue($this->has($visitor));
        }

        $this->assertFalse($this->has('Ann', '9a4c32d0e1f2a3b4'), 'Another secret');
        $this->assertFalse($this->has('Ann', name: 'x-tunnel'), 'The same in another header');
        $this->assertStringNotContainsString(self::SECRET, $this->stored(), 'A secret isn’t kept as it is');
    }

    public function testOneVisitorsIdIsNotCommonHoweverOftenTheyCome(): void
    {
        for ($visit = 0; $visit < 9; $visit++) {
            $this->assertFalse($this->has('Ann'));
            $this->assertFalse($this->has('Ben'));
        }
        $this->assertSame([], CommonHeaders::names($this->cache));
    }

    public function testEachOfASitesMachinesCanHaveItsOwn(): void
    {
        foreach (range(1, 12) as $machine) {
            $this->makeCommon(md5((string) $machine));
        }
        $this->assertTrue($this->has('Dan', md5('12')));
        $this->assertTrue($this->has('Dan', md5('3')));
        $this->assertFalse($this->has('Dan', md5('2')), 'Ten at once: a secret is changed now and then');
        $this->assertSame([self::HEADER], CommonHeaders::names($this->cache));
    }

    public function testAnIdOfEachVisitorsOwnIsGivenUp(): void
    {
        $this->makeCommon();
        foreach (range(1, 11) as $i) {
            $this->assertFalse($this->has("visitor $i", md5((string) $i)));
        }
        $stored = $this->stored();
        foreach (['Ann', 'Ben', 'Cleo', 'Dan'] as $visitor) {
            $this->assertFalse($this->has($visitor, md5('1')));
        }

        $this->assertSame($stored, $this->stored(), 'Nothing more is remembered about it');
        $this->assertTrue($this->has('Dan'), 'What’s common stays so');
        $this->assertSame([], CommonHeaders::names($this->cache), 'Most visitors still get a page of their own');
    }

    public function testNamesSomeoneMakesUpDoNotFillTheCache(): void
    {
        $this->makeCommon();
        foreach (range(1, 100) as $i) {
            $this->assertFalse($this->has('Eve', self::SECRET, "x-made-up-$i"));
        }
        $this->assertLessThan(2000, strlen($this->stored()));
        $this->assertTrue($this->has('Dan'));
        $this->makeCommon(name: 'x-tunnel');

        $long = 'x-' . str_repeat('long-', 13);
        foreach (['Ann', 'Ben', 'Cleo', 'Dan'] as $visitor) {
            $this->assertFalse($this->has($visitor, name: $long));
        }
        // ... not even if they come as several
        foreach (range(3, 10) as $i) {
            $this->makeCommon(name: "x-made-up-$i");
        }
        $this->assertFalse($this->has('Ann', name: 'x-eleventh'));
        $this->assertStringNotContainsString('x-eleventh', $this->stored());
        $this->assertCount(10, CommonHeaders::names($this->cache));
    }

    public function testItIsLookedAtAnewAfterAWeekWithoutNews(): void
    {
        $lives = [];
        $this->cache = $this->createPartialMock(ArrayCache::class, ['set']);
        $this->cache->method('set')->willReturnCallback(function ($key, $value, $life) use (&$lives) {
            $lives[] = $life;

            return true;
        });
        $this->has('Ann');

        $this->assertSame([7 * 86400], $lives);
    }
}
