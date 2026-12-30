<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;

/**
 * How long a page may be kept without anything on it being changed. Time itself changes pages: an entry goes live, an
 * offer ends, "today" becomes another day. Most of that happens at a full or half hour.
 */
final class PageLife
{
    private const LONGEST = 1800;

    /**
     * @param int|null $duration How long Craft would keep it, in seconds
     * @param int $begun When the page was begun: what begins or ends while it's being made may not be on it
     * @param ReadStatement[] $statements What was read from the database for it
     * @param string[] $tags The cache tags it has
     * @return int Not after now if something did, or if what's on it may be from before something changed
     */
    public static function end(?int $duration, int $begun, array $statements, array $tags = []): int
    {
        $offset = (new \DateTimeZone(Craft::$app->getTimeZone()))->getOffset(new \DateTime("@$begun"));
        $ends = [$begun + self::LONGEST - ($begun + $offset) % self::LONGEST];
        if ($duration !== null) {
            $ends[] = $begun + $duration;
        }
        // (Entries always: the next to go live or expire could belong in a list on the page)
        $dates = OtherTables::DATES_OF_ENTRIES + OtherTables::withDates($statements);
        $ends = [...$ends, ...self::datesAfter($begun, $dates)];

        // What the site keeps for a minute can be from before any change until that's a minute ago, and only the site
        // knows when it looks again. (Among the changes are dates that have come: nobody tells of those.)
        $timesOf = static fn(array $tags): array => array_map(
            static fn(string $tag): int => (int) ceil(CacheTags::seconds(CacheTags::timeOf($tag))),
            $tags,
        );
        $ages = array_map(static fn(ReadStatement $statement) => $statement->age, $statements);
        foreach (array_filter(array_unique($ages)) as $age) {
            $kept = array_filter($statements, static fn(ReadStatement $statement) => $statement->age === $age);
            // (It can be any number, and a database doesn't take any date)
            $since = max(0, $begun - $age);
            $dates = self::datesAfter($since, OtherTables::withDates($kept));
            $changes = [
                ...$timesOf(OtherTables::in($kept)),
                ...array_filter($dates, static fn(int $date) => $date <= $begun),
            ];
            if (array_filter($kept, static fn(ReadStatement $statement) => $statement->isOfQuery) !== []) {
                // (The tags of what an element query finds are among the page's)
                array_push($changes, ...$ofPage ??= $timesOf($tags));
            }
            if ($changes !== [] && max($changes) > $since) {
                return $begun;
            }
        }

        return min($ends);
    }

    /**
     * When something next begins or ends, by a date in one of these columns. Not everything does so in that very
     * second: an entry goes live as its minute begins, a price in Commerce is right until that second is over, and a
     * discount until the minute is.
     *
     * @param array<string, string[]> $dates The columns by their table
     * @return int[]
     */
    private static function datesAfter(int $time, array $dates): array
    {
        $changes = [];
        foreach ($dates as $table => $columns) {
            // (An entry that went live in this minute is there already)
            $from = $table === Table::ENTRIES ? $time + 1 : $time - $time % 60;
            foreach ($columns as $column) {
                $first = self::firstDate($table, $column, $from);
                // (One that has come can go on until its minute is over, and another one come before that)
                $next = $first !== null && $first < $time ? self::firstDate($table, $column, $time) : null;
                foreach (array_filter([$first, $next]) as $date) {
                    $minute = $date - $date % 60;
                    array_push($changes, $minute, $date, $date + 1, $minute + 60);
                }
            }
        }

        return array_filter($changes, static fn(int $change) => $change > $time);
    }

    private static function firstDate(string $table, string $column, int $from): ?int
    {
        $date = (new Query())
            ->from($table)
            ->where(['>=', $column, Db::prepareDateForDb(new \DateTime("@$from"))])
            ->min("[[$column]]");

        return is_string($date) ? (new \DateTime($date, new \DateTimeZone('UTC')))->getTimestamp() : null;
    }
}
