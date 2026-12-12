<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;

/**
 * The plugin's part of someone else's work (a checkout, an editor's save, a form submission, a control panel page)
 * never stops that work. A failure in it (the plugin's database work failing: a lock wait timeout or deadlock on its
 * tables, a table lost in a partial restore) is logged, and the work goes on without the plugin's part.
 *
 * Inside the caller's database transaction it runs in a savepoint, rolled back if it fails. Without one, a failed
 * statement on Postgres aborts the caller's whole transaction and Postgres turns its COMMIT into a silent rollback:
 * R10 found a checkout whose order Commerce reported complete but never saved.
 */
final class FailOpen
{
    /** @var array<int, array{string, callable}> Work waiting for the caller's transaction to commit */
    private static array $deferred = [];

    /** @var array<int, true> Connections (by object ID) whose commit and rollback are listened to */
    private static array $listening = [];

    /**
     * Run $work as run() does, but once the caller's database transaction has committed, if there is one: work
     * that only counts (an add to cart, an order, a refund) has no reason to be part of a checkout's or an
     * editor's save, and inside it a conflict with a page view counting at the same moment (a deadlock, or on
     * MariaDB 11.6+ a snapshot isolation conflict, which rolls back the whole transaction) failed the save itself
     * (R17-K1). If the caller's transaction is rolled back, so is the work it would have counted: it's dropped.
     *
     * Nothing tells when only a part of the transaction (a savepoint) was rolled back, so $work reads what it counts
     * from the database again rather than trusting what it was given (R18-O2).
     */
    public static function afterCommit(string $what, callable $work): void
    {
        $db = Craft::$app->getDb();
        if ($db->getTransaction() === null) {
            self::run($what, $work);

            return;
        }
        self::$deferred[] = [$what, $work];
        $id = spl_object_id($db);
        if (isset(self::$listening[$id])) {
            return;
        }
        self::$listening[$id] = true;
        $db->on(\yii\db\Connection::EVENT_COMMIT_TRANSACTION, static function () {
            // Taken first: work that uses a transaction of its own doesn't run, or drop, what's left here
            $deferred = self::$deferred;
            self::$deferred = [];
            foreach ($deferred as [$what, $work]) {
                self::run($what, $work);
            }
        });
        // A commit that failed, or a connection that dropped, fires neither event. What was waiting for it was never
        // saved, so it mustn't run after the next transaction, in a queue worker another job's (R18-O5)
        $db->on(\yii\db\Connection::EVENT_BEGIN_TRANSACTION, static function () {
            self::$deferred = [];
        });
        $db->on(\yii\db\Connection::EVENT_ROLLBACK_TRANSACTION, static function () {
            self::$deferred = [];
        });
    }

    /**
     * Run $work; on failure log it under $what and return $fallback.
     *
     * If the caller's transaction itself is gone (MySQL rolls back the whole transaction on a deadlock), the error is
     * thrown after all: carrying on would commit the caller's work half done. The caller's own error handling then
     * reports it.
     *
     * @template T
     * @param callable(): T $work
     * @param T $fallback
     * @return T
     */
    public static function run(string $what, callable $work, mixed $fallback = null): mixed
    {
        // Outside the savepoint, so a lock that times out aborts only the savepoint
        return LockWait::bounded(fn() => self::runInSavepoint($what, $work, $fallback));
    }

    private static function runInSavepoint(string $what, callable $work, mixed $fallback): mixed
    {
        $db = Craft::$app->getDb();
        $savepoint = null;
        $level = 0;
        try {
            if ($db->getTransaction() !== null) {
                $savepoint = $db->beginTransaction();
                $level = $savepoint->level;
                self::mark($db, $level);
            }
            $result = $work();
        } catch (\Throwable $e) {
            if ($savepoint !== null && self::callerTransactionLost($db, $savepoint, $level, 'ROLLBACK TO')) {
                throw $e;
            }
            if ($savepoint !== null && $savepoint->getIsActive() && $savepoint->level === $level) {
                try {
                    $savepoint->rollBack();
                } catch (\Throwable) {
                    throw $e;
                }
            }
            self::log($what, $e);

            return $fallback;
        }

        if ($savepoint === null) {
            return $result;
        }
        if (self::callerTransactionLost($db, $savepoint, $level, 'RELEASE')) {
            throw new \yii\db\Exception(sprintf(
                'ABTestCraft: the database transaction was rolled back during %s (a deadlock or a write conflict), '
                . 'so the work around it was stopped.',
                $what,
            ));
        }
        try {
            $savepoint->commit();

            return $result;
        } catch (\Throwable $e) {
            // The plugin's own code caught a database error and carried on, but Postgres had aborted the savepoint
            // all the same, so releasing it failed (R13-F1). Yii lowers the level before releasing, so roll back to
            // the savepoint by name; then the caller's transaction works again. If the caller's transaction is gone
            // (MySQL rolled it back on a deadlock), carrying on would commit its work half done: throw.
            $pdo = $db->getMasterPdo();
            if (!$pdo?->inTransaction()) {
                throw $e;
            }
            try {
                $db->getSchema()->rollBackSavepoint('LEVEL' . ($level - 1));
            } catch (\Throwable) {
                throw $e;
            }
            self::log($what, $e);

            return $fallback;
        }
    }

    /**
     * MySQL and MariaDB: a savepoint of our own inside Yii's, to ask the database afterwards whether the transaction
     * is still the one we started in (callerTransactionLost)
     */
    private static function mark(\yii\db\Connection $db, int $level): void
    {
        if ($db->getDriverName() === 'mysql' && $db->getMasterPdo()?->inTransaction()) {
            $db->createCommand("SAVEPOINT abtestcraft$level")->execute();
        }
    }

    /**
     * Whether the caller's transaction is gone: MySQL rolls back the whole transaction on a deadlock, and MariaDB
     * 11.6+ on a snapshot isolation conflict too.
     *
     * PDO can't tell: after either error it still says it's in a transaction (R18-D1; only an explicit ROLLBACK, which
     * R14-F1 was tested with, changes its mind), and Craft ignores "SAVEPOINT does not exist". So the database is
     * asked: its savepoints went with the transaction. On Postgres neither error undoes more than the savepoint.
     *
     * The savepoint is unwound in Yii's bookkeeping so the caller's own rollBack works at its level.
     *
     * @param string $statement What to do with our own savepoint if it's there: `ROLLBACK TO` or `RELEASE`
     */
    private static function callerTransactionLost(
        \yii\db\Connection $db,
        \yii\db\Transaction $savepoint,
        int $level,
        string $statement,
    ): bool {
        if ($db->getMasterPdo()?->inTransaction() !== false) {
            if ($db->getDriverName() !== 'mysql') {
                return false;
            }
            try {
                $db->createCommand("$statement SAVEPOINT abtestcraft$level")->execute();

                return false;
            } catch (\Throwable) {
                // Gone, with the caller's work (or the connection is)
            }
        }
        while ($savepoint->getIsActive() && $savepoint->level >= $level) {
            try {
                $savepoint->rollBack();
            } catch (\Throwable) {
                break;
            }
        }

        return true;
    }

    public static function log(string $what, \Throwable $e): void
    {
        try {
            Craft::error(sprintf(
                'ABTestCraft: %s failed, and was skipped: %s (%s:%d)',
                $what,
                $e->getMessage(),
                basename($e->getFile()),
                $e->getLine(),
            ), 'abtestcraft');
        } catch (\Throwable) {
        }
    }
}
