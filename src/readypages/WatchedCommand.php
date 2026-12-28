<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use craft\db\Command;

/**
 * Craft's own database command, which tells RenderWatch what a page does
 */
final class WatchedCommand extends Command
{
    /** @var (\Closure(string): void)|null */
    public static ?\Closure $listener = null;

    public function execute()
    {
        self::tell((string) $this->getSql());

        return parent::execute();
    }

    /** (A new record on Postgres is saved with a query: `INSERT ... RETURNING`) */
    protected function queryInternal($method, $fetchMode = null)
    {
        self::tell((string) $this->getSql());

        return parent::queryInternal($method, $fetchMode);
    }

    private static function tell(string $sql): void
    {
        if (self::$listener !== null) {
            (self::$listener)($sql);
        }
    }
}
