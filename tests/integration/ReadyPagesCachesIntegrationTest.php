<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\events\InvalidateElementCachesEvent;
use craft\helpers\FileHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\CacheTags;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\readypages\OtherTables;
use livehand\abtestcraft\readypages\SitesTurn;
use livehand\abtestcraft\services\StateService;
use livehand\abtestcraft\tests\Support\ReadyVisits;
use livehand\abtestcraft\tests\Support\RequestEnd;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\caching\Cache;
use yii\caching\CacheInterface;
use yii\caching\FileCache;
use yii\db\Connection;
use yii\db\Exception as DbException;
use yii\queue\ExecEvent;
use yii\queue\Queue;

/**
 * Tested pages kept ready (ReadyPagesService) on servers that don't share Craft's cache, and with commands that have
 * none or can't write to it: what changes there is seen here at once too
 */
final class ReadyPagesCachesIntegrationTest extends Unit
{
    use ReadyVisits;

    private const ADDS_A_ROW = "INSERT INTO %s ([[hours]]) VALUES ('second')";

    /** The site's code for keepReady(): Craft's cache is where cacheInDatabase() puts it */
    private const CACHE_IN_DATABASE = "Craft::\$app->set('cache', new craft\\cache\\DbCache(['gcProbability' => 0]));";

    /** ... and for addresses with `server=2`, another server's */
    private const SECOND_SERVER = <<<'PHP'
        if (str_contains($_SERVER['QUERY_STRING'] ?? '', 'server=2')) {
            Craft::$app->set('cache', new yii\caching\ArrayCache());
        }
        PHP;

    /** @param string $sql With %s for the table showTable() made */
    private function changeTable(string $sql = "UPDATE %s SET [[hours]] = 'second'"): void
    {
        $sql = sprintf($sql, self::TABLE);
        $this->notInAPageView(static fn() => Craft::$app->getDb()->createCommand($sql)->execute());
    }

    /** Craft keeps what it knows of the database's tables in its cache, unless it's in dev mode, and now it's not known */
    private function asOnALiveSite(\Closure $do): void
    {
        $db = Craft::$app->getDb();
        $before = $db->enableSchemaCache;
        $db->getSchema()->refresh();
        $db->enableSchemaCache = true;
        try {
            $do();
        } finally {
            $db->enableSchemaCache = $before;
        }
    }

