<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\cache\DbCache;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\TestRulesService;
use livehand\abtestcraft\services\TestsService;
use yii\caching\DummyCache;

/**
 * The check after requests (scheduled starts and ends, guardrails, the weekly
 * summary) runs at most once a minute, with any of Craft's caches
 */
class ScheduledCheckIntegrationTest extends Unit
{
    private const TABLE = '{{%abtc_test_cache}}';

    /**
     * Craft's database cache (Craft Cloud without Valkey uses it) keeps
     * expired rows until its occasional clean-up, and its add() fails while
     * one is there. The check must still run once the minute is up.
     */
    public function testTheCheckRunsEveryMinuteWithTheDatabaseCache(): void
    {
        $db = Craft::$app->getDb();
        $cacheBefore = Craft::$app->getCache();
        if ($db->getTableSchema(self::TABLE, true) !== null) {
            $db->createCommand()->dropTable(self::TABLE)->execute();
        }
        $db->createCommand()->createTable(self::TABLE, [
            'id' => 'string(128) NOT NULL PRIMARY KEY',
            'expire' => 'integer',
            'data' => 'binary',
        ], $db->getIsMysql() ? 'ENGINE = InnoDB DEFAULT CHARACTER SET = utf8mb4' : null)->execute();
        // (Craft 5.0.0's own MySQL options name the utf8 character set with a utf8mb4 collation)

        try {
            // gcProbability 0: expired rows stay, as they mostly do
            Craft::$app->set('cache', new DbCache(['cacheTable' => self::TABLE, 'gcProbability' => 0]));
            $rules = new class extends TestRulesService {
                public int $runs = 0;

                public function tick(?float $budget = null): array
                {
                    $this->runs++;
                    return [];
                }
            };

            $this->minuteIsUp();
            $rules->maybeTick();
            $this->assertSame(1, $rules->runs, 'The first request runs the check');
            $rules->maybeTick();
            $this->assertSame(1, $rules->runs, 'Not again within the minute');

            // The minute is up: the row has expired but is still in the table
            $db->createCommand()->update(self::TABLE, ['expire' => time() - 1])->execute();
            $this->minuteIsUp();
            $this->assertNotFalse((new \craft\db\Query())->from(self::TABLE)->one());

            $rules->maybeTick();
            $this->assertSame(2, $rules->runs, 'The next request after the minute runs it');
            $rules->maybeTick();
            $this->assertSame(2, $rules->runs, 'And not again within the minute');
        } finally {
            Craft::$app->set('cache', $cacheBefore);
            $db->createCommand()->dropTable(self::TABLE)->execute();
            $this->minuteIsUp();
        }
    }

    /**
     * R10: a cache that keeps nothing (a misconfigured or full cache server) ran the whole check, about 20 queries,
     * on every request. The database has the time it last ran too.
     */
    public function testTheCheckRunsOnceAMinuteWhenTheCacheKeepsNothing(): void
    {
        $cacheBefore = Craft::$app->getCache();
        $state = ABTestCraft::getInstance()->state;
        $storedBefore = $state->get(TestRulesService::TICK_STATE_KEY);
        try {
            Craft::$app->set('cache', new DummyCache());
            $state->set(TestRulesService::TICK_STATE_KEY, '0');
            $rules = new class extends TestRulesService {
                public int $runs = 0;

                public function tick(?float $budget = null): array
                {
                    $this->runs++;
                    return [];
                }
            };

            $rules->maybeTick();
            $this->assertSame(1, $rules->runs, 'The first request runs the check');
            $rules->maybeTick();
            $rules->maybeTick();
            $this->assertSame(1, $rules->runs, 'Not again within the minute, with nothing in the cache');

            $this->minuteIsUp();
            $rules->maybeTick();
            $this->assertSame(2, $rules->runs, 'The next request after the minute runs it');
        } finally {
            Craft::$app->set('cache', $cacheBefore);
            $state->set(TestRulesService::TICK_STATE_KEY, $storedBefore ?? '0');
        }
    }

