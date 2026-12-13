<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use Craft;
use craft\db\Migration;
use craft\helpers\Db;
use yii\db\Connection;

/**
 * An index for revenue (1.10.0): the results add up each buyer's orders by
 * test, version and visitor. Without it, a test with 400,000 orders took
 * 2.7 s and the tests list 5.5 s with a million (R10); with it, 0.4 s and 0.9 s.
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261210_000001_orders_revenue_index extends Migration
{
    private const TABLE = '{{%abtestcraft_orders}}';
    private const COLUMNS = ['testId', 'excluded', 'variant', 'visitorId', 'currency', 'amountNet', 'refundedNet'];

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return true;
        }
        $existing = Db::findIndex(self::TABLE, self::COLUMNS, false, $this->db);
        if ($existing !== null && !self::isInvalid($this->db, $existing)) {
            return true;
        }
        $transaction = $this->db->getTransaction();
        if (!$this->db->getIsPgsql() || $transaction === null || $transaction->level <= 1) {
            // MySQL builds an index without blocking writes. On Postgres in this migration's own transaction
            // (`craft up`), the build holds writes to the table for its few seconds, and then it's committed.
            // Building it concurrently there would wait for every older transaction in the database, a backup
            // or a long report included, with the site showing Craft's update page meanwhile (R16-U2).
            if ($existing !== null) {
                // Left INVALID by a build that failed: Postgres never uses it but still updates it (R16-U1)
                $this->dropIndex($existing, self::TABLE);
            }
            $this->createIndex(null, self::TABLE, self::COLUMNS);
            return true;
        }

        // Inside an update that runs every migration in one transaction (Craft's web updater), building it there
        // blocks writes to the table until the whole update commits, and an order completed meanwhile wasn't
        // recorded (R15-F3). Built without blocking once that transaction is done. If that fails, the index it
        // leaves is removed, so results are only slower (logged).
        $db = $this->db;
        $build = null;
        $build = static function () use ($db, &$build): void {
            if ($db->getTransaction() !== null) {
                return;
            }
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $build);
            $name = $db->quoteTableName($db->getSchema()->getRawTableName('{{%idx_abtestcraft_orders_revenue}}'));
            try {
                $existing = Db::findIndex(self::TABLE, self::COLUMNS, false, $db);
                if ($existing !== null && !self::isInvalid($db, $existing)) {
                    return;
                }
                if ($existing !== null) {
                    $db->createCommand('DROP INDEX CONCURRENTLY IF EXISTS ' . $db->quoteTableName($existing))
                        ->execute();
                }
                $db->createCommand(sprintf(
                    'CREATE INDEX CONCURRENTLY %s ON %s (%s)',
                    $name,
                    $db->quoteTableName($db->getSchema()->getRawTableName(self::TABLE)),
                    implode(', ', array_map([$db, 'quoteColumnName'], self::COLUMNS)),
                ))->execute();
            } catch (\Throwable $e) {
                Craft::warning(
                    'ABTestCraft: the revenue index on abtestcraft_orders couldn\'t be built: ' . $e->getMessage(),
                    __METHOD__
                );
                try {
                    $db->createCommand('DROP INDEX CONCURRENTLY IF EXISTS ' . $name)->execute();
                } catch (\Throwable) {
                    // Left for the next update to rebuild
                }
            }
        };
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $build);

        return true;
    }

    /**
     * Postgres keeps an index a failed CREATE INDEX CONCURRENTLY leaves, marked invalid
     */
    private static function isInvalid(Connection $db, string $index): bool
    {
        if (!$db->getIsPgsql()) {
            return false;
        }

        return (int) $db->createCommand(
            'SELECT CASE WHEN indisvalid THEN 0 ELSE 1 END FROM pg_index WHERE indexrelid = CAST(:index AS regclass)',
            [':index' => $db->quoteTableName($index)]
        )->queryScalar() === 1;
    }

    public function safeDown(): bool
    {
        echo "m261210_000001_orders_revenue_index cannot be reverted.\n";
        return false;
    }
}
