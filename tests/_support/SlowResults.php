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

    private int $skip = 0;

    /**
     * Run $check, with $meanwhile happening once while it works out a test's results
     *
     * @param int $time Which time it does: a check that has changed something can work them out again
     */
    public static function during(\Closure $check, \Closure $meanwhile, int $time = 1): mixed
    {
        $plugin = ABTestCraft::getInstance();
        $before = $plugin->stats;
        $slow = new self();
        $slow->meanwhile = $meanwhile;
        $slow->skip = $time - 1;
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
        if ($this->skip-- > 0) {
            return $stats;
        }
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        if ($meanwhile !== null) {
            $meanwhile();
        }

        return $stats;
    }
}
