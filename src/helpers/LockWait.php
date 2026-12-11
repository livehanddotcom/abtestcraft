<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;

/**
 * How long the plugin's own database work waits for a lock on Postgres.
 *
 * Postgres waits for a lock forever by default (`lock_timeout` 0), unlike MySQL, which gives up after
 * `innodb_lock_wait_timeout`. A lock held on the plugin's tables (a long `craft up`, a backup, someone's open
 * transaction) would make every page wait for it, since the plugin checks every page for tests. With a limit the
 * wait ends in an error, and the plugin falls back as it does for any other failure: the page shows without it, a
 * tracking request answers 503 (R14-J4).
 *
 * Only on Postgres, and only when the site hasn't set a limit of its own. The connection's setting is put back
 * afterwards, so Craft's own queries wait as they always have.
 */
final class LockWait
{
    /** Long enough for the plugin's own short transactions, short enough that a visitor barely notices */
    public const TIMEOUT = '2s';

    /** How deep in bounded work we are: the setting is changed once, at the outermost call */
    private static int $depth = 0;

    /** The connection's own setting, read once per connection ('0' = no limit) */
    private static ?string $sessionValue = null;

    private static ?int $sessionConnection = null;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function bounded(callable $work): mixed
    {
        if (self::$depth > 0 || !self::limit()) {
            return $work();
        }

        self::$depth++;
        try {
            return $work();
        } finally {
            self::$depth--;
            self::restore();
        }
    }

    /** Set the limit; false when it isn't ours to set */
    private static function limit(): bool
    {
        try {
            $db = Craft::$app->getDb();
            if (!$db->getIsPgsql() || $db->getMasterPdo() === null) {
                return false;
            }
            $connection = spl_object_id($db->getMasterPdo());
            if (self::$sessionConnection !== $connection) {
                self::$sessionValue = (string) $db->createCommand('SHOW lock_timeout')->queryScalar();
                self::$sessionConnection = $connection;
            }
            if (self::$sessionValue !== '0') {
                return false;
            }
            $db->createCommand(sprintf("SET lock_timeout = '%s'", self::TIMEOUT))->execute();

            return true;
        } catch (\Throwable) {
            // In a transaction Postgres has already aborted, nothing can run: the work fails on its own
            return false;
        }
    }

    private static function restore(): void
    {
        try {
            // In an aborted transaction this fails, and the transaction's rollback undoes the SET anyway
            Craft::$app->getDb()->createCommand('SET lock_timeout = 0')->execute();
        } catch (\Throwable) {
        }
    }
}
