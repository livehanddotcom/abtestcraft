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
 * Only lowered, never raised: a site's own shorter limit stays. On the primary connection and a read replica. The
 * connection's settings are put back afterwards, so Craft's own queries wait as they always have.
 */
final class LockWait
{
    /** Long enough for the plugin's own short transactions, short enough that a visitor barely notices */
    public const TIMEOUT = '2s';

    /** The same, in whole seconds (MySQL) */
    private const SECONDS = 2;

    /** How deep in bounded work we are: the settings are changed once, at the outermost call */
    private static int $depth = 0;

    /**
     * @var \WeakMap<\PDO, array<string, string>>|null Each connection's own settings, read once (a reconnect is a
     *      new PDO, so it's read again). Each time in a command or queue job: an import can set its own at any moment.
     */
    private static ?\WeakMap $sessionValues = null;

    /**
     * @var array<int, array{\yii\db\Connection, array<string, string>, string}> The settings to put back after the
     *      current work, each with its scope
     */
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
            // A read replica too: Craft sends SELECTs there, and a lock replayed on it (Postgres replays a primary's
            // table locks; an ALTER TABLE holds MySQL's metadata lock) made the page wait as long (R16-L3)
            $connections = [$db];
            $replica = $db->getSlave(false);
            if ($replica instanceof \yii\db\Connection && $replica !== $db) {
                $connections[] = $replica;
            }
            foreach ($connections as $connection) {
                self::limitConnection($connection);
            }

            return self::$changed !== [];
        } catch (\Throwable) {
            // In a transaction Postgres has already aborted, nothing can run: the work fails on its own
            self::restore();
            return false;
        }
    }

    private static function limitConnection(\yii\db\Connection $db): void
    {
        $pdo = $db->getMasterPdo();
        if ($pdo === null) {
            return;
        }
        self::$sessionValues ??= new \WeakMap();
        if (!isset(self::$sessionValues[$pdo]) || VisitorRequest::isLongRunning()) {
            /** @var array<string, string> $values */
            $values = $db->getIsPgsql()
                ? ['lock_timeout' => (string) $db->createCommand('SHOW lock_timeout')->queryScalar()]
                : array_map('strval', (array) $db->createCommand(
                    'SELECT @@SESSION.lock_wait_timeout AS lock_wait_timeout, '
                    . '@@SESSION.innodb_lock_wait_timeout AS innodb_lock_wait_timeout'
                )->queryOne());
            self::$sessionValues[$pdo] = $values;
        }

        $changes = [];
        foreach (self::$sessionValues[$pdo] as $name => $value) {
            if ($db->getIsPgsql()) {
                // None (0), or longer than ours (R16-L4: only 0 was lowered); a site's own shorter limit stays
                $ms = self::postgresMilliseconds($value);
                if ($ms !== null && ($ms === 0.0 || $ms > self::SECONDS * 1000)) {
                    $changes[$name] = sprintf("'%s'", self::TIMEOUT);
                }
            } elseif ((int) $value > self::SECONDS) {
                $changes[$name] = (string) self::SECONDS;
            }
        }
        if ($changes === []) {
            return;
        }
        // (In Postgres, a site can have a limit for one transaction alone: it's over with that)
        $scope = $db->getIsPgsql() && $pdo->inTransaction() ? 'LOCAL' : 'SESSION';
        self::set($db, $changes, $scope);
        self::$changed[] = [$db, array_intersect_key(self::$sessionValues[$pdo], $changes), $scope];
    }

    /**
     * In one statement: on every page, each is another trip to the database
     *
     * @param array<string, string> $values As they're written in SQL
     */
    private static function set(\yii\db\Connection $db, array $values, string $scope): void
    {
        $settings = array_map(static fn($name, $value) => "$name = $value", array_keys($values), $values);
        $db->createCommand("SET $scope " . implode(', ', $settings))->execute();
    }

    /**
     * A Postgres time setting as `SHOW` gives it (`0`, `500ms`, `20s`, `1min`), in milliseconds; null if unreadable
     */
    private static function postgresMilliseconds(string $value): ?float
    {
        if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*(us|ms|s|min|h|d)?\s*$/', $value, $m)) {
            return null;
        }
        $factors = ['us' => 0.001, 'ms' => 1, 's' => 1000, 'min' => 60000, 'h' => 3600000, 'd' => 86400000];
        $factor = $factors[($m[2] ?? '') === '' ? 'ms' : $m[2]];

        return (float) $m[1] * $factor;
    }

    private static function restore(): void
    {
        foreach (self::$changed as [$db, $values, $scope]) {
            try {
                // In an aborted Postgres transaction this fails, and the transaction's rollback undoes the SET
                // anyway. MySQL's SET isn't undone by a rollback, but always runs.
                self::set($db, array_map(
                    static fn($value) => $db->getIsPgsql() ? $db->quoteValue($value) : (string) (int) $value,
                    $values,
                ), $scope);
            } catch (\Throwable) {
            }
        }
        self::$changed = [];
    }
}
