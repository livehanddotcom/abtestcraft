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
     * @param string $id Their address and browser, as a hash
     * @param string $network The part of the internet they're in, as a hash: everyone in an office has the same
     */
    public function __construct(
        public readonly array $traits,
        public readonly string $id,
        public readonly string $network,
    ) {
    }
}
