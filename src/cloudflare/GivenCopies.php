<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use livehand\abtestcraft\ABTestCraft;

/**
 * Of which pages Cloudflare can still have a copy for people who are new (FirstCopies), by their address. In the
 * database: each of a site's servers has to know, also once Craft's cache has been cleared.
 */
final class GivenCopies
{
    public const KEY = 'cloudflareGiven.';

    /** Written down again after this many seconds, at the earliest: each of Cloudflare's locations asks for its own */
    private const EVERY = 60;

    /** ... and a copy can take this long to get there */
    private const ON_ITS_WAY = 60;

    /** @param bool $isForAds Whether it's for people whose address an ad added something to: those have their own */
    public static function note(string $address, bool $isForAds): void
    {
        $key = self::key($address, $isForAds);
        $cache = Craft::$app->getCache();
        if ((int) $cache->get($key) <= time()) {
            $until = time() + Copy::LASTS + self::EVERY + self::ON_ITS_WAY;
            ABTestCraft::getInstance()->state->set($key, (string) $until);
            $cache->set($key, time() + self::EVERY, self::EVERY);
        }
    }

    public static function canBeOut(string $address, bool $isForAds): bool
    {
        return (int) ABTestCraft::getInstance()->state->get(self::key($address, $isForAds)) > time();
    }

    /** As if there weren't any */
    public static function forget(string $address): void
    {
        foreach ([false, true] as $isForAds) {
            $key = self::key($address, $isForAds);
            ABTestCraft::getInstance()->state->delete($key);
            Craft::$app->getCache()->delete($key);
        }
    }

    private static function key(string $address, bool $isForAds): string
    {
        return self::KEY . ($isForAds ? 'ads.' : '') . sha1($address);
    }
}
