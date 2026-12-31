<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\ConsentService;

/**
 * The first two rules a site's Cloudflare zone needs, in Cloudflare's own language. They name no page, test or secret,
 * so they're added once and never change: the first asks for the copy a visitor's cookie names, the second lets
 * Cloudflare keep a copy for as long as the server says. The other two are for people who are new (NewVisitorRules).
 */
final class Rules
{
    /** Which copy a visitor gets on one page. Their browser keeps it for that page's address. */
    public const COOKIE = '_abtestcraft_copy';

    /** The same, in the address between Cloudflare and the server: never in the visitor's address bar */
    public const PARAM = '__abtc';

    /** Addresses with more parts than this stay with the server, as each level makes the first rule longer */
    public const LEVELS = 6;

    /** How Craft's cookie of whoever stays signed in ends, and Commerce's of whoever has a cart */
    private const PERSONAL = ['_identity', '_commerce_cart'];

    /**
     * When the first rule applies: someone in a test opening exactly the page their cookie is for
     *
     * @param string[] $others More cookies like personalCookies(), of other sites in the zone
     */
    public static function rewriteWhen(array $others = []): string
    {
        $cookie = self::COOKIE;
        $conditions = [
            'http.request.method eq "GET"',
            'http.request.uri.query eq ""',
            // Opened in a tab, rather than asked for by a script, a frame or a page builder
            'http.request.headers["sec-fetch-dest"][0] eq "document"',
            // The same header as rewriteTo() reads: if only another form of it matched, that would put every cookie
            // in the address
            "http.request.headers[\"cookie\"][0] wildcard \"*$cookie=*~*~*\"",
            // The server takes this one back when a visitor withdraws consent: then no page has a copy for them
            'http.cookie contains "' . AssignmentService::MARKER_COOKIE . '=1"',
            'not http.cookie contains "' . ConsentService::CONSENT_COOKIE . '=0"',
        ];
        $personal = array_unique([...self::personalCookies(), ...$others]);
        // The same text whichever site adds it
        sort($personal);
        foreach ($personal as $name) {
            $conditions[] = "not http.cookie contains \"$name=\"";
        }
        $pages = [];
        for ($parts = 1; $parts <= self::LEVELS; $parts++) {
            // Browsers send a page's cookie to the pages below it too. With no more slashes, it's the page itself.
            $isBelow = 'http.request.uri.path wildcard "' . str_repeat('/*', $parts + 1) . '"';
            $pages[] = "(http.cookie contains \"$cookie=$parts~\" and not $isBelow)";
            $pages[] = "(http.cookie contains \"$cookie=$parts-~\" and ends_with(http.request.uri.path, \"/\")"
                . " and not $isBelow)";
        }

        return '(' . implode(' and ', $conditions) . ' and (' . implode(' or ', $pages) . '))';
    }

    /** What the first rule makes the query string */
    public static function rewriteTo(): string
    {
        return 'wildcard_replace(http.request.headers["cookie"][0], "*' . self::COOKIE . '=*~*~*", "'
            . self::PARAM . '=${3}")';
    }

    /**
     * When the second rule applies: whenever the first or the third did. Nobody gets a copy by following a link to its
     * address: they lack the cookie, or it's in their own address.
     */
    public static function cacheWhen(): string
    {
        [$cookie, $param] = [self::COOKIE, self::PARAM];

        return "((starts_with(http.request.uri.query, \"$param=\") and http.cookie contains \"$cookie=\")"
            . " or (starts_with(http.request.uri.query, \"$param=r\") and not http.cookie contains \"=\""
            . " and not starts_with(raw.http.request.uri.query, \"$param=\")))";
    }

    /** @return string[] The cookies rewriteWhen() was given or knew itself */
    public static function cookiesIn(string $when): array
    {
        preg_match_all('/not http\.cookie contains "([^"]+)="/', $when, $matches);

        return $matches[1];
    }

    /**
     * The first rule as Cloudflare's API takes it (phase http_request_transform)
     *
     * @param string[] $others See rewriteWhen()
     * @return array<string, mixed>
     */
    public static function rewrite(array $others = []): array
    {
        return [
            'description' => 'ABTestCraft 1: returning visitors get the copy of their version',
            'expression' => self::rewriteWhen($others),
            'action' => 'rewrite',
            'action_parameters' => ['uri' => ['query' => ['expression' => self::rewriteTo()]]],
            'enabled' => true,
        ];
    }

    /** @return array<string, mixed> The second (phase http_request_cache_settings) */
    public static function cache(): array
    {
        return [
            'description' => 'ABTestCraft 2: keep those copies for as long as the site says',
            'expression' => self::cacheWhen(),
            'action' => 'set_cache_settings',
            'action_parameters' => [
                'cache' => true,
                'edge_ttl' => ['mode' => 'bypass_by_default'],
                // Or a zone's "Browser Cache TTL", 4 hours by default, has browsers keep a tested page that long
                'browser_ttl' => ['mode' => 'respect_origin'],
            ],
            'enabled' => true,
        ];
    }

    /**
     * What a page's cookie starts with, so that the first rule can tell the page from the ones below it: how many
     * slashes its address has, and a dash if it ends in one. Null for an address that stays with the server.
     */
    public static function shape(string $path): ?string
    {
        // What a cookie's Path can hold, and no address that Cloudflare would tidy up
        if (
            strlen($path) > 1000 || preg_match('~^(?:/[\w.\~%!$&\'()*+=:@-]+)*/?$~D', $path) !== 1
            || preg_match('~/\.{1,2}(/|$)~', $path) === 1
        ) {
            return null;
        }
        $parts = substr_count($path, '/');

        return $parts < 1 || $parts > self::LEVELS ? null : $parts . (str_ends_with($path, '/') ? '-' : '');
    }

    /** @return string[] Cookies of visitors whose page can be their own: a session (a login), "remember me", a cart */
    public static function personalCookies(): array
    {
        $names = [Craft::$app->getConfig()->getGeneral()->phpSessionName, ...self::PERSONAL];
        // (The site can give it a name of its own)
        $cart = ShoppingCart::cookieName();
        $isNamed = array_filter($names, static fn(string $name) => str_ends_with((string) $cart, $name)) !== [];

        return $cart === null || $isNamed ? $names : [...$names, $cart];
    }
}