    /**
     * The check after a conversion, and the one queued after an order, are once a minute per test too when the
     * cache keeps nothing (R13 J4: they ran, or were queued, for every conversion and order)
     */
    public function testTheChecksAfterConversionsAndOrdersAreLimitedWhenTheCacheKeepsNothing(): void
    {
        $plugin = ABTestCraft::getInstance();
        $cacheBefore = Craft::$app->getCache();
        $rulesBefore = $plugin->rules;
        $test = new Test(['id' => 987654, 'handle' => 'cacheKeepsNothing', 'name' => 'Cache keeps nothing']);
        try {
            Craft::$app->set('cache', new DummyCache());
            $rules = new class extends TestRulesService {
                public int $checks = 0;

                public function checkTest(Test $test): ?string
                {
                    $this->checks++;
                    return null;
                }
            };
            $plugin->set('rules', $rules);

            $check = fn() => (fn() => $this->checkSignificance($test))->call($plugin->tracking);
            $check();
            $check();
            $check();
            $this->assertSame(1, $rules->checks, 'Once a minute, with nothing in the cache');

            $jobs = fn() => (int) (new \craft\db\Query())->from(\craft\db\Table::QUEUE)
                ->where(['like', 'description', 'Checking an A/B test after new orders'])->count();
            $before = $jobs();
            $plugin->tracking->queueRulesCheck($test);
            $plugin->tracking->queueRulesCheck($test);
            $this->assertSame($before + 1, $jobs(), 'One check queued for both orders');
        } finally {
            Craft::$app->set('cache', $cacheBefore);
            $plugin->set('rules', $rulesBefore);
            \craft\helpers\Db::delete('{{%abtestcraft_state}}', [
                'key' => ['rulesAfterConversion.987654', 'rulesQueued.987654'],
            ]);
            \craft\helpers\Db::delete(\craft\db\Table::QUEUE, ['like', 'description', 'Checking an A/B test after new orders']);
        }
    }

    /** The check last ran over a minute ago, by the time kept in the database */
    /**
     * R17-S2: in an update's 503 window (the new code in place, `craft up` not run yet) a request reaching Craft ran
     * the check, which emptied Blitz for the changed page script: the whole site was then served Craft's 503
     */
    public function testTheCheckWaitsForAPendingUpdate(): void
    {
        $plugin = ABTestCraft::getInstance();
        $schema = $plugin->schemaVersion;
        $rules = new class extends TestRulesService {
            public int $runs = 0;

            public function tick(?float $budget = null): array
            {
                $this->runs++;
                return [];
            }
        };
        try {
            // A newer schema than the one installed: an update waiting for `craft up`
            $plugin->schemaVersion = '999.0.0';
            Craft::$app->getCache()->delete('abtestcraft_rules_tick');
            $this->minuteIsUp();
            $rules->maybeTick();
            $this->assertSame(0, $rules->runs, 'Not while the update is pending');
        } finally {
            $plugin->schemaVersion = $schema;
        }
        $rules->maybeTick();
        $this->assertSame(1, $rules->runs, 'Once it has run');
        $this->minuteIsUp();
    }

    private function minuteIsUp(): void
    {
        ABTestCraft::getInstance()->state->set(TestRulesService::TICK_STATE_KEY, (string) (time() - 61));
    }

