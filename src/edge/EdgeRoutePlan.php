<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

/** Which of our routes to add, repair and remove in a zone. Routes that don't point to our Worker are never touched. */
final class EdgeRoutePlan
{
    /** @var list<string> Patterns to add */
    public array $add = [];
    /** @var array<string, string> Our routes that don't fail open: ID => pattern */
    public array $repair = [];
    /** @var array<string, string> Our routes that are no longer wanted: ID => pattern */
    public array $remove = [];
    /** @var array<string, string> Patterns left out: pattern => why */
    public array $skipped = [];

    /**
     * @param list<string> $wanted Exact addresses without a scheme, such as example.com/pricing
     * @param list<array{id: string, pattern: string, script: ?string, open: bool}> $existing
     */
    public function __construct(array $wanted, array $existing, string $worker)
    {
        $ours = $others = [];
        foreach ($existing as $route) {
            if ($route['script'] === $worker) {
                $ours[self::plain($route['pattern'])] = $route;
            } else {
                $others[] = $route;
            }
        }
        $keep = [];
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
            if (!isset($ours[$pattern])) {
                $this->add[] = $address;
            } elseif (!$ours[$pattern]['open']) {
                $this->repair[$ours[$pattern]['id']] = $address;
            }
        }
        foreach ($ours as $pattern => $route) {
            if (!isset($keep[$pattern])) {
                $this->remove[$route['id']] = $route['pattern'];
            }
        }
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
