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
use livehand\abtestcraft\tests\Support\Statements;

/**
 * The conversion rate limit under simultaneous requests: several processes
 * counting the same visitor and test at the same moment (two tabs, a double
 * click, a script). And the page views' own, which is counted roughly.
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

    /**
     * Every page view of everyone in a test calls in, and writing to the database was the slowest part of the answer.
     * One in ten is written down, for ten. A script that calls in without a pause is still stopped.
     */
    public function testOnePageViewInTenIsWrittenDown(): void
    {
        $visitorId = StringHelper::UUID();
        $this->cacheKey = 'abtestcraft_rate_' . hash('sha256', "{$visitorId}|__page__");
        $controller = new TrackController('track', ABTestCraft::getInstance());
        $isAllowed = fn(): bool => (fn() => $this->checkRateLimit(
            $visitorId,
            '__page__',
            self::PAGE_VISIT_RATE_LIMIT,
            self::PAGE_VISITS_PER_COUNT
        ))->call($controller);
        $counted = fn(): int => (int) (new Query())->select(['requestCount'])->from(RateLimitRecord::tableName())
            ->where(['cacheKey' => $this->cacheKey])->scalar();

        $allowed = 0;
        $sent = Statements::ofThePlugin(function () use ($isAllowed, &$allowed): void {
            for ($i = 0; $i < 1000; $i++) {
                $allowed += (int) $isAllowed();
            }
        });
        $this->assertSame(240, $counted());
        $this->assertCount(24, preg_grep('/^(INSERT|UPDATE)/i', $sent), 'Written down');
        // By chance about 240: what matters is that nobody who's reading is stopped, and that a script is
        $this->assertGreaterThan(60, $allowed);
        $this->assertLessThan(900, $allowed);
        $this->assertFalse($isAllowed());

        // A minute later
        RateLimitRecord::updateAll(['windowStart' => date('Y-m-d H:i:s', time() - 90)], ['cacheKey' => $this->cacheKey]);
        for ($i = 0; $i < 1000 && $counted() === 240; $i++) {
            $this->assertTrue($isAllowed());
        }
        $this->assertSame(10, $counted(), 'Counted from the start again');
    }
}
