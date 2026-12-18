<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

/**
 * Which version of a page a request gets, and why: VersionDecider's answer. Deciding writes nothing; commit() makes
 * the visitor's part of it real (cookies, their row) and gives the final decision; RoutingService then applies it to
 * the response and the render. See docs/internal/edge-p1/DESIGN.md.
 */
final class Decision
{
    /** The page as it is: no test here, or nothing to do for this request */
    public const NONE = 'none';
    /** A valid preview link: the version it asks for, not counted */
    public const PREVIEW_LINK = 'previewLink';
    /** An ended test's winner, shown to everyone or to this visitor's group */
    public const WINNER = 'winner';
    /** A winner shown only to a group this visitor isn't in (or Blitz's generator): the original */
    public const WINNER_NOT_FOR_VISITOR = 'winnerNotForVisitor';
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
     * @param VisitorState|null $visitor What was read about the visitor, for commit()
     * @param bool $mayJoin Whether someone new to the test joins on this view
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
        public readonly ?VisitorState $visitor = null,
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
}
