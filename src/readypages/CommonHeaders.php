<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\caching\CacheInterface;

/**
 * Request headers with a value that looks like a visitor's ID, but is the same for many of them: a secret that tells a
 * site's server that a request came through its CDN, the name a host or a tunnel has for one of its machines. No list
 * can have all of these (KnownNames), and where each request has one, no page would ever be ready.
 *
 * A value that several visitors came with counts as it is, like any that's no ID: only visitors with the same share a
 * page (Traits). So it does no harm to be wrong here. This only keeps a header that's another one for each visitor
 * from filling the cache with values nobody else will ever have.
 */
final class CommonHeaders
{
    private const KEY = 'abtestcraft.commonHeaders';

    /** How long it's all remembered since the last thing that was new, in seconds */
    private const LIFE = 7 * 86400;

    /** How many visitors with the same value make it a common one */
    private const VISITORS = 3;

    /** How many other values a header can have meanwhile. With more, it's each visitor's own for as long as that. */
    private const VALUES = 10;

    /** How many headers are remembered, and how long their names can be: anyone can make up more */
    private const NAMES = 10;
    private const MAX_LENGTH = 64;

    /**
     * @param string $salt Values are kept as fingerprints: this makes them the site's own
     * @param string $visitor A fingerprint of whoever asks for the page
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly string $salt,
        private readonly string $visitor,
    ) {
    }

    /** Whether several visitors have sent exactly this. It's remembered that this one did. */
    public function has(string $name, string $value): bool
    {
        $headers = self::known($this->cache);
        $header = $headers[$name] ?? ['common' => [], 'seen' => []];
        $print = substr(hash_hmac('sha256', $value, $this->salt), 0, 16);
        if (in_array($print, $header['common'], true)) {
            return true;
        }
        $visitors = $header['seen'][$print] ?? [];
        if ($header['seen'] === null || in_array($this->visitor, $visitors, true) || !self::hasRoom($headers, $name)) {
            return false;
        }

        $visitors[] = $this->visitor;
        $isCommon = count($visitors) >= self::VISITORS;
        $header['seen'][$print] = $visitors;
        if ($isCommon) {
            unset($header['seen'][$print]);
            $header['common'] = [...array_slice($header['common'], 1 - self::VALUES), $print];
        } elseif (count($header['seen']) > self::VALUES) {
            $header['seen'] = null;
        }
        $this->cache->set(self::KEY, [$name => $header] + $headers, self::LIFE);

        return $isCommon;
    }

    /**
     * The headers that no visitor is sent the ordinary way for any more
     *
     * @return string[]
     */
    public static function names(CacheInterface $cache): array
    {
        $isSettled = static fn(array $header) => $header['common'] !== [] && $header['seen'] !== null;

        return array_keys(array_filter(self::known($cache), $isSettled));
    }

    /** @param array<string, array{common: string[], seen: array<string, string[]>|null}> $headers */
    private static function hasRoom(array &$headers, string $name): bool
    {
        if (strlen($name) > self::MAX_LENGTH) {
            return false;
        }
        if (!isset($headers[$name]) && count($headers) >= self::NAMES) {
            $headers = array_filter($headers, static fn(array $header) => $header['common'] !== []);
        }

        return isset($headers[$name]) || count($headers) < self::NAMES;
    }

    /** @return array<string, array{common: string[], seen: array<string, string[]>|null}> */
    private static function known(CacheInterface $cache): array
    {
        $headers = $cache->get(self::KEY);

        return is_array($headers) ? $headers : [];
    }
}
