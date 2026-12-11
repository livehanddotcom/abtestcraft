<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;
use craft\helpers\Db;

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
        if ($this->db->tableExists(self::TABLE) && !Db::findIndex(self::TABLE, self::COLUMNS, false, $this->db)) {
            $this->createIndex(null, self::TABLE, self::COLUMNS);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261210_000001_orders_revenue_index cannot be reverted.\n";
        return false;
    }
}
