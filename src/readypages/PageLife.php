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
        // (Entries always: the next to go live or expire could belong in a list on the page)
        $dates = [Table::ENTRIES => ['postDate', 'expiryDate']] + OtherTables::withDates($statements);
        foreach ($dates as $table => $columns) {
            // (An entry that went live in this minute is on the page already)
            $from = $table === Table::ENTRIES ? $begun + 1 : $begun - $begun % 60;
            $from = Db::prepareDateForDb(new \DateTime("@$from"));
            foreach ($columns as $column) {
                $next = (new Query())->from($table)->where(['>=', $column, $from])->min("[[$column]]");
                if (is_string($next)) {
                    $date = (new \DateTime($next, new \DateTimeZone('UTC')))->getTimestamp();
                    $ends[] = self::nextChange($date, $begun);
                }
            }
        }
        // If something's kept for a minute, it can be from before the last change until that's a minute ago
        $lastChange = static fn(array $tags): int => (int) ceil(max([0, ...array_map(
            static fn(string $tag) => CacheTags::seconds(CacheTags::timeOf($tag)),
            $tags,
        )]));
        foreach (array_filter($statements, static fn(ReadStatement $statement) => $statement->age > 0) as $statement) {
            // (The tags of what an element query finds are among the page's)
            $changed = $lastChange(OtherTables::in([$statement]));
            $isRight = $statement->age
                + ($statement->isOfQuery ? max($changed, $ofPage ??= $lastChange($tags)) : $changed);
            if ($isRight > $begun) {
                $ends[] = $isRight;
            }
        }

        return min($ends);
    }

    /**
     * When something with this date next begins or ends. Not everything does so in that very second: an entry goes live
     * as its minute begins, a price in Commerce is right until that second is over, and a discount until the minute is.
     */
    private static function nextChange(int $date, int $after): int
    {
        $minute = $date - $date % 60;
        foreach ([$minute, $date, $date + 1] as $change) {
            if ($change > $after) {
                return $change;
            }
        }

        return $minute + 60;
    }
}
