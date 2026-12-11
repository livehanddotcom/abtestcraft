<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;

/**
 * Adds abtestcraft_visitor_goals: one row per counted conversion slot, so
 * conversion de-duplication is atomic and works per goal type.
 *
 * Before this, "one conversion per goal type" was checked against the single
 * visitor row, whose conversionType is overwritten on each conversion, so a
 * visitor alternating goal types (phone, email, phone...) was counted again
 * and again. Existing conversions are backfilled so already-converted
 * visitors stay de-duplicated.
 */
class m261125_000002_add_visitor_goals_table extends Migration
{
    private const TABLE = '{{%abtestcraft_visitor_goals}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            $this->createTable(self::TABLE, [
                'id' => $this->primaryKey(),
                'testId' => $this->integer()->notNull(),
                'visitorId' => $this->string(36)->notNull(),
                'goalType' => $this->string(50)->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, self::TABLE, ['testId', 'visitorId', 'goalType'], true);
            $this->addForeignKey(
                null,
                self::TABLE,
                ['testId'],
                '{{%abtestcraft_tests}}',
                ['id'],
                'CASCADE',
                'CASCADE'
            );
        }

        // Backfill from converted visitors: their last goal type, plus the
        // '*' slot used by first-conversion-only mode
        $now = Db::prepareDateForDb(new DateTime());
        $query = (new Query())
            ->select(['id', 'testId', 'visitorId', 'conversionType'])
            ->from('{{%abtestcraft_visitors}}')
            ->where(['not', ['dateConverted' => null]])
            ->orderBy(['id' => SORT_ASC])
            ->limit(500);

        // A page at a time by ID, so memory stays flat however many visitors converted: Yii's batch() reads the
        // whole result into memory on MySQL (R10: the per-visitor stats migration ran out of memory that way)
        $lastId = 0;
        while (($rows = (clone $query)->andWhere(['>', 'id', $lastId])->all($this->db)) !== []) {
            $lastId = (int) end($rows)['id'];
            // Rows a run that stopped partway already added (MySQL commits the new table straight away, so
            // its rows stay): skipped, or the unique index stops every rerun (R13-F3)
            $existing = [];
            $done = (new Query())
                ->select(['testId', 'visitorId', 'goalType'])
                ->from(self::TABLE)
                ->where(['visitorId' => array_column($rows, 'visitorId')])
                ->all($this->db);
            foreach ($done as $slot) {
                $existing[$slot['testId'] . '|' . $slot['visitorId'] . '|' . $slot['goalType']] = true;
            }
            $insert = [];
            foreach ($rows as $row) {
                foreach (array_filter([$row['conversionType'], '*']) as $goalType) {
                    $key = $row['testId'] . '|' . $row['visitorId'] . '|' . $goalType;
                    if (isset($existing[$key])) {
                        continue;
                    }
                    $existing[$key] = true;
                    $insert[] = [
                        (int) $row['testId'],
                        $row['visitorId'],
                        $goalType,
                        $now,
                        $now,
                        StringHelper::UUID(),
                    ];
                }
            }
            if ($insert) {
                $columns = ['testId', 'visitorId', 'goalType', 'dateCreated', 'dateUpdated', 'uid'];
                $this->batchInsert(self::TABLE, $columns, $insert);
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);
        return true;
    }
}
