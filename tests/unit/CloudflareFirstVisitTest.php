<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\cloudflare\FirstVisit;
use livehand\abtestcraft\cloudflare\JoinScript;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\OwnScript;
use livehand\abtestcraft\readypages\KnownNames;
use livehand\abtestcraft\services\VisitorFilterService;

/**
 * People who are new to the site: the number that Cloudflare draws for them, and what their first page needs
 */
final class CloudflareFirstVisitTest extends Unit
{
    /**
     * @dataProvider splits
     * @param int[] $shares
     * @param string[] $versions By number
     */
    public function testWhichVersionEachNumberGets(array $shares, array $versions): void
    {
        $this->assertSame($versions, FirstVisit::versions($shares));
        $visit = $this->visit(3);
        $this->assertSame(isset($versions[3]), $visit->isShared($shares));
        if ($versions === []) {
            $this->assertNull($visit->version($shares), 'The server draws the version itself');
        }
    }

    public static function splits(): array
    {
        return [
            '50/50' => [['a' => 50, 'b' => 50], ['a', 'a', 'b', 'b']],
            '75/25' => [['a' => 75, 'b' => 25], ['a', 'a', 'a', 'b']],
            '25/75' => [['a' => 25, 'b' => 75], ['a', 'b', 'b', 'b']],
            'everyone gets one' => [['b' => 100], ['b', 'b', 'b', 'b']],
            'three alike' => [['a' => 34, 'b' => 33, 'c' => 33], ['a', 'b', 'c']],
            'four alike' => [['a' => 25, 'b' => 25, 'c' => 25, 'd' => 25], ['a', 'b', 'c', 'd']],
            'half of them, and two quarters' => [['a' => 50, 'b' => 25, 'c' => 25], ['a', 'a', 'b', 'c']],
            '51/49' => [['a' => 51, 'b' => 49], []],
            // One version's visitors would get theirs from Cloudflare more often than the other's
            '60/40' => [['a' => 60, 'b' => 40], []],
            '90/10' => [['a' => 90, 'b' => 10], []],
            'five alike' => [['a' => 20, 'b' => 20, 'c' => 20, 'd' => 20, 'e' => 20], []],
            'two alike and a small one' => [['a' => 45, 'b' => 45, 'c' => 10], []],
            'no version at all' => [[], []],
        ];
    }

    /** What the numbers leave over is drawn so that the split comes out as the test says */
    public function testTheSplitComesOutExactly(): void
    {
        $shares = ['a' => 34, 'b' => 33, 'c' => 33];
        $got = array_count_values(array_map(
            fn(int $i) => (string) $this->visit($i % FirstVisit::NUMBERS)->version($shares),
            range(1, 40_000),
        ));
        foreach ($shares as $version => $share) {
            // (Six standard deviations of what's drawn: 10,000 visits)
            $this->assertEqualsWithDelta(400 * $share, $got[$version], 290);
        }
    }

    /** Whoever comes with one of them, the plugin knows that it's an ad's and not something the page is made from */
    public function testParametersOfAdsAreKnown(): void
    {
        foreach (NewVisitorRules::AD_PARAMS as $name) {
            $this->assertNotNull(KnownNames::clickId($name) ?? KnownNames::campaign($name), $name);
        }
        $this->assertSame(NewVisitorRules::AD_PARAMS, array_unique(NewVisitorRules::AD_PARAMS));
    }

