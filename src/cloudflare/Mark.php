<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use livehand\abtestcraft\ABTestCraft;

/**
 * What a tested page says on the tag of the plugin's script, for the script to report once the page has been shown:
 * - from the server, which copy its visitor gets the next time. Only they can report it: if something on the way hands
 *   their page to others, that gives nobody else their version's copy;
 * - in a copy, which test and version it's of, and which copy it is.
 */
final class Mark
{
    public const NEXT = 'next';
    public const COPY = 'copy';

    /**
     * @param string $kind NEXT or COPY
     * @param string $what The copy's name (Names); in one after `<test ID>.<version>.`
     * @param string $address The page's own
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $what,
        public readonly string $address,
    ) {
    }

    /** What the script of this visitor's page reported, if the site said it to them */
    public static function read(string $reported, string $visitorId): ?self
    {
        $said = explode(' ', Seal::open($reported) ?? Seal::open($reported, $visitorId) ?? '');

        return count($said) === 3 ? new self(...$said) : null;
    }

    /** Where a page has room for it: in the tag of the plugin's script. Null if that isn't there as it was made. */
    public static function placeIn(string $html): ?int
    {
        $script = ABTestCraft::getInstance()->pageVisits->getBeaconScript();
        $at = strpos($html, $script);

        return $at === false || strrpos($html, $script) !== $at ? null : $at + strlen('<script');
    }

    /**
     * @param array<string, mixed> $page As PageLearner gave it to PageStore: one that has a name (Names)
     * @param string $visitorId Whose page it is; none for a copy
     * @return array<string, mixed>
     */
    public function putIn(array $page, string $visitorId = ''): array
    {
        $mark = htmlspecialchars(Seal::on("$this->kind $this->what $this->address", $visitorId));

        return ['html' => substr_replace($page['html'], " data-abtc-mark=\"$mark\"", $page['mark'], 0)] + $page;
    }
}
