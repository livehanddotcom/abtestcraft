<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Rules;

/**
 * A page's address, and what its cookie says about it for Cloudflare's rule
 */
final class CloudflareAddressTest extends Unit
{
    public function testAPagesShape(): void
    {
        $shapes = [
            '/' => '1-', '/a' => '1', '/a/' => '2-', '/a/b' => '2', '/a/b/' => '3-', '/a/b/c/d/e/f' => '6',
            '/a/b/c/d/e/f/' => null, '' => null, 'a' => null, '//a' => null, '/a//b' => null, '/a/../b' => null,
            '/a/.' => null, '/a;b' => null, '/a,b' => null, '/a b' => null, "/a\n" => null, '/%C3%A9' => '1',
            '/.well-known' => '1', '/' . str_repeat('a', 1000) => null,
        ];
        foreach ($shapes as $path => $shape) {
            $this->assertSame($shape, Rules::shape((string) $path), (string) $path);
        }
    }

    public function testHostAndPath(): void
    {
        $addresses = [
            'https://www.Example.com:8443/caf%C3%A9?a=/b#c' => ['www.example.com:8443', '/caf%C3%A9'],
            'HTTP://example.com' => ['example.com', '/'],
            'https://example.com?a=1' => ['example.com', '/'],
            'https://example.com#a' => ['example.com', '/'],
            '/pricing/?a=http://x/y' => ['', '/pricing/'],
            '?a=1' => ['', '/'],
            '//example.com/a' => ['', '//example.com/a'],
        ];
        foreach ($addresses as $url => $expected) {
            $this->assertSame($expected, [Address::host($url), Address::path($url)], $url);
        }
    }
}
