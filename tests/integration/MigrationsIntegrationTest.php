<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\migrations\m261125_000002_add_visitor_goals_table;
use livehand\abtestcraft\migrations\m261210_000001_orders_revenue_index;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;

/**
 * Migrations that can run again after stopping partway. Each test runs in a
 * transaction that's rolled back, so the site's data is left as it was.
 */
class MigrationsIntegrationTest extends Unit
{
    /**
     * R13-F3: on MySQL the visitor-goals table is committed as soon as it's
     * created, so a backfill that stopped partway leaves rows behind. The
     * rerun skips them instead of failing on the unique index every time.
     */
    public function testTheVisitorGoalsBackfillCanRunAgain(): void
    {
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        try {
            $entryId = (int) (new Query())->select(['id'])->from('{{%entries}}')->scalar();
            $this->assertGreaterThan(0, $entryId, 'Needs an entry');
            $test = new TestRecord();
            $test->siteId = Craft::$app->getSites()->getPrimarySite()->id;
            $test->name = 'Migration rerun';
            $test->handle = 'migrationRerun' . StringHelper::randomString(6);
            $test->status = Test::STATUS_RUNNING;
            $test->controlEntryId = $entryId;
            $test->goalType = Goal::TYPE_PHONE;
            $test->save(false);

            $visitorId = StringHelper::UUID();
            $now = Db::prepareDateForDb(new \DateTime());
            Db::insert('{{%abtestcraft_visitors}}', [
                'testId' => $test->id, 'visitorId' => $visitorId, 'variant' => Test::VARIANT_VARIANT,
                'converted' => true, 'conversionType' => Goal::TYPE_PHONE, 'dateConverted' => $now,
            ]);
            // What the run that stopped had already added
            Db::insert('{{%abtestcraft_visitor_goals}}', [
                'testId' => $test->id, 'visitorId' => $visitorId, 'goalType' => Goal::TYPE_PHONE,
            ]);

            $migration = new m261125_000002_add_visitor_goals_table(['db' => $db]);
            $migration->compact = true;
            $this->assertTrue($migration->safeUp());

            $slots = (new Query())->select(['goalType'])->from('{{%abtestcraft_visitor_goals}}')
                ->where(['testId' => $test->id, 'visitorId' => $visitorId])->orderBy(['goalType' => SORT_ASC])->column();
            $this->assertSame(['*', Goal::TYPE_PHONE], $slots);
        } finally {
            $transaction->rollBack();
        }
    }

    /**
     * R15-F3: on Postgres the revenue index was built in the update's transaction, which blocked writes to the
     * orders table until the whole update committed: an order completed meanwhile wasn't recorded. It's now built
     * without blocking, once that transaction is done.
     */
    public function testTheRevenueIndexIsBuiltAfterTheUpdatesTransaction(): void
    {
        $db = Craft::$app->getDb();
        $table = '{{%abtestcraft_orders}}';
        $columns = ['testId', 'excluded', 'variant', 'visitorId', 'currency', 'amountNet', 'refundedNet'];
        $existing = Db::findIndex($table, $columns, false, $db);
        $this->assertNotNull($existing, 'Installed with the index');
        $db->createCommand()->dropIndex($existing, $table)->execute();

        $transaction = $db->beginTransaction();
        try {
            $migration = new m261210_000001_orders_revenue_index(['db' => $db]);
            $migration->compact = true;
            $this->assertTrue($migration->safeUp());
            if ($db->getIsPgsql()) {
                $this->assertNull(Db::findIndex($table, $columns, false, $db), 'Not in the update\'s transaction');
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $e;
        } finally {
            if (!Db::findIndex($table, $columns, false, $db)) {
                $db->createCommand()->createIndex($db->getIndexName(), $table, $columns)->execute();
                $this->fail('The index wasn\'t built');
            }
        }

        if ($db->getIsPgsql()) {
            $valid = (new Query())->select(['i.indisvalid'])->from(['i' => 'pg_index'])
                ->innerJoin(['c' => 'pg_class'], '[[c.oid]] = [[i.indexrelid]]')
                ->where(['c.relname' => Db::findIndex($table, $columns, false, $db)])->scalar();
            $this->assertTrue((bool) $valid, 'A valid index');
            // Built once: a later commit doesn't build it again
            $db->createCommand()->dropIndex(Db::findIndex($table, $columns, false, $db), $table)->execute();
            $db->transaction(fn() => null);
            $this->assertNull(Db::findIndex($table, $columns, false, $db));
            $db->createCommand()->createIndex($db->getIndexName(), $table, $columns)->execute();
        }
    }
}
