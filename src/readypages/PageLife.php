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
     * @param string[] $statements What was read from the database for it
     */
    public static function end(?int $duration, int $now, array $statements): int
    {
        $offset = (new \DateTimeZone(Craft::$app->getTimeZone()))->getOffset(new \DateTime("@$now"));
        $ends = [$now + self::LONGEST - ($now + $offset) % self::LONGEST];
        if ($duration !== null) {
            $ends[] = $now + $duration;
        }
        // (Entries always: the next to go live or expire could belong in a list on the page)
        $dates = [Table::ENTRIES => ['postDate', 'expiryDate']] + OtherTables::withDates($statements);
        $time = Db::prepareDateForDb(new \DateTime("@$now"));
        foreach ($dates as $table => $columns) {
            foreach ($columns as $column) {
                $next = (new Query())->from($table)->where(['>', $column, $time])->min("[[$column]]");
                if (is_string($next)) {
                    $ends[] = (new \DateTime($next, new \DateTimeZone('UTC')))->getTimestamp();
                }
            }
        }

        return min($ends);
    }
}
