<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;

/**
 * How long the plugin's own database work waits for a lock.
 *
 * Postgres waits for a lock forever by default (`lock_timeout` 0). MySQL waits 50 seconds for a row lock
 * (`innodb_lock_wait_timeout`) and a year for a table or metadata lock (`lock_wait_timeout`: `LOCK TABLES`, a backup
 * without `--single-transaction`, an `ALTER TABLE` in a migration). A lock held on the plugin's tables would make
 * every page wait for it, since the plugin checks every page for tests. With a limit the wait ends in an error, and
 * the plugin falls back as it does for any other failure: the page shows without it, a tracking request answers 503
 * (R14-J4, R15-F1 for MySQL).
 *
 * Only lowered, never raised: a site's own shorter limit stays. The connection's settings are put back afterwards,
 * so Craft's own queries wait as they always have.
 */
final class LockWait
{
    /** Long enough for the plugin's own short transactions, short enough that a visitor barely notices */
    public const TIMEOUT = '2s';

    /** The same, in whole seconds (MySQL) */
    private const SECONDS = 2;

    /** How deep in bounded work we are: the settings are changed once, at the outermost call */
    private static int $depth = 0;

    /** @var array<string, string> The connection's own settings that were lowered, read once per connection */
    private static array $sessionValues = [];

    private static ?int $sessionConnection = null;

    /** @var array<string, string> The settings to put back after the current work */
    private static array $changed = [];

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

    /** Set the limit; false when there's nothing of ours to set */
    private static function limit(): bool
    {
        try {
            $db = Craft::$app->getDb();
            if ($db->getMasterPdo() === null) {
                return false;
            }
            $connection = spl_object_id($db->getMasterPdo());
            if (self::$sessionConnection !== $connection) {
                self::$sessionValues = $db->getIsPgsql()
                    ? ['lock_timeout' => (string) $db->createCommand('SHOW lock_timeout')->queryScalar()]
                    : array_map('strval', (array) $db->createCommand(
                        'SELECT @@SESSION.lock_wait_timeout AS lock_wait_timeout, '
                        . '@@SESSION.innodb_lock_wait_timeout AS innodb_lock_wait_timeout'
                    )->queryOne());
                self::$sessionConnection = $connection;
            }

            $changes = [];
            foreach (self::$sessionValues as $name => $value) {
                if ($db->getIsPgsql()) {
                    // The site's own limit, if it has one, stays
                    if ($value === '0') {
                        $changes[$name] = sprintf("'%s'", self::TIMEOUT);
                    }
                } elseif ((int) $value > self::SECONDS) {
                    $changes[$name] = (string) self::SECONDS;
                }
            }
            if ($changes === []) {
                return false;
            }
            foreach ($changes as $name => $value) {
                $db->createCommand("SET SESSION $name = $value")->execute();
            }
            self::$changed = array_intersect_key(self::$sessionValues, $changes);

            return true;
        } catch (\Throwable) {
            // In a transaction Postgres has already aborted, nothing can run: the work fails on its own
            return false;
        }
    }

    private static function restore(): void
    {
        $db = Craft::$app->getDb();
        foreach (self::$changed as $name => $value) {
            try {
                // In an aborted Postgres transaction this fails, and the transaction's rollback undoes the SET
                // anyway. MySQL's SET isn't undone by a rollback, but always runs.
                $value = $db->getIsPgsql() ? $db->quoteValue($value) : (string) (int) $value;
                $db->createCommand("SET SESSION $name = $value")->execute();
            } catch (\Throwable) {
            }
        }
        self::$changed = [];
    }
}
