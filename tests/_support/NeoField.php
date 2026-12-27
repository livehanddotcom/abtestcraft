<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use craft\base\Field;

/**
 * Stands in for Neo's field (`spicyweb/craft-neo`), which the test sites don't have
 */
class NeoField extends Field
{
    public static function displayName(): string
    {
        return 'Neo';
    }
}
