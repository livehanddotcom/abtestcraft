<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\readypages\ReadyPage;

/**
 * What a tested page says on the tag of the plugin's script, for the script to report once the page has been shown:
 * which test and version it's of, and
 * - from the server, which copy its visitor gets the next time, or that only people who are new get one: they do once
 *   browsers have reported each version, and the page has passed the check. Only this visitor can report it: if
 *   something on the way hands their page to others, that gives nobody else their version's copy;
 * - in a copy, which one it is;
 * - in a page for someone new, where it came from. There it's in a script of its own (JoinScript).
 */
final class Mark
{
    public const NEXT = 'next';
    public const COPY = 'copy';
    public const FIRST = 'first';

    /** Someone new got their page from this server */
    public const FROM_HERE = 'here';

    /** The visitor's next page comes from this server too */
    public const NO_COPY = '-';

    /**
     * @param string $kind NEXT, COPY or FIRST
     * @param string $copy The copy's name (Names) or NO_COPY. For someone new FROM_HERE, or '' if it's from Cloudflare
     * @param string $address The page's own
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $testId,
        public readonly string $label,
        public readonly string $copy,
        public readonly string $address,
    ) {
    }

    /** What the script of this visitor's page reported, if the site said it to them */
    public static function read(string $reported, string $visitorId): ?self
    {
        $text = Seal::open($reported) ?? Seal::open($reported, $visitorId) ?? '';

        return preg_match('/^(\w+) (\d+)\.([\w-]+)\.([\w-]*) (\S+)$/D', $text, $said) === 1
            ? new self($said[1], (int) $said[2], $said[3], $said[4], $said[5])
            : null;
    }

    /** Where a page has room for it: in the tag of the plugin's script. Null if that isn't there as it was made. */
    public static function placeIn(string $html): ?int
    {
        return OwnScript::in($html, ABTestCraft::getInstance()->pageVisits->getBeaconScript())?->inTag;
    }

    /**
     * @param array<string, mixed> $page As PageLearner gave it to PageStore: one that has a name (Names)
     * @param string $visitorId Whose page it is; none for a copy
     * @return array<string, mixed>
     */
    public function putIn(array $page, string $visitorId = ''): array
    {
        $mark = htmlspecialchars($this->sealed($visitorId));

        return ReadyPage::withMore($page, $page['mark'], " data-abtc-mark=\"$mark\"");
    }

    /** What read() takes, from this visitor or, if none is given, from anyone */
    public function sealed(string $visitorId = ''): string
    {
        return Seal::on("$this->kind $this->testId.$this->label.$this->copy $this->address", $visitorId);
    }
}
