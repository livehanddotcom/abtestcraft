<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\services\Gql;
use yii\base\Event;

/**
 * Craft's cache tags of the elements that are asked for from start() to stop(). Craft can be collecting them for
 * several at once, one within the other (`{% cache %}` does it for each block, Craft Cloud for each response): ours has
 * a mark.
 */
final class CollectedTags
{
    private const MARK = 'abtestcraft.watch';

    /** Craft keeps what `gql()` gave. Before this version it doesn't say which elements are in that. */
    private const TELLS_OF_GRAPHQL = '5.11.0';

    /** Gql::EVENT_AFTER_EXECUTE_GQL_QUERY (without loading that class for each page) */
    private const GRAPHQL_DONE = 'afterExecuteGqlQuery';

    /** Listens for GraphQL that may not say what's in it */
    private static ?\Closure $listener = null;
    private static bool $hasUntold = false;

    public static function start(): void
    {
        $elements = Craft::$app->getElements();
        $elements->startCollectingCacheInfo();
        $elements->collectCacheTags([self::MARK]);
        self::$hasUntold = false;
        if (self::$listener === null && version_compare(Craft::$app->getVersion(), self::TELLS_OF_GRAPHQL, '<')) {
            self::$listener = static function (): void {
                self::$hasUntold = true;
            };
            Event::on(Gql::class, self::GRAPHQL_DONE, self::$listener);
        }
    }

    /**
     * @return array{tags: string[], duration: ?int}|null With how long what they're for can be kept, as Craft works it
     *         out (an entry expires, say), in seconds. Null when it can't be told what's ours.
     */
    public static function stop(): ?array
    {
        if (self::$listener !== null) {
            Event::off(Gql::class, self::GRAPHQL_DONE, self::$listener);
            self::$listener = null;
        }
        $elements = Craft::$app->getElements();
        $ours = null;
        $others = $durations = [];
        try {
            while ($ours === null && $elements->getIsCollectingCacheInfo()) {
                [$dependency, $duration] = $elements->stopCollectingCacheInfo();
                $tags = $dependency->tags ?? [];
                if ($duration !== null) {
                    $durations[] = $duration;
                }
                if (in_array(self::MARK, $tags, true)) {
                    $ours = $tags;
                } else {
                    array_unshift($others, [$tags, $duration]);
                }
            }
        } finally {
            // Begun after ours, and they go on: Craft Cloud's ends with the response
            foreach ($others as [$tags, $duration]) {
                $elements->startCollectingCacheInfo();
                $elements->collectCacheTags($tags);
                if ($duration !== null) {
                    $elements->setCacheExpiryDate(new \DateTime("+$duration seconds"));
                }
            }
        }
        if ($ours === null) {
            return null;
        }
        $tags = array_values(array_diff($ours, [self::MARK]));

        return [
            'tags' => self::$hasUntold ? [...$tags, ...self::ofAnyElement()] : $tags,
            'duration' => $durations === [] ? null : min($durations),
        ];
    }

    /** @return string[] One of these goes with each change to an element */
    private static function ofAnyElement(): array
    {
        return array_map(
            static fn(string $type) => "element::$type::*",
            array_values(Craft::$app->getElements()->getAllElementTypes()),
        );
    }
}
