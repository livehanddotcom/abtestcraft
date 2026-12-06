<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;

/**
 * Commerce revenue goals (1.9.0).
 *
 * - `abtestcraft_orders`: one row per order counted in a test, with its value
 *   both ways ("products after discounts" and "order total"), refunds, whether
 *   it's excluded by its status, whether it's the order that made the visitor
 *   a buyer, and the visitor's groups. No foreign key to Commerce's tables:
 *   Commerce is optional, and the rows outlive their orders (the order ID is
 *   cleared when the test ends or the order is deleted).
 * - `abtestcraft_carts`: which test visitor a cart belongs to, so an order
 *   completed without the visitor's cookies (a payment provider's webhook)
 *   is still linked. Deleted when the order completes, and after 90 days.
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261205_000002_commerce_orders extends Migration
{
    private const ORDERS = '{{%abtestcraft_orders}}';
    private const CARTS = '{{%abtestcraft_carts}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::ORDERS)) {
            $this->createTable(self::ORDERS, [
                'id' => $this->primaryKey(),
                'testId' => $this->integer()->notNull(),
                'orderId' => $this->integer()->null(),
                'visitorId' => $this->string(36)->notNull(),
                'variant' => $this->string(20)->notNull(),
                'currency' => $this->string(3)->notNull(),
                'dateOrdered' => $this->dateTime()->notNull(),
                'amountNet' => $this->decimal(14, 4)->notNull()->defaultValue(0),
                'amountTotal' => $this->decimal(14, 4)->notNull()->defaultValue(0),
                'refundedNet' => $this->decimal(14, 4)->notNull()->defaultValue(0),
                'refundedTotal' => $this->decimal(14, 4)->notNull()->defaultValue(0),
                'excluded' => $this->boolean()->notNull()->defaultValue(false),
                'countsAsPurchase' => $this->boolean()->notNull()->defaultValue(false),
                'device' => $this->string(10)->null(),
                'visitorType' => $this->string(10)->null(),
                'utmCampaign' => $this->string(100)->null(),
                'utmSource' => $this->string(100)->null(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, self::ORDERS, ['testId', 'orderId'], true);
            $this->createIndex(null, self::ORDERS, ['testId', 'visitorId']);
            $this->createIndex(null, self::ORDERS, ['orderId']);
            $tests = '{{%abtestcraft_tests}}';
            $this->addForeignKey(null, self::ORDERS, ['testId'], $tests, ['id'], 'CASCADE', 'CASCADE');
        }

        if (!$this->db->tableExists(self::CARTS)) {
            $this->createTable(self::CARTS, [
                'id' => $this->primaryKey(),
                'orderId' => $this->integer()->notNull(),
                'visitorId' => $this->string(36)->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, self::CARTS, ['orderId'], true);
            $this->createIndex(null, self::CARTS, ['visitorId']);
            $this->createIndex(null, self::CARTS, ['dateUpdated']);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::ORDERS);
        $this->dropTableIfExists(self::CARTS);

        return true;
    }
}
