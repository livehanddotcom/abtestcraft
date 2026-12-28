<?php

declare(strict_types=1);

namespace livehand\abtestcraft\migrations;

use Craft;
use craft\db\Migration;
use craft\helpers\Db;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\LockWait;
use putyourlightson\blitz\helpers\SiteUriHelper;

/**
 * What faster tested pages leave without a use:
 *
 * - Two indexes of the visitors table, written with every new visitor. Nobody is looked up by whether they converted,
 *   and a test's visitors are found with the index that has the visitor's ID too.
 * - The copies of tested pages in Blitz's cache ("Cache each version of tested pages" in 1.11). Tested pages are kept
 *   in Craft's cache now, so nobody asks for them, but Blitz would keep them and make them again when they change.
 *
 * Nothing depends on them being gone: if it doesn't work now (a backup holds the table, say), they stay.
 */
class m261228_000001_ready_pages extends Migration
{
    private const VISITORS = '{{%abtestcraft_visitors}}';

    public function safeUp(): bool
    {
        // MySQL needs an index for the foreign key on testId
        if (Db::findIndex(self::VISITORS, ['testId', 'visitorId'], true, $this->db) !== null) {
            $this->dropUnused(['testId']);
        }
        $this->dropUnused(['converted']);

        FailOpen::afterCommit('Clearing the copies of tested pages from Blitz', static function (): void {
            $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
            if (!$blitz || !class_exists(SiteUriHelper::class)) {
                return;
            }
            // Each had an address of its own, below its page's
            $copies = array_values(array_filter(
                SiteUriHelper::getSiteUrisFromTags(['abtc-versions']),
                static fn($uri): bool => str_starts_with(basename(explode('?', $uri->uri, 2)[0]), '__abtestcraft-')
            ));
            if ($copies !== []) {
                $blitz->clearCache->clearUris($copies);
                $blitz->cachePurger->purgeUris($copies);
                $blitz->flushCache->flushUris($copies);
            }
        });

        return true;
    }

    /**
     * @param string[] $columns
     */
    private function dropUnused(array $columns): void
    {
        LockWait::bounded(function () use ($columns): void {
            // On Postgres a statement that fails spoils the update's transaction, unless it's in a savepoint. MySQL has
            // none left here: it commits by itself at each change of a table.
            $savepoint = $this->db->getIsPgsql() ? $this->db->beginTransaction() : null;
            try {
                $this->dropIndexIfExists(self::VISITORS, $columns);
                $savepoint?->commit();
            } catch (\Throwable $e) {
                $savepoint?->rollBack();
                Craft::warning(
                    'ABTestCraft: an index nothing uses couldn\'t be dropped, so it stays: ' . $e->getMessage(),
                    __METHOD__
                );
            }
        });
    }

    public function safeDown(): bool
    {
        echo "m261228_000001_ready_pages cannot be reverted.\n";
        return false;
    }
}
