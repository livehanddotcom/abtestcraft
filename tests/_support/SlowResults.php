<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\StatsService;

/**
 * A test's results take a while to work out (seconds, with a large store): someone else changes the test after a
 * check has read it, and before the check acts on what it found
 */
final class SlowResults extends StatsService
{
    private ?\Closure $meanwhile = null;

    /**
     * Run $check, with $meanwhile happening once while it works out a test's results
     */
    public static function during(\Closure $check, \Closure $meanwhile): mixed
    {
        $plugin = ABTestCraft::getInstance();
        $before = $plugin->stats;
        $slow = new self();
        $slow->meanwhile = $meanwhile;
        $plugin->set('stats', $slow);
        try {
            return $check();
        } finally {
            $plugin->set('stats', $before);
        }
    }

    public function getSummaryStats(Test $test): array
    {
        $stats = parent::getSummaryStats($test);
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        if ($meanwhile !== null) {
            $meanwhile();
        }

        return $stats;
    }
}
