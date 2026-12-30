<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

/**
 * A kind of value in a page that belongs to one visitor: found when the page is stored, made for each visitor when it's
 * sent. One that isn't recognized stays in the page, and since it's different every time, such a page is never shared.
 */
interface OwnValue
{
    /** @return Mark[] */
    public function find(string $html): array;

    /**
     * This visitor's, from a mark's recipe. If it can't be made it throws, and they get the page the ordinary way.
     *
     * @param array<int, mixed> $recipe
     */
    public function make(array $recipe): string;
}
