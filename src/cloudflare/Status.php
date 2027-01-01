<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use livehand\abtestcraft\ABTestCraft;

/**
 * Whether Cloudflare is connected and works, in words: for the settings page, the console and "Get help"
 */
final class Status
{
    /** What's true once somebody has disconnected, whatever is left at Cloudflare: a copy is kept for eleven minutes */
    public const DISCONNECTED = 'Disconnected: within about ten minutes, every page comes from this server again.';

    /** To whoever was connecting or checking it while somebody else did that */
    public const OVERTAKEN = 'Somebody disconnected the site from Cloudflare while this was running. It’s still '
        . 'disconnected.';

    /** ... and the other way round, while the rules were to be removed */
    public const RECONNECTED = 'Somebody connected the site to Cloudflare again while this was running. It’s still '
        . 'connected, and its rules are still there.';

    /**
     * What the settings page's part about Cloudflare shows. Finished values, as the template can't make them itself:
     * which classes Twig's create() accepts depends on the Craft version (5.9.0 to 5.9.18 accept none of these).
     *
     * @return array<string, mixed>
     */
    public static function forSettings(): array
    {
        return [
            'hosts' => array_map(self::withList(...), self::ofHosts()),
            'canSignIn' => Login::isOffered(),
            'hasToken' => Setup::token() !== '',
            'rewriteWhen' => Rules::rewriteWhen(),
            'rewriteTo' => Rules::rewriteTo(),
            'cacheWhen' => Rules::cacheWhen(),
        ];
    }

    /**
     * Each host the sites are on: since when it's connected, and its last check
     *
     * @param bool $isDetailed Whether the text may have an address or an answer of Cloudflare's in it
     * @return array<string, array{
     *     host: string, since: int|null, isPassed: bool|null, needsRules: bool, text: string, time: int|null,
     *     address: string
     * }> `needsRules`: the ones for new visitors aren't right, and connecting again can change that
     */
    public static function ofHosts(bool $isDetailed = true): array
    {
        $hosts = [];
        foreach (Setup::hosts() as $host => $address) {
            $last = ABTestCraft::getInstance()->cloudflareCheck->last($address);
            $text = $last === null
                ? 'Not checked yet.'
                : self::explain($last['result'], $isDetailed ? $last['detail'] : '');
            // (Of a page that isn't on Cloudflare's list, it says nothing)
            $forNew = $last === null || $last['forNew'] === Probe::PASSED
                || ($last['forNew'] === Probe::NOT_LISTED && !Check::isListed($last['address']))
                ? null : $last['forNew'];
            $problem = PageList::problem($host);
            $hasEnded = PageList::hasEnded($host) && !PageList::needsNobody($host);
            $still = 'New visitors still get their first page from this server: ';
            $sentences = [$text, match (true) {
                $problem !== null && Connection::pages($host) !== null => 'The list of tested pages at Cloudflare '
                    . 'couldn’t be renewed'
                    . (Setup::token() === '' ? '.' : ' with the token in the site’s environment.'),
                $problem !== null => "{$still}the list of tested pages isn’t in Cloudflare.",
                $hasEnded => 'New visitors get their first page from this server again: Cloudflare’s list of tested '
                    . 'pages lasts six months, and they’re over. Connect again.',
                $forNew !== null => $still . self::explainForNew($forNew) . '.',
                default => '',
            }, $isDetailed ? $problem : ''];
            $hosts[$host] = [
                'host' => $host,
                'since' => Connection::since($host),
                'isPassed' => $last === null ? null : $last['result'] === Probe::PASSED,
                'needsRules' => $problem !== null || $hasEnded
                    || in_array($forNew, [Probe::NOT_LISTED, Probe::QUERY_LOST], true),
                'text' => implode(' ', array_filter($sentences)),
                'time' => $last['time'] ?? null,
                'address' => $last['address'] ?? $address,
            ];
        }

        return $hosts;
    }

    /**
     * Also what connecting again would change about Cloudflare's list of tested pages: which are missing on it, and
     * which aren't tested any more. Nothing where a token in the environment has that done without anybody, or where
     * the text says already that the list has ended.
     *
     * @param array{host: string, since: int|null} $host
     * @return array<string, mixed>
     */
    private static function withList(array $host): array
    {
        ['host' => $name, 'since' => $since] = $host;
        $isSaid = $since === null || PageList::needsNobody($name) || PageList::hasEnded($name);
        $listed = $isSaid ? null : Connection::pages($name);

        return $host + [
            'missing' => $listed === null ? [] : PageList::missing($name),
            'over' => $listed === null ? [] : array_values(array_diff($listed['paths'], PageList::of($name))),
            'isEnding' => $listed !== null && $listed['paths'] !== [] && $listed['until'] < time() + PageList::RENEWED,
        ];
    }

