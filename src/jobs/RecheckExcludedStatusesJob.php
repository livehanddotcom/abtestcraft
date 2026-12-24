<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;

/**
 * Rechecks orders in running and paused tests after "Don't count orders with these statuses" changed, in the
 * background: with thousands of orders in a changed status it takes longer than saving the settings should
 * (R17-R4)
 */
class RecheckExcludedStatusesJob extends BaseJob
{
    public function execute($queue): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('abtestcraft')) {
            // Switched off while this waited (R43-J-1): switched on, it's queued again within an hour
            return;
        }
        ABTestCraft::getInstance()->commerce->recheckExcludedStatusesIfChanged();
    }

    protected function defaultDescription(): ?string
    {
        return 'Rechecking A/B test orders after the excluded order statuses changed';
    }
}
