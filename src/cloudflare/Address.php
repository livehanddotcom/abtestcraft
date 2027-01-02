<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;

/**
 * A tested page's address, as visitors' browsers and Cloudflare have it
 */
final class Address
{
    /** An address's host, with its port if it names one */
    public static function host(string $url): string
    {
        return preg_match('~^https?://([^/?#]+)~i', $url, $match) === 1 ? strtolower($match[1]) : '';
    }

    /** An address's path as the browser has it, still encoded */
    public static function path(string $url): string
    {
        return (string) preg_replace(['~^https?://[^/?#]*~i', '~[?#].*$~s'], '', $url) ?: '/';
    }

    /**
     * A page's own, as the site's links have it. Null if it can't have copies: too deep, or on a host that's only
     * known from the request (anyone can send any).
     */
    public static function ofPage(int $siteId, string $uri): ?string
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        // As it's set, with the variables and aliases in it: does it come down to @web, which the request can decide?
        $base = strtr((string) preg_replace_callback(
            '/\$\{?(\w+)\}?/',
            static fn(array $match) => (string) App::env($match[1]),
            (string) $site?->getBaseUrl(false),
        ), array_filter(Craft::$app->getConfig()->getGeneral()->aliases, is_string(...)));
        $isFixed = !Craft::$app->getRequest()->isWebAliasSetDynamically || !str_contains($base, '@web');
        $isKnown = $isFixed && preg_match('~^https?://[^/]~i', (string) $site?->getBaseUrl()) === 1;
        $own = $isKnown ? UrlHelper::siteUrl($uri, null, null, $siteId) : '';
        if (preg_match('~^(https?://[^/?#]+)(/[^?#]*)?$~iD', $own, $match) !== 1) {
            return null;
        }
        // As browsers send it: anything but plain characters encoded
        $path = (string) preg_replace_callback(
            '/[^\x21-\x7E]+/',
            static fn(array $other) => rawurlencode($other[0]),
            $match[2] ?? '/',
        );

        return Rules::shape($path) === null ? null : strtolower($match[1]) . $path;
    }

    /**
     * The same as the visitor has it, who can be there with or without a slash at the end. Null if they're elsewhere:
     * on another host than the site's own, or at another spelling, which would be one more address to check for each.
     */
    public static function visited(int $siteId, string $uri, string $url): ?string
    {
        $own = self::ofPage($siteId, $uri);
        $path = self::path($url);
        $isOwn = $own !== null
            && self::host($own) === self::host((string) Craft::$app->getRequest()->getHostInfo())
            && rtrim($path, '/') === rtrim(self::path($own), '/')
            && Rules::shape($path) !== null;

        return $isOwn ? substr($own, 0, -strlen(self::path($own))) . $path : null;
    }
}
