<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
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

    /**
     * Where Craft writes about elements itself: nested ones that are saved or deleted in the control panel (then their
     * owner changed, too: VariantDraftsService) or along with what they're in (CKEditor does that in an event), a new
     * draft's blocks, and what it clears away for good later on
     */
    private const CRAFTS_OWN = '~^craft/(?:controllers/|elements/(?:actions/|NestedElementManager$)'
        . '|services/(?:Drafts|Gc)$)~';

    /**
     * @return string One of the above, or the class of a plugin's element that writes about itself: Formie gives what
     *         a visitor sent a title once it's saved
     */
    public static function ofThis(): string
    {
        $sender = null;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS | DEBUG_BACKTRACE_PROVIDE_OBJECT) as $call) {
            $class = $call['class'] ?? '';
            $name = strtr($class, '\\', '/');
            if ($sender === null && preg_match(self::PASSING_ON, $name) !== 1) {
                if (str_starts_with($name, self::PLUGINS_OWN)) {
                    return self::PLUGIN;
                }
                if (preg_match(self::CRAFTS_OWN, $name) === 1) {
                    return self::CRAFT;
                }
                $object = $call['object'] ?? null;
                $sender = self::isPluginsElement($object) ? $object::class : self::OTHER;
            }
            // (What someone does once an element is saved can be about another one)
            if ($call['function'] === 'trigger') {
                break;
            }
            if (is_a($class, Elements::class, true)) {
                return self::CRAFT;
            }
        }

        return $sender ?? self::OTHER;
    }

    /** @phpstan-assert-if-true ElementInterface $object */
    private static function isPluginsElement(?object $object): bool
    {
        return $object instanceof ElementInterface && !str_starts_with($object::class, 'craft\\elements\\');
    }

    /** Whether it's an element query's, or Craft looks for whatever has an address (which it then asks for with one) */
    public static function isElementQuery(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
            $class = $call['class'] ?? '';
            if (preg_match(self::PASSING_ON, strtr($class, '\\', '/')) !== 1) {
                return is_a($class, ElementQuery::class, true) || is_a($class, Elements::class, true);
            }
        }

        return false;
    }
}