    /**
     * During a web request the check runs when the action finishes: before
     * Craft's after-request callbacks, where Craft Cloud sends the cache
     * purges for pages a scheduled start invalidated. Once per request.
     */
    public function testTheCheckRunsBeforeAfterRequestCallbacks(): void
    {
        $plugin = \livehand\abtestcraft\ABTestCraft::getInstance();
        $rulesBefore = $plugin->rules;
        $ran = new \ReflectionProperty($plugin, 'requestChecksRan');
        $order = new \ArrayObject();
        $plugin->set('rules', new class ($order) extends TestRulesService {
            public function __construct(private \ArrayObject $order)
            {
                parent::__construct();
            }

            public function maybeTick(): void
            {
                $this->order[] = 'check';
            }
        });
        $app = Craft::$app;
        $stateBefore = $app->state;
        try {
            $ran->setValue($plugin, false);
            $plugin->registerRequestChecks();
            $app->state = \yii\base\Application::STATE_HANDLING_REQUEST;
            $app->onAfterRequest(function () use ($order) {
                $order[] = 'after-request callback';
            });

            $app->trigger(\yii\base\Application::EVENT_AFTER_ACTION);
            $app->state = \yii\base\Application::STATE_AFTER_REQUEST;
            $app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);

            $this->assertSame(['check', 'after-request callback'], $order->getArrayCopy());

            // A request that ends without its action finishing still gets the check
            $ran->setValue($plugin, false);
            $order->exchangeArray([]);
            $app->trigger(\yii\base\Application::EVENT_AFTER_REQUEST);
            $this->assertSame(['check'], $order->getArrayCopy());
        } finally {
            $app->off(\yii\base\Application::EVENT_AFTER_ACTION, [$plugin, 'runRequestChecks']);
            $app->off(\yii\base\Application::EVENT_AFTER_REQUEST, [$plugin, 'runRequestChecks']);
            $app->state = $stateBefore;
            $ran->setValue($plugin, false);
            $plugin->set('rules', $rulesBefore);
        }
    }

    /**
     * R10: a page view's check spends a set time on the tests' rules (with
     * 150 running tests and a million orders all of them took 1.5 s) and the
     * next one carries on where it stopped; cron's check does every test
     */
    public function testAPageViewsCheckTakesTurnsThroughTheTests(): void
    {
        $plugin = ABTestCraft::getInstance();
        $testsBefore = $plugin->tests;
        $running = array_map(fn(int $id) => new Test(['id' => $id, 'status' => Test::STATUS_RUNNING]), [7, 3, 12]);
        $plugin->set('tests', new class ($running) extends TestsService {
            /** @param Test[] $running */
            public function __construct(private array $running)
            {
                parent::__construct();
            }

            public function getTestsByStatus(string $filter = 'active', int|string|null $siteId = null): array
            {
                return $this->running;
            }
        });
        $rules = new class extends TestRulesService {
            /** @var int[] */
            public array $checked = [];

            public function checkTest(Test $test): ?string
            {
                $this->checked[] = $test->id;
                return null;
            }
        };
        try {
            $plugin->state->set(TestRulesService::CURSOR_STATE_KEY, '0');
            // No time to spare: one test each time, in turn, starting again after the last
            foreach (range(1, 4) as $i) {
                $rules->checkRunningTests(0.0);
            }
            $this->assertSame([3, 7, 12, 3], $rules->checked);

            // Cron's check: every test
            $rules->checked = [];
            $rules->checkRunningTests();
            $this->assertSame([3, 7, 12], $rules->checked);
        } finally {
            $plugin->set('tests', $testsBefore);
            Craft::$app->getDb()->createCommand()
                ->delete('{{%abtestcraft_state}}', ['key' => TestRulesService::CURSOR_STATE_KEY])->execute();
        }
    }

    /**
     * Two requests at once don't both run it
     */
    public function testOneCheckAtATime(): void
    {
        $rules = new class extends TestRulesService {
            public int $runs = 0;

            public function tick(?float $budget = null): array
            {
                $this->runs++;
                return [];
            }
        };
        Craft::$app->getCache()->delete('abtestcraft_rules_tick');
        $this->minuteIsUp();

        // Another request is running the check
        $mutex = Craft::$app->getMutex();
        $this->assertTrue($mutex->acquire('abtestcraft_rules_tick'));
        try {
            $rules->maybeTick();
            $this->assertSame(0, $rules->runs);
        } finally {
            $mutex->release('abtestcraft_rules_tick');
        }

        $rules->maybeTick();
        $this->assertSame(1, $rules->runs);
        Craft::$app->getCache()->delete('abtestcraft_rules_tick');
        $this->minuteIsUp();
    }
}
