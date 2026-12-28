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
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\tests\Support\PageRenders;
use livehand\abtestcraft\tests\Support\Statements;
use yii\caching\DummyCache;

/**
 * What the plugin keeps in Craft's cache about which pages are in tests, so that it needs no database for the others.
 * (That it says the same as the database is in TestsServiceIntegrationTest::testLiveRolesForEntry().)
 */
class TestedPagesIntegrationTest extends Unit
{
    use PageRenders;

    /** @var array<string, mixed> What the renders here change for the whole process, as it was */
    private array $global = [];

    /** @var array<string, object> The plugin's services this test replaced */
    private array $replaced = [];

    private object $cache;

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
        (new \ReflectionProperty(TestedPages::class, 'limit'))->setValue(null, 2000);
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

    public function testAPageInNoTestCostsNoDatabaseWork(): void
    {
        [$page, $test] = $this->runningTest();
        $other = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        ABTestCraft::getInstance()->rules->maybeTick();

        $this->assertNotSame([], $this->askedFor($other), 'The first page view since the change: the site\'s pages in tests');
        $this->assertSame([], $this->askedFor($other), 'From then on, nothing at all');
        $this->assertSame([], $this->askedFor(null), 'Nor for a page that isn\'t an entry');
        $this->assertNotSame([], $this->askedFor($page), 'The tested page still asks for its test');
        $this->assertSame(1, $this->rows($test), '... and its visitor is counted');
        $this->assertSame([], $this->askedFor($other));

        // Any change to a test is known at the next page view
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->pauseTest($tests->getTestById((int) $test->id)));
        $this->assertNotSame([], $this->askedFor($other));
        $this->assertNotSame([], $this->askedFor($other), 'Someone who\'s in it: it may run again, and this server not know');
        $cookies = $_COOKIE;
        $this->forgetCookies();
        $this->assertSame([], $this->askedFor($other));
        $this->assertSame([], $this->askedFor($page), 'Its test is paused: a page like any other');
        $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id)));
        $_COOKIE = $cookies;
        $this->assertNotSame([], $this->askedFor($other));
        $this->assertSame([], $this->askedFor($other), 'One that has ended never runs again');
    }

    /**
     * Servers that don't share Craft's cache: one of them hasn't heard of a new test yet
     */
    public function testAMapFromBeforeATestKeepsItsVisitorsInTheirVersion(): void
    {
        [$page, $test] = $this->runningTest();
        $status = static fn(string $to) => TestRecord::updateAll(['status' => $to], ['id' => $test->id]);
        $status(Test::STATUS_PAUSED);
        TestedPages::forget();
        $this->assertSame([], $this->shown($page));
        $status(Test::STATUS_RUNNING);

        $this->assertSame([], $this->shown($page), 'Someone new isn\'t in the test yet');
        $this->assertSame(0, $this->rows($test));

        // They were on a server that knows
        TestedPages::forget();
        $this->assertSame([$test->getFirstVariant()->entryId], $this->shown($page));
        $this->assertSame(1, $this->rows($test));
        $cookies = $_COOKIE;
        $this->assertArrayHasKey('_abtestcraft_' . $page->siteId . '_' . $test->handle, $cookies);

        // ... and come to one that doesn't
        $status(Test::STATUS_PAUSED);
        TestedPages::forget();
        $this->forgetCookies();
        $this->assertSame([], $this->shown($page));
        $status(Test::STATUS_RUNNING);
        $_COOKIE = $cookies;
        $this->assertSame([$test->getFirstVariant()->entryId], $this->shown($page), 'They keep their version');
        $this->assertSame(1, $this->rows($test));
    }

    public function testMorePagesThanAreKept(): void
    {
        [$page, $test] = $this->runningTest();
        $children = [$this->childOf($page), $this->childOf($page), $this->childOf($page)];
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        $other = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        $roles = static function (Entry $of): ?array {
            $roles = TestedPages::rolesOf((int) $of->id, (int) $of->siteId);

            return $roles === null ? null : array_keys(array_filter($roles));
        };
        TestedPages::forget();
        $this->assertSame([['descendant'], ['descendant'], ['descendant']], array_map($roles, $children));
        $this->assertSame([], $roles($other));

        (new \ReflectionProperty(TestedPages::class, 'limit'))->setValue(null, 2);
        TestedPages::forget();
        $found = array_map($roles, $children);
        sort($found);
        $this->assertSame([null, ['descendant'], ['descendant']], $found);
        $this->assertNull($roles($other), 'Left out of the map, or in no test: the database knows');
        $this->assertNull($roles($page), 'The tested page may be below another test\'s page too');

        // Nothing is lost by that
        foreach ($children as $child) {
            $this->forgetCookies();
            $this->assertNotSame([], $this->askedFor($child));
            $this->assertArrayHasKey('_abtestcraft_' . $page->siteId . '_' . $test->handle, $_COOKIE);
        }
        $this->assertSame(3, $this->rows($test));
    }

    public function testACacheThatKeepsNothing(): void
    {
        [$page, $test] = $this->runningTest();
        $other = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        $siteId = (int) $page->siteId;
        Craft::$app->set('cache', new DummyCache());
        foreach ([1, 2] as $_) {
            $this->onSite($other, function () use ($other, $siteId): void {
                $asked = Statements::ofThePlugin(fn() => $this->assertNull(TestedPages::rolesOf((int) $other->id, $siteId)));
                $this->assertSame([], $asked, 'No map for a cache that wouldn\'t keep it');
            });
        }
        $asked = array_filter($this->askedFor($other, false), static fn(string $sql) => !str_starts_with($sql, 'SET '));
        $this->assertCount(1, $asked, 'One query, as before there was a map');
        $this->assertSame([$test->getFirstVariant()->entryId], $this->shown($page));
    }

    /**
     * A site can have a service of its own for tests, which may know of more tests than the plugin's table
     */
    public function testASitesOwnTestsServiceIsAsked(): void
    {
        [$page] = $this->runningTest();
        $other = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        $own = new class extends TestsService {
            /** @var int[] */
            public array $askedFor = [];

            public function getLiveRolesForEntry(int $entryId, int $siteId): array
            {
                $this->askedFor[] = $entryId;

                return parent::getLiveRolesForEntry($entryId, $siteId);
            }
        };
        $this->replace('tests', $own);
        $this->shown($other);
        $this->shown($other);
        $this->assertSame([(int) $other->id, (int) $other->id], $own->askedFor);
    }

    /**
     * @return string[] What the plugin asks of the database for a visit to a page (null: one that isn't an entry)
     */
    private function askedFor(?Entry $page, bool $withChecks = true): array
    {
        $asked = [];
        $this->replace('routing', new RoutingService());
        $matched = $page ?? new Entry();
        $this->onSite($matched, function (ABTestCraft $plugin) use ($page, $withChecks, &$asked): void {
            if ($page === null) {
                Craft::$app->getUrlManager()->setMatchedElement(false);
            }
            $event = $page ? $this->pageEvent($page) : new TemplateEvent(['template' => 'x', 'variables' => [], 'output' => '<main></main>']);
            (new \ReflectionProperty($plugin, 'requestChecksRan'))->setValue($plugin, false);
            $asked = Statements::ofThePlugin(function () use ($plugin, $event, $withChecks): void {
                $plugin->beforeRenderPage($event);
                $plugin->afterRenderPage($event);
                if ($withChecks) {
                    $plugin->runRequestChecks();
                }
            });
        });

        return $asked;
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
