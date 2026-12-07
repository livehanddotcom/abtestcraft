<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;

/**
 * The email list (1.9.0): who gets ABTestCraft emails besides the addresses in
 * the plugin's settings. Kept in the database, not project config, so it can
 * be changed on a live site where admin changes are off.
 *
 * - An address typed on the Emails page (`email`), or a user who clicked
 *   "Email me" (`userId`, emailed at their current address; removed with the user)
 * - `token`: for the "stop getting these emails" link in each email
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261207_000001_email_recipients extends Migration
{
    private const TABLE = '{{%abtestcraft_recipients}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            $this->createTable(self::TABLE, [
                'id' => $this->primaryKey(),
                'email' => $this->string(255)->null(),
                'userId' => $this->integer()->null(),
                'token' => $this->string(64)->notNull(),
                'addedById' => $this->integer()->null(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, self::TABLE, ['email'], true);
            $this->createIndex(null, self::TABLE, ['userId'], true);
            $this->createIndex(null, self::TABLE, ['token'], true);
            $this->addForeignKey(null, self::TABLE, ['userId'], '{{%users}}', ['id'], 'CASCADE', 'CASCADE');
            $this->addForeignKey(null, self::TABLE, ['addedById'], '{{%users}}', ['id'], 'SET NULL', 'CASCADE');
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);

        return true;
    }
}
