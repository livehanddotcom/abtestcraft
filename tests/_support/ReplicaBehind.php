<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use yii\db\Connection;

/** A database with a read replica (Craft's `replicas` setting), which gets everything a moment later */
trait ReplicaBehind
{
    /** Do something while the replica stays as it was when that began */
    private function whileTheReplicaIsBehind(\Closure $do): void
    {
        $db = Craft::$app->getDb();
        $swap = static fn(array $values) => \Closure::bind(function () use ($values): array {
            $were = [];
            foreach ($values as $name => $value) {
                [$were[$name], $this->$name] = [$this->$name, $value];
            }

            return $were;
        }, $db, Connection::class)();
        // (Yii reads from the primary during a transaction. Some tests keep all they do in one, and a request doesn't.)
        $were = $swap([
            'slaves' => [['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password]],
            '_slave' => false,
            '_transaction' => null,
        ]);
        $replica = null;
        try {
            $replica = $db->getSlave(false);
            self::assertNotNull($replica);
            foreach ($db->getIsPgsql() ? ['BEGIN ISOLATION LEVEL REPEATABLE READ'] : [
                'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'START TRANSACTION WITH CONSISTENT SNAPSHOT',
            ] as $statement) {
                $replica->pdo->exec($statement);
            }
            // (Postgres notes how things are with the first question)
            $replica->pdo->query('SELECT 1')->fetchAll();
            $do();
        } finally {
            $swap($were);
            $replica?->close();
        }
    }
}
