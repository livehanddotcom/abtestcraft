<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\cache\DbCache;
use livehand\abtestcraft\services\TestRulesService;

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

                public function tick(): array
                {
                    $this->runs++;
                    return [];
                }
            };

            $rules->maybeTick();
            $this->assertSame(1, $rules->runs, 'The first request runs the check');
            $rules->maybeTick();
            $this->assertSame(1, $rules->runs, 'Not again within the minute');

            // The minute is up: the row has expired but is still in the table
            $db->createCommand()->update(self::TABLE, ['expire' => time() - 1])->execute();
            $this->assertNotFalse((new \craft\db\Query())->from(self::TABLE)->one());

            $rules->maybeTick();
            $this->assertSame(2, $rules->runs, 'The next request after the minute runs it');
            $rules->maybeTick();
            $this->assertSame(2, $rules->runs, 'And not again within the minute');
        } finally {
            Craft::$app->set('cache', $cacheBefore);
            $db->createCommand()->dropTable(self::TABLE)->execute();
        }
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
     * Two requests at once don't both run it
     */
    public function testOneCheckAtATime(): void
    {
        $rules = new class extends TestRulesService {
            public int $runs = 0;

            public function tick(): array
            {
                $this->runs++;
                return [];
            }
        };
        Craft::$app->getCache()->delete('abtestcraft_rules_tick');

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
    }
}
