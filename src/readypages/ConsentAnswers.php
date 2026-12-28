<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What a visitor told a consent banner, from its cookie. Most banners keep an ID and times with the answers: no two
 * visitors have the same cookie, though they said the same.
 */
final class ConsentAnswers
{
    private const YES_OR_NO = 'true|false|yes|no|allow|deny|granted|denied|0|1';

    /** What banners keep besides the answers, by the end of its name */
    private const BESIDES = '/(?:^|[^a-z])(?:uu?|consent|user|visitor|device|session)?-?_?id$|(?:uuid|identifier|key'
        . '|token|stamp|hash|rand|nonce|date|time|utc|expires|expiry|created|updated|version|ver|revision|count'
        . '|landingpath)$/i';

    /** The yes and no in it, and lists of what was allowed: enough to tell visitors apart who'd see another page */
    public static function in(string $cookie): string
    {
        $text = self::decoded($cookie);
        preg_match_all(
            "/([\\w.-]{1,40})[\"']?\\s*[:=]\\s*[\"']?(" . self::YES_OR_NO . ')(?![\\w.-])/i',
            $text,
            $answers,
            PREG_SET_ORDER,
        );
        preg_match_all('/"[\w.-]{1,40}"\s*:\s*\[["\w\s.,-]*\]/', $text, $lists);
        $said = [...array_map(static fn(array $m) => "$m[1]:$m[2]", $answers), ...$lists[0]];

        return $said === [] ? (string) self::all($cookie) : implode(',', $said);
    }

    /**
     * Everything it says apart from IDs and times, for a page that looks at it. Null when something's left that looks
     * like one: then only this visitor has it.
     */
    public static function all(string $cookie): ?string
    {
        $text = self::decoded($cookie);
        $data = json_decode($text, true);
        $said = [];
        foreach (is_array($data) ? self::flat($data) : self::pairs($text) as [$name, $value]) {
            if (preg_match(self::BESIDES, $name) === 1 || self::isIdOrTime($value)) {
                continue;
            }
            if (strlen($name) > 80 || !Traits::isPlain($value)) {
                return null;
            }
            $said[] = "$name:$value";
        }

        return implode("\n", $said);
    }

    private static function decoded(string $cookie): string
    {
        for ($i = 0; $i < 2 && preg_match('/%[\da-f]{2}/i', $cookie) === 1; $i++) {
            $cookie = urldecode($cookie);
        }
        if (preg_match('~^[\w+/-]{16,}={0,2}$~', $cookie) === 1) {
            $text = base64_decode(strtr($cookie, '-_', '+/'), true);
            if (is_string($text) && preg_match('/^[{\[].*[}\]]$/s', $text) === 1 && mb_check_encoding($text, 'UTF-8')) {
                return $text;
            }
        }

        return $cookie;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<array{string, string}> Each value with its name, whatever it's inside of
     */
    private static function flat(array $data, string $inside = ''): array
    {
        $found = [];
        foreach ($data as $name => $value) {
            $name = "$inside$name";
            if (is_array($value)) {
                array_push($found, ...self::flat($value, "$name/"));
            } else {
                $found[] = [$name, is_string($value) ? $value : (string) json_encode($value)];
            }
        }

        return $found;
    }

    /** @return list<array{string, string}> Of `{stamp:'a1b2',necessary:true}`, `groups=C0001:1,C0002:0&version=6` */
    private static function pairs(string $text): array
    {
        $found = [];
        foreach (preg_split('/[&,;|!{}\[\]\n]+/', $text) ?: [] as $part) {
            $names = [];
            $value = trim($part);
            while (preg_match('~^["\']?([\w$.\s-]*?)["\']?\s*[=:]\s*(?!/)(.*)$~s', $value, $m) === 1) {
                $names[] = $m[1];
                $value = $m[2];
                if (preg_match(self::BESIDES, $m[1]) === 1) {
                    break;
                }
            }
            if ($names !== [] || $value !== '') {
                $found[] = [implode('/', $names), trim($value, " \"'")];
            }
        }

        return $found;
    }

    private static function isIdOrTime(string $value): bool
    {
        return preg_match('/^(?:[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}|\d{9,}|[\da-f]{24,})$/i', $value) === 1
            || preg_match('/\b(?:19|20)\d\d\b.*\d\d:\d\d|^\d{4}-\d\d-\d\d/', $value) === 1;
    }
}
