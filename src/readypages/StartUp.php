<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\base\Element;
use craft\elements\db\ElementQuery;
use livehand\abtestcraft\helpers\FailOpen;

/**
 * What's read from the database as the site starts, before a page is begun: a module can look up the opening hours
 * then, or the entry with the site's settings, and give them to every template. RenderWatch takes over from here.
 *
 * (Which tables were read before the plugin was there, is found by reading that code: UsedFiles.)
 */
final class StartUp
{
    /** The one that's listening now */
    private static ?self $current = null;

    /** When it began */
    public readonly float $since;

    /** Whether something it read couldn't be noted */
    public bool $hasFailed = false;

    /** @var array<string, ReadStatement> By their text */
    private array $statements = [];

    private function __construct()
    {
        $this->since = microtime(true);
    }

    /** From now on, until a page is begun (handOver()) or won't be watched (stop()) */
    public static function listen(): void
    {
        try {
            $noted = new self();
            WatchedCommand::install();
            WatchedCommand::$listener = $noted->noteStatement(...);
            CollectedTags::start();
            // If any elements were asked for before, which ones can't be told
            Craft::$app->getElements()->collectCacheTags(self::allElements());
            self::$current = $noted;
        } catch (\Throwable $e) {
            FailOpen::log('Looking at what the site reads as it starts', $e);
        }
    }

    /** @return string[] Craft's cache tags of all the elements that could have been asked for so far */
    public static function allElements(): array
    {
        $types = class_exists(ElementQuery::class, false)
            ? array_filter(get_declared_classes(), static fn(string $class) => is_subclass_of($class, Element::class))
            : [];

        return array_map(static fn(string $type) => "element::$type::*", array_values($types));
    }

    /** Someone goes on listening: Craft's cache tags are still being collected. Null when it wasn't on. */
    public static function handOver(): ?self
    {
        $noted = self::$current;
        self::$current = null;

        return $noted;
    }

    public static function stop(): void
    {
        if (self::handOver() !== null) {
            WatchedCommand::$listener = null;
            CollectedTags::stop();
        }
    }

    /** @return ReadStatement[] What was asked. (What was written is, too, when a ready page is sent.) */
    public function statements(): array
    {
        return array_filter(
            array_values($this->statements),
            static fn(ReadStatement $statement) => Sql::writtenTables($statement->sql) === [],
        );
    }

    /** @param array<int|string, mixed> $values */
    private function noteStatement(string $sql, array $values, int $age): void
    {
        try {
            $this->statements[$sql] ??= new ReadStatement($sql);
            $this->statements[$sql]->sentWith($values, $age);
        } catch (\Throwable $e) {
            $this->hasFailed = true;
            FailOpen::log('Looking at what the site reads as it starts', $e);
        }
    }
}
