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
    /**
     * @var \WeakMap<\yii\db\Transaction, list<array{string, callable, bool}>>|null Work waiting for the caller's
     *     transaction to commit, by that transaction
     */
    private static ?\WeakMap $deferred = null;

    /** @var array<int, true> Connections (by object ID) whose commits are listened to */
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
        $transaction = $db->getTransaction();
        if ($transaction === null) {
            self::run($what, $work);

            return;
        }
        // Kept with its own transaction, so nothing but that one's commit runs it: not the next transaction after a
        // commit that failed or a connection that dropped, which fire no event (in a queue worker, another job's:
        // R18-O5). And another plugin's transaction, begun by what it does after this commit, doesn't drop it: that
        // can run before the listener below (R19-R3).
        self::$deferred ??= new \WeakMap();
        $waiting = self::$deferred[$transaction] ?? [];
        $waiting[] = [$what, $work, VisitorRequest::inJob()];
        self::$deferred[$transaction] = $waiting;

        $id = spl_object_id($db);
        if (isset(self::$listening[$id])) {
            return;
        }
        self::$listening[$id] = true;
        $db->on(\yii\db\Connection::EVENT_COMMIT_TRANSACTION, static function () {
            $committed = self::transactionCommitting();
            if ($committed === null) {
                return;
            }
            $waiting = self::$deferred[$committed] ?? [];
            unset(self::$deferred[$committed]);
            foreach ($waiting as [$what, $work, $leftByJob]) {
                VisitorRequest::runLeftWork($leftByJob, static fn() => self::run($what, $work));
            }
        });
    }

    /** The transaction whose commit the event listener calling this hears about: the event doesn't say */
    private static function transactionCommitting(): ?\yii\db\Transaction
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 12);
        foreach ($trace as $call) {
            if (($call['object'] ?? null) instanceof \yii\db\Transaction && $call['function'] === 'commit') {
                return $call['object'];
            }
        }

        return null;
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

    /**
     * Run $work as run() does, but wait for locks as long as Craft does: for the plugin's part in saving what Craft
     * writes itself next. With a limit, Craft waited for the same lock after it, and then went on without that part.
     *
     * @template T
     * @param callable(): T $work
     * @param T $fallback
     * @return T
     */
    public static function runWithoutLimit(string $what, callable $work, mixed $fallback = null): mixed
    {
        return self::runInSavepoint($what, $work, $fallback);
    }

    private static function runInSavepoint(string $what, callable $work, mixed $fallback): mixed
    {
        $db = Craft::$app->getDb();
        $savepoint = null;
        $level = 0;
        try {
            // (MySQL commits by itself at a CREATE or ALTER TABLE, in a site's own migration say. Yii still counts
            // itself in the transaction then, but there's none to lose: R19-R2)
            if ($db->getTransaction() !== null && $db->getMasterPdo()?->inTransaction()) {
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
        if ($db->getDriverName() === 'mysql') {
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
