<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What tells one page from another, apart from the random IDs many templates and plugins give their elements, new each
 * time a page is made (`{% set id = 'accordion-' ~ random(9999) %}`, Formie's `fui-contact-qwerty`).
 *
 * Such an ID only ties a label to its field or a script to its element. So it's compared by its place in the page, but
 * only where it can't be anything else: in the attributes that name an element, in scripts and styles. In a field's
 * value or name, in an address or in the text it makes the page another one.
 *
 * One that only looks random can still choose what's shown (the ID of a HubSpot form). So the values are kept too:
 * SeenPages finds out which of them are others each time.
 */
final class Fingerprint
{
    /** Formie's forms are known to have random ones: six letters */
    private const FORMIE = '/^fui-\w+-[a-z]{6}(?=-|$)/i';

    /** IDs told apart; any more are looked at as one */
    private const MAX_IDS = 60;

    /** What an element's ID is used in, apart from scripts and styles */
    private const NAMES = 'id|for|form|list|headers|usemap|popovertarget|commandfor|aria-[\w-]+|data-[\w-]+|on\w+'
        . '|x-[\w:.-]+|[@:][\w:.-]+|hx-target|hx-swap-oob';

    /** How much of a page difference() shows, in bytes */
    private const DIFFERENCE = 100;

    /**
     * @param string $hash The page, with each ID that looks random only by its place
     * @param array<string, string> $ids These IDs as hashes, by what comes before the random part and a number
     */
    public function __construct(public readonly string $hash, public readonly array $ids = [])
    {
    }

    public static function of(string $page): self
    {
        $page = self::withoutDrawingsNames($page);
        $ids = self::randomIds($page);
        $values = [];
        $numbers = [];
        foreach (preg_grep(self::FORMIE, $ids, PREG_GREP_INVERT) ?: [] as $id) {
            $name = (string) preg_replace(
                '/(?:^|(?<=[^a-z\d]))(?:[a-z\d]*\d{3}|(?=[a-z]*\d)(?=\d*[a-z])[a-z\d]{5}).*$/is',
                '',
                $id,
            );
            $numbers[$name] = ($numbers[$name] ?? 0) + 1;
            $place = count($values) < self::MAX_IDS ? "$name $numbers[$name]" : 'more';
            $values[$place] = substr(md5(($values[$place] ?? '') . $id), 0, 8);
        }

        return new self(md5(self::numbered($page, $ids)), $values);
    }

    /**
     * @param string[] $ids
     * @return string The page with a number for each of them, wherever it's the name of an element
     */
    private static function numbered(string $page, array $ids): string
    {
        if ($ids === []) {
            return $page;
        }
        $number = 0;
        $numbered = [];
        foreach ($ids as $id) {
            $numbered[$id] = "\0" . $number++ . "\0";
        }
        // (A script without an end goes on to the end of the page, as in a browser)
        $pattern = '~<(script|style)\b[^>]*+(?:>(?:.*?</\1>|.*+)|\z)'
            . '|\s(?:' . self::NAMES . ')\s*=\s*(?:"[^"]*+"|\'[^\']*+\')'
            . '|\s(?:xlink:)?href\s*=\s*["\']\#[^"\']*+["\']~is';
        if (!preg_match_all($pattern, $page, $found, PREG_OFFSET_CAPTURE)) {
            return $page;
        }
        $places = array_column($found[0], 0);
        // (All at once: with thousands of IDs, one by one takes seconds)
        $replaced = explode("\1", strtr(implode("\1", $places), $numbered));
        if (count($replaced) !== count($places)) {
            return $page;
        }

        $same = '';
        $from = 0;
        foreach ($found[0] as $i => [$text, $at]) {
            $same .= substr($page, $from, $at - $from) . $replaced[$i];
            $from = $at + strlen($text);
        }

        return $same . substr($page, $from);
    }

    /**
     * Craft puts ten random letters and a dash before every ID and class in a drawing it writes into the page
     * (`{{ svg(entry.icon.one()) }}`), so that no two drawings get in each other's way
     */
    private static function withoutDrawingsNames(string $page): string
    {
        $evened = preg_replace_callback(
            '~(<svg\b[^>]*+>)((?:[^<]++|<(?!/svg))*+)~i',
            static function (array $drawing): string {
                preg_match_all('/\s(?:id|class)\s*=\s*["\']([^"\']+)/i', $drawing[2], $names);
                // (The template can give the drawing itself another class)
                $isNamed = $names[1] === []
                    ? preg_match('/\sid\s*=\s*["\']([a-z]{10}-)/i', $drawing[1], $found)
                    : preg_match('/^\s*([a-z]{10}-)\S*(?:\s+\1\S*)*+\s*$/i', implode(' ', $names[1]), $found);

                return $isNamed === 1 ? str_replace($found[1], "\0-", $drawing[0]) : $drawing[0];
            },
            $page,
        );

        return $evened ?? $page;
    }

    /** How many of the page's elements have an ID that looks random */
    public static function countRandomIds(string $page): int
    {
        return count(self::randomIds($page));
    }

    /**
     * The elements' IDs that look random, in the order they come: with three digits in a row, or a part that mixes
     * letters and digits
     *
     * @return list<string>
     */
    private static function randomIds(string $page): array
    {
        preg_match_all('/\sid\s*=\s*(?:"([^"\s<>]{4,150})"|\'([^\'\s<>]{4,150})\')/i', $page, $found);
        $ids = array_filter(
            array_unique(array_map(static fn($a, $b) => $a . $b, $found[1], $found[2])),
            static fn(string $id) => preg_match('/\D.*\d{3}|\d{3}.*\D/', $id) === 1
                || preg_match('/(?:^|[-_:.])(?=[a-z]*\d)(?=\d*[a-z])[a-z\d]{5,}(?=$|[-_:.])/i', $id) === 1
                || preg_match(self::FORMIE, $id) === 1,
        );

        return array_values($ids);
    }

    /**
     * Where two pages first differ, for people: the last thing they have in common. (Not what differs: that can be
     * the visitor's own.)
     */
    public static function difference(string $page, string $other): ?string
    {
        [$page, $other] = [self::withoutDrawingsNames($page), self::withoutDrawingsNames($other)];
        $page = self::numbered($page, self::randomIds($page));
        $other = self::numbered($other, self::randomIds($other));
        if ($page === $other) {
            return null;
        }
        $same = strspn($page ^ $other, "\0");
        $end = substr($page, max(0, $same - self::DIFFERENCE), min($same, self::DIFFERENCE));

        return trim((string) preg_replace('/\s+/', ' ', mb_scrub(str_replace("\0", '', $end), 'UTF-8')));
    }
}
