<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\web\Request;

/**
 * Whether anything asks Craft for the visitor's IP address while a page is made: such a page can be made for where they
 * are. Craft remembers the address once it's asked, so it's made to forget it first.
 */
final class VisitorIp
{
    private const MEMORY = '_ipAddress';

    public static function forget(): void
    {
        self::memory()?->setValue(Craft::$app->getRequest(), null);
    }

    /** Whether it was asked for since. With a Craft that remembers it another way it can't be told. */
    public static function wasAsked(): bool
    {
        return self::memory()?->getValue(Craft::$app->getRequest()) !== null;
    }

    private static function memory(): ?\ReflectionProperty
    {
        return Craft::$app->getRequest() instanceof Request && property_exists(Request::class, self::MEMORY)
            ? new \ReflectionProperty(Request::class, self::MEMORY)
            : null;
    }
}
