<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

/** Which of our routes to add, repair and remove in a zone. Routes that don't point to our Worker are never touched. */
final class EdgeRoutePlan
{
    /** @var list<string> Patterns to add */
    public array $add = [];
    /** @var array<string, string> Our routes that don't fail open, or aren't quite right otherwise: ID => address */
    public array $repair = [];
    /** @var array<string, string> Our routes that are no longer wanted: ID => pattern */
    public array $remove = [];
    /** @var array<string, string> Patterns left out: pattern => why */
    public array $skipped = [];

    /**
     * @param list<string> $wanted Exact addresses without a scheme, such as example.com/pricing
     * @param list<array{id: string, pattern: string, script: ?string, open: bool}> $existing
     * @param array<string, bool> $sites Each site's address => whether its routes stay as they are for now
     * @param array<string, string> $former Site address => the Worker an earlier connection of that site used
     */
    public function __construct(array $wanted, array $existing, string $worker, array $sites = [], array $former = [])
    {
        krsort($sites); // The longest match first: example.com/fr/ before example.com/
        $ours = $others = $keep = [];
        foreach ($existing as $route) {
            $pattern = self::plain($route['pattern']);
            $site = null;
            foreach (array_keys($sites) as $address) {
                if (str_starts_with($pattern, $address)) {
                    $site = $address;
                    break;
                }
            }
            $isFormer = $route['script'] !== null && ($former[$site] ?? null) === $route['script'];
            if ($route['script'] !== $worker && !$isFormer) {
                $others[] = $route;
            } elseif (isset($ours[$pattern])) {
                $this->remove[$route['id']] = $route['pattern']; // The same address twice, with and without a scheme
            } else {
                $ours[$pattern] = $route;
                if ($site !== null && $sites[$site]) {
                    $keep[$pattern] = true;
                }
            }
        }
        foreach (array_unique($wanted) as $address) {
            $pattern = self::plain($address);
            $covering = array_filter($others, static fn(array $route) => self::covers($route['pattern'], $pattern));
            if ($covering) {
                // Ours is more specific, so it would take the page away from what the site's owner set up
                $script = reset($covering)['script'];
                $this->skipped[$address] = $script === null
                    ? 'a route without a Worker already covers it' : "the Worker \"$script\" already covers it";
                continue;
            }
            $keep[$pattern] = true;
            $route = $ours[$pattern] ?? null;
            if (!$route) {
                $this->add[] = $address;
            } elseif (
                !$route['open'] || $route['script'] !== $worker || !str_starts_with($route['pattern'], 'https://')
            ) {
                $this->repair[$route['id']] = $address;
            }
        }
        foreach ($ours as $pattern => $route) {
            if (!isset($keep[$pattern])) {
                $this->remove[$route['id']] = $route['pattern'];
            }
        }
    }

    /** The Worker of an earlier connection that a site's Check address still points to, if any */
    public static function formerWorker(array $existing, string $site, string $worker): ?string
    {
        foreach ($existing as $route) {
            if (
                self::plain($route['pattern']) === $site . '_abtc-edge-check' && $route['script'] !== $worker
                && preg_match('/^abtestcraft-[0-9a-f]{8}$/D', (string)$route['script'])
            ) {
                return $route['script'];
            }
        }
        return null;
    }

    /** Whether a route pattern matches an address. Only a leading host wildcard and a trailing one are possible. */
    public static function covers(string $pattern, string $address): bool
    {
        if (str_starts_with(strtolower($pattern), 'http://')) {
            return false; // Edge delivery is HTTPS only
        }
        $regex = str_replace('\*', '.*', preg_quote(self::plain($pattern), '~'));
        return preg_match("~^$regex$~D", self::plain($address)) === 1;
    }

    /** Without the scheme, the host in lower case, and with the path Cloudflare assumes */
    private static function plain(string $pattern): string
    {
        $pattern = (string)preg_replace('~^https?://~i', '', $pattern);
        $parts = explode('/', $pattern, 2);
        $path = isset($parts[1]) ? '/' . $parts[1] : (str_ends_with($parts[0], '*') ? '' : '/');
        return strtolower($parts[0]) . $path;
    }
}
