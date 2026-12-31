<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

/**
 * One of the plugin's scripts in the HTML of a page
 */
final class OwnScript
{
    private const TAG = '<script';

    /**
     * @param int $inTag Where its tag has room for an attribute
     * @param int $end Where it's over
     */
    private function __construct(public readonly int $inTag, public readonly int $end)
    {
    }

    /**
     * Null if it isn't there once, as it was made. (Its tag has the nonce of the page's own scripts, where those have
     * one: Facebook's embed code does, also without a policy.)
     */
    public static function in(string $html, string $script): ?self
    {
        $code = substr($script, strlen(self::TAG));
        $at = strpos($html, $code);
        $isThere = $at !== false && strrpos($html, $code) === $at
            && preg_match('~' . self::TAG . '(?: nonce="[^"<>]*")?$~D', substr($html, 0, $at), $tag) === 1;

        return $isThere ? new self($at - strlen($tag[0]) + strlen(self::TAG), $at + strlen($code)) : null;
    }
}
