<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\web\Request;

/**
 * Whether anything asks for the visitor's IP address while a page is made: such a page can be made for where they are.
 * Craft remembers the address once it's asked, so it's made to forget it first. Nothing tells when code finds it
 * without Craft (`$_SERVER[$header]`): that's told by what the code calls it.
 */
final class VisitorIp
{
    private const MEMORY = '_ipAddress';

    /**
     * PHP's own names for it and those of the headers a proxy puts it in (`HTTP_X_FORWARDED_FOR`, `X-Real-IP`), and
     * Craft's list of those
     */
    private const NAMES = '(?:remote|user)[-_](?:addr|host)\b|forwarded[-_]for\b|\bhttp_(?:x_)?forwarded\b'
        . '|(?:client|real|connecting|connection|original|user|remote|visitor)[-_]ip(?:v[46])?\b|[-_]clientip\b'
        . '|viewer[-_]address\b|gethostbyaddr|\bipHeaders\b';

    /** What else a site's own code calls it (`$userIp`, `getRemoteIP()`), and Craft's other settings with such names */
    private const WORDS = self::NAMES . '|(?:user|client|visitor|remote|real|connecting)ip\b'
        . '|(?:remote|user)(?:addr|host)\b|\b(?:trustedHosts|secureHeaders)\b';

    /** The files in the site's config folder in which Craft is told about its request */
    private const CRAFTS_FILES = ['general.php', 'app.php', 'app.web.php'];

    /**
     * ... and how: which header a proxy puts the address in, and which proxies to believe
     * (`->ipHeaders(['CF-Connecting-IP'])`)
     */
    private const CRAFTS_SETTINGS = '/(?:->\s*|["\'])(?:ipHeaders|trustedHosts|secureHeaders)\b["\']?\s*\]?'
        . '\s*(?:=>?|\()\s*(?:(\[(?:[^\[\]]++|(?1))*+\])|array\s*(\((?:[^()]++|(?2))*+\)))?/';

    /** A plugin's setting, by its name (`'recordRemoteIp' => true`): no header is written like that */
    private const SETTING = '/(["\'])[a-z]+(?:[A-Z][a-z0-9]*)+\1\s*=>/';

    public static function forget(): void
    {
        self::memory()?->setValue(Craft::$app->getRequest(), null);
    }

    /** Whether it was asked for since. With a Craft that remembers it another way it can't be told. */
    public static function wasAsked(): bool
    {
        return self::memory()?->getValue(Craft::$app->getRequest()) !== null;
    }

    /**
     * Whether a file of the site's own speaks of it. Whatever that's for, the page can depend on it; but not if it only
     * says in the site's config where Craft finds it, or what a plugin does with it.
     *
     * @param string $configFolder Its real path
     */
    public static function isMentionedIn(string $file, string $code, string $configFolder): bool
    {
        if (preg_match('/' . self::WORDS . '/i', $code) !== 1) {
            return false;
        }
        $code = self::withoutComments($file, $code);
        if (str_starts_with($file, $configFolder . DIRECTORY_SEPARATOR)) {
            // (Someone who goes through a list of headers there can mean this one)
            $isForCraft = in_array(basename($file), self::CRAFTS_FILES, true) && !AskingCode::isByAnyName($code);
            $code = $isForCraft ? preg_replace(self::CRAFTS_SETTINGS, '', $code) ?? $code : $code;
            $code = preg_replace(self::SETTING, '', $code) ?? $code;
        }

        return preg_match('/' . self::WORDS . '/i', $code) === 1;
    }

    /** Whether a package's file knows one of its names, and so can look for it among all headers */
    public static function isNamedIn(string $file, string $code): bool
    {
        $names = '/' . self::NAMES . '/i';

        return preg_match($names, $code) === 1 && preg_match($names, self::withoutComments($file, $code)) === 1;
    }

    /** (Only for what has something in it that counts: it takes longer) */
    private static function withoutComments(string $file, string $code): string
    {
        return str_ends_with($file, '.php')
            ? php_strip_whitespace($file) ?: $code
            : preg_replace('/\{#.*?#\}/s', '', $code) ?? $code;
    }

    private static function memory(): ?\ReflectionProperty
    {
        return Craft::$app->getRequest() instanceof Request && property_exists(Request::class, self::MEMORY)
            ? new \ReflectionProperty(Request::class, self::MEMORY)
            : null;
    }
}
