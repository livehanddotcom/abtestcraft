<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What a visitor told a consent banner, from its cookie. Most banners keep an ID and times with the answers: no two
 * visitors have the same cookie, though they said the same.
 */
final class ConsentAnswers
{
    private const YES_OR_NO = 'true|false|yes|no|allow|deny|granted|denied|accepted|rejected|revoked|0|1';

    /** What banners keep besides the answers, by the end of its name: another one for each visitor or each time */
    private const IDS_AND_TIMES = '/(?:^|[^a-z])(?:uu?|consent|user|visitor|device|session)?-?_?id$|(?:uuid|identifier'
        . '|key|token|stamp|hash|rand|nonce|date|time|utc|expires|expiry|created|updated)$/i';

    /** ... and the same for many: it counts, whatever it looks like */
    private const COUNTS = '/(?:version|ver|revision|count|landingpath)$/i';

    /** An ID or a time by its form: a UUID, a long number, `2026-12-27T10:00:00Z`, `Sun Dec 27 2026 10:00:00 GMT` */
    private const ID_OR_TIME = '~^(?:[\da-f]{8}-(?:[\da-f]{4}-){3}[\da-f]{12}|\d{9,}|[\da-f]{24,}'
        . '|\d{4}-\d\d-\d\d(?:[T ][\d:.]+)?(?: ?(?:Z|UTC|GMT|[+-]\d\d:?\d\d))?'
        . '|(?:[a-z]{3},? )?(?:[a-z]{3} \d{1,2}|\d{1,2} [a-z]{3}),? \d{4} \d\d:[\d:]+(?: [\w:+-]+)?'
        . '(?: \([^()<>"\'&\\\\]*\))?)$~Di';

    /** A value with its names, or one of a list: `"a":"b"`, `a:'b'`, `a=b:c` */
    private const PART = '~(?:"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\'|[^"\'&,;|!{}\[\]\n])++~s';
    private const NAME = '~^\s*(?|"([^"\\\\]*+)"|\'([^\'\\\\]*+)\'|([\w$.\s-]*?))\s*[:=]\s*(?!/)~';
    private const MAX_NAMES = 5;

    /** The yes and no in it, and lists of what was allowed: enough to tell visitors apart who'd see another page */
    public readonly string $short;

    /**
     * All of it as it's written in the cookie, for a page that looks at it. Only IDs and times are left out (each is a
     * `\0`). Null when something else in it looks like one: then only this visitor has it.
     */
    public readonly ?string $exact;

    /** @var string[] The IDs and times: a page with one in it is theirs alone */
    public array $leftOut = [];

    private bool $isRead = true;

    public function __construct(string $cookie)
    {
        $text = self::decoded($cookie);
        $way = self::wayOfWriting($cookie, $text);
        $said = preg_replace_callback(self::PART, fn(array $part) => $this->withoutId($part[0]), $text);
        // (No banner writes a "\0")
        $isExact = $this->isRead && $way !== null && !str_contains($text, "\0");
        $this->exact = $isExact ? "$way\0$said" : null;
        $this->short = self::shortened($text) ?? (string) $this->exact;
    }

    private static function shortened(string $text): ?string
    {
        preg_match_all(
            "/([\\w.-]{1,40})[\"']?\\s*[:=]\\s*[\"']?(" . self::YES_OR_NO . ')(?![\\w.-])/i',
            $text,
            $answers,
            PREG_SET_ORDER,
        );
        preg_match_all('/"[\w.-]{1,40}"\s*:\s*\[["\w\s.,-]*\]/', $text, $lists);
        $said = [...array_map(static fn(array $m) => "$m[1]:$m[2]", $answers), ...$lists[0]];

        return $said === [] ? null : implode(',', $said);
    }

    /** A part of what's in the cookie, with its ID or time left out if it has one */
    private function withoutId(string $part): string
    {
        $names = '';
        $name = null;
        for ($i = 0; $i < self::MAX_NAMES; $i++) {
            $value = trim($part, " \"'");
            // (A short one couldn't be looked for in a page: it counts as it is)
            $isPlain = strlen($value) < Traits::SEARCHABLE || Traits::isPlain($value);
            if ($name !== null && preg_match(self::COUNTS, $name) === 1) {
                return $names . $part;
            }
            $isNamedSo = $name !== null && preg_match(self::IDS_AND_TIMES, $name) === 1;
            $isGenerated = $isNamedSo && !$isPlain && Secrets::isUsual($value);
            if ($isGenerated || preg_match(self::ID_OR_TIME, $value) === 1) {
                $this->leftOut[] = $value;

                return $names . str_replace($value, "\0", $part);
            }
            if (preg_match(self::NAME, $part, $found) !== 1) {
                break;
            }
            $name = $found[1];
            $names .= $found[0];
            $part = substr($part, strlen($found[0]));
        }
        $this->isRead = $this->isRead && $isPlain;

        return $names . $part;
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
     * How the text is written in the cookie: a page may only be able to read one way. Null for one that's unusual, as
     * there's no end to those.
     */
    private static function wayOfWriting(string $cookie, string $text): ?string
    {
        $encoded = rawurlencode($text);
        $asBrowsersDo = ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*'];
        $way = array_search($cookie, [
            'as it is' => $text,
            'encoded' => $encoded,
            'encoded by PHP' => urlencode($text),
            'encoded by a browser' => strtr($encoded, $asBrowsersDo),
            'base64' => base64_encode($text),
        ], true);

        return $way === false ? null : $way;
    }
}
