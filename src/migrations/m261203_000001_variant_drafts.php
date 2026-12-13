<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use craft\db\Migration;

/**
 * Same-page tests (1.6.0): a test's variant can be a draft of its original
 * page instead of another entry.
 *
 * - `variantType`: "entry" (another entry, as before) or "draft"
 * - `variantDraftId`: the draft (Craft's drafts table). Set to null when the
 *   draft goes away (published or deleted), so the test and its results stay.
 *   Not `variantEntryId`: that has a cascading key to elements, and Craft
 *   hard-deletes a draft's element when it's applied, which would delete the test.
 * - `variantEntryId` becomes optional, as draft tests don't have one
 *
 * Self-contained on purpose (Install creates the same for new installs).
 */
class m261203_000001_variant_drafts extends Migration
{
    use AddsForeignKeys;

    private const TESTS = '{{%abtestcraft_tests}}';

    public function safeUp(): bool
    {
        if (!$this->db->columnExists(self::TESTS, 'variantType')) {
            $column = $this->string(20)->notNull()->defaultValue('entry')->after('controlEntryId');
            $this->addColumn(self::TESTS, 'variantType', $column);
        }

        if (!$this->db->columnExists(self::TESTS, 'variantDraftId')) {
            $this->addColumn(self::TESTS, 'variantDraftId', $this->integer()->null()->after('variantEntryId'));
        }
        $this->createIndexIfMissing(self::TESTS, ['variantDraftId']);
        $this->addForeignKeyIfMissing(self::TESTS, ['variantDraftId'], '{{%drafts}}', 'SET NULL');

        $this->alterColumn(self::TESTS, 'variantEntryId', $this->integer()->null());

        return true;
    }

    public function safeDown(): bool
    {
        // Draft tests can't be represented without these columns
        $this->delete(self::TESTS, ['variantType' => 'draft']);

        if ($this->db->columnExists(self::TESTS, 'variantDraftId')) {
            $this->dropForeignKeyIfExists(self::TESTS, ['variantDraftId']);
            $this->dropColumn(self::TESTS, 'variantDraftId');
        }
        if ($this->db->columnExists(self::TESTS, 'variantType')) {
            $this->dropColumn(self::TESTS, 'variantType');
        }
        $this->alterColumn(self::TESTS, 'variantEntryId', $this->integer()->notNull());

        return true;
    }
}
