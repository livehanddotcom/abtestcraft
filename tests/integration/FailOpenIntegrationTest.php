<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\StringHelper;
use craft\events\TemplateEvent;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\jobs\CheckTestRulesJob;
use livehand\abtestcraft\jobs\RebuildCascadeJob;
use livehand\abtestcraft\jobs\RecordActivityJob;
use livehand\abtestcraft\jobs\RecheckExcludedStatusesJob;
use livehand\abtestcraft\jobs\SendEmailJob;
use livehand\abtestcraft\jobs\UpdateVariantDraftsJob;
use livehand\abtestcraft\services\CascadeService;
use livehand\abtestcraft\services\ConsentService;
use livehand\abtestcraft\services\StateService;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\widgets\TestsWidget;
use livehand\abtestcraft\log\RecentProblemsTarget;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\variables\ABTestCraftVariable;
use craft\elements\Entry;

/**
 * R10: when the plugin's database work fails (a lock wait timeout or deadlock on its tables, a table lost in a partial
 * restore), visitors get the page as it would be without the plugin, never an error page, and the work the plugin
 * takes part in (a checkout, an editor's save) goes on without the plugin's part.
 */
class FailOpenIntegrationTest extends Unit
{
    private const PAGE = '<html><head></head><body><h1>The original</h1></body></html>';

    /** @var array<string, object> The plugin's own components, put back after each test */
    private array $saved = [];

