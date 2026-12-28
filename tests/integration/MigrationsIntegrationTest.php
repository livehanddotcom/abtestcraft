<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\migrations\m261125_000002_add_visitor_goals_table;
use livehand\abtestcraft\migrations\m261127_000001_share_links;
use livehand\abtestcraft\migrations\m261210_000001_orders_revenue_index;
use livehand\abtestcraft\migrations\m261228_000001_ready_pages;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;

/**
 * Migrations that can run again after stopping partway. Each test runs in a
 * transaction that's rolled back, so the site's data is left as it was.
 */
class MigrationsIntegrationTest extends Unit
{
    private const REVENUE_TABLE = '{{%abtestcraft_orders}}';
    private const REVENUE_COLUMNS = ['testId', 'excluded', 'variant', 'visitorId', 'currency', 'amountNet', 'refundedNet'];
    private const VISITORS_TABLE = '{{%abtestcraft_visitors}}';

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
     * R20-P3: MySQL keeps each step of an update as it's made. One killed after creating a table, and run again,
     * counted as done with that table's indexes and foreign keys missing.
     */
    public function testAnUpdateThatWasKilledIsFinishedWhenRunAgain(): void
    {
        $db = Craft::$app->getDb();
        $table = '{{%abtestcraft_share_links}}';
        $unique = fn() => Db::findIndex($table, ['token'], true, $db);
        $keys = fn() => array_map(fn(string $column) => Db::findForeignKey($table, [$column], $db) !== null, ['testId', 'createdById']);
        $this->assertNotNull($unique());

        $migration = new m261127_000001_share_links(['db' => $db]);
        $migration->compact = true;
        try {
            foreach (['testId', 'createdById'] as $column) {
                $db->createCommand()->dropForeignKey(Db::findForeignKey($table, [$column], $db), $table)->execute();
            }
            $db->createCommand()->dropIndex($unique(), $table)->execute();
            $db->getSchema()->refresh();
            $this->assertSame([null, [false, false]], [$unique(), $keys()]);
        } finally {
            $this->assertTrue($migration->safeUp());
            $db->getSchema()->refresh();
        }
        $this->assertSame([true, [true, true]], [$unique() !== null, $keys()]);

        // Nothing is made twice
        $count = fn(): int => count($db->getSchema()->findIndexes($table));
        $before = $count();
        $this->assertTrue($migration->safeUp());
        $db->getSchema()->refresh();
        $this->assertSame($before, $count());
    }

    /**
     * Two indexes nothing used were written with every new visitor. MySQL needs one for the foreign key on testId: the
     * one with the visitor's ID too does.
     */
    public function testTheVisitorIndexesNothingUsesAreDropped(): void
    {
        $this->assertSame([false, false, true, true], $this->visitorIndexes(), 'New installs don\'t have them');
        $this->addUnusedVisitorIndexes();
        $this->assertSame([true, true, true, true], $this->visitorIndexes());

        foreach (['An update', 'Run again'] as $run) {
            $this->runReadyPagesMigration();
            $this->assertSame([false, false, true, true], $this->visitorIndexes(), $run);
        }
    }

    /**
     * Something else has the table (a backup, a long report): the update doesn't wait for it, and the indexes stay
     */
    public function testAnUpdateDoesntWaitToDropThem(): void
    {
        $db = Craft::$app->getDb();
        $this->addUnusedVisitorIndexes();
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->exec('START TRANSACTION');
        $other->query('SELECT count(*) FROM ' . $db->quoteTableName($db->getSchema()->getRawTableName(self::VISITORS_TABLE)))
            ->fetchAll();
        try {
            $start = microtime(true);
            $this->runReadyPagesMigration();
            $this->assertLessThan(10, microtime(true) - $start);
            $this->assertSame([true, true, true, true], $this->visitorIndexes());
            $this->assertGreaterThan(0, (new Query())->from('{{%users}}')->count(), 'The connection still works');
        } finally {
            $other->exec('COMMIT');
            $this->runReadyPagesMigration();
        }
        $this->assertSame([false, false, true, true], $this->visitorIndexes());
    }

