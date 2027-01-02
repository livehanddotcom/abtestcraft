<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\cloudflare\PagePolicy;

/**
 * Whether a page's Content-Security-Policy lets the script in a copy run, and report the page: as browsers read it
 */
final class CloudflarePagePolicyTest extends Unit
{
    private const SCRIPTS = "script-src 'unsafe-inline'";

    /**
     * @dataProvider policiesForScripts
     * @dataProvider policiesForReports
     * @param string[] $policies
     */
    public function testWhetherAPageCanBeReported(bool $isAllowed, array $policies, string $html = ''): void
    {
        $this->assertSame($isAllowed, self::isAllowed($policies, html: $html));
    }

    public static function policiesForScripts(): array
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
            '... which older browsers don’t know' => [false, ["script-src 'self'; script-src-elem 'unsafe-inline'"]],
            '... and both allow it' => [true, ["default-src 'self' 'unsafe-inline'; script-src-elem 'unsafe-inline'"]],
            'one with a letter that browsers don’t take' => [
                false, ["default-src 'self'; script-src 'unsafe-inline' https://bücher.example"],
            ],
            '... which older ones do' => [false, ["script-src 'self' https://bücher.example; img-src 'self'"]],
            '... in what’s about something else' => [
                true, ["script-src 'unsafe-inline'; img-src 'self' https://bücher.example"],
            ],
            'a nonce, which goes before' => [false, ["script-src 'unsafe-inline' 'nonce-abc123'"]],
            'a hash, too' => [false, ["Script-Src 'unsafe-inline' 'sha256-abc='"]],
            'trust passed on' => [false, ["script-src 'unsafe-inline' 'strict-dynamic'"]],
            'two of them: both count' => [false, ["script-src 'unsafe-inline'", "script-src 'self'"]],
            'two in one header' => [false, ["script-src 'unsafe-inline', default-src 'none'"]],
            '... of which the second forbids it' => [false, ["frame-ancestors 'self', script-src 'self'"]],
            '... that both allow it' => [true, ["script-src 'unsafe-inline', img-src *"]],
            'the first of two rules alike counts' => [true, ["script-src 'unsafe-inline'; script-src 'self'"]],
            'in the page' => [false, [], $meta('script-src &#039;self&#039;')],
            'in the page, and allowed' => [true, [], $meta("script-src 'unsafe-inline'")],
            '... with its quotes encoded' => [true, [], $meta('script-src &#039;unsafe-inline&#039;')],
            'in the page, with a comma that belongs to it' => [false, [], $meta("script-src 'unsafe-inline', img-src *")],
            '... or ends it, in some browsers' => [false, [], $meta("img-src *, script-src 'self'")],
            '... and doesn’t matter' => [true, [], $meta("script-src 'unsafe-inline'; img-src https://a.example, *")],
            'in the page, in a way that can’t be read' => [true, [], '<meta http-equiv=content-security-policy>'],
        ];
    }

    /** The script sends its report to the page's own site */
    public static function policiesForReports(): array
    {
        $only = static fn(string $sources) => [self::SCRIPTS . "; connect-src $sources"];

        return [
            'to the site' => [true, $only("'self'")],
            'to the site and others' => [true, $only("https://api.example.com 'self'")],
            'to others only' => [false, $only('https://api.example.com')],
            'to nobody' => [false, $only("'none'")],
            'to nobody, as it names nobody' => [false, [self::SCRIPTS . '; connect-src']],
            'by default, to others only' => [false, ["default-src 'unsafe-inline' https://cdn.example.com"]],
            'by default, and its own rule goes before' => [
                true, ["default-src 'unsafe-inline' https://cdn.example.com; connect-src 'self'"],
            ],
            'in the page' => [false, [], '<meta http-equiv="Content-Security-Policy" content="connect-src \'none\'">'],
            'in a second policy' => [false, [self::SCRIPTS, "Connect-Src https://api.example.com"]],
            'in a sandbox' => [false, ['sandbox']],
            'in one without cookies' => [false, ['sandbox allow-scripts allow-forms']],
            'in one without scripts' => [false, ['sandbox allow-same-origin']],
            'in one with both' => [true, ['sandbox allow-forms Allow-Scripts allow-same-origin']],
        ];
    }

    /** @dataProvider sources */
    public function testWhichSourcesTakeInTheSite(bool $isIn, string $source, string $address = 'https://Shop.example.com/a'): void
    {
        $this->assertSame($isIn, self::isAllowed([self::SCRIPTS . "; connect-src https://b.example.org $source"], $address));
    }

    public static function sources(): array
    {
        $local = 'http://localhost:8080/a';

        return [
            'everything' => [true, '*'],
            'everything with https' => [true, 'https:'],
            '... which a page without it hasn’t' => [false, 'https:', $local],
            'everything with http, which takes in https' => [true, 'http:'],
            '... also for a page without it' => [true, 'http:', $local],
            'something that isn’t a site' => [false, 'data:'],
            'its name' => [true, 'shop.example.com'],
            'its name in capitals' => [true, 'HTTPS://SHOP.EXAMPLE.COM/'],
            'its address' => [true, 'https://shop.example.com'],
            'its address with http' => [true, 'http://shop.example.com'],
            'its address with https, on a page without it' => [false, 'https://localhost:8080', $local],
            'with the usual port' => [true, 'https://shop.example.com:443'],
            'with any port' => [true, 'shop.example.com:*'],
            'with another port' => [false, 'shop.example.com:8443'],
            'with its own port' => [true, 'localhost:8080', $local],
            'without its port' => [false, 'localhost', $local],
            'all below a name' => [true, '*.example.com'],
            'all below its own name: not itself' => [false, '*.shop.example.com'],
            'all below another name that ends alike' => [false, '*.ample.com'],
            'all names with https' => [true, 'https://*'],
            'the name above' => [false, 'example.com'],
            'another name' => [false, 'https://www.example.com'],
            'one place on it' => [false, 'https://shop.example.com/api/'],
            'a name that isn’t one' => [false, 'shop.example.com?x'],
        ];
    }

    /** @param string[] $policies */
    private static function isAllowed(
        array $policies,
        string $address = 'https://shop.example.com/',
        string $html = '',
    ): bool {
        return PagePolicy::allowsReports("<html><head>$html</head></html>", $policies, $address);
    }
}
