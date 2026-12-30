<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

/**
 * A place in a page that's different for every visitor, or every time the page is made, without the page being another
 */
final class Mark
{
    /**
     * @param int $at Where it is in the page, in bytes
     * @param string $text What stands there
     * @param string $means What it says, the same for every visitor: pages are compared by this
     * @param array<int, mixed>|null $recipe What makes another visitor's (OwnValue::make()); null when this one does
     *        for everyone
     */
    public function __construct(
        public readonly int $at,
        public readonly string $text,
        public readonly string $means,
        public readonly ?array $recipe = null,
    ) {
    }

    /**
     * Everywhere a text stands in a page
     *
     * @param array<int, mixed>|null $recipe
     * @return self[]
     */
    public static function all(string $html, string $text, string $means, ?array $recipe = null): array
    {
        $marks = [];
        for ($at = strpos($html, $text); $at !== false; $at = strpos($html, $text, $at + strlen($text))) {
            $marks[] = new self($at, $text, $means, $recipe);
        }

        return $marks;
    }
}
