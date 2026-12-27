<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\db\Command;

/**
 * What the plugin asks of the database while Craft does something. Its own statements only, told by who called: how many
 * Craft sends isn't always the same (a row saved twice within a second is updated once).
 */
final class Statements extends Command
{
    /** @var string[] */
    private static array $sent = [];

    /**
     * @return string[] The SQL statements the plugin sent while $work ran
     */
    public static function ofThePlugin(\Closure $work): array
    {
        $db = Craft::$app->getDb();
        // (Yii uses this before its map by driver)
        $before = $db->commandClass;
        $db->commandClass = self::class;
        self::$sent = [];
        try {
            $work();

            return self::$sent;
        } finally {
            $db->commandClass = $before;
        }
    }

    /**
     * @param string|null $rawSql
     */
    protected function internalExecute($rawSql): void
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $call) {
            if (SwitchedOff::isOurs($call['class'] ?? '')) {
                self::$sent[] = (string) $this->getSql();
                break;
            }
        }
        parent::internalExecute($rawSql);
    }
}
