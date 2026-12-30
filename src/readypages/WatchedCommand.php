<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\cache\ElementQueryTagDependency;
use craft\db\Command;

/**
 * Craft's own database command, which tells RenderWatch what a page does, and OtherTables what changed
 */
final class WatchedCommand extends Command
{
    /**
     * @var (\Closure(string, array<int|string, mixed>, int): void)|null Told of each statement, with its values, and
     *      how old what it gives can be, in seconds
     */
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
        self::wasSent($sql);

        return $rows;
    }

    /** (A new record on Postgres is saved with a query: `INSERT ... RETURNING`) */
    protected function queryInternal($method, $fetchMode = null)
    {
        $sql = $this->begin($method !== '');
        $result = parent::queryInternal($method, $fetchMode);
        self::wasSent($sql);

        return $result;
    }

    /** The statement did what it does: an error now, and the site would take it for one of the statement's */
    private static function wasSent(string $sql): void
    {
        try {
            OtherTables::changed($sql);
            CommittedChanges::checkTransaction();
            SitesTurn::checkTransaction();
        } catch (\Throwable $e) {
            CommittedChanges::failed('Looking at what a statement changed', $e);
        }
    }

    /**
     * @param bool $mayBeKept Whether what it gives can come from Craft's cache (`craft.query()…cache(60)`)
     * @return string The statement that's about to be sent
     */
    private function begin(bool $mayBeKept = false): string
    {
        SitesTurn::end($this->db);
        $sql = (string) $this->getSql();
        if (self::$listener !== null) {
            [, $keptFor, $until] = ($mayBeKept
                ? $this->db->getQueryCacheInfo($this->queryCacheDuration, $this->queryCacheDependency)
                : null) ?? [null, 0, null];
            // (What an element query keeps by itself is dropped with Craft's cache tags)
            $age = $until instanceof ElementQueryTagDependency ? 0 : (int) $keptFor;
            (self::$listener)($sql, $this->params, $age);
        }

        return $sql;
    }
}
