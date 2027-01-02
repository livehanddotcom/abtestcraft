<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\web\Response;
use yii\base\Configurable;
use yii\base\Event;

/**
 * Something that's done to a response after everything else is: after the site's own handlers and other plugins',
 * whenever those were added
 */
final class LastHandler
{
    /** Call it from a handler of Response::EVENT_AFTER_PREPARE. (Yii asks an interface's handlers after all others.) */
    public static function add(Response $response, string $what, \Closure $do): void
    {
        $handler = static function (Event $event) use ($response, $what, $do, &$handler): void {
            if ($event->sender === $response) {
                Event::off(Configurable::class, Response::EVENT_AFTER_PREPARE, $handler);
                try {
                    $do();
                } catch (\Throwable $e) {
                    FailOpen::log($what, $e);
                }
            }
        };
        Event::on(Configurable::class, Response::EVENT_AFTER_PREPARE, $handler);
    }
}
