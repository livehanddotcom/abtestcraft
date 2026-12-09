<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\SegmentsService;

/**
 * Results by group, who's in the test, and where goals count (1.7.0).
 *
 * - `abtestcraft_visitors`: the visitor's groups when they were assigned
 *   (device, new or returning, campaign, source). Null for visitors assigned
 *   before this migration.
 * - `abtestcraft_segment_stats`: per day, version, group and goal, how many
 *   visitors were assigned and how many converted. One row per group value
 *   (not per combination), with '*' for "any goal" so the unique index works
 *   on every database (NULLs never collide in a unique index).
 * - `abtestcraft_tests.targeting`: who's in the test (null: everyone).
 * - `abtestcraft_tests.goalScope`: where goals count, "any" page or only the
 *   "tested" page. Null for tests created before 1.7.0, which keep counting
 *   exactly as before (clicks on the tested page, Easy-mode forms anywhere).
 * - `abtestcraft_tests.serveWinnerToGroup`: a targeted test's winner shown only
 *   to the visitors it was tested on.
 *
 * Remembers the upgrade date, so the results of tests that were already
 * running can say their breakdown starts then, and clears Blitz's cache once
 * so cached pages get the new page script.
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261204_000001_segments_and_targeting extends Migration
{
    private const TESTS = '{{%abtestcraft_tests}}';
    private const VISITORS = '{{%abtestcraft_visitors}}';
    private const SEGMENT_STATS = '{{%abtestcraft_segment_stats}}';

    public function safeUp(): bool
    {
        $visitorColumns = ['device' => 10, 'visitorType' => 10, 'utmCampaign' => 100, 'utmSource' => 100];
        foreach ($visitorColumns as $column => $length) {
            if (!$this->db->columnExists(self::VISITORS, $column)) {
                $this->addColumn(self::VISITORS, $column, $this->string($length)->null());
            }
        }

        if (!$this->db->columnExists(self::TESTS, 'targeting')) {
            $this->addColumn(self::TESTS, 'targeting', $this->json()->null());
        }
        if (!$this->db->columnExists(self::TESTS, 'goalScope')) {
            $this->addColumn(self::TESTS, 'goalScope', $this->string(20)->null());
        }
        if (!$this->db->columnExists(self::TESTS, 'serveWinnerToGroup')) {
            $this->addColumn(self::TESTS, 'serveWinnerToGroup', $this->boolean()->notNull()->defaultValue(false));
        }

        if (!$this->db->tableExists(self::SEGMENT_STATS)) {
            $this->createTable(self::SEGMENT_STATS, [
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
            $this->createIndex(null, self::SEGMENT_STATS, ['testId']);
            $this->createIndex(
                null,
                self::SEGMENT_STATS,
                ['testId', 'date', 'variant', 'dimension', 'value', 'goalType'],
                true
            );
            $this->addForeignKey(null, self::SEGMENT_STATS, ['testId'], self::TESTS, ['id'], 'CASCADE', 'CASCADE');
        }

        $plugin = ABTestCraft::getInstance();
        if ($plugin !== null && $plugin->state->get(SegmentsService::SINCE_STATE_KEY) === null) {
            $plugin->state->set(SegmentsService::SINCE_STATE_KEY, SiteTime::date());
        }

        // The script on every page changed (first-visit cookie, goals on any page): pages Blitz cached
        // before the update don't have it, so clear and purge Blitz's cache once. A no-op without Blitz.
        $plugin?->pageCache->clearAllIfPageScriptChanged(true);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::SEGMENT_STATS);

        foreach (['device', 'visitorType', 'utmCampaign', 'utmSource'] as $column) {
            if ($this->db->columnExists(self::VISITORS, $column)) {
                $this->dropColumn(self::VISITORS, $column);
            }
        }
        foreach (['targeting', 'goalScope', 'serveWinnerToGroup'] as $column) {
            if ($this->db->columnExists(self::TESTS, $column)) {
                $this->dropColumn(self::TESTS, $column);
            }
        }

        return true;
    }
}
