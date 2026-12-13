<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;

/**
 * Test history (1.4.0):
 *
 * - `pausedAt` and `pausedSeconds` on tests, so time spent paused doesn't count
 *   toward a test's days, minimum duration or time estimate
 * - an activity table: what happened to each test and when (started, paused,
 *   settings changed, its pages edited...), with notes
 *
 * Existing tests get the history their dates already tell (created, started,
 * paused by the guardrail, ended, trashed), marked as recorded before history
 * was kept, as who did it isn't known.
 *
 * Self-contained on purpose (Install creates the same for new installs): a
 * migration that calls into today's code can break upgrades from old releases
 * once that code changes.
 */
class m261127_000002_test_history extends Migration
{
    use AddsForeignKeys;

    private const TESTS = '{{%abtestcraft_tests}}';
    private const ACTIVITY = '{{%abtestcraft_activity}}';

    public function safeUp(): bool
    {
        if (!$this->db->columnExists(self::TESTS, 'pausedAt')) {
            $this->addColumn(self::TESTS, 'pausedAt', $this->dateTime()->null()->after('endedAt'));
        }
        if (!$this->db->columnExists(self::TESTS, 'pausedSeconds')) {
            $column = $this->integer()->notNull()->defaultValue(0)->after('pausedAt');
            $this->addColumn(self::TESTS, 'pausedSeconds', $column);
        }

        if (!$this->db->tableExists(self::ACTIVITY)) {
            $this->createTable(self::ACTIVITY, [
                'id' => $this->primaryKey(),
                'testId' => $this->integer()->notNull(),
                'type' => $this->string(30)->notNull(),
                'userId' => $this->integer()->null(),
                'data' => $this->json()->null(),
                'note' => $this->text()->null(),
                'noteUserId' => $this->integer()->null(),
                'noteUpdatedAt' => $this->dateTime()->null(),
                'eventAt' => $this->dateTime()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
        }
        $this->createIndexIfMissing(self::ACTIVITY, ['testId', 'eventAt']);
        $this->addForeignKeyIfMissing(self::ACTIVITY, ['testId'], self::TESTS, 'CASCADE');
        $this->addForeignKeyIfMissing(self::ACTIVITY, ['userId'], '{{%users}}', 'SET NULL');
        $this->addForeignKeyIfMissing(self::ACTIVITY, ['noteUserId'], '{{%users}}', 'SET NULL');
        if (!(new Query())->from(self::ACTIVITY)->exists($this->db)) {
            $this->backfill();
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::ACTIVITY);
        if ($this->db->columnExists(self::TESTS, 'pausedSeconds')) {
            $this->dropColumn(self::TESTS, 'pausedSeconds');
        }
        if ($this->db->columnExists(self::TESTS, 'pausedAt')) {
            $this->dropColumn(self::TESTS, 'pausedAt');
        }

        return true;
    }

    /**
     * History for existing tests, from the dates they already store
     */
    private function backfill(): void
    {
        $tests = (new Query())
            ->select([
                'id', 'status', 'winnerVariant', 'serveWinner', 'startedAt', 'endedAt',
                'guardrailTriggeredAt', 'guardrailMessage', 'dateCreated', 'dateUpdated', 'dateDeleted',
            ])
            ->from(self::TESTS)
            ->all($this->db);

        $now = Db::prepareDateForDb(new \DateTime());
        $rows = [];
        $add = function (array $test, string $type, mixed $at, array $data = []) use (&$rows, $now): void {
            if (!$at) {
                return;
            }
            $rows[] = [
                (int) $test['id'],
                $type,
                ['recordedBefore' => true] + $data,
                $at,
                $now,
                $now,
                StringHelper::UUID(),
            ];
        };

        foreach ($tests as $test) {
            $add($test, 'created', $test['dateCreated']);
            $add($test, 'started', $test['startedAt']);

            if ($test['status'] === 'paused') {
                // The pause time isn't stored: the last update is the best guess
                // (pausing updates it), and resuming counts the pause from there
                $pausedAt = $test['guardrailTriggeredAt'] ?: $test['dateUpdated'];
                $this->update(self::TESTS, ['pausedAt' => $pausedAt], ['id' => $test['id']], [], false);
                $add($test, 'paused', $pausedAt, $test['guardrailTriggeredAt']
                    ? ['by' => 'guardrail', 'message' => $test['guardrailMessage']]
                    : []);
            }

            // A running test in the trash isn't running: it comes back paused,
            // and its time in the trash counts as paused
            if ($test['status'] === 'running' && $test['dateDeleted']) {
                $this->update(self::TESTS, ['pausedAt' => $test['dateDeleted']], ['id' => $test['id']], [], false);
            }

            if ($test['status'] === 'completed') {
                $add($test, 'completed', $test['endedAt'], array_filter([
                    'winner' => $test['winnerVariant'],
                    'served' => (bool) $test['serveWinner'],
                    'by' => $test['guardrailTriggeredAt'] ? 'guardrail' : null,
                ], fn($value) => $value !== null && $value !== false));
            }

            $add($test, 'trashed', $test['dateDeleted']);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $this->batchInsert(
                self::ACTIVITY,
                ['testId', 'type', 'data', 'eventAt', 'dateCreated', 'dateUpdated', 'uid'],
                $chunk,
            );
        }
    }
}
