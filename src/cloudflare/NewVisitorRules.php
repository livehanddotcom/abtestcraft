<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

/**
 * Two more rules (Rules), for people whose browser has no cookie yet that could name their copy. The third draws a
 * number for them (FirstVisit) and puts it in the address, as the first does with a name. The fourth tells the server
 * what the address had there itself: it needs that whenever it makes the page.
 *
 * The third is for some pages of one host alone (PageList): a page cache in front of PHP, which goes by the address,
 * wouldn't find any other page with a number in it. It ends by itself, so that one that's left behind doesn't cost a
 * site anything for good.
 */
final class NewVisitorRules
{
    /** Where the server gets the visitor's own query string, after a question mark */
    public const QUERY_HEADER = 'X-ABTestCraft-Query';

    /** The parameters that ads and newsletters add to a page's address. Whoever has another gets the page itself. */
    public const AD_PARAMS = [
        'gclid', 'gbraid', 'wbraid', 'gclsrc', 'gad_source', 'gad_campaignid', 'dclid', 'srsltid', '_gl', 'fbclid',
        'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'epik', 'rdt_cid', 'utm_source', 'utm_medium', 'utm_campaign',
        'utm_term', 'utm_content', 'utm_id', 'mc_cid', 'mc_eid', '_hsenc', '_hsmi', '_kx', 'vgo_ee', 'mkt_tok',
        'hsa_acc', 'hsa_cam', 'hsa_grp', 'hsa_ad', 'hsa_src', 'hsa_tgt', 'hsa_kw', 'hsa_mt', 'hsa_net', 'hsa_ver',
    ];

    /** What crawlers have in their names: search engines are to see the original page, as the server gives it to them */
    private const CRAWLERS = ['bot', 'http', 'spider', 'compatible;'];

    /** What Cloudflare takes: a rule's condition can have this many characters */
    private const LONGEST = 4096;

    /** How many days the third rule works once it's put in */
    private const LASTS = 180;

    /**
     * When the third rule applies: someone without any cookie opens one of these pages in a tab. Without any pages,
     * never: a path begins with a slash.
     *
     * @param string $host The site's
     * @param string[] $paths The tested pages', the most important first: as many as there's room for
     */
    public static function numberWhen(string $host, array $paths): string
    {
        if ($paths === []) {
            return '(' . self::ofHost($host) . ' and http.request.uri.path eq "")';
        }
        $ads = implode(' ', array_map(static fn(string $name) => "\"$name\"", self::AD_PARAMS));
        $conditions = [
            self::ofHost($host),
            'http.request.timestamp.sec lt ' . self::until(),
            'http.request.method eq "GET"',
            'http.request.headers["sec-fetch-dest"][0] eq "document"',
            'not http.cookie contains "="',
            ...array_map(
                static fn(string $name) => "not lower(http.user_agent) contains \"$name\"",
                self::CRAWLERS,
            ),
            // (With a "=" in it, as numberTo() goes by that)
            '(http.request.uri.query eq "" or (http.request.uri.query contains "=" and '
                . "all(http.request.uri.args.names[*] in {{$ads}})))",
        ];
        $when = static fn(string $pages) => '(' . implode(' and ', $conditions)
            . " and http.request.uri.path in {{$pages}})";
        $pages = '';
        foreach ($paths as $path) {
            $more = ltrim("$pages \"$path\"");
            if (strlen($when($more)) > self::LONGEST) {
                break;
            }
            $pages = $more;
        }

        return $when($pages);
    }

    /** When a third rule that's put in now ends: the same all day, so that putting it in twice changes nothing */
    public static function until(): int
    {
        return (intdiv(time(), 86400) + 1 + self::LASTS) * 86400;
    }

    /** What only this host's third rule has in it */
    public static function ofHost(string $host): string
    {
        return "http.host eq \"$host\"";
    }

    /** What the third rule makes the query string: `__abtc=r2`, or `__abtc=ra2` if an ad had added something to it */
    public static function numberTo(): string
    {
        return 'concat("' . Rules::PARAM . '=r", wildcard_replace(http.request.uri.query, "*=*", "a"), '
            . 'to_string(hash_in_range(0, ' . FirstVisit::NUMBERS . ', cf.random_seed)))';
    }

    /** When the fourth rule applies */
    public static function queryWhen(): string
    {
        return '(starts_with(http.request.uri.query, "' . Rules::PARAM . '=r"))';
    }

    /** What it puts in the header */
    public static function queryTo(): string
    {
        return 'concat("?", raw.http.request.uri.query)';
    }

    /** @return string[] The pages that numberWhen() was given and had room for */
    public static function pathsIn(string $when): array
    {
        preg_match('/http\.request\.uri\.path in \{([^}]*)\}\)*$/D', $when, $match);
        preg_match_all('/"([^"]+)"/', $match[1] ?? '', $paths);

        return $paths[1];
    }

    /**
     * The third rule as Cloudflare's API takes it (phase http_request_transform). It's switched off without any pages.
     * (Those don't count towards the number of rules a plan has room for.)
     *
     * @param string[] $paths See numberWhen()
     * @return array<string, mixed>
     */
    public static function number(string $host, array $paths): array
    {
        return [
            'description' => "ABTestCraft 3: new visitors of $host get a copy of a version"
                . ($paths === [] ? ' (off while there’s no tested page for them)' : ''),
            'expression' => self::numberWhen($host, $paths),
            'action' => 'rewrite',
            'action_parameters' => ['uri' => ['query' => ['expression' => self::numberTo()]]],
            'enabled' => $paths !== [],
        ];
    }

    /** @return array<string, mixed> The fourth (phase http_request_late_transform) */
    public static function query(): array
    {
        return [
            'description' => 'ABTestCraft 4: the site still gets what ads add to a page’s address',
            'expression' => self::queryWhen(),
            'action' => 'rewrite',
            'action_parameters' => ['headers' => [
                self::QUERY_HEADER => ['operation' => 'set', 'expression' => self::queryTo()],
            ]],
            'enabled' => true,
        ];
    }
}
