<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use craft\base\Element;

/**
 * Stands in for a block of Neo (`spicyweb/craft-neo`), which the test sites don't have
 */
class NeoBlock extends Element
{
    public static function displayName(): string
    {
        return 'Neo block';
    }

    public static function hasTitles(): bool
    {
        return true;
    }
}
