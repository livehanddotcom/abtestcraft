<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\edge\EdgeRoutePlan;

final class EdgeRoutePlanTest extends Unit
{
    private const US = 'abtestcraft-1a2b3c4d';

    private static function route(string $id, string $pattern, ?string $script = self::US, bool $open = true): array
    {
        return ['id' => $id, 'pattern' => $pattern, 'script' => $script, 'open' => $open];
    }

    public function testAddsRepairsAndRemovesOnlyOurs(): void
    {
        $plan = new EdgeRoutePlan(['example.com/a', 'example.com/b', 'example.com/c', 'example.com/a'], [
            self::route('1', 'example.com/b'),
            self::route('2', 'https://Example.com/c', open: false),
            self::route('3', 'example.com/gone'),
            self::route('4', 'example.com/shop/*', 'their-shop', false),
            self::route('5', 'example.com/assets/*', null, false),
        ], self::US);
        self::assertSame(['example.com/a'], $plan->add);
        self::assertSame(['2' => 'example.com/c'], array_combine(array_map('strval', array_keys($plan->repair)), $plan->repair));
        self::assertSame([3], array_keys($plan->remove));
        self::assertSame([], $plan->skipped);
    }

    public function testLeavesPagesThatAnotherRouteCovers(): void
    {
        $plan = new EdgeRoutePlan(['example.com/shop/sale', 'example.com/free', 'www.example.com/'], [
            self::route('1', 'example.com/shop/*', 'their-shop'),
            self::route('2', 'example.com/free', null),
            self::route('3', '*.example.com/*', 'their-www'),
            // Ours from before theirs was added: theirs wins from now on
            self::route('4', 'example.com/shop/sale'),
        ], self::US);
        self::assertSame([], $plan->add);
        self::assertSame([4], array_keys($plan->remove));
        self::assertStringContainsString('their-shop', $plan->skipped['example.com/shop/sale']);
        self::assertStringContainsString('without a Worker', $plan->skipped['example.com/free']);
        self::assertStringContainsString('their-www', $plan->skipped['www.example.com/']);
    }

    /** @dataProvider patterns */
    public function testMatchesLikeCloudflare(string $pattern, string $address, bool $expected): void
    {
        self::assertSame($expected, EdgeRoutePlan::covers($pattern, $address));
    }

    /** From the table in Cloudflare's routing documentation */
    public static function patterns(): array
    {
        return [
            ['*example.com/*', 'example.com/', true], ['*.example.com/*', 'example.com/', false],
            ['*.example.com/*', 'www.example.com/path', true], ['*example.com/*', 'myexample.com/', true],
            ['example.com', 'example.com/', true], ['example.com', 'example.com/a', false],
            ['https://example.com/path*', 'example.com/path2', true], ['http://example.com/*', 'example.com/a', false],
            ['example.com/Images/*', 'example.com/images/a', false], ['EXAMPLE.com/*', 'example.com/a', true],
            ['example.com/a.b', 'example.com/axb', false],
        ];
    }
}
