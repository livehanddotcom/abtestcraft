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
        if (!$this->db->tableExists(self::TABLE) || Db::findIndex(self::TABLE, self::COLUMNS, false, $this->db)) {
            return true;
        }
        if (!$this->db->getIsPgsql() || $this->db->getTransaction() === null) {
            // MySQL builds an index without blocking writes
            $this->createIndex(null, self::TABLE, self::COLUMNS);
            return true;
        }

        // On Postgres, building it in the update's transaction blocks writes to the table until the whole update
        // commits, and an order completed meanwhile wasn't recorded (R15-F3). Built without blocking once the
        // update's transaction is done. If that fails, results are only slower (logged).
        $db = $this->db;
        $build = null;
        $build = static function () use ($db, &$build): void {
            if ($db->getTransaction() !== null) {
                return;
            }
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $build);
            try {
                if (!Db::findIndex(self::TABLE, self::COLUMNS, false, $db)) {
                    $db->createCommand(sprintf(
                        'CREATE INDEX CONCURRENTLY IF NOT EXISTS %s ON %s (%s)',
                        $db->quoteTableName($db->getSchema()->getRawTableName('{{%idx_abtestcraft_orders_revenue}}')),
                        $db->quoteTableName($db->getSchema()->getRawTableName(self::TABLE)),
                        implode(', ', array_map([$db, 'quoteColumnName'], self::COLUMNS)),
                    ))->execute();
                }
            } catch (\Throwable $e) {
                Craft::warning(
                    'ABTestCraft: the revenue index on abtestcraft_orders couldn\'t be built: ' . $e->getMessage(),
                    __METHOD__
                );
            }
        };
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $build);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261210_000001_orders_revenue_index cannot be reverted.\n";
        return false;
    }
}
