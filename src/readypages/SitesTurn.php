<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use yii\base\Application;
use yii\db\Connection;

/**
 * MySQL has a new row's ID for whoever added it until the next statement, and after one of the plugin's the site would
 * be told 0. So as long as the ID is there to be asked for, what the plugin has to say to the database waits: until the
 * site sends another statement, or is done.
 */
final class SitesTurn
{
    /** @var \Closure[] What waits until it's over */
    private static array $waiting = [];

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
        if (self::$listeningTo !== $db) {
            self::$listeningTo = $db;
            $end = static fn() => self::end();
            // (No command begins or ends a transaction. What waits mustn't be part of one, which can be undone.)
            $db->on(Connection::EVENT_BEGIN_TRANSACTION, $end);
            $db->on(Connection::EVENT_COMMIT_TRANSACTION, $end);
            // Before the response is sent: whoever changed something looks at it next
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, $end);
            // ... and for what's left after that, or by code that just exits
            register_shutdown_function($end);
        }
    }

    /**
     * The site goes on, or is done (also with a queue job: ReadyPagesService::listenToChanges())
     *
     * @param Connection|null $db Where it's about to send a statement. (A new row's ID is there on its own connection.)
     */
    public static function end(?Connection $db = null): void
    {
        if (self::$waiting === [] || ($db !== null && $db !== Craft::$app->getDb())) {
            return;
        }
        while (self::$waiting !== []) {
            array_shift(self::$waiting)();
        }
    }
}
