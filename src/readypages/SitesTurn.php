<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use livehand\abtestcraft\helpers\FailOpen;
use yii\base\Application;
use yii\db\Connection;

/**
 * When the plugin may say something to the database while the site is at work with it.
 *
 * MySQL has a new row's ID for whoever added it until the next statement, and after one of the plugin's the site would
 * be told 0. So as long as the ID is there to be asked for, that waits: until the site sends another statement, or is
 * done.
 *
 * And a site can begin a transaction by itself (`BEGIN`, PDO's own method), which Yii doesn't know of. What the plugin
 * wrote in that would stay locked until it's over, with everyone else's changes waiting for it. On Postgres, one that
 * waited too long would undo all that the site did.
 */
final class SitesTurn
{
    /** @var \Closure[] What waits until the site goes on */
    private static array $waiting = [];

    /** @var \Closure[] What waits until a transaction that the site began by itself is over */
    private static array $uncommitted = [];

    /** @var array<string, \Closure> What's done once the request is over */
    private static array $last = [];

    /** The connection whose transactions are listened to */
    private static ?Connection $listeningTo = null;

    /**
     * Do something that takes a statement: now, or once the site's turn is over
     *
     * @param \Closure(): void $do Begins no transaction: it can be done just before one of the site's, and Yii would
     *        lose sight of that
     */
    public static function after(\Closure $do): void
    {
        $db = Craft::$app->getDb();
        if (!$db->getIsMysql() || in_array($db->pdo?->lastInsertId(), [null, false, '', '0'], true)) {
            $do();

            return;
        }
        self::$waiting[] = $do;
        self::listen();
    }

    /**
     * The same for something that writes, or that others are to see: not in a transaction the site began by itself.
     * (One of Yii's: FailOpen::afterCommit())
     *
     * @param \Closure(): void $do
     */
    public static function afterCommit(\Closure $do): void
    {
        if (!self::isInTransaction()) {
            self::after($do);

            return;
        }
        self::$uncommitted[] = $do;
        self::listen();
    }

    /**
     * Do something once the request or queue job is over
     *
     * @param string $what Done only once, however often it's said
     * @param \Closure(): mixed $do
     */
    public static function atTheEnd(string $what, \Closure $do): void
    {
        self::$last[$what] = $do;
        self::listen();
    }

    /** Whether the site is in a transaction that it began by itself */
    public static function isInTransaction(): bool
    {
        $db = Craft::$app->getDb();

        return $db->getTransaction() === null && $db->pdo?->inTransaction() === true;
    }

    /** That one may be over by now: the statement just sent can have been its COMMIT */
    public static function checkTransaction(): void
    {
        if (self::$uncommitted !== [] && !self::isInTransaction()) {
            self::doWhatWaited();
        }
    }

    /**
     * The site goes on
     *
     * @param Connection|null $db Where it's about to send a statement. (A new row's ID is there on its own connection.)
     */
    public static function end(?Connection $db = null): void
    {
        if ((self::$waiting === [] && self::$uncommitted === []) || ($db !== null && $db !== Craft::$app->getDb())) {
            return;
        }
        self::checkTransaction();
        self::doAll(self::$waiting);
    }

    /** The site is done, with a request or a queue job */
    public static function isOver(): void
    {
        self::end();
        self::doAll(self::$last);
        self::end();
    }

    private static function doWhatWaited(): void
    {
        if (self::$uncommitted === []) {
            return;
        }
        $isCommitted = !self::isInTransaction();
        self::doAll(self::$uncommitted);
        // (With `SET autocommit = 0`, any statement begins a transaction: that was one of the plugin's)
        if ($isCommitted && self::isInTransaction()) {
            Craft::$app->getDb()->pdo?->exec('COMMIT');
        }
    }

    /**
     * It can be in the middle of the site's work: none of it may break that
     *
     * @param array<\Closure> $waiting What's done isn't there any more
     */
    private static function doAll(array &$waiting): void
    {
        while ($waiting !== []) {
            try {
                array_shift($waiting)();
            } catch (\Throwable $e) {
                FailOpen::log('Telling that something changed', $e);
            }
        }
    }

    private static function listen(): void
    {
        $db = Craft::$app->getDb();
        if (self::$listeningTo === $db) {
            return;
        }
        self::$listeningTo = $db;
        $end = static fn() => self::end();
        // (No command begins or ends a transaction. What waits mustn't be part of one, which can be undone.)
        $db->on(Connection::EVENT_BEGIN_TRANSACTION, $end);
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $end);
        // Before the response is sent: whoever changed something looks at it next
        $isOver = static fn() => self::isOver();
        Craft::$app->on(Application::EVENT_AFTER_REQUEST, $isOver);
        // ... and for what's left after that, or by code that just exits
        register_shutdown_function($isOver);
        // After whatever else waits for this. (Still in a transaction? It's undone now, unless the site goes on.)
        register_shutdown_function(static fn() => register_shutdown_function(static function () use ($isOver): void {
            $isOver();
            self::doWhatWaited();
        }));
    }
}
