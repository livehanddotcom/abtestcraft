<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * A visitor, as far as it matters for which page they get. Who they are isn't in it: only hashes, to tell two apart.
 */
final class Visitor
{
    /**
     * @param array<string, string> $traits What about them could change the page (Traits)
     * @param string[] $ids What they're known by, as hashes: their address and browser, and each ID they have.
     *        Whoever shares one of these is the same person, somewhere else or in another browser.
     * @param string $network The part of the internet they're in, as a hash: everyone in an office has the same
     * @param array<string, string|null> $answers What they'd answer a page that asks (Traits)
     * @param string $kind Those of their traits a page is likely to choose something by, in one
     * @param string $new For someone who's new to the site: which link they followed (Traits). '' for anybody else.
     */
    public function __construct(
        public readonly array $traits,
        public readonly array $ids,
        public readonly string $network,
        private readonly array $answers = [],
        public readonly string $kind = '',
        public readonly string $new = '',
    ) {
    }

    /**
     * The first of the questions that only they can answer
     *
     * @param string[] $questions
     */
    public function secretAskedIn(array $questions): ?string
    {
        foreach ($questions as $question) {
            if (array_key_exists($question, $this->answers) && $this->answers[$question] === null) {
                return $question;
            }
        }

        return null;
    }

    /**
     * What they'd answer, all together
     *
     * @param string[] $questions
     */
    public function answersTo(array $questions): string
    {
        // (Null for what they don't have: no answer is that one)
        return serialize(array_map(fn(string $question) => $this->answers[$question] ?? null, $questions));
    }
}
