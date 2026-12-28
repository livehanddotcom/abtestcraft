<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use craft\services\Elements;

/**
 * Who sent the statement that changes something just now. By that it's told whether Craft's cache tags say what
 * changed: they do when Craft saves an element, and a plugin's element writes to a table of its own meanwhile.
 */
final class Sender
{
    public const CRAFT = 'Craft, for an element';
    public const PLUGIN = 'this plugin';
    public const OTHER = 'other code';

    /** What only passes statements on */
    private const PASSING_ON = '~^(?:yii/db/|craft/db/|craft/helpers/Db$|livehand/abtestcraft/readypages/)~';
    private const PLUGINS_OWN = 'livehand/abtestcraft/';

    public static function ofThis(): string
    {
        $isSender = true;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
            $class = $call['class'] ?? '';
            $name = strtr($class, '\\', '/');
            if ($isSender && preg_match(self::PASSING_ON, $name) !== 1) {
                if (str_starts_with($name, self::PLUGINS_OWN)) {
                    return self::PLUGIN;
                }
                $isSender = false;
            }
            // (What someone does once an element is saved can be about another one)
            if ($call['function'] === 'trigger') {
                return self::OTHER;
            }
            if (is_a($class, Elements::class, true)) {
                return self::CRAFT;
            }
        }

        return self::OTHER;
    }
}
