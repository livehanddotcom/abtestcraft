<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;

/**
 * The email list (1.9.0): who gets ABTestCraft emails besides the addresses in
 * the plugin's settings. Kept in the database, not project config, so it can
 * be changed on a live site where admin changes are off.
 *
 * - An address typed on the Emails page (`email`), or a user who clicked
 *   "Email me" (`userId`, emailed at their current address; removed with the user)
 * - `token`: for the "stop getting these emails" link in each email
 *
 * The weekly summary's switch moves to the Emails page (state
 * `emailWeeklySummary`): a site that had Send Weekly Summary on keeps it on.
 * Copied now, because saving the plugin's settings page afterwards drops the
 * old setting from project config (Craft keeps only the fields the form posts).
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261207_000001_email_recipients extends Migration
{
    private const TABLE = '{{%abtestcraft_recipients}}';
    private const STATE = '{{%abtestcraft_state}}';
    private const WEEKLY_KEY = 'emailWeeklySummary';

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

        $this->keepWeeklySummary();

        return true;
    }

    private function keepWeeklySummary(): void
    {
        $plugin = Craft::$app->getPlugins()->getPlugin('abtestcraft');
        $settings = $plugin?->getSettings();
        if (!$settings || empty($settings->sendWeeklySummary) || !$this->db->tableExists(self::STATE)) {
            return;
        }
        $exists = (new Query())->from(self::STATE)->where(['key' => self::WEEKLY_KEY])->exists($this->db);
        if (!$exists) {
            $now = Db::prepareDateForDb(new DateTime());
            $this->insert(self::STATE, [
                'key' => self::WEEKLY_KEY,
                'value' => '1',
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        }
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);

        return true;
    }
}