    /** (Which whatever a test does itself would be taken for) */
    private function notInAPageView(\Closure $do): void
    {
        $before = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $do();
        } finally {
            $_SERVER = $before;
        }
    }

    /** @dataProvider changes */
    public function testAChangeOnAnotherServerIsSeenAtOnce(\Closure $change, string $before, string $after): void
    {
        $this->keepReady();
        $this->pages['draft'] = $this->variantDraft('Our variant');
        $test = $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $this->pages['draft']->draftId]);
        $this->showTable('first');
        $this->assertStringContainsString($before, $this->makeReady()['body']);
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->elsewhere(fn() => $change->call($this, $test));
        foreach (self::NEXT_VISITORS as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString($after, $response['body']);
        }
        $this->later(61);
        $this->visit(4);
        $ready = $this->visit(5);
        $this->assertTrue(self::isReady($ready));
        $this->assertStringContainsString($after, $ready['body']);
    }

    /** @return array<string, array{\Closure, string, string}> */
    public static function changes(): array
    {
        $title = static fn(string $title) => "<h1 id=\"page-title\">$title</h1>";
        $edit = function (): void {
            $this->pages['draft']->title = 'Edited';
            $this->assertTrue(Craft::$app->getElements()->saveElement($this->pages['draft']));
        };

        return [
            'an edit' => [$edit, $title('Our variant'), $title('Edited')],
            'an edit in a transaction' => [
                function () use ($edit): void {
                    $transaction = Craft::$app->getDb()->beginTransaction();
                    $edit->call($this);
                    $transaction->commit();
                },
                $title('Our variant'),
                $title('Edited'),
            ],
            "a table of the site's own" => [
                fn() => $this->changeTable(),
                '<p id="extra">first</p>',
                '<p id="extra">second</p>',
            ],
            "the test's goals" => [
                fn(Test $test) => ABTestCraft::getInstance()->goals->saveGoalsForTest($test, [
                    ['goalType' => Goal::TYPE_EMAIL, 'isEnabled' => true],
                ]),
                '"goals":{"phone"',
                '"goals":{"email"',
            ],
        ];
    }

    /**
     * Each of the other caches' pages would be made again
     */
    public function testWhatVisitorsDontSeeIsntTold(): void
    {
        $this->keepReady();
        $this->pages['draft'] = $this->variantDraft('Our variant');
        $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $this->pages['draft']->draftId]);
        $guide = $this->guidePage('Another page');
        $this->makeReady();

        $this->elsewhere(function () use ($guide): void {
            // An editor writes, and Craft saves what they have so far
            $writing = Craft::$app->getDrafts()->createDraft($guide, null, provisional: true);
            $writing->title = 'What they have so far';
            $this->assertTrue(Craft::$app->getElements()->saveElement($writing));
            Craft::$app->getRevisions()->createRevision($guide);
        });
        $hasEvent = property_exists(InvalidateElementCachesEvent::class, 'element');
        $this->assertSame($hasEvent, self::isReady($this->visit(1)), '(Before 5.2 Craft doesn\'t say which draft it is)');

        $this->elsewhere(fn() => $this->changeTitle((int) $guide->id, 'Now they saved it'));
        $this->assertFalse(self::isReady($this->visit(2)), 'It could be on the page');
    }

    /**
     * An address of the site's own can start an import, as a scheduled job opens it. That's no page view. (In one of
     * those, a plugin may count how often the page was seen: the other server's pages stay as they are.)
     */
    public function testWhatAnAddressOfTheSitesOwnChangesIsSeenAtOnce(): void
    {
        $module = var_export(CRAFT_TESTS_PATH . '/_support/site/hours.php', true);
        $this->keepReady([], "require_once $module; " . self::SECOND_SERVER);
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $counts = "UPDATE {{%opening_hours}} SET [[hours]] = [[hours]]";
        $this->addToPage(file_get_contents(end($this->templates))
            . "{% if craft.app.request.getQueryParam('counts') %}"
            . "{% do craft.app.db.createCommand('$counts').execute() %}{% endif %}");
        $this->assertSame('first', $this->extra($this->makeReady()));

        $this->assertSame(200, $this->get('/pages/contact?counts=1&server=2')['status']);
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->assertSame(['did' => 'added', 'id' => 2], $this->get('/hours/add?server=2')['json']);
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('added', $this->extra($response));
    }

    /**
     * A command run by a user who mayn't change the files of the web server's
     */
    public function testAChangeTheCacheCantBeToldIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->makeReady();
        $ours = Craft::$app->getCache();
        $readOnly = new class (['cachePath' => $ours->cachePath, 'keyPrefix' => $ours->keyPrefix]) extends FileCache {
            protected function setValue($key, $value, $duration)
            {
                return false;
            }
        };
        usleep(1_100_000);
        $changes = [
            'Edited' => fn() => $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited'),
            'second' => $this->changeTable(...),
        ];
        foreach ($changes as $new => $change) {
            $this->assertTrue(self::isReady($this->visit(1)));
            $this->elsewhere($change, $readOnly);
            foreach (self::NEXT_VISITORS as $who) {
                $response = $this->visit($who);
                $this->assertFalse(self::isReady($response));
                $this->assertStringContainsString(">$new<", $response['body']);
            }
            $this->later(61);
            $this->visit(4);
        }
    }

    /**
     * As on Craft Cloud without Valkey. What a page is made from and what's kept of it are asked for on one connection.
     */
    public function testPagesAreReadyWithTheCacheInTheDatabase(): void
    {
        $cache = $this->cacheInDatabase();
        $this->keepReady([], self::CACHE_IN_DATABASE);
        $this->elsewhere(function (): void {
            $this->createTest(['trafficSplit' => 100]);
            $this->showTable('first');
            $this->makeReady();
            $changes = [
                'Edited' => fn() => $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited'),
                'second' => fn() => $this->changeTable(self::ADDS_A_ROW),
            ];
            foreach ($changes as $new => $change) {
                $this->assertTrue(self::isReady($this->visit(1)));
                $change();
                $response = $this->visit(2);
                $this->assertFalse(self::isReady($response));
                $this->assertStringContainsString(">$new<", $response['body']);
                $this->visit(3);
                $this->later(61);
                $this->visit(4);
            }
            $this->assertTrue(self::isReady($this->visit(5)));
        }, $cache);
    }

    /**
     * Craft's cache in the database answers "it's there already" with a failed statement and a warning in the site's
     * log, the whole request with it: not at every visit
     *
     * @dataProvider sitesWithAndWithoutPages
     */
    public function testTheSitesLogStaysQuietWithTheCacheInTheDatabase(string $code, bool $isReady): void
    {
        $cache = $this->cacheInDatabase();
        $count = <<<'PHP'
            Craft::$app->set('cache', new class(['gcProbability' => 0]) extends craft\cache\DbCache {
                public int $warnings = 0;
                protected function addValue($key, $value, $duration): bool {
                    $isAdded = parent::addValue($key, $value, $duration);
                    $this->warnings += $isAdded ? 0 : 1;
                    return $isAdded;
                }
            });
            yii\base\Event::on(craft\web\Response::class, 'afterPrepare', static function (yii\base\Event $event): void {
                // (A header that isn't kept with the page)
                $event->sender->getHeaders()->set('X-Runtime', (string) Craft::$app->getCache()->warnings);
            });
            PHP;
        $this->addToPage(self::SLOWLY);
        $this->keepReady([], $count . $code);
        $this->elsewhere(function () use ($isReady): void {
            $this->createTest(['trafficSplit' => 100]);
            $this->visit(9);
            $responses = [$this->visit(1), $this->visit(2)];
            $this->later(61);
            array_push($responses, $this->visit(3), $this->visit(4));
            $this->assertSame($isReady, self::isReady($responses[3]));
            // It's due: one of them has it made again, and whoever comes meanwhile gets this one
            $this->later(301);
            $responses[] = $this->visit(1, meanwhile: function () use (&$responses): void {
                array_push($responses, $this->visit(2), $this->visit(3));
            });
            $this->assertSame($isReady, self::isReady($responses[4]));
            $this->assertSame(
                array_fill(0, 7, '0'),
                array_map(static fn(array $response) => $response['headers']['x-runtime'], $responses),
            );
        }, $cache);
    }

    /** @return array<string, array{string, bool}> The site's code, and whether it has ready pages */
    public static function sitesWithAndWithoutPages(): array
    {
        return [
            'with ready pages' => ['', true],
            'with an obstacle' => [
                "yii\\base\\Event::on(craft\\controllers\\TemplatesController::class, 'beforeAction', 'is_object');",
                false,
            ],
        ];
    }

    /**
     * A plugin or module that adds a row asks for its ID next, and Craft for a new entry's. MySQL only has that until
     * the next statement, so none of ours may come in between. Postgres has the last one that any table gave a row, if
     * it isn't asked for a certain table's, so none of ours may take one.
     *
     * @dataProvider caches
     * @param \Closure(self): CacheInterface $cache
     */
    public function testWhoeverAddsARowGetsItsId(\Closure $cache): void
    {
        $this->keepReady();
        $this->showTable('first');
        // (The first change of all is added, and the next ones replace it)
        ABTestCraft::getInstance()->state->delete(OtherCaches::LAST_CHANGE);
        $add = function (int $id): void {
            $db = Craft::$app->getDb();
            $before = $this->lastChange();
            $this->changeTable(self::ADDS_A_ROW);
            $this->assertSame([$id, $id], [(int) $db->getLastInsertID(), (int) $db->getLastInsertID(self::TABLE)]);
            SitesTurn::end();
            $this->assertNotSame($before, $this->lastChange());
        };
        $this->elsewhere(function () use ($add): void {
            $this->notInAPageView(static fn() => array_map($add, [2, 3]));
            $this->guidePage('A new page');
        }, $this->withPages($cache($this)));
    }

    /** @return array<string, array{\Closure}> */
    public static function caches(): array
    {
        return [
            "with Craft's cache in the database" => [static fn(self $test) => $test->cacheInDatabase()],
            'with another cache' => [static fn() => new ArrayCache()],
            'while others change something too, and are quicker' => [static fn() => new class () extends ArrayCache {
                public function set($key, $value, $duration = null, $dependency = null)
                {
                    // It's about to write down its new name
                    if (str_starts_with((string) $key, 'abtestcraft.newChange.')) {
                        $theirs = clone Craft::$app->getDb();
                        $name = ['value' => 'Theirs ' . random_int(0, PHP_INT_MAX)];
                        $theirs->createCommand()->update(StateService::TABLE, $name, ['key' => OtherCaches::LAST_CHANGE])->execute();
                        $theirs->close();
                    }

                    return parent::set($key, $value, $duration, $dependency);
                }
            }],
        ];
    }

    /**
     * On MySQL others are told of a new row once whoever added it had the chance to ask for its ID
     *
     * @dataProvider waysToGoOn
     * @param \Closure(\Closure(): void): void $goOn Adds a row by what it's given, and goes on
     */
    public function testOthersAreToldOfANewRowHoweverTheSiteGoesOn(\Closure $goOn): void
    {
        $this->keepReady();
        $this->showTable('first');
        $add = function (): void {
            $before = $this->lastChange();
            $this->changeTable(self::ADDS_A_ROW);
            if (Craft::$app->getDb()->getIsMysql()) {
                $this->assertSame($before, $this->lastChange(), 'Not yet');
            }
        };
        foreach ([new ArrayCache(), $this->cacheInDatabase()] as $cache) {
            $this->elsewhere(function () use ($goOn, $add, $cache): void {
                $before = $this->lastChange();
                $this->notInAPageView(static fn() => $goOn($add));
                $this->assertNotSame($before, $this->lastChange());
                $this->assertNotSame('0 0', $cache->get($this->tableKey($cache)), "This one's pages too");
            }, $this->withPages($cache));
        }
    }

    /** @return array<string, array{\Closure}> */
    public static function waysToGoOn(): array
    {
        return [
            'with another statement' => [function (\Closure $add): void {
                $add();
                Craft::$app->getDb()->createCommand('SELECT 1')->queryScalar();
            }],
            "with a transaction that's undone" => [function (\Closure $add): void {
                $add();
                Craft::$app->getDb()->beginTransaction()->rollBack();
            }],
            'when its transaction is over' => [function (\Closure $add): void {
                $transaction = Craft::$app->getDb()->beginTransaction();
                $add();
                $transaction->commit();
            }],
            'when the request is over' => [function (\Closure $add): void {
                $add();
                RequestEnd::reach();
            }],
            // (A worker's request isn't over for days)
            'when the queue job is over' => [function (\Closure $add): void {
                $add();
                Event::trigger(Queue::class, Queue::EVENT_AFTER_EXEC, new ExecEvent());
            }],
            'with the end of a transaction that it began itself' => [function (\Closure $add): void {
                $send = static fn(string $sql) => Craft::$app->getDb()->createCommand($sql)->execute();
                $send('START TRANSACTION');
                $add();
                $send('COMMIT');
            }],
            "... with PDO's own methods, when the request is over" => [function (\Closure $add): void {
                Craft::$app->getDb()->pdo->beginTransaction();
                $add();
                Craft::$app->getDb()->pdo->commit();
                RequestEnd::reach();
            }],
        ];
    }

    /** The same in a request of its own, and in one whose code just ends it */
    public function testOthersAreToldOfTheLastThingARequestAdds(): void
    {
        $this->keepReady([], sprintf('require_once %s;', var_export(CRAFT_TESTS_PATH . '/_support/site/hours.php', true)));
        $this->showTable('first');
        foreach (['' => ['did' => 'added', 'id' => 2], '?leave=1' => null] as $query => $answer) {
            $before = $this->lastChange();
            $response = $this->request('GET', "/actions/hours/hours/add$query", [], [], self::BROWSER);
            $this->assertSame($answer, $response['json']);
            $this->assertNotSame($before, $this->lastChange());
        }
        $rows = (new Query())->from(self::TABLE)->count();
        $this->assertSame(3, (int) $rows);
    }

    /**
     * Whatever the plugin wrote in a transaction that the site began by itself would keep everyone else's changes
     * waiting until it's over. And if one of its statements waited too long, Postgres would undo all the site did.
     *
     * @dataProvider ownTransactions
     * @param \Closure(Connection): mixed $begin
     * @param \Closure(Connection): mixed $commit
     */
    public function testNothingIsWrittenInATransactionOfTheSites(\Closure $begin, \Closure $commit): void
    {
        $this->keepReady();
        $this->showTable('first');
        OtherCaches::tell();
        foreach ([new ArrayCache(), $this->cacheInDatabase()] as $cache) {
            $this->elsewhere(fn() => $this->notInAPageView(function () use ($begin, $commit, $cache): void {
                $db = Craft::$app->getDb();
                $rows = (new Query())->from(self::TABLE);
                $count = (int) $rows->count();
                $before = $this->lastChange();
                // Another server is telling of a change just now
                $theirs = clone $db;
                $telling = $theirs->beginTransaction();
                $isLast = ['key' => OtherCaches::LAST_CHANGE];
                $theirs->createCommand()->update(StateService::TABLE, ['value' => 'Theirs'], $isLast)->execute();

                $begin($db);
                $this->changeTable();
                $this->changeTable(self::ADDS_A_ROW);
                $this->changeTable();
                $telling->rollBack();
                $this->assertSame($before, $this->lastChange(), 'Not yet');
                $commit($db);
                $this->assertSame($count + 1, (int) $rows->count());
                $this->assertNotSame($before, $this->lastChange());
                $this->assertNotSame('0 0', $cache->get($this->tableKey($cache)), "This one's pages too");
                $theirs->close();
            }), $this->withPages($cache));
        }
    }

    /**
     * While a site has a table of its own locked, MySQL lets it reach no other one, Craft's cache there included. And
     * it may never unlock it.
     *
     * @group needs-mysql
     * @dataProvider whereTheCacheIs
     */
    public function testAChangeWhileTheSiteHasATableLockedIsSeenAtOnce(bool $isInDatabase): void
    {
        $this->keepReady([], $isInDatabase ? self::CACHE_IN_DATABASE : '');
        $this->elsewhere(function (): void {
            $this->createTest(['trafficSplit' => 100]);
            $this->showTable('first');
            $this->makeReady();
            $this->assertTrue(self::isReady($this->visit(1)));

            $before = $this->lastChange();
            $db = Craft::$app->getDb();
            $db->createCommand('LOCK TABLES ' . self::TABLE . ' WRITE')->execute();
            try {
                $this->asOnALiveSite(fn() => $this->changeTable());
                $this->assertNotSame($before, $this->lastChange());
            } finally {
                $db->createCommand('UNLOCK TABLES')->execute();
            }
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString('>second<', $response['body']);
        }, $isInDatabase ? $this->cacheInDatabase() : Craft::$app->getCache());
    }

    /** Another server has the plugin's table locked for longer than this one waits for it */
    public function testWhatOthersCouldntBeToldTheyreToldInTheEnd(): void
    {
        $this->keepReady();
        $this->showTable('first');
        OtherCaches::tell();
        $before = $this->lastChange();
        $theirs = clone Craft::$app->getDb();
        $telling = $theirs->beginTransaction();
        $isLast = ['key' => OtherCaches::LAST_CHANGE];
        $theirs->createCommand()->update(StateService::TABLE, ['value' => 'Theirs'], $isLast)->execute();
        $this->changeTable();
        $telling->rollBack();
        $theirs->close();
        $this->assertSame($before, $this->lastChange());

        $this->notInAPageView(static fn() => RequestEnd::reach());
        $this->assertNotSame($before, $this->lastChange());
    }

    /**
     * Redis is restarted while a script is at work, say
     *
     * @dataProvider changesWithoutTheCache
     * @param \Closure(self): string $change Gives what the page shows from then on
     */
    public function testAChangeWhileTheCacheIsAwayIsSeenOnceItsBack(\Closure $change): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $new = '';
        $isAway = static fn() => throw new DbException('Connection refused');
        $this->elsewhere(function () use ($change, &$new): void {
            $new = $change($this);
        }, new class ($isAway) extends Cache {
            public function __construct(private readonly \Closure $isAway)
            {
                parent::__construct();
            }

            protected function getValue($key)
            {
                return ($this->isAway)();
            }

            protected function setValue($key, $value, $duration)
            {
                return ($this->isAway)();
            }

            protected function addValue($key, $value, $duration)
            {
                return ($this->isAway)();
            }

            protected function deleteValue($key)
            {
                return ($this->isAway)();
            }

            protected function flushValues()
            {
                return ($this->isAway)();
            }
        });
        $response = $this->visit(2);
        $this->assertSame($new === 'Variant page', self::isReady($response));
        $this->assertStringContainsString(">$new<", $response['body']);
    }

    /** @return array<string, array{\Closure}> */
    public static function changesWithoutTheCache(): array
    {
        return [
            'of a row' => [static function (self $test): string {
                $test->asOnALiveSite(static fn() => $test->changeTable());

                return 'second';
            }],
            'in a transaction' => [static function (self $test): string {
                $test->asOnALiveSite(static function () use ($test): void {
                    $transaction = Craft::$app->getDb()->beginTransaction();
                    $test->changeTable();
                    $transaction->commit();
                });

                return 'second';
            }],
            'in one the site began by itself' => [static function (self $test): string {
                $test->asOnALiveSite(static function () use ($test): void {
                    Craft::$app->getDb()->createCommand('START TRANSACTION')->execute();
                    $test->changeTable();
                    Craft::$app->getDb()->createCommand('COMMIT')->execute();
                });

                return 'second';
            }],
            // (Craft fails: newer ones before it's saved, others after that)
            'of an entry' => [static function (self $test): string {
                $page = $test->pages['variant-page'];
                try {
                    $test->changeTitle((int) $page->id, 'Edited');
                    $test->fail('Without the cache?');
                } catch (DbException) {
                    $where = ['elementId' => $page->id, 'siteId' => $page->siteId];

                    return (new Query())->select('title')->from(Table::ELEMENTS_SITES)->where($where)->scalar();
                }
            }],
        ];
    }

    /**
     * An import empties its table and fails while it fills it again. MySQL ended its transaction as it was emptied, so
     * nothing is undone.
     *
     * @group needs-mysql
     */
    public function testWhatMysqlCommitsByItselfIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->createTable('{{%new_hours}}', ['id' => 'pk']);
        $this->makeReady();
        $db = Craft::$app->getDb();
        $import = $db->beginTransaction();
        $this->changeTable();
        $this->assertTrue(self::isReady($this->visit(1)));
        $db->createCommand()->truncateTable('{{%new_hours}}')->execute();
        foreach (['second' => null, 'third' => "UPDATE %s SET [[hours]] = 'third'"] as $new => $sql) {
            if ($sql !== null) {
                $this->changeTable($sql);
            }
            foreach (self::NEXT_VISITORS as $who) {
                $response = $this->visit($who);
                $this->assertFalse(self::isReady($response));
                $this->assertStringContainsString(">$new<", $response['body']);
            }
            $this->later(61);
            $this->visit(4);
            $this->assertTrue(self::isReady($this->visit(5)));
        }
        $import->rollBack();
    }

    /** @return array<string, array{bool}> */
    public static function whereTheCacheIs(): array
    {
        return ['cache in files' => [false], 'cache in the database' => [true]];
    }

    /** The name of the last change others were told of, as they ask for it: on another connection */
    private function lastChange(): ?string
    {
        $theirs = clone Craft::$app->getDb();
        try {
            $value = (new Query())->select(['value'])->from(StateService::TABLE)->where(['key' => OtherCaches::LAST_CHANGE]);

            return $value->scalar($theirs) ?: null;
        } finally {
            $theirs->close();
        }
    }

    /** A cache with a page that shows the site's own table */
    private function withPages(CacheInterface $cache): CacheInterface
    {
        $cache->set(CacheTags::keys($cache, [OtherCaches::TAG])[0], microtime());
        $cache->set($this->tableKey($cache), '0 0');

        return $cache;
    }

    /** Where a cache has when the site's own table last changed */
    private function tableKey(CacheInterface $cache): string
    {
        $table = Craft::$app->getDb()->getSchema()->getRawTableName(self::TABLE);

        return CacheTags::keys($cache, OtherTables::tags([$table]))[0];
    }

    /**
     * A page few people open has long run out in the cache when the next one comes, and is stored there once more.
     * (Before Yii 2.0.52, Craft's file cache can't read it in the same request: it's not a cache that keeps nothing.)
     */
    public function testAPageThatRanOutInTheCacheIsKeptAgain(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->later(7200);
        $isPage = static fn(string $file) => str_contains((string) file_get_contents($file), '"isCompressed"');
        $files = array_filter(FileHelper::findFiles(Craft::$app->getCache()->cachePath), $isPage);
        $this->assertNotSame([], $files);
        array_map(static fn(string $file) => touch($file, time() - 10), $files);

        $this->assertFalse(self::isReady($this->visit(2)));
        $this->assertTrue(self::isReady($this->visit(3)));
        $new = ['DNT: 1'];
        $this->assertFalse(self::isReady($this->visit(4, headers: $new)), 'Nobody like them has been seen');
        $this->assertTrue(self::isReady($this->visit(5, headers: $new)), 'It still learns who else gets the page');
    }

    /** Whether a server's cache missed a change, as the next view of a ready page there would find out */
    private function hasMissedOne(CacheInterface $cache): bool
    {
        $this->elsewhere(static function () use ($cache, &$hasMissedOne, &$isDropped): void {
            $before = CacheTags::timeOf(OtherCaches::TAG);
            $hasMissedOne = OtherCaches::hasMissedOne($cache->get(OtherCaches::LAST_CHANGE));
            $isDropped = CacheTags::timeOf(OtherCaches::TAG) !== $before;
        }, $cache);
        $this->assertSame($hasMissedOne, $isDropped);

        return $hasMissedOne;
    }

    /**
     * One change is enough to drop its pages, once
     */
    public function testACacheNoticesWhatOnlyOthersWereTold(): void
    {
        $this->keepReady();
        $caches = ['a' => self::cacheWithPages(), 'b' => self::cacheWithPages(), 'none' => new ArrayCache()];
        array_map($this->hasMissedOne(...), array_slice($caches, 0, 2));
        $told = [
            ['a', ['b']],
            ['a', ['b']],
            ['b', ['a']],
            ['none', ['a', 'b']],
            ['none', ['a', 'b']],
            ['b', ['a']],
        ];
        foreach ($told as [$by, $missedBy]) {
            $this->elsewhere(static fn() => OtherCaches::tell(), $caches[$by]);
            foreach (['a', 'b'] as $name) {
                $isMissed = in_array($name, $missedBy, true);
                $this->assertSame($isMissed, $this->hasMissedOne($caches[$name]), "$by was told, not $name?");
                $this->assertFalse($this->hasMissedOne($caches[$name]));
            }
        }
        $this->elsewhere(static fn() => OtherCaches::tell(isToldHere: false), $caches['b']);
        $this->assertTrue($this->hasMissedOne($caches['a']));
        $this->assertTrue($this->hasMissedOne($caches['b']), 'It couldn\'t be told either');

        $this->elsewhere(fn() => $this->assertSame(
            gethostname() . ' (cli)',
            OtherCaches::lastMissed()['by'] ?? null,
        ), $caches['b']);
    }

    /**
     * Its own change isn't the only one it needs to know
     */
    public function testACacheThatWasToldStillNoticesWhatItMissedBefore(): void
    {
        $this->keepReady();
        [$a, $b] = [self::cacheWithPages(), self::cacheWithPages()];
        array_map($this->hasMissedOne(...), [$a, $b]);
        $this->elsewhere(static fn() => OtherCaches::tell(), $a);
        $this->elsewhere(function (): void {
            $before = CacheTags::timeOf(OtherCaches::TAG);
            OtherCaches::tell();
            $this->assertNotSame($before, CacheTags::timeOf(OtherCaches::TAG));
        }, $b);
        $this->assertFalse($this->hasMissedOne($b));
        $this->assertTrue($this->hasMissedOne($a));
    }

    /** The one before the last change: its name was in the database until then, and this cache knew it */
    public function testABackupThatsPutBackIsNoticed(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $title = fn(string $title) => $this->changeTitle((int) $this->pages['variant-page']->id, $title);
        $title('Before');
        $state = ABTestCraft::getInstance()->state;
        $backup = $state->get(OtherCaches::LAST_CHANGE);
        // (That's more than a moment ago)
        Craft::$app->getCache()->delete(OtherCaches::keyOfNew($backup));
        $title('After');
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $state->set(OtherCaches::LAST_CHANGE, $backup);
        foreach (self::NEXT_VISITORS as $who) {
            $this->assertFalse(self::isReady($this->visit($who)));
        }
        $this->later(61);
        $this->visit(4);
        $this->assertTrue(self::isReady($this->visit(5)));
    }

    public function testChangesOnTwoServersAtTheSameTimeAreBothNoticed(): void
    {
        $this->keepReady();
        [$a, $b] = [self::cacheWithPages(), self::cacheWithPages()];
        array_map($this->hasMissedOne(...), [$a, $b]);
        // B's change gets its name just after A read the last one
        $this->meanwhile(fn() => $this->elsewhere(static fn() => OtherCaches::tell(), $b), function () use ($a): void {
            $this->elsewhere(function (): void {
                $before = CacheTags::timeOf(OtherCaches::TAG);
                OtherCaches::tell();
                $this->assertNotSame($before, CacheTags::timeOf(OtherCaches::TAG), 'B\'s change');
            }, $a);
        });
        $this->assertFalse($this->hasMissedOne($a));
        $this->assertTrue($this->hasMissedOne($b), 'A\'s change');
    }

    /**
     * ... and on one server nobody missed anything: two orders in a shop, or two processes of an import
     *
     * @dataProvider moments
     */
    public function testChangesOnOneServerAtTheSameTimeArentMissed(bool $isWhileLooking): void
    {
        $this->keepReady();
        $another = static fn() => OtherCaches::tell();
        $cache = new class () extends ArrayCache {
            public ?\Closure $beforeWriting = null;

            public function set($key, $value, $duration = null, $dependency = null)
            {
                if ($key === OtherCaches::LAST_CHANGE) {
                    [$do, $this->beforeWriting] = [$this->beforeWriting, null];
                    $do?->__invoke();
                }

                return parent::set($key, $value, $duration, $dependency);
            }
        };
        $cache->set(CacheTags::keys($cache, [OtherCaches::TAG])[0], microtime());
        $other = self::cacheWithPages();
        array_map($this->hasMissedOne(...), [$cache, $other]);

        $this->elsewhere(function () use ($cache, $another, $isWhileLooking): void {
            $before = CacheTags::timeOf(OtherCaches::TAG);
            if ($isWhileLooking) {
                $this->meanwhile($another, $another);
            } else {
                $cache->beforeWriting = $another;
                $another();
            }
            $this->assertSame($before, CacheTags::timeOf(OtherCaches::TAG), 'Its pages were dropped');
            $this->assertNull(OtherCaches::lastMissed());
            $last = ABTestCraft::getInstance()->state->get(OtherCaches::LAST_CHANGE);
            $this->assertSame([$last], $cache->get(OtherCaches::LAST_CHANGE));

            // Someone opens a page: what the cache knows is read first, and then the database
            $known = $cache->get(OtherCaches::LAST_CHANGE);
            $another();
            $this->assertFalse(OtherCaches::hasMissedOne($known));
        }, $cache);
        $this->assertTrue($this->hasMissedOne($other), 'Another server still did');
    }

    /** @return array<string, array{bool}> */
    public static function moments(): array
    {
        return ['as it looks what the last one was' => [true], 'as it writes down its own' => [false]];
    }

    /** Something else happens right after the last change's name was read once */
    private function meanwhile(\Closure $something, \Closure $do): void
    {
        $plugin = ABTestCraft::getInstance();
        $state = $plugin->state;
        $plugin->set('state', new class ($something) extends StateService {
            public function __construct(private ?\Closure $meanwhile)
            {
                parent::__construct();
            }

            public function get(string $key): ?string
            {
                $value = parent::get($key);
                [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                $meanwhile?->__invoke();

                return $value;
            }
        });
        try {
            $do();
        } finally {
            $plugin->set('state', $state);
        }
    }

    /**
     * What changed is only said to this server's cache. Others only know that something did.
     */
    public function testWhatIsntOnThePageOnlyDropsItWhenItsOnAnotherServer(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $change = static fn() => Craft::$app->getElements()->invalidateCachesForElementType(Asset::class);
        $change();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->elsewhere($change);
        $this->assertFalse(self::isReady($this->visit(2)));
    }
}
