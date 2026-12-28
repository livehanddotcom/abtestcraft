<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\events\TemplateEvent;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\tests\Support\PageRenders;
use livehand\abtestcraft\tests\Support\Statements;
use yii\caching\DummyCache;

/**
 * What a page view asks of the database: next to nothing for a page in no test, which is most of a site. And what the
 * plugin keeps in Craft's cache about the pages that are in one, for what has to know before Craft looks up the page
 * (more of that is in PageCacheIntegrationTest).
 */
class TestedPagesIntegrationTest extends Unit
{
    use PageRenders;

    /** @var array<string, mixed> What the renders here change for the whole process, as it was */
    private array $global = [];

    /** @var array<string, object> The plugin's services this test replaced */
    private array $replaced = [];

    private object $cache;

    /** What the page shown() last told page caches */
    private ?string $cacheControl = null;

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        $this->cache = Craft::$app->getCache();
        $this->global = [
            'events' => (new \ReflectionProperty(\yii\base\Event::class, '_events'))->getValue(),
            'templateCaching' => Craft::$app->getConfig()->getGeneral()->enableTemplateCaching,
            'metaTags' => Craft::$app->getView()->metaTags,
            'requestChecksRan' => (new \ReflectionProperty($plugin, 'requestChecksRan'))->getValue($plugin),
        ];
        $this->forgetCookies();
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        Craft::$app->set('cache', $this->cache);
        foreach ($this->replaced as $id => $service) {
            $plugin->set($id, $service);
        }
        $this->deletePages();
        $this->forgetCookies();
        (new \ReflectionProperty(\yii\base\Event::class, '_events'))->setValue(null, $this->global['events']);
        (new \ReflectionProperty($plugin, 'requestChecksRan'))->setValue($plugin, $this->global['requestChecksRan']);
        Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = $this->global['templateCaching'];
        Craft::$app->getView()->metaTags = $this->global['metaTags'];
    }

    public function testAPageInNoTestCostsOneQuestion(): void
    {
        [$page, $test] = $this->runningTest();
        $other = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        // (Not maybeTick(): the site's own server can be running the check right now)
        $this->assertNotNull(ABTestCraft::getInstance()->rules->tickNow());
        // (The cache's entry for it may have run out before, and Yii before 2.0.52 doesn't see the new one in a request
        // that saw the old one. A page view only looks once.)
        clearstatcache();

        foreach (['the first', 'any other'] as $which) {
            $asked = $this->askedFor($other);
            $questions = $this->withoutSettings($asked);
            $this->assertCount(1, $questions, "Whether it's in a test, at $which page view: " . implode("\n", $questions));
            // (Read, set, and put back: read only once for each connection)
            $this->assertLessThanOrEqual(4, count($asked), 'With how long the connection waits for a lock');
            $this->assertSame([], $this->askedFor(null), 'A page that isn\'t an entry can\'t be in one');
        }
        $this->assertGreaterThan(1, count($this->withoutSettings($this->askedFor($page))), 'The tested page asks more');
        $this->assertSame(1, $this->rows($test), '... and its visitor is counted');
        $asked = $this->withoutSettings($this->askedFor($other));
        $this->assertCount(1, $asked, 'Nor does someone who\'s in a test cost more elsewhere');

        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->pauseTest($tests->getTestById((int) $test->id)));
        $asked = $this->withoutSettings($this->askedFor($page));
        $this->assertCount(1, $asked, 'Its test is paused: a page like any other');
    }

    /**
     * Started by a command, or on a server with a cache of its own: this server's cache hasn't heard of it. Without the
     * test, the page would be one that page caches may keep, long after everyone has heard.
     */
    public function testATestStartedElsewhereCountsAtOnce(): void
    {
        [$page, $test] = $this->runningTest();
        $status = static fn(string $to) => TestRecord::updateAll(['status' => $to], ['id' => $test->id]);
        $status(Test::STATUS_PAUSED);
        TestedPages::forget();
        $siteId = (int) $page->siteId;
        $this->assertFalse(TestedPages::has($siteId, (string) $page->uri));
        $this->assertSame([], $this->shown($page));
        $this->assertNull($this->cacheControl, 'For everyone');

        $status(Test::STATUS_RUNNING);
        $this->assertFalse(TestedPages::has($siteId, (string) $page->uri), 'What this server has kept is out of date');
        $this->assertSame([$test->getFirstVariant()->entryId], $this->shown($page));
        $this->assertStringContainsString('private', (string) $this->cacheControl);
        $this->assertSame(1, $this->rows($test));

        // ... and one that's paused elsewhere ends at once
        TestedPages::forget();
        $this->assertTrue(TestedPages::has($siteId, (string) $page->uri));
        $status(Test::STATUS_PAUSED);
        $this->assertSame([], $this->shown($page));
        $this->assertNull($this->cacheControl);
    }

    public function testACacheThatKeepsNothing(): void
    {
        [$page, $test] = $this->runningTest();
        $siteId = (int) $page->siteId;
        Craft::$app->set('cache', new DummyCache());
        foreach ([1, 2] as $_) {
            $this->onSite($page, function () use ($page, $siteId): void {
                $asked = Statements::ofThePlugin(
                    fn() => $this->assertFalse(TestedPages::has($siteId, (string) $page->uri))
                );
                $this->assertSame([], $asked, 'No map for a cache that wouldn\'t keep it');
            });
        }
        $this->assertSame([$test->getFirstVariant()->entryId], $this->shown($page));
    }

    /**
     * @return string[] What the plugin asks of the database for a visit to a page (null: one that isn't an entry)
     */
    private function askedFor(?Entry $page): array
    {
        $asked = [];
        $this->replace('routing', new RoutingService());
        $matched = $page ?? new Entry();
        $this->onSite($matched, function (ABTestCraft $plugin) use ($page, &$asked): void {
            if ($page === null) {
                Craft::$app->getUrlManager()->setMatchedElement(false);
            }
            $event = $page ? $this->pageEvent($page) : new TemplateEvent(['template' => 'x', 'variables' => [], 'output' => '<main></main>']);
            (new \ReflectionProperty($plugin, 'requestChecksRan'))->setValue($plugin, false);
            $asked = Statements::ofThePlugin(function () use ($plugin, $event): void {
                $plugin->beforeRenderPage($event);
                $plugin->afterRenderPage($event);
                $plugin->runRequestChecks();
            });
        });

        return $asked;
    }

    /**
     * @param string[] $asked
     * @return string[] Without how long the connection waits for a lock (LockWait)
     */
    private function withoutSettings(array $asked): array
    {
        return array_filter($asked, static fn(string $sql) => !preg_match('/^(SET SESSION|SHOW|SELECT @@SESSION)/', $sql));
    }

    /**
     * @return int[] The entry a visitor gets instead of the page, if there is one
     */
    private function shown(Entry $page): array
    {
        $shown = [];
        $this->replace('routing', new RoutingService());
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, &$shown): void {
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $entryId = (int) $event->variables['entry']->id;
            $shown = $entryId === (int) $page->id ? [] : [$entryId];
            $this->cacheControl = Craft::$app->getResponse()->getHeaders()->get('Cache-Control');
        });

        return $shown;
    }

    /** (A request has services of its own) */
    private function replace(string $id, object $service): void
    {
        $plugin = ABTestCraft::getInstance();
        $this->replaced[$id] ??= $plugin->get($id);
        $plugin->set($id, $service);
    }
}