    /**
     * 1.11 kept copies of tested pages in Blitz's cache, each under an address of its own. Nobody asks for them now.
     *
     * @group needs-blitz
     */
    public function testOldCopiesOfTestedPagesGoFromBlitz(): void
    {
        $blitzClass = 'putyourlightson\\blitz\\Blitz';
        if (!class_exists($blitzClass) || !Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            $this->markTestSkipped('Needs Blitz');
        }
        $blitz = $blitzClass::$plugin;
        $db = Craft::$app->getDb();
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        // The page itself, its two copies, and a page of the site's own that's named a bit like one
        $isCopy = [
            'abtc-old' => false,
            'abtc-old/__abtestcraft-12-c0ffee' => true,
            'abtc-old/__abtestcraft-12-c0ffee?page=2' => true,
            'abtc-old/about-__abtestcraft-' => false,
        ];
        $pages = [];
        foreach (array_keys($isCopy) as $uri) {
            $pages[$uri] = new \putyourlightson\blitz\models\SiteUriModel(['siteId' => $siteId, 'uri' => $uri]);
            $blitz->cacheStorage->save("<html>{$uri}</html>", $pages[$uri]);
            // (Newer versions of Blitz have a hash of the address too)
            $hash = $db->columnExists('{{%blitz_caches}}', 'uriHash') ? ['uriHash' => md5($uri)] : [];
            Db::insert('{{%blitz_caches}}', ['siteId' => $siteId, 'uri' => $uri] + $hash, $db);
            $id = (new Query())->select(['id'])->from('{{%blitz_caches}}')->where(['siteId' => $siteId, 'uri' => $uri])->scalar();
            Db::insert('{{%blitz_cachetags}}', ['cacheId' => $id, 'tag' => 'abtc-versions'], $db);
        }
        $kept = fn(): array => array_map(fn($page): array => [
            (string) $blitz->cacheStorage->get($page) !== '',
            (new Query())->from('{{%blitz_caches}}')->where(['siteId' => $siteId, 'uri' => $page->uri])->exists(),
        ], $pages);
        try {
            $this->assertSame(array_fill_keys(array_keys($isCopy), [true, true]), $kept());
            $this->runReadyPagesMigration();
            $this->assertSame(array_map(fn(bool $copy): array => [!$copy, !$copy], $isCopy), $kept());
        } finally {
            $blitz->clearCache->clearUris(array_values($pages));
            $blitz->flushCache->flushUris(array_values($pages));
        }
    }

    private function runReadyPagesMigration(): void
    {
        $migration = new m261228_000001_ready_pages(['db' => Craft::$app->getDb()]);
        $migration->compact = true;
        $this->assertNotFalse($migration->up(true));
    }

    private function addUnusedVisitorIndexes(): void
    {
        $db = Craft::$app->getDb();
        foreach (['testId', 'converted'] as $column) {
            $db->createCommand()->createIndex($db->getIndexName(), self::VISITORS_TABLE, [$column])->execute();
        }
    }

    /** @return bool[] Whether the visitors table has those by test, by converted, by both IDs and by visitor */
    private function visitorIndexes(): array
    {
        $has = fn(array $columns, bool $isUnique = false): bool
            => Db::findIndex(self::VISITORS_TABLE, $columns, $isUnique, Craft::$app->getDb()) !== null;

        return [$has(['testId']), $has(['converted']), $has(['testId', 'visitorId'], true), $has(['visitorId'])];
    }

