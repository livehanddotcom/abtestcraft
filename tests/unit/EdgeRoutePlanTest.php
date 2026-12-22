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
            self::route('1', 'https://example.com/b'),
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

    public function testMakesOurRoutesHttpsOnlyAndRemovesTwins(): void
    {
        $plan = new EdgeRoutePlan(['example.com/a', 'example.com/b'], [
            self::route('1', 'example.com/a'),
            self::route('2', 'https://example.com/b'),
            self::route('3', 'example.com/b'),
            self::route('4', 'http://example.com/*', 'their-redirect'),
        ], self::US);
        self::assertSame([[], [1 => 'example.com/a'], [3 => 'example.com/b'], []], [
            $plan->add, $plan->repair, $plan->remove, $plan->skipped,
        ]);
    }

    public function testKeepsTheRoutesOfASiteThatIsHeld(): void
    {
        $plan = new EdgeRoutePlan([], [
            self::route('1', 'https://example.com/a'), self::route('2', 'https://example.com/fr/a'),
        ], self::US, ['example.com/' => false, 'example.com/fr/' => true]);
        self::assertSame([1], array_keys($plan->remove));
        $plan = new EdgeRoutePlan([], [
            self::route('1', 'https://example.com/a'), self::route('2', 'https://example.com/fr/a'),
        ], self::US, ['example.com/' => true, 'example.com/fr/' => false]);
        self::assertSame([2], array_keys($plan->remove));
    }

    public function testTakesOverOnlyTheSiteWhoseCheckAddressShowsIt(): void
    {
        $old = 'abtestcraft-00000000';
        $routes = [
            self::route('1', 'https://example.com/fr/_abtc-edge-check', $old),
            self::route('2', 'https://example.com/fr/a', $old), self::route('3', 'https://example.com/fr/gone', $old),
            self::route('4', 'https://example.com/other', $old), self::route('5', 'https://example.com/fr/b', 'theirs'),
        ];
        self::assertNull(EdgeRoutePlan::formerWorker($routes, 'example.com/', self::US));
        self::assertNull(EdgeRoutePlan::formerWorker($routes, 'example.com/fr/', $old));
        self::assertSame($old, EdgeRoutePlan::formerWorker($routes, 'example.com/fr/', self::US));
        $plan = new EdgeRoutePlan(
            ['example.com/fr/_abtc-edge-check', 'example.com/fr/a', 'example.com/fr/b', 'example.com/other'],
            $routes,
            self::US,
            ['example.com/' => false, 'example.com/fr/' => false],
            ['example.com/fr/' => $old],
        );
        self::assertSame([1, 2], array_keys($plan->repair));
        self::assertSame([3], array_keys($plan->remove));
        self::assertSame(['example.com/fr/b', 'example.com/other'], array_keys($plan->skipped));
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
