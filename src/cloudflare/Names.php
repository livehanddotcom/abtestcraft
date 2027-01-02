<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use livehand\abtestcraft\readypages\KnownNames;
use livehand\abtestcraft\readypages\KnownVersion;
use livehand\abtestcraft\readypages\Questions;
use livehand\abtestcraft\readypages\SeenPages;
use livehand\abtestcraft\readypages\Traits;
use livehand\abtestcraft\readypages\Visitor;

/**
 * Which copy of a page Cloudflare may hand to a visitor the next time. Before the server sends a ready page, it looks
 * at everything the page asks about its visitor (SeenPages). Cloudflare can't. So a visitor gets the copy of the page
 * the server has just given them, and only if nothing the page asks can have another answer once they come back.
 */
final class Names
{
    /** Why a version of a page has no copies (obstacles()) */
    public const ASKS = 'asks';
    public const NETWORKS = 'networks';
    public const VARIES = 'varies';
    public const NO_SCRIPT = 'noScript';
    public const POLICY = 'policy';

    /** The same, about what's each visitor's own in it: as OwnValues calls the kinds */
    public const FREEFORM = 'freeform';
    public const FORMIE = 'formie';
    public const NONCE = 'nonce';
    public const TOKEN = 'token';

    /** Why it has none for people who are new to the site, besides what's in the page (obstacleForNew()) */
    public const DIFFERS = 'differs';
    public const NOT_FOR_ALL_NEW = 'notForAllNew';

    private const LENGTH = 20;

    /** Names a version's page has at most (forVisitor()) */
    private const MOST = 10;

    /**
     * Headers with the same value the next time a visitor opens the page in a tab: it's in the address, or what their
     * browser can show. (Or only a script or a service sends it: KnownNames.) Not the browser's name ("Request desktop
     * site" changes that), its language, dark mode or "do not track": someone can switch those between two visits.
     *
     * For people who are new, these are the same if a browser opened the page: Traits::$new.
     */
    private const HEADERS = '/^(?:host|x-forwarded-(?:proto|host|port)|x-original-host|front-end-https'
        . '|accept(?:-encoding)?|sec-fetch-(?:dest|mode))$/';

    /**
     * What a page's copies are named after: the address, the version, and what's in them. So an old copy is never
     * taken for the new one, and a page that's made again the same goes on with the same.
     *
     * @param array{
     *     html: string, headers: array<string, string[]>, values: list<array{int, string, array<int, mixed>}>,
     *     mark: int|null, join: int|null, isBlocked?: bool
     * } $page `isBlocked`: whether its policy keeps a script that's written in it from reporting it (PagePolicy)
     * @return string Or why it can't have any: something in it is each visitor's own, or nothing in it would report
     *         that it was seen
     */
    public static function ofPage(string $address, int $testId, string $label, array $page, string $salt): string
    {
        $data = [$address, $testId, $label, $page['html'], $page['headers']];
        $own = array_column($page['values'], 1);

        return match (true) {
            // (Of several, one that nobody can have a script load)
            $page['values'] !== [] =>
                current(array_intersect([self::FREEFORM, self::FORMIE, self::NONCE], $own)) ?: self::TOKEN,
            $page['isBlocked'] ?? false => self::POLICY,
            $page['mark'] === null || $page['join'] === null => self::NO_SCRIPT,
            array_filter(self::variesBy($page), static fn(string $question) => !self::isSameNextTime($question)) !== []
                => self::VARIES,
            default => substr(hash_hmac('sha256', serialize($data), $salt), 0, self::LENGTH),
        };
    }

    /**
     * The copy a visitor gets. Null unless they'd get one in every version: how long a page takes changes what people
     * do on it, so no version may be the faster one.
     *
     * Cloudflare keeps a copy for as long as people ask for it. One of a version with nine times the visitors would
     * nearly always be there, and the other's often not. So the larger version has nine copies, under as many names,
     * and each is asked for as often as the other version's. A visitor always gets the same.
     *
     * @param array<string, KnownVersion> $versions What's known about the page
     * @param array<string, int> $shares Which share of the visitors each version of the test gets
     */
    public static function forVisitor(
        array $versions,
        array $shares,
        string $label,
        Visitor $visitor,
        string $visitorId,
    ): ?string {
        $names = [];
        foreach (array_keys($shares) as $version) {
            $known = $versions[$version] ?? null;
            $place = $known?->seen->placeFor($visitor);
            if ($place === null || self::askedAgain($known) !== [] || !self::hasName($known->seen->pages()[$place])) {
                return null;
            }
            $names[$version] = $known->seen->pages()[$place]['name'] ?? '';
        }

        return isset($names[$label]) ? self::ofCopy($names[$label], $shares, $label, $visitorId) : null;
    }

    /**
     * Whether a copy a visitor was shown is still of a page their version has, and can have copies of
     *
     * @param array<string, int> $shares See forVisitor()
     */
    public static function isOf(
        KnownVersion $known,
        string $copy,
        array $shares,
        string $label,
        string $visitorId,
    ): bool {
        $copies = array_map(
            static fn(string $name) => isset($shares[$label]) ? self::ofCopy($name, $shares, $label, $visitorId) : null,
            array_column($known->seen->pages(), 'name'),
        );

        return self::askedAgain($known) === [] && in_array($copy, $copies, true);
    }

    /** @param array<string, int> $shares */
    private static function ofCopy(string $page, array $shares, string $label, string $visitorId): string
    {
        $copies = min(self::MOST, max(1, (int) round($shares[$label] / min($shares))));
        $number = hexdec(substr(hash('sha256', $visitorId), 0, 8)) % $copies;

        return 'c' . substr(hash('sha256', "$page.$number"), 0, 19);
    }