    /** @var string[] State keys a test wrote */
    private array $stateKeys = [];

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach ($this->saved as $id => $component) {
            $plugin->set($id, $component);
        }
        $this->saved = [];
        if ($this->stateKeys !== []) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_state}}', ['key' => $this->stateKeys])->execute();
        }
        (new \ReflectionProperty(ABTestCraft::class, 'renderFailed'))->setValue($plugin, false);
    }

    public function testAFailureChoosingTheVersionShowsThePageAsItIs(): void
    {
        $plugin = ABTestCraft::getInstance();
        $this->swap('routing', new class extends RoutingService {
            public function handleBeforeRender(TemplateEvent $event, ?array $roles = null): void
            {
                // Half way through swapping in the variant
                $event->template = 'variant/_entry';
                $event->variables['entry'] = 'the variant';
                throw new \RuntimeException('R10 test: the plugin\'s tables are unreadable');
            }
        });

        $before = new TemplateEvent(['template' => 'pages/_entry', 'variables' => ['entry' => 'the original']]);
        $plugin->beforeRenderPage($before);

        $this->assertSame('pages/_entry', $before->template, 'The page\'s own template');
        $this->assertSame(['entry' => 'the original'], $before->variables, 'The page\'s own entry');

        // No tracking script on a page whose version wasn't chosen
        $after = new TemplateEvent(['template' => 'pages/_entry', 'output' => self::PAGE]);
        $plugin->afterRenderPage($after);
        $this->assertSame(self::PAGE, $after->output);
    }

    /**
     * R15-A1: `{% exit 404 %}` in a tested page's template makes Craft render its error page as a page template
     * too. The version was chosen again for it: variant visitors got the variant's template without its
     * variables (an error in production), and every visitor was counted twice.
     */
    public function testCraftsErrorPageIsLeftAsItIs(): void
    {
        $plugin = ABTestCraft::getInstance();
        $calls = new \ArrayObject();
        $this->swap('routing', new class($calls) extends RoutingService {
            public function __construct(private \ArrayObject $calls)
            {
                parent::__construct();
            }

            public function handleBeforeRender(TemplateEvent $event, ?array $roles = null): void
            {
                $this->calls[] = $event->template;
                $event->template = 'variant/_entry';
            }
        });
        $errorHandler = Craft::$app->getErrorHandler();
        $errorHandler->exception = new \yii\web\NotFoundHttpException();
        try {
            $error = new TemplateEvent(['template' => '404', 'variables' => ['statusCode' => 404]]);
            $plugin->beforeRenderPage($error);
        } finally {
            $errorHandler->exception = null;
        }
        $this->assertSame('404', $error->template);
        $this->assertSame([], $calls->getArrayCopy(), 'The version isn\'t chosen (or counted) again');

        $page = new TemplateEvent(['template' => 'pages/_entry', 'variables' => []]);
        $plugin->beforeRenderPage($page);
        $this->assertSame('variant/_entry', $page->template, 'Pages are still handled');
    }

    /**
     * R14-F2: the template helpers the README suggests for navigation run during the render, outside the plugin's
     * render handlers. A failure in them gives the page Craft's own answer, not an error page, and keeps it out of
     * page caches.
     */
    public function testAFailureInTheTemplateHelpersGivesCraftsOwnAnswer(): void
    {
        $this->swap('cascade', new class extends CascadeService {
            public function isVariantEntry(int $entryId, ?int $siteId = null): ?\livehand\abtestcraft\models\Test
            {
                throw new \RuntimeException('R14 test: the plugin\'s tables are unreadable');
            }
        });
        $entry = Entry::find()->section('*')->level(1)->hasDescendants()->status(null)->one()
            ?? Entry::find()->status(null)->one();
        $this->assertNotNull($entry);
        Craft::$app->getResponse()->getHeaders()->remove('Cache-Control');
        $variable = new ABTestCraftVariable();

        $this->assertFalse($variable->isVariantEntry($entry));
        $this->assertSame(
            array_map(fn($e) => $e->id, $entry->getChildren()->all()),
            array_map(fn($e) => $e->id, $variable->getChildren($entry)),
        );
        $this->assertSame('private, no-cache', Craft::$app->getResponse()->getHeaders()->get('Cache-Control'));
        Craft::$app->getResponse()->getHeaders()->remove('Cache-Control');
    }

    public function testAFailureAddingTheScriptLeavesThePageAsRendered(): void
    {
        $plugin = ABTestCraft::getInstance();
        $consent = new class extends ConsentService {
            public bool $called = false;

            public function getConsentScript(?string $endpoint = null): string
            {
                $this->called = true;
                throw new \RuntimeException('R10 test: the plugin\'s tables are unreadable');
            }
        };
        $this->swap('consent', $consent);

        $after = new TemplateEvent(['template' => 'pages/_entry', 'output' => self::PAGE]);
        $plugin->afterRenderPage($after);

        $this->assertTrue($consent->called, 'It failed while adding the script, not before');
        $this->assertSame(self::PAGE, $after->output);
    }

    public function testWithoutAFailureTheScriptIsAdded(): void
    {
        $after = new TemplateEvent(['template' => 'pages/_entry', 'output' => self::PAGE]);
        ABTestCraft::getInstance()->afterRenderPage($after);

        $this->assertStringContainsString('<script', $after->output, 'The page-visit beacon');
        $this->assertStringEndsWith('</body></html>', $after->output);
    }

    /**
     * Inside the caller's transaction (Commerce completing an order, Craft saving an entry), a failure must leave
     * that transaction working. Without a savepoint, Postgres aborts it and turns its COMMIT into a silent rollback:
     * R10 found a checkout whose order Commerce reported complete but never saved.
     */
    public function testAFailureInsideTheCallersTransactionLeavesItWorking(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $before = $this->stateKey();
        $inside = $this->stateKey();
        $after = $this->stateKey();

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $state->set($before, 'the caller\'s work before');
            $result = FailOpen::run('R10 test', function () use ($state, $inside) {
                $state->set($inside, 'the plugin\'s part');
                return (new Query())->from('{{%abtestcraft_r10_no_such_table}}')->all();
            }, 'fallback');
            $this->assertSame('fallback', $result);
            // Fails on Postgres if the failed statement aborted the transaction
            $state->set($after, 'the caller\'s work after');
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        $this->assertSame('the caller\'s work before', $state->get($before));
        $this->assertSame('the caller\'s work after', $state->get($after));
        $this->assertNull($state->get($inside), 'The plugin\'s own part rolled back');
    }

    /**
     * R13-F1: the plugin's own code often catches a database error itself and carries on (a counter that couldn't
     * be updated, a duplicate order row). On Postgres the savepoint is aborted all the same, so releasing it fails;
     * the savepoint must still be rolled back, or the caller's transaction stays aborted and its COMMIT is lost.
     */
    public function testAnErrorThePluginCaughtItselfStillLeavesTheCallersTransactionWorking(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $before = $this->stateKey();
        $after = $this->stateKey();

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $state->set($before, 'the caller\'s work before');
            $result = FailOpen::run('R13 test', function () {
                try {
                    (new Query())->from('{{%abtestcraft_r13_no_such_table}}')->all();
                } catch (\Throwable) {
                    // the plugin's own code swallowing it
                }
                return 'carried on';
            }, 'fallback');
            $this->assertContains($result, ['carried on', 'fallback']);
            $state->set($after, 'the caller\'s work after');
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $e;
        }

        $this->assertSame('the caller\'s work before', $state->get($before));
        $this->assertSame('the caller\'s work after', $state->get($after));
    }

    /**
     * R14-F1: on a deadlock MySQL rolls back the caller's whole transaction, not just the statement. Yii then skips
     * the savepoint's release or rollback without a word, so carrying on would commit the rest of the caller's work
     * on its own (an order saved without the line items added before the deadlock). The error must reach the caller,
     * whether the plugin's code threw it or caught it itself.
     *
     * @dataProvider transactionLostProvider
     */
    public function testWhenTheCallersTransactionIsLostTheCallerIsTold(bool $pluginCatchesIt): void
    {
        $state = ABTestCraft::getInstance()->state;
        $before = $this->stateKey();
        $db = Craft::$app->getDb();

        $transaction = $db->beginTransaction();
        $thrown = null;
        try {
            $state->set($before, 'the caller\'s work before');
            FailOpen::run('R14 test', function () use ($db, $pluginCatchesIt) {
                // What InnoDB does on a deadlock: the whole transaction is rolled back
                $db->createCommand('ROLLBACK')->execute();
                $e = new \yii\db\Exception('Deadlock found', ['40001', 1213, 'Deadlock found'], 1213);
                if ($pluginCatchesIt) {
                    return 'carried on';
                }
                throw $e;
            }, 'fallback');
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'The caller is told its transaction is gone');
        // The caller's own error handling rolls back as usual, at its own level
        $this->assertSame(1, $transaction->level);
        $transaction->rollBack();
        $this->assertFalse($transaction->getIsActive());
        $this->assertNull($state->get($before));
    }

    /**
     * R18-D1: after a real deadlock PDO still says it's in a transaction (unlike after the ROLLBACK above), and Craft
     * ignores that the savepoint is gone: the caller was told nothing, and an editor's save was lost while Craft said
     * it was saved
     *
     * @group needs-mysql
     * @dataProvider transactionLostProvider
     */
    public function testARealDeadlockReachesTheCaller(bool $pluginCatchesIt): void
    {
        $db = Craft::$app->getDb();
        if ($db->getDriverName() !== 'mysql') {
            $this->markTestSkipped('On Postgres a deadlock undoes only the savepoint');
        }
        $state = ABTestCraft::getInstance()->state;
        [$before, $mine, $theirs] = [$this->stateKey(), $this->stateKey(), $this->stateKey()];
        $state->set($mine, '0');
        $state->set($theirs, '0');

        // The other side of the deadlock. It has changed more rows, so InnoDB picks our transaction to roll back
        $table = $db->quoteTableName($db->getSchema()->getRawTableName('{{%abtestcraft_state}}'));
        $child = proc_open([PHP_BINARY, '-r', <<<'PHP'
            [$table, $mine, $theirs, $prefix] = array_slice($argv, 1);
            $pdo = new PDO(getenv('R18_DSN'), getenv('R18_USER'), getenv('R18_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            for ($i = 0; $i < 300; $i++) {
                $pdo->exec("INSERT INTO $table (`key`, value, dateCreated, dateUpdated) VALUES ('$prefix-$i', '', NOW(), NOW())");
            }
            $pdo->exec("UPDATE $table SET value = '1' WHERE `key` = '$theirs'");
            echo "locked\n";
            usleep(700000);
            try {
                $pdo->exec("UPDATE $table SET value = '1' WHERE `key` = '$mine'");
            } catch (Throwable) {
            }
            $pdo->rollBack();
            PHP, $table, $mine, $theirs, $before], [1 => ['pipe', 'w']], $pipes, null, [
            'R18_DSN' => $db->dsn, 'R18_USER' => $db->username, 'R18_PASSWORD' => $db->password,
        ] + getenv());
        $this->assertSame("locked\n", fgets($pipes[1]));

        $transaction = $db->beginTransaction();
        $thrown = null;
        try {
            $state->set($before, 'the caller\'s work');
            $state->set($mine, '2');
            FailOpen::run('R18 test', function () use ($state, $theirs, $pluginCatchesIt) {
                try {
                    $state->set($theirs, '2');
                } catch (\Throwable $e) {
                    if (!$pluginCatchesIt) {
                        throw $e;
                    }
                }
            });
            $transaction->commit();
        } catch (\Throwable $e) {
            $thrown = $e;
            $this->assertSame(1, $transaction->level);
            $transaction->rollBack();
        } finally {
            proc_close($child);
        }

        $this->assertNotNull($thrown, 'The caller was told nothing, and its work is gone');
        $this->assertNull($state->get($before));
    }

    /**
     * R18-D1 on MariaDB 11.6+'s defaults: someone else changed a row between our reading and writing it. The
     * database undoes the whole transaction for that too. (On other databases the write goes through, and the
     * caller's work is there.)
     */
    public function testARealWriteConflictReachesTheCaller(): void
    {
        $db = Craft::$app->getDb();
        $state = ABTestCraft::getInstance()->state;
        [$before, $hot] = [$this->stateKey(), $this->stateKey()];
        $state->set($hot, '0');
        $table = $db->quoteTableName($db->getSchema()->getRawTableName('{{%abtestcraft_state}}'));
        $key = $db->quoteColumnName('key');
        $other = new \PDO($db->dsn, $db->username, $db->password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

        $transaction = $db->beginTransaction();
        $thrown = null;
        try {
            $state->set($before, 'the caller\'s work');
            $state->get($hot);
            $other->exec("UPDATE $table SET value = '1' WHERE $key = '$hot'");
            FailOpen::run('R18 test', fn() => $state->set($hot, '2'));
            $transaction->commit();
        } catch (\Throwable $e) {
            $thrown = $e;
            $transaction->rollBack();
        }
        $this->assertTrue(
            $thrown !== null || $state->get($before) !== null,
            'The caller was told nothing, and its work is gone'
        );
    }

    /**
     * R18-O5: a commit that fails fires no event, so work waiting for it stayed, and ran after the next transaction:
     * an order that was never saved was counted
     */
    public function testWorkWaitingForACommitThatFailedIsDropped(): void
    {
        $db = Craft::$app->getDb();
        $ran = new \ArrayObject();
        $db->beginTransaction();
        FailOpen::afterCommit('R18 test', fn() => $ran->append('never saved'));
        // The connection drops inside the transaction
        $db->close();
        $db->open();

        $transaction = $db->beginTransaction();
        FailOpen::afterCommit('R18 test', function () use ($ran, $db) {
            $ran->append('first');
            // A transaction of its own doesn't drop what's left
            $db->beginTransaction()->commit();
        });
        FailOpen::afterCommit('R18 test', fn() => $ran->append('second'));
        $transaction->commit();

        $this->assertSame(['first', 'second'], $ran->getArrayCopy());
    }

    /**
     * R19-R3: what another plugin saves once the transaction is committed (Craft's onAfterTransaction(), or its own
     * commit listener) is a transaction of its own. Its beginning dropped the work waiting for the one before: the
     * add to cart of every shopper wasn't counted.
     */
    public function testWorkWaitingForACommitSurvivesAnotherPluginsWorkAfterIt(): void
    {
        $db = Craft::$app->getDb();
        $ran = new \ArrayObject();
        $transaction = $db->beginTransaction();
        $db->onAfterTransaction(function () use ($db, $ran) {
            $other = $db->beginTransaction();
            FailOpen::afterCommit('R19 test', fn() => $ran->append('the other plugin\'s'));
            $other->commit();
        });
        FailOpen::afterCommit('R19 test', fn() => $ran->append('ours'));
        $transaction->commit();

        $this->assertSame(['the other plugin\'s', 'ours'], $ran->getArrayCopy());

        $transaction = $db->beginTransaction();
        FailOpen::afterCommit('R19 test', fn() => $ran->append('rolled back'));
        $transaction->rollBack();
        $db->beginTransaction()->commit();
        $this->assertNotContains('rolled back', $ran->getArrayCopy());
    }

    /**
     * R19-R2: MySQL commits by itself at a CREATE TABLE, while Yii still counts itself in a transaction. Taking that
     * for a deadlock, the plugin stopped a site's own migration that creates a table and then saves an entry.
     */
    public function testACallerWhoseTransactionTheDatabaseAlreadyCommittedGoesOn(): void
    {
        $db = Craft::$app->getDb();
        $state = ABTestCraft::getInstance()->state;
        $key = $this->stateKey();
        $table = '{{%abtestcraft_r19_test}}';
        $transaction = $db->beginTransaction();
        try {
            // (not createTable(): its charset and collation from Craft 5.0 can clash)
            $db->createCommand("CREATE TABLE $table ([[id]] INTEGER)")->execute();
            $this->assertSame('done', FailOpen::run('R19 test', function () use ($state, $key) {
                $state->set($key, 'the plugin\'s part');

                return 'done';
            }));
            $this->assertSame('fallback', FailOpen::run(
                'R19 test',
                fn() => (new Query())->from('{{%abtestcraft_r19_no_such_table}}')->all(),
                'fallback',
            ));
            $transaction->commit();
        } finally {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            $db->createCommand()->dropTableIfExists($table)->execute();
        }
        $this->assertSame('the plugin\'s part', $state->get($key));
    }

    /**
     * R19-Q1: whose doing something is, is decided when it happens, not when its transaction commits; and a job that
     * runs another one is still a job when that one is done
     */
    public function testWorkAJobLeavesForTheCommitIsStillTheJobs(): void
    {
        $queue = Craft::$app->getQueue();
        $event = new \yii\queue\ExecEvent(['id' => 'r19', 'ttr' => 300, 'attempt' => 1]);
        $inJob = new \ArrayObject();
        $note = fn() => $inJob->append(VisitorRequest::inJob());

        $transaction = Craft::$app->getDb()->beginTransaction();
        $queue->trigger(\yii\queue\Queue::EVENT_BEFORE_EXEC, $event);
        $queue->trigger(\yii\queue\Queue::EVENT_BEFORE_EXEC, $event);
        $queue->trigger(\yii\queue\Queue::EVENT_AFTER_EXEC, $event);
        $note();
        FailOpen::afterCommit('R19 test', $note);
        $queue->trigger(\yii\queue\Queue::EVENT_AFTER_EXEC, $event);
        FailOpen::afterCommit('R19 test', $note);
        $transaction->commit();
        $note();

        $this->assertSame([true, true, false, false], $inJob->getArrayCopy());
    }

    public static function transactionLostProvider(): array
    {
        return ['the plugin\'s code throws' => [false], 'the plugin\'s code catches it' => [true]];
    }

    /**
     * R15-F2: when reading the recent problems failed (the plugin's tables locked), saving went ahead and replaced
     * the problems kept so far with this request's, losing the ones that explained the outage.
     */
    public function testRecentProblemsAreKeptWhenReadingThemFails(): void
    {
        $writes = new \ArrayObject();
        $this->swap('state', new class($writes) extends StateService {
            public function __construct(private \ArrayObject $writes)
            {
                parent::__construct();
            }

            public function get(string $key): ?string
            {
                if ($key === RecentProblemsTarget::STATE_KEY) {
                    throw new \yii\db\Exception('R15 test: lock timeout');
                }
                return parent::get($key);
            }

            public function set(string $key, string $value): void
            {
                $this->writes[] = $key;
            }
        });
        $target = new RecentProblemsTarget();
        $target->messages = [['R15 test problem', \yii\log\Logger::LEVEL_ERROR, 'abtestcraft', time()]];
        $target->export();

        $this->assertNotContains(RecentProblemsTarget::STATE_KEY, $writes->getArrayCopy(), 'Not overwritten');
    }

    /**
     * R14-F3: the plugin's recent problems are saved whenever the logger flushes, usually in the middle of someone
     * else's transaction (an entry or order save). A failure saving them must leave that transaction working.
     */
    public function testSavingRecentProblemsInsideTheCallersTransactionLeavesItWorking(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $before = $this->stateKey();
        $after = $this->stateKey();
        $this->swap('state', new class extends StateService {
            public function set(string $key, string $value): void
            {
                if ($key === RecentProblemsTarget::STATE_KEY) {
                    (new Query())->from('{{%abtestcraft_r14_no_such_table}}')->all();
                }
                parent::set($key, $value);
            }
        });
        $target = new RecentProblemsTarget();
        $target->messages = [['R14 test problem', \yii\log\Logger::LEVEL_ERROR, 'abtestcraft', time()]];

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            ABTestCraft::getInstance()->state->set($before, 'the caller\'s work before');
            $target->export();
            // Fails on Postgres if the failed statement aborted the transaction
            ABTestCraft::getInstance()->state->set($after, 'the caller\'s work after');
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $e;
        }

        $this->assertSame('the caller\'s work before', $state->get($before));
        $this->assertSame('the caller\'s work after', $state->get($after));
    }

    /**
     * R14-F4: Craft's Dashboard renders every widget without catching. A failure in the plugin's widget leaves the
     * Dashboard working, with a note in the widget.
     */
    /**
     * R16-L6: the Dashboard widget caught failures but waited out a lock on the plugin's tables, on the page users
     * land on after logging in
     */
    public function testTheWidgetDoesntWaitLongForALock(): void
    {
        $seen = new \ArrayObject();
        $this->swap('tests', new class($seen) extends TestsService {
            public function __construct(private \ArrayObject $seen)
            {
                parent::__construct();
            }

            public function getTestsByStatus(string $filter = 'active', int|string|null $siteId = null): array
            {
                $db = Craft::$app->getDb();
                $this->seen['limit'] = $db->getIsPgsql()
                    ? (string) $db->createCommand('SHOW lock_timeout')->queryScalar()
                    : (string) $db->createCommand('SELECT @@SESSION.innodb_lock_wait_timeout')->queryScalar();
                return [];
            }
        });
        $userService = Craft::$app->getUser();
        $previous = $userService->getIdentity();
        $userService->setIdentity(\craft\elements\User::find()->admin()->status(null)->one());
        try {
            (new TestsWidget())->getBodyHtml();
        } finally {
            $userService->setIdentity($previous);
        }
        $this->assertSame(Craft::$app->getDb()->getIsPgsql() ? '2s' : '2', $seen['limit'] ?? null);
    }

    public function testAFailureInTheWidgetLeavesTheDashboardWorking(): void
    {
        $this->swap('tests', new class extends TestsService {
            public function getTestsByStatus(string $filter = 'active', int|string|null $siteId = null): array
            {
                throw new \RuntimeException('R14 test: the plugin\'s tables are unreadable');
            }
        });
        $userService = Craft::$app->getUser();
        $previous = $userService->getIdentity();
        $userService->setIdentity(\craft\elements\User::find()->admin()->status(null)->one());
        try {
            $html = (new TestsWidget())->getBodyHtml();
        } finally {
            $userService->setIdentity($previous);
        }
        $this->assertStringContainsString('couldn’t be loaded', (string) $html);
    }

    /**
     * R14-J4: Postgres waits for a lock forever by default. A lock held on the plugin's tables (a long `craft up`, a
     * backup) made every page wait for it. The plugin's own work now gives up after a short wait and falls back, and
     * the connection's own setting is back afterwards, so Craft's queries wait as before. R15-F1: MySQL too, where a
     * table lock (LOCK TABLES, a backup, an ALTER TABLE) is waited for up to a year by default.
     */
    public function testALockOnThePluginsTablesEndsInAFallbackNotAWait(): void
    {
        $db = Craft::$app->getDb();
        $settings = fn() => $db->getIsPgsql()
            ? [(string) $db->createCommand('SHOW lock_timeout')->queryScalar()]
            : array_values(array_map('strval', $db->createCommand(
                'SELECT @@SESSION.lock_wait_timeout AS a, @@SESSION.innodb_lock_wait_timeout AS b'
            )->queryOne()));
        $before = $settings();
        $this->assertSame(
            $db->getIsPgsql() ? ['2s'] : ['2', '2'],
            LockWait::bounded($settings),
            'Limited during the plugin\'s work'
        );
        $this->assertSame($before, $settings(), 'and put back after it');

        $table = $db->quoteTableName($db->getSchema()->getRawTableName('{{%abtestcraft_tests}}'));
        $other = new \PDO($db->dsn, $db->username, $db->password);
        if ($db->getIsPgsql()) {
            $other->exec('BEGIN');
            $other->exec("LOCK TABLE $table IN ACCESS EXCLUSIVE MODE");
        } else {
            $other->exec("LOCK TABLES $table WRITE");
        }
        try {
            $started = microtime(true);
            $result = FailOpen::run('R14 test', fn() => (new Query())->from('{{%abtestcraft_tests}}')->count(), 'fallback');
            $waited = microtime(true) - $started;
            $this->assertSame('fallback', $result);
            $this->assertLessThan(5, $waited, 'Gave up after a short wait');

            // Inside the caller's transaction too, which goes on working
            $key = $this->stateKey();
            $transaction = $db->beginTransaction();
            $this->assertSame('fallback', FailOpen::run('R14 test', fn() => (new Query())->from('{{%abtestcraft_tests}}')->count(), 'fallback'));
            ABTestCraft::getInstance()->state->set($key, 'the caller\'s work');
            $transaction->commit();
            $this->assertSame('the caller\'s work', ABTestCraft::getInstance()->state->get($key));
        } finally {
            $other->exec($db->getIsPgsql() ? 'ROLLBACK' : 'UNLOCK TABLES');
        }

        $this->assertSame($before, $settings(), 'Craft\'s own queries wait as before');
        $this->assertSame(3, LockWait::bounded(fn() => 3));
    }

    /**
     * R16-L4: on Postgres a site's own lock_timeout was kept unless it was 0, so a longer one (20 seconds, say) made
     * pages wait that long, though the README promises 2 seconds or the site's own shorter limit
     */
    public function testASitesOwnLongerLimitIsLoweredAndAShorterOneKept(): void
    {
        $db = Craft::$app->getDb();
        $pg = $db->getIsPgsql();
        $settings = fn() => $pg
            ? [(string) $db->createCommand('SHOW lock_timeout')->queryScalar()]
            : array_values(array_map('strval', $db->createCommand(
                'SELECT @@SESSION.lock_wait_timeout AS a, @@SESSION.innodb_lock_wait_timeout AS b'
            )->queryOne()));
        // A fresh connection with the site's own limit (it's read once per connection)
        $fresh = function (int $seconds) use ($db, $pg) {
            $db->close();
            $db->open();
            if ($pg) {
                $db->createCommand("SET SESSION lock_timeout = '{$seconds}s'")->execute();
            } else {
                $db->createCommand("SET SESSION lock_wait_timeout = $seconds")->execute();
                $db->createCommand("SET SESSION innodb_lock_wait_timeout = $seconds")->execute();
            }
        };
        try {
            $fresh(20);
            $this->assertSame($pg ? ['2s'] : ['2', '2'], LockWait::bounded($settings), 'A longer limit is lowered');
            $this->assertSame($pg ? ['20s'] : ['20', '20'], $settings(), 'and put back');

            $fresh(1);
            $this->assertSame($pg ? ['1s'] : ['1', '1'], LockWait::bounded($settings), 'A shorter one stays');
        } finally {
            $db->close();
            $db->open();
        }
    }

    /** R53, D3-F10: the limit of before was put back, on the site's own import too */
    public function testALimitThatACommandSetsForItselfStays(): void
    {
        $db = Craft::$app->getDb();
        $name = $db->getIsPgsql() ? 'lock_timeout' : 'innodb_lock_wait_timeout';
        $limit = fn(): string => (string) $db
            ->createCommand($db->getIsPgsql() ? "SHOW $name" : "SELECT @@SESSION.$name")
            ->queryScalar();
        [$asked, $given] = $db->getIsPgsql() ? ["'100s'", '100s'] : ['100', '100'];
        $request = Craft::$app->getRequest();
        $isConsole = $request->getIsConsoleRequest();
        $request->setIsConsoleRequest(true);
        try {
            LockWait::bounded($limit);
            $before = $limit();
            $db->createCommand("SET SESSION $name = $asked")->execute();
            $this->assertSame($db->getIsPgsql() ? '2s' : '2', LockWait::bounded($limit));
            $this->assertSame($given, $limit());

            if ($db->getIsPgsql()) {
                // One for a transaction alone
                $db->transaction(function () use ($db, $limit): void {
                    $db->createCommand("SET LOCAL lock_timeout = '50s'")->execute();
                    $this->assertSame('2s', LockWait::bounded($limit));
                    $this->assertSame('50s', $limit());
                });
                $this->assertSame($given, $limit());
            }
            $this->assertNotSame($before, $given);
        } finally {
            $request->setIsConsoleRequest($isConsole);
            $db->close();
            $db->open();
        }
    }

    /**
     * R16-L3: with a read replica (Craft's `replicas` setting), Craft sends SELECTs there, but only the primary's
     * limit was lowered: a lock replayed on the replica made pages wait as long as it lasted
     */
    public function testAReadReplicaIsLimitedToo(): void
    {
        $db = Craft::$app->getDb();
        // Yii's own (private) record of the open replica
        $slave = fn($value = null) => \Closure::bind(function () use ($value) {
            if ($value !== null) {
                $this->_slave = $value;
            }
            return $this->_slave;
        }, $db, \yii\db\Connection::class)();
        $saved = [$db->slaves, $slave()];
        // The same database as a replica, on a connection of its own
        $db->slaves = [['dsn' => $db->dsn, 'username' => $db->username, 'password' => $db->password]];
        $slave(false);
        try {
            $replica = $db->getSlave(false);
            $this->assertNotNull($replica);
            $this->assertNotSame($db, $replica);
            $settings = fn() => $replica->getIsPgsql()
                ? [(string) $replica->createCommand('SHOW lock_timeout')->queryScalar()]
                : array_values(array_map('strval', $replica->createCommand(
                    'SELECT @@SESSION.lock_wait_timeout AS a, @@SESSION.innodb_lock_wait_timeout AS b'
                )->queryOne()));
            $before = $settings();
            $this->assertSame($replica->getIsPgsql() ? ['2s'] : ['2', '2'], LockWait::bounded($settings), 'Limited on the replica');
            $this->assertSame($before, $settings(), 'and put back');
        } finally {
            $replica?->close();
            $db->slaves = $saved[0];
            $slave($saved[1]);
        }
    }

    /**
     * R43-J-1: a job that waited in Craft's queue until the plugin was switched off failed, with an error in PHP's
     * words. Switching it on again does what most of them were for; an email isn't decided on twice, so its job still
     * fails, and says why.
     */
    public function testJobsStillWaitingWhenThePluginIsSwitchedOff(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugins = Craft::$app->getPlugins();
        $queue = Craft::$app->getQueue();
        $this->assertTrue($plugins->isPluginEnabled('abtestcraft'));
        $info = new \ReflectionProperty($plugins, '_storedPluginInfo');
        $stored = $info->getValue($plugins);
        $info->setValue($plugins, array_replace_recursive($stored, ['abtestcraft' => ['enabled' => false]]));
        ABTestCraft::setInstance(null);
        $i18n = Craft::$app->getI18n();
        $translations = $i18n->translations;
        unset($i18n->translations['abtestcraft']);
        $message = null;
        $jobs = [
            new CheckTestRulesJob(['testId' => 1]),
            new RebuildCascadeJob(['testId' => 1]),
            new RecheckExcludedStatusesJob(),
            new RecordActivityJob(),
            new UpdateVariantDraftsJob(['pageId' => 1]),
            new SendEmailJob(['subject' => 'A winner', 'body' => 'Text', 'context' => 'winner']),
        ];
        try {
            foreach ($jobs as $job) {
                // (as the queue does first, for its log: one that couldn't say what it is ended the run, R44-R-1)
                $this->assertNotEmpty($job->getDescription());
                $job->execute($queue);
            }
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        } finally {
            $i18n->translations = $translations;
            ABTestCraft::setInstance($plugin);
            $info->setValue($plugins, $stored);
        }
        $this->assertSame(
            'ABTestCraft is switched off, so this email wasn’t sent. Switch it on, then retry this job.',
            $message
        );
    }

    public function testWithoutAFailureItsResultAndWorkStand(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $key = $this->stateKey();

        $transaction = Craft::$app->getDb()->beginTransaction();
        $result = FailOpen::run('R10 test', function () use ($state, $key) {
            $state->set($key, 'kept');
            return 'done';
        }, 'fallback');
        $transaction->commit();

        $this->assertSame('done', $result);
        $this->assertSame('kept', $state->get($key));

        // And outside any transaction
        $this->assertSame('fallback', FailOpen::run('R10 test', fn() => throw new \RuntimeException('R10'), 'fallback'));
    }

    private function stateKey(): string
    {
        return $this->stateKeys[] = 'r10FailOpen' . StringHelper::randomString(8);
    }

    private function swap(string $id, object $component): void
    {
        $plugin = ABTestCraft::getInstance();
        $this->saved[$id] ??= $plugin->get($id);
        $plugin->set($id, $component);
    }
}
