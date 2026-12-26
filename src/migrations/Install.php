<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\NestedElements;
use livehand\abtestcraft\services\TestsService;

/**
 * Install migration for Split Test plugin
 *
 * This migration creates the complete schema for fresh installs.
 * It includes all tables and columns from incremental migrations:
 * - m250107_000001_add_goals_table (goals table)
 * - m250107_000003_add_test_notes_fields (hypothesis, variantDescription, learnings)
 * - m250110_000001_add_cascade_descendants_table (test_descendants table)
 * - m250110_000001_add_soft_deletes (dateDeleted column)
 * - m250110_000002_add_rate_limits_and_notifications (rate_limits table, significanceNotifiedAt)
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->clearLeftoverTables();
        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        return true;
    }

    public function safeDown(): bool
    {
        $this->releaseVariantDrafts();
        $this->releaseBlocks();
        $this->removeWidgets();
        $this->releaseQueuedJobs();
        $this->dropForeignKeys();
        $this->dropTables();

        return true;
    }

    /**
     * Tables left by an earlier install. An install that failed part way on
     * MySQL (which can't roll back creating tables) leaves them empty: they're
     * dropped, so installing again works. Tables with tests in them (the
     * plugin removed without uninstalling it) are never dropped: installing
     * stops and says so.
     */
    protected function clearLeftoverTables(): void
    {
        $prefix = $this->db->tablePrefix . 'abtestcraft_';
        $leftover = array_filter(
            $this->db->getSchema()->getTableNames('', true),
            fn(string $table) => str_starts_with($table, $prefix)
        );
        if ($leftover === []) {
            return;
        }

        $tests = $this->db->tableExists('{{%abtestcraft_tests}}')
            ? (int) (new \craft\db\Query())->from('{{%abtestcraft_tests}}')->count('*', $this->db)
            : 0;
        if ($tests > 0) {
            throw new \RuntimeException(
                "ABTestCraft's tables from an earlier install are still in the database, with {$tests} test(s) "
                . 'in them (the plugin was probably removed without being uninstalled). Installing would replace '
                . 'them, so it has stopped. To keep those tests, restore a database backup from before the plugin '
                . 'was removed. To start fresh, delete the tables whose names start with "' . $prefix . '", then '
                . 'install again.'
            );
        }

        Craft::warning(
            'Dropping empty ABTestCraft tables left by an earlier install: ' . implode(', ', $leftover),
            __METHOD__
        );
        $this->dropForeignKeys();
        $this->dropTables();
    }

    /**
     * Remove the A/B Tests dashboard widget from everyone's dashboard: once
     * the plugin is gone it would show as a "missing widget"
     */
    protected function removeWidgets(): void
    {
        $this->delete('{{%widgets}}', ['type' => 'livehand\abtestcraft\widgets\TestsWidget']);
    }

    /**
     * Remove ABTestCraft's jobs still waiting in the queue: once the plugin is
     * gone they can only fail. Never stops the uninstall.
     */
    protected function releaseQueuedJobs(): void
    {
        try {
            $queue = Craft::$app->getQueue();
            if (!$queue instanceof \craft\queue\QueueInterface) {
                return;
            }
            foreach ($queue->getJobInfo() as $info) {
                try {
                    $job = $queue->getJobDetails((string) $info['id'])['job'] ?? null;
                } catch (\Throwable) {
                    continue;
                }
                if (is_object($job) && str_starts_with(get_class($job), 'livehand\abtestcraft\\')) {
                    $queue->release((string) $info['id']);
                }
            }
        } catch (\Throwable $e) {
            Craft::warning('Could not remove ABTestCraft\'s queued jobs: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Leave variant drafts as ordinary drafts, with a name that says where they
     * came from (they'd otherwise keep "A/B test variant: …" and the notes
     * saying not to apply or delete them)
     */
    protected function releaseVariantDrafts(): void
    {
        if (!$this->db->tableExists('{{%abtestcraft_variants}}')) {
            return;
        }

        $rows = (new \craft\db\Query())
            ->select(['t.name', 'v.draftId', 'v.testId', 'v.key'])
            ->from(['v' => '{{%abtestcraft_variants}}'])
            ->innerJoin(['t' => '{{%abtestcraft_tests}}'], '[[t.id]] = [[v.testId]]')
            ->orderBy(['v.testId' => SORT_ASC, 'v.sortOrder' => SORT_ASC])
            ->all($this->db);
        // Each test's variants in order, as their letters are given (see Test::getVersionLabel())
        $keys = [];
        foreach ($rows as $row) {
            $keys[$row['testId']][] = $row['key'];
        }
        foreach ($rows as $row) {
            if ($row['draftId'] === null) {
                continue;
            }
            // With several, which one it was ("Variant B from…"), as when the test ends (R21-JR-F10)
            $which = count($keys[$row['testId']]) > 1
                ? 'Variant ' . chr(65 + (int) array_search($row['key'], $keys[$row['testId']], true))
                : 'Variant';
            $this->update('{{%drafts}}', [
                'name' => mb_substr($which . ' from A/B test “' . $row['name'] . '” (ended)', 0, 255),
                'notes' => null,
            ], ['id' => (int) $row['draftId']], [], false);
        }
    }

    /**
     * Inside a draft's own copy of a block, the plugin keeps copies of the page's blocks, so that they follow the page.
     * Before 5.10, Craft can't save that block's slideout by itself then: it deletes them, or writes what's in them
     * into the page's own (see VariantBlocksService::pageOf()). So in drafts of pages that are or were tested they're
     * copies of nothing from now on. Never stops the uninstall.
     */
    protected function releaseBlocks(): void
    {
        $isTooOld = version_compare(Craft::$app->getVersion(), '5.10', '<');
        if (!$isTooOld || !$this->db->tableExists('{{%abtestcraft_tests}}')) {
            return;
        }

        FailOpen::runWithoutLimit('Leaving their blocks to drafts of tested pages', function (): void {
            $pageIds = (new Query())
                ->select(['controlEntryId'])
                ->from('{{%abtestcraft_tests}}')
                ->where(['variantType' => 'draft'])
                ->column($this->db);
            $keys = (new Query())
                ->select(['key'])
                ->from('{{%abtestcraft_state}}')
                ->where(['like', 'key', TestsService::DELETED_KEY . '%', false])
                ->column($this->db);
            array_push($pageIds, ...str_replace(TestsService::DELETED_KEY, '', $keys));
            $draftIds = (new Query())
                ->select(['id'])
                ->from(Table::ELEMENTS)
                ->where(['canonicalId' => array_unique(array_map('intval', $pageIds))])
                ->andWhere(['not', ['draftId' => null]])
                ->column($this->db);
            NestedElements::unlinkInsideBlocks(array_map('intval', $draftIds));
        });
    }

    protected function createTables(): void
    {
        // Tests table
        $this->createTable('{{%abtestcraft_tests}}', [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'name' => $this->string(255)->notNull(),
            'handle' => $this->string(255)->notNull(),
            'hypothesis' => $this->text()->null(), // From m250107_000003
            'variantDescription' => $this->text()->null(), // From m250107_000003
            'learnings' => $this->text()->null(), // From m250107_000003
            'status' => $this->string(20)->notNull()->defaultValue('draft'), // draft, running, paused, completed
            'controlEntryId' => $this->integer()->notNull(),
            // From m261203_000001: the variant is another entry ("entry") or a draft of the original ("draft")
            'variantType' => $this->string(20)->notNull()->defaultValue('entry'),
            // The variants, their pages and shares are in abtestcraft_variants (the old variantEntryId,
            // variantDraftId and trafficSplit columns went in m261205_000003)
            'goalType' => $this->string(50)->notNull(), // phone, form, page, email, download
            'goalValue' => $this->string(500)->null(), // URL for page visit goal, or file extension patterns
            // From m261126_000001: the goal results are judged on (null = any goal)
            'primaryGoalType' => $this->string(50)->null(),
            'startedAt' => $this->dateTime()->null(),
            'endedAt' => $this->dateTime()->null(),
            // From m261127_000002: when the current pause began, and the total of earlier pauses
            'pausedAt' => $this->dateTime()->null(),
            'pausedSeconds' => $this->integer()->notNull()->defaultValue(0),
            'winnerVariant' => $this->string(20)->null(), // control, variant, or null
            'significanceNotifiedAt' => $this->dateTime()->null(), // From m250110_000002
            // From m261126_000002 (scheduling, serving the winner, auto-stop, guardrail)
            'scheduledStartAt' => $this->dateTime()->null(),
            'scheduledEndAt' => $this->dateTime()->null(),
            'serveWinner' => $this->boolean()->notNull()->defaultValue(false),
            'whenWinnerFound' => $this->string(20)->notNull()->defaultValue('notify'),
            'guardrail' => $this->json()->null(),
            'guardrailTriggeredAt' => $this->dateTime()->null(),
            'guardrailMessage' => $this->text()->null(),
            // From m261204_000001: who's in the test (null: everyone), where goals count
            // ("any" or "tested"; null for tests from before 1.7.0), winner shown only to the group
            'targeting' => $this->json()->null(),
            'goalScope' => $this->string(20)->null(),
            'serveWinnerToGroup' => $this->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'dateDeleted' => $this->dateTime()->null(), // From m250110_000001 (soft deletes)
            'uid' => $this->uid(),
        ]);

        // Goals table (from m250107_000001)
        $this->createTable('{{%abtestcraft_goals}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'goalType' => $this->string(50)->notNull(), // form, phone, email, download, page, custom
            'isEnabled' => $this->boolean()->notNull()->defaultValue(true),
            'config' => $this->json()->null(), // Flexible config per goal type
            'sortOrder' => $this->smallInteger()->unsigned()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Visitors table
        $this->createTable('{{%abtestcraft_visitors}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'visitorId' => $this->string(36)->notNull(), // UUID from cookie
            'variant' => $this->string(20)->notNull(), // control, variant
            'converted' => $this->boolean()->notNull()->defaultValue(false),
            'conversionType' => $this->string(50)->null(), // phone, form, page, email, download
            'goalId' => $this->integer()->null(), // From m250107_000001 - references goal for goal-specific conversions
            'dateConverted' => $this->dateTime()->null(),
            // From m261204_000001: the visitor's groups when assigned
            'device' => $this->string(10)->null(),
            'visitorType' => $this->string(10)->null(),
            'utmCampaign' => $this->string(100)->null(),
            'utmSource' => $this->string(100)->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Variants (from m261205_000001): one row per variant, with its entry or draft and its share
        $this->createTable('{{%abtestcraft_variants}}', [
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

        // Results by group (from m261204_000001): one row per day, version, group value and
        // goal ('*' for any goal)
        $this->createTable('{{%abtestcraft_segment_stats}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'date' => $this->date()->notNull(),
            'variant' => $this->string(20)->notNull(),
            'dimension' => $this->string(20)->notNull(),
            'value' => $this->string(100)->notNull()->defaultValue(''),
            'goalType' => $this->string(50)->notNull()->defaultValue('*'),
            'visitors' => $this->integer()->notNull()->defaultValue(0),
            'convertedVisitors' => $this->integer()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Daily stats table (aggregates for fast reporting)
        $this->createTable('{{%abtestcraft_daily_stats}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'date' => $this->date()->notNull(),
            'variant' => $this->string(20)->notNull(), // control, variant
            // From m250107_000001 - phone, form, page, email, download (null for aggregate stats)
            'goalType' => $this->string(50)->null(),
            'impressions' => $this->integer()->notNull()->defaultValue(0),
            'conversions' => $this->integer()->notNull()->defaultValue(0),
            // From m261126_000001: visitors assigned that day (goalType null row), and visitors
            // whose first conversion of that goal type (or any type, on the null row) was that day
            'visitors' => $this->integer()->notNull()->defaultValue(0),
            'convertedVisitors' => $this->integer()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Plugin state, e.g. when the weekly summary was last sent (from m261126_000002)
        $this->createTable('{{%abtestcraft_state}}', [
            'id' => $this->primaryKey(),
            'key' => $this->string(100)->notNull(),
            'value' => $this->text()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Rate limits table (from m250110_000002)
        $this->createTable('{{%abtestcraft_rate_limits}}', [
            'id' => $this->primaryKey(),
            'cacheKey' => $this->string(255)->notNull(),
            'requestCount' => $this->integer()->notNull()->defaultValue(1),
            'windowStart' => $this->dateTime()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Test descendants table for cascade support (from m250110_000001_add_cascade_descendants_table)
        $this->createTable('{{%abtestcraft_test_descendants}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'controlEntryId' => $this->integer()->notNull(),
            'descendantEntryId' => $this->integer()->notNull(),
            'variantAncestorId' => $this->integer()->notNull(),
            'depth' => $this->integer()->notNull()->defaultValue(1),
            'siteId' => $this->integer()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // One row per visitor per goal type they converted on, plus '*' for their first conversion
        // of any type (from m261125_000002_add_visitor_goals_table; every mode since 1.2.0). The
        // unique index makes de-duplication atomic.
        $this->createTable('{{%abtestcraft_visitor_goals}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'visitorId' => $this->string(36)->notNull(),
            'goalType' => $this->string(50)->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Commerce orders counted in tests, with their value (from m261205_000002). No foreign key to
        // Commerce's tables: Commerce is optional, and the order ID is cleared when the test ends
        $this->createTable('{{%abtestcraft_orders}}', [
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

        // Which test visitor a Commerce cart belongs to, for orders completed without their cookies
        // (from m261205_000002)
        $this->createTable('{{%abtestcraft_carts}}', [
            'id' => $this->primaryKey(),
            'orderId' => $this->integer()->notNull(),
            'visitorId' => $this->string(36)->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Links that let people without control panel access preview a test's
        // versions or read its results (from m261127_000001_share_links)
        $this->createTable('{{%abtestcraft_share_links}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'type' => $this->string(20)->notNull(), // preview, report
            'token' => $this->string(64)->notNull(),
            'label' => $this->string(255)->null(),
            'expiresAt' => $this->dateTime()->null(),
            'lastUsedAt' => $this->dateTime()->null(),
            'createdById' => $this->integer()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // The email list: typed addresses and users who clicked "Email me" (from m261207_000001)
        $this->createTable('{{%abtestcraft_recipients}}', [
            'id' => $this->primaryKey(),
            'email' => $this->string(255)->null(),
            'userId' => $this->integer()->null(),
            'token' => $this->string(64)->notNull(),
            'addedById' => $this->integer()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        // Each test's history, with notes (from m261127_000002_test_history)
        $this->createTable('{{%abtestcraft_activity}}', [
            'id' => $this->primaryKey(),
            'testId' => $this->integer()->notNull(),
            'type' => $this->string(30)->notNull(), // see models\Activity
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

    protected function createIndexes(): void
    {
        // Tests indexes
        $this->createIndex(null, '{{%abtestcraft_tests}}', ['siteId']);
        $this->createIndex(null, '{{%abtestcraft_tests}}', ['handle'], true);
        $this->createIndex(null, '{{%abtestcraft_tests}}', ['status']);
        $this->createIndex(null, '{{%abtestcraft_tests}}', ['controlEntryId']);
        $this->createIndex('idx_abtestcraft_tests_dateDeleted', '{{%abtestcraft_tests}}', ['dateDeleted']);

        // Goals indexes (from m250107_000001)
        $this->createIndex(null, '{{%abtestcraft_goals}}', ['testId']);
        $this->createIndex(null, '{{%abtestcraft_goals}}', ['goalType']);
        $this->createIndex(null, '{{%abtestcraft_goals}}', ['testId', 'goalType'], true);

        // Visitors indexes
        $this->createIndex(null, '{{%abtestcraft_visitors}}', ['testId']);
        $this->createIndex(null, '{{%abtestcraft_visitors}}', ['visitorId']);
        $this->createIndex(null, '{{%abtestcraft_visitors}}', ['testId', 'visitorId'], true);
        $this->createIndex(null, '{{%abtestcraft_visitors}}', ['converted']);

        // Daily stats indexes
        $this->createIndex(null, '{{%abtestcraft_daily_stats}}', ['testId']);
        $this->createIndex(null, '{{%abtestcraft_segment_stats}}', ['testId']);
        $this->createIndex(null, '{{%abtestcraft_variants}}', ['testId', 'key'], true);
        $this->createIndex(null, '{{%abtestcraft_variants}}', ['entryId']);
        $this->createIndex(null, '{{%abtestcraft_variants}}', ['draftId']);
        $this->createIndex(
            null,
            '{{%abtestcraft_segment_stats}}',
            ['testId', 'date', 'variant', 'dimension', 'value', 'goalType'],
            true
        );
        // Include goalType in unique index to allow multiple goal types per day
        $this->createIndex(null, '{{%abtestcraft_daily_stats}}', ['testId', 'date', 'variant', 'goalType'], true);

        // Rate limits indexes (from m250110_000002)
        $this->createIndex('idx_abtestcraft_rate_limits_cache_key', '{{%abtestcraft_rate_limits}}', ['cacheKey'], true);
        $this->createIndex('idx_abtestcraft_rate_limits_window', '{{%abtestcraft_rate_limits}}', ['windowStart']);

        // Visitor goals
        $this->createIndex(null, '{{%abtestcraft_visitor_goals}}', ['testId', 'visitorId', 'goalType'], true);

        // Plugin state
        $this->createIndex(null, '{{%abtestcraft_state}}', ['key'], true);

        // Commerce orders and carts
        $this->createIndex(null, '{{%abtestcraft_orders}}', ['testId', 'orderId'], true);
        $this->createIndex(null, '{{%abtestcraft_orders}}', ['testId', 'visitorId']);
        $this->createIndex(null, '{{%abtestcraft_orders}}', ['orderId']);
        // Revenue: each buyer's orders added up by test, version and visitor (m261210_000001)
        $this->createIndex(null, '{{%abtestcraft_orders}}', [
            'testId', 'excluded', 'variant', 'visitorId', 'currency', 'amountNet', 'refundedNet',
        ]);
        $this->createIndex(null, '{{%abtestcraft_carts}}', ['orderId'], true);
        $this->createIndex(null, '{{%abtestcraft_carts}}', ['visitorId']);
        $this->createIndex(null, '{{%abtestcraft_carts}}', ['dateUpdated']);

        // Share links
        $this->createIndex(null, '{{%abtestcraft_share_links}}', ['token'], true);
        $this->createIndex(null, '{{%abtestcraft_recipients}}', ['email'], true);
        $this->createIndex(null, '{{%abtestcraft_recipients}}', ['userId'], true);
        $this->createIndex(null, '{{%abtestcraft_recipients}}', ['token'], true);
        $this->createIndex(null, '{{%abtestcraft_share_links}}', ['testId']);
        $this->createIndex(null, '{{%abtestcraft_activity}}', ['testId', 'eventAt']);

        // Test descendants indexes (from m250110_000001_add_cascade_descendants_table)
        $this->createIndex(null, '{{%abtestcraft_test_descendants}}', ['testId']);
        $this->createIndex(null, '{{%abtestcraft_test_descendants}}', ['descendantEntryId']);
        $this->createIndex(null, '{{%abtestcraft_test_descendants}}', ['controlEntryId']);
        $this->createIndex(null, '{{%abtestcraft_test_descendants}}', ['siteId']);
        $this->createIndex(null, '{{%abtestcraft_test_descendants}}', ['testId', 'descendantEntryId'], true);
    }

    protected function addForeignKeys(): void
    {
        // Tests foreign keys
        $this->addForeignKey(
            null,
            '{{%abtestcraft_tests}}',
            ['siteId'],
            '{{%sites}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            null,
            '{{%abtestcraft_tests}}',
            ['controlEntryId'],
            '{{%elements}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $variants = '{{%abtestcraft_variants}}';
        $this->addForeignKey(null, $variants, ['testId'], '{{%abtestcraft_tests}}', ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, $variants, ['entryId'], '{{%elements}}', ['id'], 'SET NULL', 'CASCADE');
        // Deleting a variant entry for good leaves the test (and its results); the draft's foreign key is
        // to the drafts row, not its element, which Craft hard-deletes when the draft is applied
        $this->addForeignKey(null, $variants, ['draftId'], '{{%drafts}}', ['id'], 'SET NULL', 'CASCADE');

        // Goals foreign keys (from m250107_000001)
        $this->addForeignKey(
            null,
            '{{%abtestcraft_goals}}',
            ['testId'],
            '{{%abtestcraft_tests}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        // Visitors foreign keys
        $this->addForeignKey(
            null,
            '{{%abtestcraft_visitors}}',
            ['testId'],
            '{{%abtestcraft_tests}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        // Daily stats foreign keys
        $this->addForeignKey(
            null,
            '{{%abtestcraft_daily_stats}}',
            ['testId'],
            '{{%abtestcraft_tests}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            null,
            '{{%abtestcraft_segment_stats}}',
            ['testId'],
            '{{%abtestcraft_tests}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        // Test descendants foreign keys (from m250110_000001_add_cascade_descendants_table)
        $this->addForeignKey(
            null,
            '{{%abtestcraft_test_descendants}}',
            ['testId'],
            '{{%abtestcraft_tests}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            null,
            '{{%abtestcraft_test_descendants}}',
            ['controlEntryId'],
            '{{%elements}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            null,
            '{{%abtestcraft_test_descendants}}',
            ['descendantEntryId'],
            '{{%elements}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            null,
            '{{%abtestcraft_test_descendants}}',
            ['variantAncestorId'],
            '{{%elements}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        $this->addForeignKey(
            null,
            '{{%abtestcraft_test_descendants}}',
            ['siteId'],
            '{{%sites}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        // Visitor goals foreign keys
        $this->addForeignKey(
            null,
            '{{%abtestcraft_visitor_goals}}',
            ['testId'],
            '{{%abtestcraft_tests}}',
            ['id'],
            'CASCADE',
            'CASCADE'
        );

        // Share links: removed with their test; kept (without a creator) when the user is deleted
        $links = '{{%abtestcraft_share_links}}';
        $this->addForeignKey(null, $links, ['testId'], '{{%abtestcraft_tests}}', ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, $links, ['createdById'], '{{%users}}', ['id'], 'SET NULL', 'CASCADE');

        // The email list: a user's entry goes with the user; a typed address stays when whoever added it is deleted
        $recipients = '{{%abtestcraft_recipients}}';
        $this->addForeignKey(null, $recipients, ['userId'], '{{%users}}', ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, $recipients, ['addedById'], '{{%users}}', ['id'], 'SET NULL', 'CASCADE');

        // Commerce orders: removed with their test
        $orders = '{{%abtestcraft_orders}}';
        $this->addForeignKey(null, $orders, ['testId'], '{{%abtestcraft_tests}}', ['id'], 'CASCADE', 'CASCADE');

        // History: removed with its test; kept (without a name) when the user is deleted
        $activity = '{{%abtestcraft_activity}}';
        $this->addForeignKey(null, $activity, ['testId'], '{{%abtestcraft_tests}}', ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, $activity, ['userId'], '{{%users}}', ['id'], 'SET NULL', 'CASCADE');
        $this->addForeignKey(null, $activity, ['noteUserId'], '{{%users}}', ['id'], 'SET NULL', 'CASCADE');
    }

    protected function dropForeignKeys(): void
    {
        // Drop in reverse order of creation
        if ($this->db->tableExists('{{%abtestcraft_recipients}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_recipients}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_orders}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_orders}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_activity}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_activity}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_share_links}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_share_links}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_visitor_goals}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_visitor_goals}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_test_descendants}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_test_descendants}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_variants}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_variants}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_segment_stats}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_segment_stats}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_daily_stats}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_daily_stats}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_visitors}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_visitors}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_goals}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_goals}}');
        }
        if ($this->db->tableExists('{{%abtestcraft_tests}}')) {
            $this->dropAllForeignKeysToTable('{{%abtestcraft_tests}}');
        }
    }

    protected function dropTables(): void
    {
        $this->dropTableIfExists('{{%abtestcraft_recipients}}');
        $this->dropTableIfExists('{{%abtestcraft_carts}}');
        $this->dropTableIfExists('{{%abtestcraft_orders}}');
        $this->dropTableIfExists('{{%abtestcraft_activity}}');
        $this->dropTableIfExists('{{%abtestcraft_share_links}}');
        $this->dropTableIfExists('{{%abtestcraft_state}}');
        $this->dropTableIfExists('{{%abtestcraft_visitor_goals}}');
        $this->dropTableIfExists('{{%abtestcraft_test_descendants}}');
        $this->dropTableIfExists('{{%abtestcraft_rate_limits}}');
        $this->dropTableIfExists('{{%abtestcraft_variants}}');
        $this->dropTableIfExists('{{%abtestcraft_segment_stats}}');
        $this->dropTableIfExists('{{%abtestcraft_daily_stats}}');
        $this->dropTableIfExists('{{%abtestcraft_visitors}}');
        $this->dropTableIfExists('{{%abtestcraft_goals}}');
        $this->dropTableIfExists('{{%abtestcraft_tests}}');
    }
}
