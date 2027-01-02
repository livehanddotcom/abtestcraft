<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;

/**
 * Text that leaves the site and comes back, signed with a key only the site has: nobody else can make it up
 */
final class Seal
{
    /** Of the signature in front of the text */
    private const LENGTH = 64;

    /** @param string $for Who has to bring it back, if it only holds for them */
    public static function on(string $text, string $for = ''): string
    {
        return self::signature($text, $for) . $text;
    }

    /** The text, or null if on() didn't make this, or not for them */
    public static function open(string $sealed, string $for = ''): ?string
    {
        $text = substr($sealed, self::LENGTH);

        return hash_equals(self::signature($text, $for), substr($sealed, 0, self::LENGTH)) ? $text : null;
    }

    /** (With what it's for in it: a site's own form can have Craft sign something a visitor typed) */
    private static function signature(string $text, string $for): string
    {
        $key = Craft::$app->getConfig()->getGeneral()->securityKey;

        return hash_hmac('sha256', "ABTestCraft Cloudflare\n$for\n$text", $key);
    }
}
