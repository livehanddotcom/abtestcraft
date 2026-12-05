<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;

/**
 * Several variants per test (1.8.0).
 *
 * - `abtestcraft_variants`: one row per variant, with its entry or draft, its
 *   share of the traffic, and whether the safety guardrail switched it off.
 *   Each existing test gets one row from its `variantEntryId`,
 *   `variantDraftId` and `trafficSplit`, with the key "variant" its stats and
 *   cookies already use. Those columns stay, kept in step with the first
 *   variant, for one release.
 * - The variant entry's foreign key on `abtestcraft_tests` (and on the new
 *   table) sets null instead of cascading: deleting a variant entry for good
 *   used to delete the whole test and its results.
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261205_000001_variants extends Migration
{
    private const TESTS = '{{%abtestcraft_tests}}';
    private const VARIANTS = '{{%abtestcraft_variants}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::VARIANTS)) {
            $this->createTable(self::VARIANTS, [
                'id' => $this->primaryKey(),
                'testId' => $this->integer()->notNull(),
                'key' => $this->string(20)->notNull(),
                'sortOrder' => $this->smallInteger()->notNull()->defaultValue(0),
                'entryId' => $this->integer()->null(),
                'draftId' => $this->integer()->null(),
                'trafficShare' => $this->integer()->notNull()->defaultValue(50),
                'disabledAt' => $this->dateTime()->null(),
                'disabledReason' => $this->text()->null(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, self::VARIANTS, ['testId', 'key'], true);
            $this->createIndex(null, self::VARIANTS, ['entryId']);
            $this->createIndex(null, self::VARIANTS, ['draftId']);
            $this->addForeignKey(null, self::VARIANTS, ['testId'], self::TESTS, ['id'], 'CASCADE', 'CASCADE');
            $this->addForeignKey(null, self::VARIANTS, ['entryId'], '{{%elements}}', ['id'], 'SET NULL', 'CASCADE');
            $this->addForeignKey(null, self::VARIANTS, ['draftId'], '{{%drafts}}', ['id'], 'SET NULL', 'CASCADE');
        }

        // One variant per existing test
        $existing = (new Query())->select(['testId'])->from(self::VARIANTS)->column();
        $rows = (new Query())
            ->select(['id', 'variantType', 'variantEntryId', 'variantDraftId', 'trafficSplit'])
            ->from(self::TESTS)
            ->all();
        $now = Db::prepareDateForDb(new DateTime());
        foreach ($rows as $row) {
            if (in_array($row['id'], $existing)) {
                continue;
            }
            $isDraft = $row['variantType'] === 'draft';
            $this->insert(self::VARIANTS, [
                'testId' => (int) $row['id'],
                'key' => 'variant',
                'sortOrder' => 0,
                'entryId' => $isDraft || $row['variantEntryId'] === null ? null : (int) $row['variantEntryId'],
                'draftId' => $isDraft && $row['variantDraftId'] !== null ? (int) $row['variantDraftId'] : null,
                'trafficShare' => (int) $row['trafficSplit'],
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        }

        // Deleting a variant entry no longer deletes the test
        $this->dropForeignKeyIfExists(self::TESTS, ['variantEntryId']);
        $this->addForeignKey(null, self::TESTS, ['variantEntryId'], '{{%elements}}', ['id'], 'SET NULL', 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::VARIANTS);
        $this->dropForeignKeyIfExists(self::TESTS, ['variantEntryId']);
        $this->addForeignKey(null, self::TESTS, ['variantEntryId'], '{{%elements}}', ['id'], 'CASCADE', 'CASCADE');

        return true;
    }
}
