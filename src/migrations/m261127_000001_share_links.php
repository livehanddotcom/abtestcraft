<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;

/**
 * Client sharing (1.4.0): links that let people without control panel access
 * preview a test's versions or read its results.
 *
 * Self-contained on purpose (Install creates the same table for new installs):
 * a migration that calls into today's code can break upgrades from old
 * releases once that code changes.
 */
class m261127_000001_share_links extends Migration
{
    use AddsForeignKeys;

    private const TABLE = '{{%abtestcraft_share_links}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            $this->createTable(self::TABLE, [
                'id' => $this->primaryKey(),
                'testId' => $this->integer()->notNull(),
                'type' => $this->string(20)->notNull(),
                'token' => $this->string(64)->notNull(),
                'label' => $this->string(255)->null(),
                'expiresAt' => $this->dateTime()->null(),
                'lastUsedAt' => $this->dateTime()->null(),
                'createdById' => $this->integer()->null(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }
        $this->createIndexIfMissing(self::TABLE, ['token'], true);
        $this->createIndexIfMissing(self::TABLE, ['testId']);
        $this->addForeignKeyIfMissing(self::TABLE, ['testId'], '{{%abtestcraft_tests}}', 'CASCADE');
        $this->addForeignKeyIfMissing(self::TABLE, ['createdById'], '{{%users}}', 'SET NULL');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);

        return true;
    }
}
