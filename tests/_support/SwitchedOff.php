<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use yii\base\Event;

/**
 * ABTestCraft switched off, as Craft leaves it then: not loaded, so none of its event handlers are there
 */
final class SwitchedOff
{
    public static function during(\Closure $work): mixed
    {
        $property = new \ReflectionProperty(Event::class, '_events');
        $events = $property->getValue();
        $property->setValue(null, array_map(
            fn(array $classes) => array_map(
                fn(array $handlers) => array_values(array_filter($handlers, fn(array $h) => !self::isOurs(self::classOf($h[0])))),
                $classes
            ),
            $events
        ));
        try {
            return $work();
        } finally {
            $property->setValue(null, $events);
        }
    }

    /**
     * The plugin stops listening to an event. For what it only listens to from some point of a request on, once that
     * request is over
     */
    public static function forget(string $class, string $event): void
    {
        $property = new \ReflectionProperty(Event::class, '_events');
        $events = $property->getValue();
        $events[$event][$class] = array_values(array_filter(
            $events[$event][$class] ?? [],
            fn(array $handler) => !self::isOurs(self::classOf($handler[0]))
        ));
        $property->setValue(null, $events);
    }

    private static function classOf(mixed $handler): string
    {
        return (string) match (true) {
            $handler instanceof \Closure => (new \ReflectionFunction($handler))->getClosureScopeClass()?->getName(),
            is_array($handler) => is_object($handler[0]) ? $handler[0]::class : $handler[0],
            default => $handler,
        };
    }

    /**
     * Whether a class is the plugin's own (and not one of its tests)
     */
    public static function isOurs(string $class): bool
    {
        return str_starts_with($class, 'livehand\abtestcraft\\')
            && !str_starts_with($class, 'livehand\abtestcraft\tests\\');
    }
}
