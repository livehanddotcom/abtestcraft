<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;

/**
 * Runs a test's rules (the safety guardrail, "When a winner is found" and the
 * winner email) after Commerce orders and carts change its results. Those
 * conversions happen during checkout, which shouldn't wait for the full
 * results to be computed. One job per test is queued at a time (see
 * TrackingService::queueRulesCheck).
 */
class CheckTestRulesJob extends BaseJob
{
    /** The key in the plugin's state table, then the test's ID */
    public const STATE_PREFIX = 'rulesQueued.';

    public int $testId;

    public static function cacheKey(int $testId): string
    {
        return "abtestcraft-rules-queued-{$testId}";
    }

    /** The same, in the plugin's state table, for a cache that keeps nothing */
    public static function stateKey(int $testId): string
    {
        return self::STATE_PREFIX . $testId;
    }

    public function execute($queue): void
    {
        // Orders arriving from now on queue another check
        Craft::$app->getCache()->delete(self::cacheKey($this->testId));
        if (!Craft::$app->getPlugins()->isPluginEnabled('abtestcraft')) {
            // Switched off while this waited (R43-J-1). Switched on, the next check of every test covers it.
            return;
        }
        ABTestCraft::getInstance()->state->set(self::stateKey($this->testId), '0');

        $test = ABTestCraft::getInstance()->tests->getTestById($this->testId);
        if (!$test || !$test->isRunning()) {
            return;
        }

        ABTestCraft::getInstance()->rules->checkTest($test);
    }

    protected function defaultDescription(): ?string
    {
        return 'Checking an A/B test after new orders';
    }
}
