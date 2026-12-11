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
use livehand\abtestcraft\services\ConsentService;
use livehand\abtestcraft\services\RoutingService;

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

    public function testAFailureAddingTheScriptLeavesThePageAsRendered(): void
    {
        $plugin = ABTestCraft::getInstance();
        $consent = new class extends ConsentService {
            public bool $called = false;

            public function getConsentScript(): string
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
