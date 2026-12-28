<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use livehand\abtestcraft\helpers\FailOpen;
use yii\caching\TagDependency;
use yii\db\Transaction;

/**
 * What's changed in a database transaction is there for visitors once it's committed. A page made before that shows
 * what was there until then, and nothing would tell it from a new one. So what changed is told after the commit.
 */
final class CommittedChanges
{
    /** @var \WeakMap<Transaction, \ArrayObject<string, true>>|null The cache tags of what changed in each */
    private static ?\WeakMap $tags = null;

    /**
     * Drop everything with these cache tags
     *
     * @param string[] $tags
     */
    public static function drop(array $tags): void
    {
        $cache = Craft::$app->getCache();
        $keys = array_combine($tags, array_map(
            static fn(string $tag) => $cache->buildKey([TagDependency::class, $tag]),
            $tags,
        ));
        // (Nothing in the cache has a tag that isn't there)
        $times = $cache->multiGet(array_values($keys));
        $known = array_keys(array_filter($keys, static fn(string $key) => ($times[$key] ?? false) !== false));
        if ($known !== []) {
            TagDependency::invalidate($cache, array_map('strval', $known));
        }
    }

    /**
     * Drop them once what was changed is there for everyone
     *
     * @param string[] $tags
     * @return bool Whether there's a transaction to wait for
     */
    public static function dropAfterCommit(array $tags): bool
    {
        $transaction = Craft::$app->getDb()->getTransaction();
        if ($transaction === null) {
            return false;
        }
        self::$tags ??= new \WeakMap();
        $changed = self::$tags[$transaction] ?? null;
        if ($changed === null) {
            self::$tags[$transaction] = $changed = new \ArrayObject();
            FailOpen::afterCommit(
                'Dropping pages made before a change was there',
                static fn() => self::drop(array_map('strval', array_keys($changed->getArrayCopy()))),
            );
        }
        foreach ($tags as $tag) {
            $changed[$tag] = true;
        }

        return true;
    }
}
