<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * How often a page used chance: Twig's `random()` and `|shuffle` and PHP's own functions for it take their numbers from
 * one row. It's started from a number we know, and once the page is made we look how far along the row it is.
 */
final class Chance
{
    private const MOST = 2000;

    private readonly int $seed;

    public function __construct()
    {
        $this->seed = random_int(0, 0xFFFFFFFF);
        mt_srand($this->seed);
    }

    /** @return int|null How many numbers were taken since. Null: too many to tell, or something started its own row. */
    public function drawn(): ?int
    {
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
