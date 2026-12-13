<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\TrackController;
use livehand\abtestcraft\records\RateLimitRecord;

/**
 * The conversion rate limit under simultaneous requests: several processes
 * counting the same visitor and test at the same moment (two tabs, a double
 * click, a script)
 */
class RateLimitIntegrationTest extends Unit
{
    private const PROCESSES = 6;

    private const REQUESTS_EACH = 5;

    private string $cacheKey = '';

    protected function _after(): void
    {
        if ($this->cacheKey !== '') {
            RateLimitRecord::deleteAll(['cacheKey' => $this->cacheKey]);
        }
    }

    /**
     * Every request is counted, from the first: a first request at the same moment as another one
     * (both creating the visitor's row) isn't an error that lets it through uncounted, and the count is
     * added in the database, so requests at the same moment don't overwrite each other's
     */
    public function testSimultaneousRequestsAreAllCounted(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('Needs the pcntl and posix extensions');
        }

        $visitorId = StringHelper::UUID();
        $handle = 'race' . StringHelper::randomString(8);
        $this->cacheKey = 'abtestcraft_rate_' . hash('sha256', "{$visitorId}|{$handle}");
        $controller = new TrackController('track', ABTestCraft::getInstance());
        $check = fn() => (fn() => $this->checkRateLimit($visitorId, $handle, 1000))->call($controller);

        // Each process opens its own connection; they all start at the same moment
        $db = Craft::$app->getDb();
        $db->close();
        $startAt = microtime(true) + 1.0;
        $children = [];
        for ($i = 0; $i < self::PROCESSES; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Couldn’t start a process');
            if ($pid === 0) {
                $db->open();
                time_sleep_until($startAt);
                for ($j = 0; $j < self::REQUESTS_EACH; $j++) {
                    $check();
                }
                $db->close();
                // Straight out: no shutdown functions from the test run in the copy
                posix_kill(getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $db->open();

        $counted = (new Query())->select(['requestCount'])->from(RateLimitRecord::tableName())
            ->where(['cacheKey' => $this->cacheKey])->column();
        $this->assertCount(1, $counted, 'One row per visitor and test');
        $this->assertSame(self::PROCESSES * self::REQUESTS_EACH, (int) $counted[0], 'Requests lost from the count');
    }
}
