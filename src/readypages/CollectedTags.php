<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;

/**
 * Craft's cache tags of the elements that are asked for from start() to stop(). Craft can be collecting them for
 * several at once, one within the other (`{% cache %}` does it for each block): ours has a mark.
 */
final class CollectedTags
{
    private const MARK = 'abtestcraft.watch';

    public static function start(): void
    {
        $elements = Craft::$app->getElements();
        $elements->startCollectingCacheInfo();
        $elements->collectCacheTags([self::MARK]);
    }

    /**
     * @return array{tags: string[], duration: ?int}|null With how long what they're for can be kept, as Craft works it
     *         out (an entry expires, say), in seconds. Null when it can't be told what's ours.
     */
    public static function stop(): ?array
    {
        $elements = Craft::$app->getElements();
        if (!$elements->getIsCollectingCacheInfo()) {
            return null;
        }
        [$dependency, $duration] = $elements->stopCollectingCacheInfo();
        $tags = $dependency->tags ?? [];
        if (!in_array(self::MARK, $tags, true)) {
            // Someone else's, begun after ours and not ended: theirs again
            $elements->startCollectingCacheInfo();
            $elements->collectCacheTags($tags);

            return null;
        }

        return ['tags' => array_values(array_diff($tags, [self::MARK])), 'duration' => $duration];
    }
}