    /** What a check's result means, and what to do about it */
    public static function explain(string $result, string $detail = ''): string
    {
        $answer = $detail === '' ? '' : " ($detail)";

        return match ($result) {
            Probe::PASSED => 'It works: Cloudflare keeps a copy of each version, and keeps them apart.',
            'not-cloudflare' => 'The check didn’t go through Cloudflare. In Cloudflare’s DNS settings, this host has '
                . 'to be proxied (the orange cloud). If it is, this server finds the host by itself, for example with '
                . 'its hosts file.',
            'challenged' => "Cloudflare or a firewall stopped the check$answer, most likely as a bot. In Cloudflare, "
                . 'add an IP Access Rule that allows this server’s IP address.',
            'no-answer' => "The check didn’t get the page$answer. The site’s base URL has to be the address visitors "
                . 'end up at, with no redirect or login in front of it.',
            'not-rewritten' => 'Cloudflare doesn’t use the first rule. Connect again. If the rule is there, another '
                . 'URL Rewrite Rule after it changes the query string too: the last one wins.',
            'not-kept' => 'The first rule works, but Cloudflare doesn’t keep the copies. Connect again, and make sure '
                . 'the second rule is the last one under Cache Rules and Development Mode is off.',
            'mixed' => 'Cloudflare would give visitors of one version the copy of another, because something there '
                . 'ignores the query string: a page rule, the zone’s Caching Level (it has to be Standard) or a cache '
                . 'rule. To leave the copies out of a cache rule, put brackets around its expression and add: and not '
                . 'starts_with(http.request.uri.query, "' . Rules::PARAM . '=")',
            'browser-ttl' => "Cloudflare tells browsers to keep tested pages$answer. In the second rule, Browser TTL "
                . 'has to be “Respect origin”, and the rule has to be the last one under Cache Rules.',
            'private-kept' => 'Cloudflare also keeps pages that are only for one visitor. The second rule has to be '
                . 'the last one under Cache Rules, and to use the site’s own cache-control header.',
            'kept-for-all' => 'Cloudflare hands out this page from its own cache though the site says not to, so '
                . 'everyone gets the same version. Purge the page in Cloudflare. If this comes back, a cache rule or '
                . 'page rule there ignores the site’s cache-control header: leave tested pages out of it.',
            'session' => 'Visitors with a session, such as a login or a cart, would get a shared copy: the first rule '
                . 'doesn’t know the site’s session cookie. Connect again.',
            Check::DOUBTED => 'Visitors were shown another version than theirs, so this page’s copies are off for a '
                . 'day.',
            default => "This server couldn’t reach the page$answer.",
        };
    }

    /** Why people who are new don't get copies of a page (FirstCopies::obstacle(), Check::obstacleForNew()) */
    public static function explainForNew(string $obstacle): string
    {
        return match ($obstacle) {
            FirstCopies::NOT_FOR_ALL => 'the test isn’t for all visitors',
            FirstCopies::CONSENT => 'they’re asked for consent first',
            FirstCopies::SPLIT => 'Cloudflare can’t share out this split. It can at 50/50, 75/25, and three or four '
                . 'versions with the same share',
            FirstCopies::OWN_RULES => 'the site’s own code says who gets which version',
            Check::UNCHECKED => 'the page’s address hasn’t been checked yet',
            Check::UNREPORTED => 'no visitor’s browser has reported this page lately',
            Probe::NOT_LISTED => 'Cloudflare’s third rule doesn’t name this page, or its six months are over. '
                . 'Connect again',
            Probe::QUERY_LOST => 'what ads add to a page’s address doesn’t arrive here. The fourth rule isn’t '
                . 'there, or something after it removes the header ' . NewVisitorRules::QUERY_HEADER,
            'kept-for-new' => 'Cloudflare keeps pages that are only for one of them. A cache rule or page rule there '
                . 'ignores the site’s cache-control header',
            Probe::POLICY => 'the page’s Content-Security-Policy doesn’t let a script that’s written in the page '
                . 'run and report to this site (script-src and connect-src), and their copy needs one',
            'challenged' => 'Cloudflare or a firewall stopped the check for them, most likely as a bot',
            default => 'the check for them didn’t get the page',
        };
    }

    /** Why a version of a page has no copies (Names::obstacles(), Names::obstacleForNew(), Check::unreported()) */
    public static function why(string $obstacle): string
    {
        $isMadeHere = ', and only this server can make one for each visitor';

        return match ($obstacle) {
            Names::NETWORKS => 'no page is ready that visitors in three networks got',
            Names::NOT_FOR_ALL_NEW => 'no page is ready that all of them get: one that people without cookies got '
                . 'in three networks, on phones and on computers',
            Names::ASKS => 'it looks at something about its visitor that can change from one visit to the next',
            Names::DIFFERS => 'it looks at something that isn’t the same for all of them',
            Names::VARIES => 'it says that it depends on something about its visitor (Vary)',
            Names::NO_SCRIPT => 'the plugin’s script isn’t in it as it was made: something changes the page’s HTML',
            Names::FREEFORM => "there’s a Freeform form on it$isMadeHere",
            Names::FORMIE => "there’s a Formie form on it$isMadeHere",
            Names::NONCE => "its scripts have a nonce for the Content-Security-Policy$isMadeHere",
            Names::POLICY => 'its Content-Security-Policy doesn’t let a script that’s written in the page run and '
                . 'report to this site (script-src and connect-src), and a copy needs one',
            Check::UNREPORTED => 'no visitor’s browser has reported it lately',
            default => 'there’s a security token of each visitor’s own in it, like a form’s (from Craft 5.1 on, the '
                . 'setting asyncCsrfInputs has a script load that)',
        };
    }
}
