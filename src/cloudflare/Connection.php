<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;

/**
 * Which of the site's hosts have their two rules in Cloudflare. It's kept with the site's data and not in a setting,
 * as settings are locked on most live sites; and by host, so that it's off on a copy of the site.
 */
final class Connection
{
    private const KEY = 'cloudflare.';

    /** Whether this request came through Cloudflare, to a host that's connected */
    public static function isOn(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request
            && $request->getHeaders()->has('cf-ray')
            && ABTestCraft::getInstance()->getSettings()->versionCache
            && self::since(Address::host((string) $request->getHostInfo())) !== null;
    }

    /** When a host was connected, or null if it isn't */
    public static function since(string $host): ?int
    {
        $since = ABTestCraft::getInstance()->state->get(self::key($host));

        return $since === null ? null : (int) $since;
    }

    public static function begin(string $host): void
    {
        ABTestCraft::getInstance()->state->add(self::key($host), (string) time());
    }

    /** Visitors get every page from the server from now on, whatever the rules do */
    public static function end(string $host): void
    {
        ABTestCraft::getInstance()->state->delete(self::key($host));
    }

    private static function key(string $host): string
    {
        // (The column has room for 100 characters)
        return self::KEY . (strlen($host) > 80 ? sha1($host) : $host);
    }
}
