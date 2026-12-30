<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * Lets a visitor go once their response is sent, while PHP does the rest: with PHP-FPM and LiteSpeed. With anything
 * else their connection stays open until PHP is done.
 */
final class EarlyEnd
{
    private const FUNCTIONS = ['fastcgi_finish_request', 'litespeed_finish_request'];

    public static function isPossible(): bool
    {
        return self::available() !== null;
    }

    public static function now(): void
    {
        $finish = self::available();
        if ($finish !== null) {
            $finish();
        }
    }

    private static function available(): ?string
    {
        return array_values(array_filter(self::FUNCTIONS, 'function_exists'))[0] ?? null;
    }
}
