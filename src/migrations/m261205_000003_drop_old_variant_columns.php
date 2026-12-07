<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;

/**
 * Drops the tests table's old variant columns (1.9.0, planned in 1.8.0).
 *
 * Since 1.8.0 a test's variants live in `abtestcraft_variants`, and
 * `variantEntryId`, `variantDraftId` and `trafficSplit` only mirrored the
 * first one. Any test without a variant row (written straight to the
 * database) gets one from those columns first, as in m261205_000001, so
 * nothing is lost. Their foreign keys and indexes go too, found by column:
 * their names differ between MySQL and Postgres, and between fresh and
 * upgraded installs.
 *
 * Going back to 1.8.0 afterwards isn't supported (the columns aren't put
 * back with their values).
 *
 * Self-contained on purpose (Install no longer creates these columns).
 */
class m261205_000003_drop_old_variant_columns extends Migration
{
    private const TESTS = '{{%abtestcraft_tests}}';
    private const VARIANTS = '{{%abtestcraft_variants}}';
    private const COLUMNS = ['variantEntryId', 'variantDraftId', 'trafficSplit'];

    public function safeUp(): bool
    {
        $existing = array_filter(self::COLUMNS, fn(string $column) => $this->db->columnExists(self::TESTS, $column));
        if ($existing === []) {
            return true;
        }

        // Only with every column still there: a run that stopped partway (MySQL can't roll back
        // dropped columns) had already added the variants before dropping any
        if (count($existing) === count(self::COLUMNS)) {
            $this->addMissingVariants();
        }

        foreach (self::COLUMNS as $column) {
            if (!$this->db->columnExists(self::TESTS, $column)) {
                continue;
            }
            $this->dropForeignKeyIfExists(self::TESTS, [$column]);
            $this->dropIndexIfExists(self::TESTS, [$column]);
            $this->dropColumn(self::TESTS, $column);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261205_000003_drop_old_variant_columns cannot be reverted.\n";

        return false;
    }

    /**
     * Tests with no variant row get their first variant from the old columns
     */
    private function addMissingVariants(): void
    {
        if (!$this->db->tableExists(self::VARIANTS)) {
            return;
        }

        $rows = (new Query())
            ->select(['t.id', 't.variantType', 't.variantEntryId', 't.variantDraftId', 't.trafficSplit'])
            ->from(['t' => self::TESTS])
            ->leftJoin(['v' => self::VARIANTS], '[[v.testId]] = [[t.id]]')
            ->where(['v.id' => null])
            ->all($this->db);
        $now = Db::prepareDateForDb(new DateTime());
        foreach ($rows as $row) {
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
    }
}
