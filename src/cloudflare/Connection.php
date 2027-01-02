<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\helpers\Json;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\StateService;

/**
 * Which of the site's hosts have their rules in Cloudflare. It's kept with the site's data and not in a setting, as
 * settings are locked on most live sites; and by host, so that it's off on a copy of the site.
 *
 * Each host has a mark: since when it's connected, or a new one each time somebody disconnects it. To connect one takes
 * a while (the rules, a check), and what was pressed last counts: so it's only connected if it still has the mark that
 * it had when that began (marks(), begin()).
 */
final class Connection
{
    private const KEY = 'cloudflare.';
    private const ENDED = 'ended ';
    private const PAGES_KEY = 'cloudflarePages.';
    private const PROBLEM_KEY = 'cloudflareProblem.';

    /** Whether this request came through Cloudflare, to a host that's connected */
    public static function isOn(): bool
    {
        $request = Craft::$app->getRequest();
        $plugin = ABTestCraft::getInstance();

        // (For a visitor's page, any database will do: this isn't read())
        return $request instanceof Request
            && $request->getHeaders()->has('cf-ray')
            && $plugin->getSettings()->versionCache
            && self::isConnected($plugin->state->get(self::key(Address::host((string) $request->getHostInfo()))));
    }

    /** When a host was connected, or null if it isn't */
    public static function since(string $host): ?int
    {
        $mark = self::marks([$host])[$host];

        return self::isConnected($mark) ? (int) $mark : null;
    }

    /**
     * To be noted before any work that ends with begin()
     *
     * @param string[] $hosts
     * @return array<string, string|null> By host: its mark, or null if it was never connected or disconnected
     */
    public static function marks(array $hosts): array
    {
        $keys = array_combine($hosts, array_map(static fn(string $host) => self::key($host), $hosts));
        $marks = self::read(static fn(StateService $state) => $state->getMany(array_values($keys)));

        return array_map(static fn(string $key) => $marks[$key] ?? null, $keys);
    }

    /**
     * Connect a host, unless somebody has disconnected it in the meantime
     *
     * @param array<string, string|null>|null $marks Noted when the work began. Null: it only takes this moment.
     * @return bool Whether it's connected now
     */
    public static function begin(string $host, ?array $marks = null): bool
    {
        $mark = ($marks ?? self::marks([$host]))[$host] ?? null;
        if (!self::isConnected($mark)) {
            $state = ABTestCraft::getInstance()->state;
            $now = (string) time();
            $mark === null ? $state->add(self::key($host), $now) : $state->replace(self::key($host), $mark, $now);
        }

        return self::since($host) !== null;
    }

    /**
     * Whether somebody has disconnected a host since then, and nobody has connected it again
     *
     * @param array<string, string|null> $marks
     */
    public static function hasEndedSince(string $host, array $marks): bool
    {
        $mark = self::marks([$host])[$host];

        return !self::isConnected($mark) && $mark !== ($marks[$host] ?? null);
    }

    /**
     * The list of pages (PageList) that Cloudflare got from here, when that was, and until when it goes by it. Null if
     * it isn't known what it has: someone added the rules by hand.
     *
     * @return array{paths: string[], since: int, until: int}|null
     */
    public static function pages(string $host): ?array
    {
        $key = self::key($host, self::PAGES_KEY);
        $pages = json_decode((string) self::read(static fn(StateService $state) => $state->get($key)), true);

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
        return self::read(static fn(StateService $state) => $state->get(self::key($host, self::PROBLEM_KEY)));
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
        ABTestCraft::getInstance()->state->set(self::key($host), self::ENDED . bin2hex(random_bytes(8)));
        self::setPages($host, null);
    }

    /**
     * From the primary database: what was written a moment ago counts, and read replicas (Craft's `replicas` setting)
     * can still be without it
     *
     * @template T
     * @param \Closure(StateService): T $read
     * @return T
     */
    private static function read(\Closure $read): mixed
    {
        return Craft::$app->getDb()->usePrimary(static fn() => $read(ABTestCraft::getInstance()->state));
    }

    private static function isConnected(?string $mark): bool
    {
        return $mark !== null && !str_starts_with($mark, self::ENDED);
    }

    private static function key(string $host, string $what = self::KEY): string
    {
        // (The column has room for 100 characters)
        return $what . (strlen($host) > 80 ? sha1($host) : $host);
    }
}
