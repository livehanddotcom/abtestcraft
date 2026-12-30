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
     * @return int Not after now if something did
     */
    public static function end(?int $duration, int $begun, array $statements, array $tags = []): int
    {
        $offset = (new \DateTimeZone(Craft::$app->getTimeZone()))->getOffset(new \DateTime("@$begun"));
        $ends = [$begun + self::LONGEST - ($begun + $offset) % self::LONGEST];
        if ($duration !== null) {
            $ends[] = $begun + $duration;
        }
        $kept = array_filter($statements, static fn(ReadStatement $statement) => $statement->age > 0);
        $lastDate = 0;
        // (Entries always: the next to go live or expire could belong in a list on the page)
        $dates = [Table::ENTRIES => ['postDate', 'expiryDate']] + OtherTables::withDates($statements);
        foreach ($dates as $table => $columns) {
            // (An entry that went live in this minute is on the page already)
            $from = $table === Table::ENTRIES ? $begun + 1 : $begun - $begun % 60;
            foreach ($columns as $column) {
                $next = self::changesAt(self::rowsBy($table, $column, '>=', $from)->min("[[$column]]"));
                $ends = [...$ends, ...array_filter($next, static fn(int $change) => $change > $begun)];
                if ($kept !== []) {
                    $last = self::changesAt(self::rowsBy($table, $column, '<=', $begun)->max("[[$column]]"));
                    $lastDate = max([$lastDate, ...array_filter($last, static fn(int $change) => $change <= $begun)]);
                }
            }
        }
        // If something's kept for a minute, it can be from before the last change until that's a minute ago. (Nobody
        // tells of one that comes with time.)
        $lastChange = static fn(array $tags): int => (int) ceil(max([0, ...array_map(
            static fn(string $tag) => CacheTags::seconds(CacheTags::timeOf($tag)),
            $tags,
        )]));
        foreach ($kept as $statement) {
            $changed = max($lastDate, $lastChange(OtherTables::in([$statement])));
            if ($statement->isOfQuery) {
                // (The tags of what an element query finds are among the page's)
                $changed = max($changed, $ofPage ??= $lastChange($tags));
            }
            if ($statement->age + $changed > $begun) {
                $ends[] = $statement->age + $changed;
            }
        }

        return min($ends);
    }

    /**
     * When something with this date begins or ends. Not everything does so in that very second: an entry goes live as
     * its minute begins, a price in Commerce is right until that second is over, and a discount until the minute is.
     *
     * @param mixed $date As the database gave it
     * @return int[] None without a date
     */
    private static function changesAt(mixed $date): array
    {
        if (!is_string($date)) {
            return [];
        }
        $date = (new \DateTime($date, new \DateTimeZone('UTC')))->getTimestamp();
        $minute = $date - $date % 60;

        return [$minute, $date, $date + 1, $minute + 60];
    }

    /** @param string $is `>=` or `<=` */
    private static function rowsBy(string $table, string $column, string $is, int $time): Query
    {
        return (new Query())->from($table)->where([$is, $column, Db::prepareDateForDb(new \DateTime("@$time"))]);
    }
}
