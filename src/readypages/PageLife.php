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

    /** @param int|null $duration How long Craft would keep it, in seconds */
    public static function end(?int $duration, int $now): int
    {
        $offset = (new \DateTimeZone(Craft::$app->getTimeZone()))->getOffset(new \DateTime("@$now"));
        $ends = [$now + self::LONGEST - ($now + $offset) % self::LONGEST];
        if ($duration !== null) {
            $ends[] = $now + $duration;
        }
        $next = self::nextDate($now);
        if ($next !== null) {
            $ends[] = $next;
        }

        return min($ends);
    }

    /** When the next entry goes live or expires: it could belong in a list on the page */
    private static function nextDate(int $now): ?int
    {
        $time = Db::prepareDateForDb(new \DateTime("@$now"));
        $next = [];
        foreach (['postDate', 'expiryDate'] as $column) {
            $next[] = (new Query())->from(Table::ENTRIES)->where(['>', $column, $time])->min("[[$column]]");
        }
        $next = array_filter($next, 'is_string');

        return $next === [] ? null : (new \DateTime(min($next), new \DateTimeZone('UTC')))->getTimestamp();
    }
}
