<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\db\Query;
use craft\db\Table;

/**
 * When this site got ABTestCraft 1.10.0, for what earlier versions left behind
 */
final class UpdateTime
{
    /** One of 1.10.0's migrations: Craft records when it ran, also on a new install */
    private const MIGRATION = 'm261210_000001_orders_revenue_index';

    /**
     * @return string|null As the database has it (UTC), or null when it's not known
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
}
