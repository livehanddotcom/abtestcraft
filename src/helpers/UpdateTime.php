<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\db\MigrationManager;
use craft\db\Query;
use craft\db\Table;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\VariantRepairsService;

/**
 * When this site got some versions of ABTestCraft and Craft, for what earlier ones left behind. As the database has it
 * (UTC)
 */
final class UpdateTime
{
    /** One of 1.10.0's migrations: Craft records when it ran, also on a new install */
    private const MIGRATION = 'm261210_000001_orders_revenue_index';

    /** One of Craft 5.10.0's */
    public const CRAFT_510_MIGRATION = 'm260401_155236_min_authors_setting';

    /**
     * @return string|null Null when it's not known
     */
    public static function of110(): ?string
    {
        return self::ofMigration('plugin:abtestcraft', self::MIGRATION);
    }

    /**
     * Craft 5.10, or a later version if the site went to that at once
     *
     * @return string|null Null when the site doesn't have it yet
     */
    public static function ofCraft510(): ?string
    {
        return self::ofMigration(MigrationManager::TRACK_CRAFT, self::CRAFT_510_MIGRATION);
    }

    private static function ofMigration(string $track, string $name): ?string
    {
        $applied = (new Query())
            ->select(['applyTime'])
            ->from(Table::MIGRATIONS)
            ->where(['track' => $track, 'name' => $name])
            ->scalar();

        return is_string($applied) && $applied !== '' ? $applied : null;
    }

    /**
     * 1.11.1 has no migrations. It's when its first check ran, which comes within a minute and looks at the pages that
     * are tested. If the site went back to an older version for a while: its first one after that
     *
     * @return string|null Null when it hasn't run yet
     */
    public static function of1111(): ?string
    {
        return ABTestCraft::getInstance()->state->get(VariantRepairsService::REPAIRED_KEY);
    }

    /**
     * When ABTestCraft was last switched back on, after it had been off for a while
     */
    public static function switchedBackOn(): ?string
    {
        return ABTestCraft::getInstance()->state->get(PageCacheService::SWITCHED_BACK_ON_KEY);
    }
}