    public function testWhoGetsANumber(): void
    {
        $when = NewVisitorRules::numberWhen('www.example.com', ['/', '/pricing']);
        $this->assertStringContainsString('http.host eq "www.example.com"', $when);
        $this->assertStringEndsWith(' and http.request.uri.path in {"/" "/pricing"})', $when);
        $this->assertSame(['/', '/pricing'], NewVisitorRules::pathsIn($when));
        $this->assertSame(substr_count($when, '('), substr_count($when, ')'));

        // The check comes as a crawler, which gets none, or as anybody else
        preg_match_all('/not lower\(http\.user_agent\) contains "([^"]+)"/', $when, $crawlers);
        $isCrawler = static fn(string $agent) => array_filter(
            $crawlers[1],
            static fn(string $name) => str_contains(strtolower($agent), $name),
        ) !== [];
        $this->assertTrue($isCrawler(VisitorFilterService::OWN_AGENT));
        $this->assertFalse($isCrawler(VisitorFilterService::OWN_AGENT_AS_VISITOR));
        foreach ([
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)',
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'Baiduspider',
        ] as $agent) {
            $this->assertTrue($isCrawler($agent), $agent);
        }
        $this->assertFalse($isCrawler(
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ));
    }

    /** Cloudflare takes conditions up to a length: the first pages have to be on the list then */
    public function testAsManyPagesAsThereIsRoomFor(): void
    {
        $paths = array_map(static fn(int $i) => "/products/a-product-with-a-long-name-$i", range(1, 200));
        $when = NewVisitorRules::numberWhen('www.example.com', $paths);
        $listed = NewVisitorRules::pathsIn($when);
        $this->assertLessThanOrEqual(4096, strlen($when));
        $this->assertGreaterThan(4096 - 60, strlen($when));
        $this->assertSame(array_slice($paths, 0, count($listed)), $listed);
        $this->assertGreaterThan(50, count($listed));
    }

    /** (As a minifier leaves it, perhaps: then there's no telling) */
    public function testWhereAPageHasOneOfThePluginsScripts(): void
    {
        $in = static function (string $html): ?array {
            $found = OwnScript::in($html, '<script data-x>var a;</script>');

            return $found === null ? null : [substr($html, 0, $found->inTag), substr($html, $found->end)];
        };
        $rest = '<script>var b;</script></head>';
        $this->assertSame(['<head><script', $rest], $in("<head><script data-x>var a;</script>$rest"));
        $this->assertSame(['<head><script', $rest], $in("<head><script nonce=\"Xy7=\" data-x>var a;</script>$rest"));
        foreach ([
            'it isn’t there' => '<head></head>',
            'twice' => '<script data-x>var a;</script><script nonce="Xy7" data-x>var a;</script>',
            'with something else in its tag' => '<script defer data-x>var a;</script>',
            'only its end' => '<b data-x>var a;</script>',
        ] as $why => $html) {
            $this->assertNull($in($html), $why);
        }
    }

    /** @dataProvider policies */
    public function testWhetherTheScriptMayRun(bool $isAllowed, array $policies, string $html = ''): void
    {
        $this->assertSame($isAllowed, JoinScript::canRunIn("<html><head>$html</head></html>", $policies));
    }

    public static function policies(): array
    {
        $meta = static fn(string $policy) => "<meta http-equiv=\"Content-Security-Policy\" content=\"$policy\">";

        return [
            'none' => [true, []],
            'about something else' => [true, ["frame-ancestors 'self'; upgrade-insecure-requests"]],
            'scripts in the page are allowed' => [true, ["default-src 'self'; script-src 'self' 'unsafe-inline'"]],
            'by default' => [true, ["default-src 'self' 'unsafe-inline'"]],
            'only the site’s files' => [false, ["script-src 'self'"]],
            'by default, only those' => [false, ["default-src https:"]],
            'another rule for elements' => [false, ["script-src 'unsafe-inline'; script-src-elem 'self'"]],
            'a nonce, which goes before' => [false, ["script-src 'unsafe-inline' 'nonce-abc123'"]],
            'a hash, too' => [false, ["Script-Src 'unsafe-inline' 'sha256-abc='"]],
            'trust passed on' => [false, ["script-src 'unsafe-inline' 'strict-dynamic'"]],
            'two of them: both count' => [false, ["script-src 'unsafe-inline'", "script-src 'self'"]],
            'two in one header' => [false, ["script-src 'unsafe-inline', default-src 'none'"]],
            'the first of two rules alike counts' => [true, ["script-src 'unsafe-inline'; script-src 'self'"]],
            'in the page' => [false, [], $meta('script-src &#039;self&#039;')],
            'in the page, and allowed' => [true, [], $meta("script-src 'unsafe-inline'")],
            'in the page, in a way that can’t be read' => [true, [], '<meta http-equiv=content-security-policy>'],
        ];
    }

    private function visit(int $number): FirstVisit
    {
        $visit = (new \ReflectionClass(FirstVisit::class))->newInstanceWithoutConstructor();
        (fn() => [$this->number, $this->query] = [$number, ''])->call($visit);

        return $visit;
    }
}
