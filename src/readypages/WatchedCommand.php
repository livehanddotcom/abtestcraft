<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Command;

/**
 * Craft's own database command, which tells RenderWatch what a page does, and OtherTables what changed
 */
final class WatchedCommand extends Command
{
    /** @var (\Closure(string): void)|null */
    public static ?\Closure $listener = null;

    /** Use it for everything the site asks its database from now on. False when that has a command of its own. */
    public static function install(): bool
    {
        $db = Craft::$app->getDb();
        // (Yii goes by the first unless it's its own, then by the second)
        $hasOneForAll = $db->commandClass !== \yii\db\Command::class;
        $driver = (string) $db->getDriverName();
        $command = $hasOneForAll ? $db->commandClass : $db->commandMap[$driver] ?? null;
        if (!in_array($command, [Command::class, self::class], true)) {
            return false;
        }
        if ($hasOneForAll) {
            $db->commandClass = self::class;
        } else {
            $db->commandMap[$driver] = self::class;
        }

        return true;
    }

    public function execute()
    {
        $sql = $this->begin();
        $rows = parent::execute();
        OtherTables::changed($sql);

        return $rows;
    }

    /** (A new record on Postgres is saved with a query: `INSERT ... RETURNING`) */
    protected function queryInternal($method, $fetchMode = null)
    {
        $sql = $this->begin();
        $result = parent::queryInternal($method, $fetchMode);
        OtherTables::changed($sql);

        return $result;
    }

    /** @return string The statement that's about to be sent */
    private function begin(): string
    {
        SitesTurn::end($this->db);
        $sql = (string) $this->getSql();
        if (self::$listener !== null) {
            (self::$listener)($sql);
        }

        return $sql;
    }
}