    /**
     * R15-F3: on Postgres the revenue index was built in the update's transaction, which blocked writes to the
     * orders table until the whole update committed: an order completed meanwhile wasn't recorded. It's now built
     * without blocking, once that transaction is done. (Craft's web updater runs every migration in one
     * transaction, around each migration's own.)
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
            $own = $db->beginTransaction();
            $migration = new m261210_000001_orders_revenue_index(['db' => $db]);
            $migration->compact = true;
            $this->assertTrue($migration->safeUp());
            $own->commit();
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

    /**
     * R16-U1: a build that failed (a statement timeout, a cancelled query) leaves Postgres an INVALID index, which
     * it never uses but still updates on every order. It counted as built, so nothing rebuilt it.
     */
    public function testAnInvalidRevenueIndexIsRebuilt(): void
    {
        $db = Craft::$app->getDb();
        $name = Db::findIndex(self::REVENUE_TABLE, self::REVENUE_COLUMNS, false, $db);
        $this->assertNotNull($name, 'Installed with the index');
        if ($db->getIsPgsql()) {
            // What a failed CREATE INDEX CONCURRENTLY leaves
            $db->createCommand(
                'UPDATE pg_index SET indisvalid = false WHERE indexrelid = CAST(:n AS regclass)',
                [':n' => $db->quoteTableName($name)]
            )->execute();
            $this->assertFalse($this->revenueIndexIsValid());
        }

        $this->runRevenueIndexMigration();

        $this->assertTrue($this->revenueIndexIsValid(), 'Rebuilt');
    }

    /**
     * R16-U2: with `craft up` the index was built concurrently after the migration's commit, which waits for every
     * older transaction in the database (a backup, a long report) with the site showing Craft's update page. In
     * the migration's own transaction it's built at once.
     */
    public function testAnOpenTransactionElsewhereDoesntHoldUpTheRevenueIndex(): void
    {
        $db = Craft::$app->getDb();
        $db->createCommand()->dropIndex(
            Db::findIndex(self::REVENUE_TABLE, self::REVENUE_COLUMNS, false, $db),
            self::REVENUE_TABLE
        )->execute();

        // A backup's snapshot, on a table the plugin doesn't use
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->exec($db->getIsPgsql() ? 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY' : 'START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $other->query('SELECT count(*) FROM ' . $db->quoteTableName($db->getSchema()->getRawTableName('{{%users}}')))
            ->fetchAll();
        try {
            if ($db->getIsPgsql()) {
                $db->createCommand('SET statement_timeout = 3000')->execute();
            }
            $start = microtime(true);
            $this->runRevenueIndexMigration();
            $took = microtime(true) - $start;
        } finally {
            $other->exec('COMMIT');
            if ($db->getIsPgsql()) {
                $db->createCommand('SET statement_timeout = 0')->execute();
            }
            if (!Db::findIndex(self::REVENUE_TABLE, self::REVENUE_COLUMNS, false, $db)) {
                $db->createCommand()->createIndex($db->getIndexName(), self::REVENUE_TABLE, self::REVENUE_COLUMNS)
                    ->execute();
            }
        }

        $this->assertLessThan(2.0, $took, 'Waited for a transaction elsewhere');
        $this->assertTrue($this->revenueIndexIsValid());
    }

    /**
     * As `craft up` runs it: in its own transaction
     */
    private function runRevenueIndexMigration(): void
    {
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        $migration = new m261210_000001_orders_revenue_index(['db' => $db]);
        $migration->compact = true;
        $this->assertTrue($migration->safeUp());
        $transaction->commit();
    }

    private function revenueIndexIsValid(): bool
    {
        $db = Craft::$app->getDb();
        $name = Db::findIndex(self::REVENUE_TABLE, self::REVENUE_COLUMNS, false, $db);
        if ($name === null) {
            return false;
        }
        if (!$db->getIsPgsql()) {
            return true;
        }

        return (int) $db->createCommand(
            'SELECT CASE WHEN indisvalid THEN 1 ELSE 0 END FROM pg_index WHERE indexrelid = CAST(:n AS regclass)',
            [':n' => $db->quoteTableName($name)]
        )->queryScalar() === 1;
    }
}