    /**
     * Why people who come back can't get copies of a version of a page that's ready, for people
     *
     * @return string[] None if they can
     */
    public static function obstacles(KnownVersion $known): array
    {
        $pages = array_filter($known->seen->pages(), static fn(array $page) => $page['shared']);
        $isNamed = array_filter($pages, static fn(array $page) => self::hasName($page)) !== [];
        $asks = self::askedAgain($known) === [] ? [] : [self::ASKS];
        $inThem = $isNamed ? [] : array_unique(array_filter(
            array_column($pages, 'name'),
            static fn(string $name) => strlen($name) !== self::LENGTH,
        ));

        return [...$asks, ...$inThem] ?: ($isNamed ? [] : [self::NETWORKS]);
    }

    /** The same for people who are new. Null if they can, once the page's address has passed the check. */
    public static function obstacleForNew(KnownVersion $known, int $now): ?string
    {
        $place = $known->seen->placeForNew(false, $now);
        $page = $place === null ? null : $known->seen->pages()[$place];

        return match (true) {
            self::askedOfNew($known) !== [] => self::DIFFERS,
            $page === null => self::NOT_FOR_ALL_NEW,
            self::hasName($page) => null,
            default => ($page['name'] ?? '') ?: self::NOT_FOR_ALL_NEW,
        };
    }

    /** Whether only people who come back can't get copies: it asks for a cookie, say, and nobody new has one */
    public static function isForNewOnly(KnownVersion $known): bool
    {
        return self::obstacles($known) === [self::ASKS] && self::askedOfNew($known) === [];
    }

    /** @return string[] What the page asks that can have another answer the next time: a cookie, whether it's a phone */
    public static function askedAgain(KnownVersion $known): array
    {
        return array_values(array_filter(
            $known->seen->asked(),
            static fn(string $question) => !self::isSameNextTime($question),
        ));
    }

    /**
     * @param bool $hasParameters See placeForNew()
     * @return string[] What the page asks that isn't the same for everyone who's new: whether it's a phone
     */
    public static function askedOfNew(KnownVersion $known, bool $hasParameters = false): array
    {
        return array_values(array_filter(
            $known->seen->asked(),
            static fn(string $question) => !self::isSameForNew($question, $hasParameters),
        ));
    }

    /** @return string[] The parameters of ads that code on the page could choose something by: `utm_source`, or `*` */
    public static function askedOfAds(KnownVersion $known): array
    {
        return array_values(preg_filter('/^' . Questions::AD . ' /', '', $known->seen->asked()));
    }

    /**
     * Where the page is that everyone who's new to the site gets in this version, if it can have copies
     *
     * @param bool $hasParameters Whether an ad or a newsletter added something to the address they came to
     * @param Visitor|null $visitor The one who asks the server
     */
    public static function placeForNew(
        KnownVersion $known,
        bool $hasParameters,
        int $now,
        ?Visitor $visitor = null,
    ): ?int {
        $place = $known->seen->placeForNew($hasParameters, $now, $visitor);

        return $place !== null && self::hasName($known->seen->pages()[$place])
            && self::askedOfNew($known, $hasParameters) === []
            ? $place : null;
    }

    /**
     * Whether a page says that it's the same for all of them
     *
     * @param array{headers: array<string, string[]>} $page
     */
    public static function isForAllNew(array $page): bool
    {
        $isOther = static fn(string $question) => !self::isSameForNew($question, true);

        return array_filter(self::variesBy($page), $isOther) === [];
    }

    /**
     * What a page tells caches that it depends on (`Vary`), as questions
     *
     * @param array{headers: array<string, string[]>} $page
     * @return string[]
     */
    private static function variesBy(array $page): array
    {
        $names = preg_split('/[\s,]+/', implode(',', $page['headers']['vary'] ?? []), -1, PREG_SPLIT_NO_EMPTY);

        return array_map(static fn(string $name) => "header $name", $names ?: []);
    }

    /** @param array{name?: string, networks: string[]} $page One that's for everyone, wherever they are */
    private static function hasName(array $page): bool
    {
        return strlen($page['name'] ?? '') === self::LENGTH && count($page['networks']) >= SeenPages::NETWORKS;
    }

    private static function isSameNextTime(string $question): bool
    {
        [$of, $name] = explode(' ', $question, 2) + [1 => ''];

        return match ($of) {
            // (Only addresses without parameters have copies)
            Questions::UNNOTICED, Questions::AD, 'parameter' => true,
            'header' => preg_match(self::HEADERS, strtolower($name)) === 1
                || KnownNames::isScriptHeader(strtolower($name)),
            // (Mostly a setting of the site's)
            'server' => $name !== '*' && !Traits::isAboutVisitor($name),
            default => false,
        };
    }

    /**
     * Whether everyone who's new to the site has the same answer: they have no cookies, but each their own browser.
     * (`parameter x` says little, and FirstCopies knows whether the page shows any: only `ad x` rules them out.)
     *
     * @param bool $hasParameters See placeForNew()
     */
    private static function isSameForNew(string $question, bool $hasParameters): bool
    {
        [$of, $name] = explode(' ', strtolower($question), 2) + [1 => ''];

        return match ($of) {
            'cookie' => true,
            Questions::AD => !$hasParameters,
            'header' => $name === 'cookie' || ($name !== 'accept' && self::isSameNextTime($question)),
            default => self::isSameNextTime($question),
        };
    }
}
