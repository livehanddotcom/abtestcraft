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
            }
            $result = $work();
        } catch (\Throwable $e) {
            if ($savepoint !== null && self::callerTransactionLost($db, $savepoint, $level)) {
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
        if (self::callerTransactionLost($db, $savepoint, $level)) {
            throw new \yii\db\Exception(sprintf(
                'ABTestCraft: the database transaction was rolled back during %s (a deadlock), '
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
     * The caller's transaction is gone when the connection is no longer in one: MySQL rolls back the whole
     * transaction on a deadlock, and Yii's commit and rollBack then skip their savepoint SQL without a word (R14-F1).
     * The savepoint is unwound in Yii's bookkeeping so the caller's own rollBack works at its level.
     */
    private static function callerTransactionLost(
        \yii\db\Connection $db,
        \yii\db\Transaction $savepoint,
        int $level,
    ): bool {
        if ($db->getMasterPdo()?->inTransaction() !== false) {
            return false;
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
