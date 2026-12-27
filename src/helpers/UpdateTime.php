<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\db\Query;
use craft\db\Table;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\VariantRepairsService;

/**
 * When this site got some versions of ABTestCraft, for what earlier ones left behind. As the database has it (UTC)
 */
final class UpdateTime
{
    /** One of 1.10.0's migrations: Craft records when it ran, also on a new install */
    private const MIGRATION = 'm261210_000001_orders_revenue_index';

    /**
     * @return string|null Null when it's not known
     */
    public static function of110(): ?string
    {
        $applied = (new Query())
            ->select(['applyTime'])
            ->from(Table::MIGRATIONS)
            ->where(['track' => 'plugin:abtestcraft', 'name' => self::MIGRATION])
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
}
