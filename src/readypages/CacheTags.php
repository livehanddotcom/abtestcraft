<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use yii\caching\CacheInterface;
use yii\caching\TagDependency;

/**
 * Craft's cache tags, as Yii's TagDependency keeps them: an entry in the cache for each, with the time something with
 * that tag last changed (as microtime() has it)
 */
final class CacheTags
{
    /** How long ago Craft can have dropped something it only just told of, in seconds */
    private const JUST_NOW = 1;

    /**
     * @param string[] $tags
     * @return string[] Where the cache has them
     */
    public static function keys(CacheInterface $cache, array $tags): array
    {
        return array_map(static fn(string $tag) => $cache->buildKey([TagDependency::class, $tag]), $tags);
    }

    /** When something with a tag last changed; '' when the cache has nothing with it */
    public static function timeOf(string $tag): string
    {
        $cache = Craft::$app->getCache();
        $time = $cache->get(self::keys($cache, [$tag])[0]);

        return is_string($time) ? $time : '';
    }

    /** A time as a number of seconds */
    public static function seconds(string $time): float
    {
        return array_sum(array_map('floatval', explode(' ', $time)));
    }

    /**
     * Drop everything in Craft's cache that has one of these tags
     *
     * @param string[] $tags
     * @return bool False if the cache couldn't be told: a command can be run by someone who mayn't write its files
     */
    public static function drop(array $tags): bool
    {
        $cache = Craft::$app->getCache();
        // (Nothing in the cache has a tag that isn't there)
        $known = array_filter($cache->multiGet(self::keys($cache, $tags)), is_string(...));

        return $known === [] || $cache->multiSet(array_fill_keys(array_keys($known), microtime())) === [];
    }

    /**
     * Whether Craft did that a moment ago. (It doesn't look whether the cache could be told.)
     *
     * @param string[] $tags
     */
    public static function wereDropped(array $tags): bool
    {
        $cache = Craft::$app->getCache();
        $times = array_filter($cache->multiGet(self::keys($cache, $tags)), is_string(...));
        $justNow = microtime(true) - self::JUST_NOW;

        return array_filter($times, static fn(string $time) => self::seconds($time) < $justNow) === [];
    }
}
