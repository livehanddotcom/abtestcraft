<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

/**
 * What a page's Content-Security-Policy lets the plugin's scripts do. A copy of a page needs them: nothing else counts
 * its visitors. Whatever isn't understood here counts as forbidden, and then this server counts them.
 */
final class PagePolicy
{
    /** What a page in a `sandbox` has to be allowed. (Without the second one, it has no cookies.) */
    private const NEEDED = ['allow-scripts', 'allow-same-origin'];

    /**
     * Whether browsers run a script that's written in a page like this one, and let it report the page to the site
     *
     * @param string[] $policies What the page's headers have of it
     * @param string $address The page's own
     */
    public static function allowsReports(string $html, array $policies, string $address): bool
    {
        foreach (self::all($html, $policies) as $rules) {
            $default = $rules['default-src'] ?? null;
            $scripts = $rules['script-src'] ?? $default;
            // (Safari before 15.4 and Firefox before 108 don't know script-src-elem, and go by the other one)
            $isAllowed = self::canRun($scripts) && self::canRun($rules['script-src-elem'] ?? $scripts)
                && self::canSend($rules['connect-src'] ?? $default, $address)
                && array_diff(self::NEEDED, $rules['sandbox'] ?? self::NEEDED) === [];
            if (!$isAllowed) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every policy has to allow it
     *
     * @param string[] $policies
     * @return list<array<string, string[]>> Of each, what it says by directive, in small letters
     */
    private static function all(string $html, array $policies): array
    {
        // (A policy can also be in the page: `<meta http-equiv="Content-Security-Policy" content="...">`)
        preg_match_all('/<meta\b[^>]*\bcontent-security-policy\b[^>]*>/i', $html, $tags);
        foreach ($tags[0] as $tag) {
            $policies[] = preg_match('/\bcontent\s*=\s*(["\'])(.*?)\1/is', $tag, $match) === 1
                ? html_entity_decode($match[2], ENT_QUOTES)
                : '';
        }
        $all = [];
        foreach (explode(',', strtolower(implode(',', $policies))) as $policy) {
            $rules = [];
            // (Browsers leave out a directive with anything but ASCII in it)
            foreach (preg_grep('/[^\x00-\x7F]/', explode(';', $policy), PREG_GREP_INVERT) ?: [] as $directive) {
                $words = preg_split('/\s+/', $directive, -1, PREG_SPLIT_NO_EMPTY) ?: [''];
                // (Of two alike, the first counts)
                $rules[$words[0]] ??= array_slice($words, 1);
            }
            $all[] = $rules;
        }

        return $all;
    }

    /** @param string[]|null $sources Null if the policy says nothing about it */
    private static function canRun(?array $sources): bool
    {
        // (With one of the others there, 'unsafe-inline' counts for nothing)
        return $sources === null || (in_array("'unsafe-inline'", $sources, true)
            && preg_grep("/^'(?:nonce-|sha\d+-|strict-dynamic'$)/", $sources) === []);
    }

    /**
     * To the page's own address
     *
     * @param string[]|null $sources
     */
    private static function canSend(?array $sources, string $address): bool
    {
        $isItsOwn = static fn(string $source) => self::isItsOwn($source, strtolower($address));

        return $sources === null || array_filter($sources, $isItsOwn) !== [];
    }

    /** Whether a source in a policy takes in the page's own site: `'self'`, `https:`, `*.example.com` */
    private static function isItsOwn(string $source, string $address): bool
    {
        $of = parse_url($address) ?: [];
        [$scheme, $host] = [$of['scheme'] ?? '', $of['host'] ?? ''];
        // (http takes in https. One with a path isn't for the address that scripts report to.)
        if (in_array($source, ["'self'", '*', "$scheme:", 'http:'], true)) {
            return true;
        }
        $isHost = preg_match('~^(?:(https?)://)?(\*|(?:\*\.)?[a-z\d.-]+)(?::(\d+|\*))?/?$~', $source, $said) === 1;
        [, $saidScheme, $saidHost, $saidPort] = $said + ['', '', '', ''];
        $usual = $scheme === 'https' ? 443 : 80;

        return $isHost
            && in_array($saidScheme, ['', 'http', $scheme], true)
            && ($saidPort === '*' || (int) ($saidPort ?: $usual) === ($of['port'] ?? $usual))
            && ($saidHost === '*' || $saidHost === $host
                || (str_starts_with($saidHost, '*.') && str_ends_with($host, substr($saidHost, 1))));
    }
}
