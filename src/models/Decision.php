<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

/**
 * Which version of a page a request gets, and why: VersionDecider's answer. Deciding writes nothing; RoutingService
 * applies it to the response and the render, and has commit() finish it where the writes were before: the visitor's
 * cookies and row, and the reads that came after a write. See docs/internal/edge-p1/DESIGN.md.
 */
final class Decision
{
    /** The page as it is: no test here, or nothing to do for this request */
    public const NONE = 'none';
    /** A valid preview link: the version it asks for, not counted */
    public const PREVIEW_LINK = 'previewLink';
    /**
     * A preview link that's expired, revoked or for another page: the page everyone sees, with a note.
     * RoutingService shows the note, then asks VersionDecider::decideServedWinner() what everyone sees.
     */
    public const PREVIEW_LINK_INVALID = 'previewLinkInvalid';
    /** An ended test's winner, shown to everyone or to this visitor's group */
    public const WINNER = 'winner';
    /** A winner shown only to a group this visitor isn't in (or Blitz's generator): the original */
    public const WINNER_NOT_FOR_VISITOR = 'winnerNotForVisitor';
    /**
     * A winner shown only to its group: commit() works out whether this visitor is in it (Blitz's generator isn't),
     * once the page is kept out of shared caches and varies by device, and turns it into WINNER or
     * WINNER_NOT_FOR_VISITOR
     */
    public const GROUP_WINNER = 'groupWinner';
    /** An editor asking for the original of a page showing a winner (`?abtestcraft=control`) */
    public const EDITOR_ORIGINAL = 'editorOriginal';
    /** Blitz's cache generator: the original, uncounted, kept out of the cache */
    public const GENERATOR = 'generator';
    /** A variant entry is missing: the original for everyone, nobody assigned */
    public const UNAVAILABLE = 'unavailable';
    /** A prefetch: refused (410, or Turbo's reload tags) */
    public const REFUSED = 'refused';
    /** An editor previewing a version: shown, not assigned or counted */
    public const EDITOR_PREVIEW = 'editorPreview';
    /** The plugin's own look at a version (cloudflare\ProbeVisit): the page its visitors get, not assigned or counted */
    public const CHECKED = 'checked';
    /**
     * Someone new whose browser puts them in the test (cloudflare\FirstCopies): their version, not assigned or counted.
     * If the page has no room for the script that does it, commit() does.
     */
    public const JOINING = 'joining';
    /** Bots, previews, control panel users, visitors without consent: the original, nothing written but cookie removal */
    public const EXCLUDED = 'excluded';
    /** Someone the test may show a version to: commit() turns it into IN_TEST, NOT_JOINING or SWITCHED_OFF */
    public const VISITOR = 'visitor';
    /** In the test, seeing their version */
    public const IN_TEST = 'inTest';
    /** New to the test and not joining now (targeting, a form's answer, a POST, the test's goal page) */
    public const NOT_JOINING = 'notJoining';
    /** Their version was switched off by the guardrail: the original, uncounted (cookies still renewed) */
    public const SWITCHED_OFF = 'switchedOff';

    /** Whom the original is shown to without being in the test (sharedAs()) */
    public const UNCOUNTED = 'uncounted';

    /**
     * @param string $kind One of the constants
     * @param Test|null $test The test that decided
     * @param string|null $version The version shown (null: the page as it is)
     * @param bool $counted Whether the view counts once the page has shown
     * @param bool $excluded Whether the page is kept out of shared caches
     * @param bool $varyByDevice Whether the page also depends on the visitor's device (a device group's winner)
     * @param array<string, mixed>|null $cascade When the page is below the tested page
     *        (CascadeService::getCascadeInfo())
     * @param array{state: string, link?: ShareLink|null, variantMissing?: bool}|null $previewLink A preview link's
     *        state, `ok` or `invalid` (expired, revoked, or not for this page: the page everyone sees, with a note)
     * @param array<string, mixed>|null $runningCascade A running test above the page, for a page a queue job renders
     *        (the original for it, but Twig's isCascaded() answers as for a visitor)
     * @param bool $mayJoin Whether someone new to the test joins on this view (commit() also keeps them out on the
     *        test's goal page below it)
     * @param bool $isFormAnswer Whether the page answers a form sent from the test's pages (commit() uses it up)
     * @param bool $isFramePrefetch A Turbo frame's prefetch by someone in the test: their version, not counted
     * @param string $reason Why, in a few words, for logs and diagnostics
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?Test $test = null,
        public readonly ?string $version = null,
        public readonly bool $counted = false,
        public readonly bool $excluded = false,
        public readonly bool $varyByDevice = false,
        public readonly ?array $cascade = null,
        public readonly ?array $previewLink = null,
        public readonly ?array $runningCascade = null,
        public readonly bool $mayJoin = false,
        public readonly bool $isFormAnswer = false,
        public readonly bool $isFramePrefetch = false,
        public readonly string $reason = '',
    ) {
    }

    /**
     * A copy with some values changed
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    public function isCascaded(): bool
    {
        return $this->cascade !== null;
    }

    /**
     * On a running test's page: what everyone has who gets the same from the plugin as this visitor. Their version, or
     * `uncounted`. Null when what they get now isn't what they, or others, get next.
     */
    public function sharedAs(): ?string
    {
        if ($this->isFormAnswer || $this->isFramePrefetch || $this->previewLink !== null) {
            return null;
        }

        return match ($this->kind) {
            self::IN_TEST, self::CHECKED, self::JOINING => $this->version,
            self::EXCLUDED, self::NOT_JOINING, self::SWITCHED_OFF => self::UNCOUNTED,
            default => null,
        };
    }
}
