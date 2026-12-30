<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * How often a page used chance: Twig's `random()` and `|shuffle` and PHP's own functions for it take their numbers from
 * one row. It's started from a number we know, and once the page is made we look how far along the row it is.
 *
 * Not where the site's own code starts that row (UsedFiles::startChance()): then it goes on as the site wants it.
 */
final class Chance
{
    private const MOST = 2000;

    private readonly ?int $seed;

    public function __construct(private readonly bool $isSites)
    {
        $this->seed = $isSites ? null : random_int(0, 0xFFFFFFFF);
        if ($this->seed !== null) {
            mt_srand($this->seed);
        }
    }

    /** The same from here on */
    public function next(): self
    {
        return new self($this->isSites);
    }

    /** @return int|null How many numbers were taken since. Null: too many to tell, or something started its own row. */
    public function drawn(): ?int
    {
        if ($this->seed === null) {
            return null;
        }
        $next = [mt_rand(), mt_rand()];
        mt_srand($this->seed);
        $here = [mt_rand(), mt_rand()];
        $drawn = 0;
        while ($here !== $next && $drawn < self::MOST) {
            $here = [$here[1], mt_rand()];
            $drawn++;
        }
        mt_srand(random_int(0, 0xFFFFFFFF));

        return $here === $next ? $drawn : null;
    }
}
