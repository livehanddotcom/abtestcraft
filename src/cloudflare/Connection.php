<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\helpers\Json;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;

/**
 * Which of the site's hosts have their rules in Cloudflare. It's kept with the site's data and not in a setting, as
 * settings are locked on most live sites; and by host, so that it's off on a copy of the site.
 */
final class Connection
{
    private const KEY = 'cloudflare.';
    private const PAGES_KEY = 'cloudflarePages.';
    private const PROBLEM_KEY = 'cloudflareProblem.';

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

    /**
     * The list of pages (PageList) that Cloudflare got from here, when that was, and until when it goes by it. Null if
     * it isn't known what it has: someone added the rules by hand.
     *
     * @return array{paths: string[], since: int, until: int}|null
     */
    public static function pages(string $host): ?array
    {
        $pages = json_decode((string) ABTestCraft::getInstance()->state->get(self::key($host, self::PAGES_KEY)), true);

        return is_array($pages) ? $pages : null;
    }

    /** @param string[]|null $paths Null to forget them */
    public static function setPages(string $host, ?array $paths): void
    {
        $state = ABTestCraft::getInstance()->state;
        $key = self::key($host, self::PAGES_KEY);
        $paths === null ? $state->delete($key) : $state->set($key, Json::encode([
            'paths' => $paths, 'since' => time(), 'until' => NewVisitorRules::until(),
        ]));
        self::setProblem($host, null);
    }

    /** Why the list couldn't be put in when that was last tried (PageList::problem()) */
    public static function problem(string $host): ?string
    {
        return ABTestCraft::getInstance()->state->get(self::key($host, self::PROBLEM_KEY));
    }

    public static function setProblem(string $host, ?string $problem): void
    {
        $state = ABTestCraft::getInstance()->state;
        $key = self::key($host, self::PROBLEM_KEY);
        $problem === null ? $state->delete($key) : $state->set($key, $problem);
    }

    /** Visitors get every page from the server from now on, whatever the rules do */
    public static function end(string $host): void
    {
        ABTestCraft::getInstance()->state->delete(self::key($host));
        self::setPages($host, null);
    }

    private static function key(string $host, string $what = self::KEY): string
    {
        // (The column has room for 100 characters)
        return $what . (strlen($host) > 80 ? sha1($host) : $host);
    }
}
