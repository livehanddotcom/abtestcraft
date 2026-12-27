<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\InvalidateElementCachesEvent;
use craft\events\PluginEvent;
use craft\helpers\StringHelper;
use craft\models\Section;
use craft\services\Elements;
use craft\services\Plugins;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\tests\Support\RequestEnd;
use livehand\abtestcraft\tests\Support\Statements;
use yii\base\Event;
use yii\caching\TagDependency;

/**
 * Starting a test, or showing its winner to everyone, clears cached copies of
 * its pages, Blitz or not.
 *
 * Craft Cloud's static cache keeps serving a page cached before a test started,
 * so ABTestCraft never runs and nobody is assigned. The plugin invalidates
 * Craft's caches for the test's entries, which Cloud (and Craft's own
 * `{% cache %}` blocks) act on.
 */
class PageCacheIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] */
    private array $pageIds = [];

    /** @var string[] tags seen by Elements::EVENT_INVALIDATE_CACHES handlers */
    private array $invalidatedTags = [];

    /** @var string[] What the last clearedAfterACheck() cleared by itself */
    private array $clearedUris = [];

    private ?User $admin = null;

    protected function _before(): void
    {
        $this->admin = User::find()->admin()->status(null)->one();
        if (!$this->admin) {
            $this->markTestSkipped('Needs an admin user');
        }

        Event::on(Elements::class, Elements::EVENT_INVALIDATE_CACHES, [$this, 'recordInvalidatedTags']);
    }

    protected function _after(): void
    {
        Event::off(Elements::class, Elements::EVENT_INVALIDATE_CACHES, [$this, 'recordInvalidatedTags']);

        foreach ($this->testIds as $id) {
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        // Children first, so deleting a parent doesn't leave them to the structure
        foreach (array_reverse($this->pageIds) as $id) {
            $page = Entry::find()->id($id)->site('*')->status(null)->drafts(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
        }
        // Tests deleted above (deleteAll() skips the record's own events) mustn't stay in the map of tested pages
        PageCacheService::forgetTestedPages();
    }

    public function recordInvalidatedTags(InvalidateElementCachesEvent $event): void
    {
        array_push($this->invalidatedTags, ...$event->tags);
    }

    /**
     * R14-P1: a template that turns Blitz's caching back on (`craft.blitz.options({cachingEnabled: true})`) after
     * the plugin kept a tested page out of it mustn't get the page saved: Blitz would serve one visitor's version
     * to everyone, and nobody would be counted.
     *
     * @group needs-blitz
     */
    public function testATemplateCantPutATestedPageBackInBlitz(): void
    {
        $blitzClass = 'putyourlightson\\blitz\\Blitz';
        if (!class_exists($blitzClass) || !Craft::$app->getPlugins()->isPluginEnabled('blitz')) {
            $this->markTestSkipped('Needs Blitz');
        }
        $pageCache = new \livehand\abtestcraft\services\PageCacheService();
        $pageCache->excludeCurrentRequest();
        $blitz = $blitzClass::$plugin;
        $this->assertFalse($blitz->generateCache->options->cachingEnabled);

        // What the template does
        (new \putyourlightson\blitz\variables\BlitzVariable())->options(['cachingEnabled' => true]);
        $this->assertTrue($blitz->generateCache->options->cachingEnabled);

        $event = new \putyourlightson\blitz\events\ResponseEvent([
            'siteUri' => new \putyourlightson\blitz\models\SiteUriModel(['siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'uri' => 'r14-p1']),
            'response' => Craft::$app->getResponse(),
        ]);
        $blitz->cacheRequest->trigger('beforeSaveAndPrepareResponse', $event);
        $this->assertFalse($event->isValid, 'Blitz is told not to save the page');
        $blitz->generateCache->options->cachingEnabled = true;
        // (Blitz's event handlers are for the whole class: this instance's stays, saying yes from now on)
        (new \ReflectionProperty($pageCache, 'keptOutOfBlitz'))->setValue($pageCache, false);
    }

    public function testStartingATestInvalidatesItsPagesChildPagesAndVariant(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);

        // A {% cache %} block (or any data cached against the child page) from before the test
        $cache = Craft::$app->getCache();
        $cacheKey = 'abtestcraft-page-cache-test-' . StringHelper::randomString(8);
        $cache->set($cacheKey, 'before the test', 0, new TagDependency(['tags' => ["element::{$child->id}"]]));

        $test = $this->createTest($parent, $variant);
        $this->invalidatedTags = [];

        $result = ABTestCraft::getInstance()->tests->startTest($test);

        $this->assertTrue($result, is_string($result) ? $result : 'startTest failed');
        $this->assertContains("element::{$parent->id}", $this->invalidatedTags);
        $this->assertContains("element::{$child->id}", $this->invalidatedTags);
        $this->assertContains("element::{$variant->id}", $this->invalidatedTags);
        $this->assertFalse($cache->get($cacheKey), 'Data cached against a child page should be invalidated');
    }

    /**
     * Child-page mappings are only read for a running test (or one showing its
     * winner): they're built when it starts, not on every save, since with a
     * large structure each rebuild is a queue job
     */
    public function testChildPagesAreMappedWhenATestStartsNotOnEverySave(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $tests = ABTestCraft::getInstance()->tests;
        $mapped = fn(int $testId) => (new \craft\db\Query())->from('{{%abtestcraft_test_descendants}}')
            ->where(['testId' => $testId])->column();

        $test = $this->createTest($parent, $variant);
        $this->assertSame([], $mapped((int) $test->id), 'A draft needs no mappings');

        $this->assertTrue($tests->startTest($test));
        $this->assertContains($child->id, array_map('intval', (new \craft\db\Query())->select(['descendantEntryId'])
            ->from('{{%abtestcraft_test_descendants}}')->where(['testId' => $test->id])->column()));
        $before = $mapped((int) $test->id);

        // Saving learnings on the running test doesn't rebuild them
        $test = $tests->getTestById((int) $test->id);
        $test->learnings = 'Noted';
        $this->assertTrue($tests->saveTest($test));
        $this->assertSame($before, $mapped((int) $test->id), 'Same rows, not rebuilt');
    }

    /**
     * R11-R4: a child page created in the control panel starts as an
     * unpublished draft, which is what goes in the structure; publishing it
     * moves nothing. It's mapped when it's published, and under a page
     * showing its winner too.
     */
    public function testChildPagesAddedLaterAreMapped(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $tests = ABTestCraft::getInstance()->tests;
        $mapped = fn(int $testId) => array_map('intval', (new \craft\db\Query())->select(['descendantEntryId'])
            ->from('{{%abtestcraft_test_descendants}}')->where(['testId' => $testId])->column());
        $test = $this->createTest($parent, $variant);
        $this->assertTrue($tests->startTest($test));

        // "New child" in the control panel: an unpublished draft in the structure, then Create
        $new = new Entry();
        $new->sectionId = $parent->sectionId;
        $new->typeId = $parent->typeId;
        $new->siteId = $parent->siteId;
        $new->title = 'Added while running ' . StringHelper::randomString(6);
        $new->slug = 'added-' . strtolower(StringHelper::randomString(8));
        $new->setParentId((int) $parent->id);
        $new->setAuthorIds([(int) $this->admin->id]);
        $this->assertTrue(Craft::$app->getDrafts()->saveElementAsDraft($new, (int) $this->admin->id, null, null, false));
        $this->pageIds[] = (int) $new->id;
        $this->assertNotContains((int) $new->id, $mapped((int) $test->id), 'A draft isn\'t a page yet');
        $published = Craft::$app->getDrafts()->applyDraft($new);
        $this->assertContains((int) $published->id, $mapped((int) $test->id), 'Mapped once published');

        // Under a page showing its winner
        $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id), Test::VARIANT_VARIANT));
        $this->assertTrue($tests->setServeWinner($tests->getTestById((int) $test->id), true));
        $later = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $parent->id);
        $this->assertContains((int) $later->id, $mapped((int) $test->id), 'Mapped under a shown winner');
    }

    public function testShowingTheWinnerToEveryoneInvalidatesItsPage(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $this->invalidatedTags = [];

        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT, true));

        $this->assertContains("element::{$parent->id}", $this->invalidatedTags);
    }

    /**
     * While ABTestCraft is switched off its pages are cached as the original (and a winner shown to everyone
     * stays cached as the winner); switched on or off, those copies are cleared, or a running test would assign
     * nobody on a page served from the cache
     */
    /**
     * R14-P3, P6: while the plugin was off, Blitz cached pages without the page script (goals counted on any page,
     * like a thank-you page, went missing there), and nothing kept the child page mappings up to date. Switching it
     * back on clears the whole page cache and maps the child pages again.
     */
    public function testSwitchingBackOnClearsEveryPageAndMapsChildPagesAgain(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id));

        $blitz = new class {
            public int $clearedAll = 0;
            public object $clearCache;
            public object $cachePurger;
            public object $refreshCache;

            public function __construct()
            {
                $owner = $this;
                $this->clearCache = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function __call(string $name, array $arguments): void
                    {
                        if ($name === 'clearAll') {
                            $this->owner->clearedAll++;
                        }
                    }
                };
                $this->cachePurger = $this->refreshCache = new class {
                    public function __call(string $name, array $arguments): void
                    {
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };
        $state = ABTestCraft::getInstance()->state;
        $fingerprint = $state->get('pageScriptFingerprint');
        try {
            $service->markSwitchedOff();
            // A page moved under the tested page while it was off: no mapping
            \craft\helpers\Db::delete('{{%abtestcraft_test_descendants}}', ['descendantEntryId' => $child->id]);

            $this->assertTrue($service->clearIfSwitchedBackOn());
            $this->assertSame(1, $blitz->clearedAll, 'Every cached page cleared');
            $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id), 'Mapped again');
            $this->assertFalse($service->clearIfSwitchedBackOn(), 'Once');
        } finally {
            $state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
            if ($fingerprint === null) {
                \craft\helpers\Db::delete('{{%abtestcraft_state}}', ['key' => 'pageScriptFingerprint']);
            } else {
                $state->set('pageScriptFingerprint', $fingerprint);
            }
        }
    }

    /**
     * R44-J-B: a page whose blocks are repaired isn't saved, which is what Blitz goes by. Other pages that show it (a
     * list of pages with their blocks, say) kept a block twice in their cached copies
     */
    public function testARepairedPageIsRefreshedWhereverBlitzHasIt(): void
    {
        $blitz = new class {
            public array $calls = [];

            public bool $isFailing = false;

            public object $refreshCache;

            public function __construct()
            {
                $this->refreshCache = new class ($this) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function addElementIds(string $elementType, array $elementIds): void
                    {
                        $this->owner->calls[] = [$elementType, $elementIds];
                    }

                    public function refresh(bool $forceClear = false, bool $forceGenerate = false): void
                    {
                        $this->owner->calls[] = 'refresh';
                        if ($this->owner->isFailing) {
                            throw new \RuntimeException('No');
                        }
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(public ?object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };

        $service->refreshPagesShowing(123);
        $this->assertSame([[Entry::class, [123]], 'refresh'], $blitz->calls);
        $blitz->isFailing = true;
        $service->refreshPagesShowing(124);
        $this->assertCount(4, $blitz->calls, 'Failing, it keeps nothing from being repaired');
        $service->fakeBlitz = null;
        $service->refreshPagesShowing(125);
        $this->assertCount(4, $blitz->calls);
    }

    /**
     * R14-P8: a "Change this page" test's child pages aren't in it. Starting one on a page with thousands of child
     * pages cleared and purged them all, and so did every page added below it.
     *
     * @group needs-blitz
     */
    public function testAChangeThisPageTestClearsOnlyItsOwnPage(): void
    {
        // The pages to clear are Blitz's own SiteUriModel objects
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        [$parent, $child] = $this->makeParentAndChild();
        $test = new Test();
        $test->siteId = (int) $parent->siteId;
        $test->name = 'Page cache draft test ' . StringHelper::randomString(6);
        $test->handle = 'pageCacheDraft' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $parent->id;
        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        $test->createVariantDraft = true;
        $test->goalType = Goal::TYPE_PHONE;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;

        $blitz = new class {
            public array $cleared = [];
            public object $clearCache;
            public object $cachePurger;

            public function __construct()
            {
                $owner = $this;
                $this->clearCache = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function clearUris(array $siteUris): void
                    {
                        foreach ($siteUris as $siteUri) {
                            $this->owner->cleared[] = $siteUri->uri;
                        }
                    }
                };
                $this->cachePurger = new class {
                    public function __call(string $name, array $arguments): void
                    {
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };
        $service->clearTestPages($test);

        $this->assertContains((string) $parent->uri, $blitz->cleared, 'Its own page');
        $this->assertNotContains((string) $child->uri, $blitz->cleared, 'Not the pages below it');
    }

    /**
     * R14-P4: ending a paused test with its winner shown to everyone rebuilt the child page mappings without clearing
     * them when the rebuild was queued (more than 50 child pages): a child page visited before the job ran stayed
     * cached without the winner.
     */
    public function testShowingAPausedTestsWinnerClearsChildPagesAfterAQueuedRebuild(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $plugin = ABTestCraft::getInstance();
        $this->assertTrue($plugin->tests->startTest($test));
        $this->assertTrue($plugin->tests->pauseTest($test));

        $cascade = $plugin->cascade;
        $spy = new class extends \livehand\abtestcraft\services\CascadeService {
            public array $flags = [];

            public function rebuildDescendants(Test $test, bool $clearPageCacheWhenQueued = false): bool
            {
                $this->flags[] = $clearPageCacheWhenQueued;
                return parent::rebuildDescendants($test, $clearPageCacheWhenQueued);
            }
        };
        $plugin->set('cascade', $spy);
        try {
            $this->assertTrue($plugin->tests->completeTest($test, Test::VARIANT_VARIANT, true));
        } finally {
            $plugin->set('cascade', $cascade);
        }
        $this->assertSame([true], $spy->flags);
    }

    public function testSwitchingThePluginOnOrOffInvalidatesRunningAndShownWinnerPages(): void
    {
        [$running] = $this->makeParentAndChild();
        $runningVariant = $this->makePage($running->sectionId, $running->typeId, $running->siteId);
        $runningTest = $this->createTest($running, $runningVariant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($runningTest));
        [$won] = $this->makeParentAndChild();
        $wonVariant = $this->makePage($won->sectionId, $won->typeId, $won->siteId);
        $wonTest = $this->createTest($won, $wonVariant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($wonTest));
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($wonTest, Test::VARIANT_VARIANT, true));

        try {
            foreach ([Plugins::EVENT_AFTER_ENABLE_PLUGIN, Plugins::EVENT_BEFORE_DISABLE_PLUGIN] as $eventName) {
                $this->invalidatedTags = [];
                Event::trigger(Plugins::class, $eventName, new PluginEvent(['plugin' => ABTestCraft::getInstance()]));

                $this->assertContains("element::{$running->id}", $this->invalidatedTags, $eventName);
                $this->assertContains("element::{$won->id}", $this->invalidatedTags, $eventName);
            }
        } finally {
            // (or the next check, in some other test, takes the plugin for just switched back on)
            ABTestCraft::getInstance()->state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
        }

        // Another plugin switched on: nothing to do
        $this->invalidatedTags = [];
        $other = clone ABTestCraft::getInstance();
        Event::trigger(Plugins::class, Plugins::EVENT_AFTER_ENABLE_PLUGIN, new PluginEvent(['plugin' => $other]));
        $this->assertNotContains("element::{$running->id}", $this->invalidatedTags);
    }

    /**
     * With SEOmatic, a variant entry is left out of its sitemaps while its test runs or is paused, and while its
     * winner is shown; each change clears what's remembered, so the next sitemap build sees it
     */
    public function testVariantEntriesStayOutOfSeomaticSitemapsWhileTested(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $tests = ABTestCraft::getInstance()->tests;

        $this->assertTrue($this->sitemapIncludes($variant), 'Listed before the test starts');

        $this->assertTrue($tests->startTest($test));
        $this->assertFalse($this->sitemapIncludes($variant), 'Left out while the test runs');
        $this->assertTrue($this->sitemapIncludes($parent), 'The tested page stays listed');

        $this->assertTrue($tests->pauseTest($test));
        $this->assertFalse($this->sitemapIncludes($variant), 'Left out while paused');

        $this->assertTrue($tests->completeTest($test, Test::VARIANT_CONTROL));
        $this->assertTrue($this->sitemapIncludes($variant), 'Listed again once the test ends');

        // The variant won (stored: showing it acts on the test as it's saved)
        TestRecord::updateAll(['winnerVariant' => Test::VARIANT_VARIANT], ['id' => $test->id]);
        $this->assertTrue($tests->setServeWinner($test, true));
        $this->assertFalse($this->sitemapIncludes($variant), 'Left out while its winner is shown');

        $this->assertTrue($tests->deleteTest($test));
        $this->assertTrue($this->sitemapIncludes($variant), 'Listed again once the test is trashed');
    }

    /**
     * Whether SEOmatic would list an entry in its sitemap, as far as ABTestCraft decides
     */
    private function sitemapIncludes(Entry $entry): bool
    {
        // Without SEOmatic, a stand-in for the class its event is triggered on
        if (!class_exists('nystudio107\\seomatic\\helpers\\Sitemap')) {
            eval('namespace nystudio107\\seomatic\\helpers; class Sitemap {}');
        }
        $event = new class () extends Event {
            public mixed $element = null;
            public bool $include = true;
        };
        $event->element = $entry;
        Event::trigger('nystudio107\\seomatic\\helpers\\Sitemap', 'includeSitemapEntry', $event);

        return $event->include;
    }

    /**
     * The script on every page changing (an update, or consent settings in
     * config/abtestcraft.php) clears Blitz's whole cache once, so cached pages
     * get the new script; the once-a-minute check notices it
     */
    public function testBlitzIsClearedWhenThePageScriptChanges(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $saved = $state->get('pageScriptFingerprint');
        $blitz = new class {
            public int $cleared = 0;
            public int $purged = 0;
            public object $clearCache;
            public object $cachePurger;

            public function __construct()
            {
                $owner = $this;
                $this->clearCache = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function clearAll(): void
                    {
                        $this->owner->cleared++;
                    }
                };
                $this->cachePurger = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function purgeAll(): void
                    {
                        $this->owner->purged++;
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };

        try {
            // Records the current script (clearing if this database's last one differed)
            $service->clearAllIfPageScriptChanged();
            $this->assertFalse($service->clearAllIfPageScriptChanged(), 'Unchanged: left alone');

            $before = $blitz->cleared;
            $state->set('pageScriptFingerprint', 'an older script');
            $this->assertTrue($service->clearAllIfPageScriptChanged(), 'Changed: cleared');
            $this->assertTrue($service->clearAllIfPageScriptChanged(true), 'Forced by an update: cleared');
            $this->assertSame($before + 2, $blitz->cleared);
            $this->assertSame($blitz->cleared, $blitz->purged, 'Purged too');

            // The check also runs during control panel requests (and saving
            // the settings is one), where Craft's action URLs carry the CP
            // trigger: the same script mustn't look changed there (R11-R2)
            $service->clearAllIfPageScriptChanged();
            $request = Craft::$app->getRequest();
            Craft::$app->set('request', new class extends \craft\web\Request {
                public function getIsCpRequest(): bool
                {
                    return true;
                }

                public function getIsConsoleRequest(): bool
                {
                    return false;
                }
            });
            try {
                $this->assertFalse($service->clearAllIfPageScriptChanged(), 'A CP request: left alone');
            } finally {
                Craft::$app->set('request', $request);
            }
            $this->assertFalse($service->clearAllIfPageScriptChanged(), 'Back on the front end: left alone');
        } finally {
            if ($saved === null) {
                \craft\helpers\Db::delete('{{%abtestcraft_state}}', ['key' => 'pageScriptFingerprint']);
            } else {
                $state->set('pageScriptFingerprint', $saved);
            }
        }
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * @return array{Entry, Entry}
     */
    /**
     * R13-A1: from Craft 5.9, moving an entry in a structure fires
     * Structures::EVENT_AFTER_UPDATE_ELEMENT, not EVENT_AFTER_MOVE_ELEMENT.
     * A page moved out from under a tested page loses its mapping, and one
     * moved under it gets one.
     */
    public function testMovingAPageInOrOutFromUnderATestedPageRemapsIt(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $other = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest($parent, $variant);
        $this->assertTrue($tests->startTest($test));
        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id));

        $structures = Craft::$app->getStructures();
        $structureId = (int) $parent->structureId;
        $structures->append($structureId, $child, $other, 'update');
        $this->assertNotContains((int) $child->id, $this->mappedIds((int) $test->id), 'Moved out: no longer mapped');

        $structures->append($structureId, $other, $parent, 'update');
        $mapped = $this->mappedIds((int) $test->id);
        $this->assertContains((int) $other->id, $mapped, 'Moved under the tested page: mapped');
        $this->assertContains((int) $child->id, $mapped, 'And the page that came with it');
    }

    /**
     * R13-A5: deleting the variant entry and restoring it from the trash
     * leaves the child pages following it again
     */
    public function testRestoringADeletedVariantEntryKeepsItsChildPagesMapped(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id));

        $this->assertTrue(Craft::$app->getElements()->deleteElement($variant));
        $restored = Entry::find()->id($variant->id)->siteId($variant->siteId)->status(null)->trashed()->one();
        $this->assertTrue(Craft::$app->getElements()->restoreElement($restored));

        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id), 'Mapped again once restored');
    }

    /**
     * R14-P2: the mappings pointed at the first variant's entry. Deleting it (cleaning up a loser after the guardrail
     * switched it off, or after another variant won) dropped every child page from the test, and no rebuild could
     * bring them back: the other variants' visitors saw the original as the parent, and Blitz cached the pages.
     */
    public function testDeletingTheFirstVariantsEntryKeepsChildPagesMapped(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $first = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $second = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $first);
        $test->setVariants([
            new \livehand\abtestcraft\models\Variant(['key' => 'variant', 'entryId' => (int) $first->id, 'trafficShare' => 25]),
            new \livehand\abtestcraft\models\Variant(['key' => 'variant2', 'entryId' => (int) $second->id, 'trafficShare' => 25]),
        ]);
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id));

        $this->assertTrue(Craft::$app->getElements()->deleteElement($first));
        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id), 'Still mapped, for the other variant');

        // And rebuilding (a page moved, the test resumed) still maps them
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        $this->assertContains((int) $child->id, $this->mappedIds((int) $test->id), 'Mapped by a rebuild');
    }

    /**
     * R13-A6: deleting a page between the tested page and a deeper page
     * moves the deeper page up; its mapping follows (depth 1, not 2)
     */
    public function testDeletingAMiddlePageUpdatesTheDepthBelowIt(): void
    {
        [$parent, $middle] = $this->makeParentAndChild();
        $deep = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $middle->id);
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $depth = fn() => (int) (new \craft\db\Query())->select(['depth'])->from('{{%abtestcraft_test_descendants}}')
            ->where(['testId' => $test->id, 'descendantEntryId' => $deep->id])->scalar();
        $this->assertSame(2, $depth());

        $this->assertTrue(Craft::$app->getElements()->deleteElement($middle));

        $this->assertSame(1, Entry::find()->id($deep->id)->siteId($deep->siteId)->status(null)->one()->level - $parent->level);
        $this->assertSame(1, $depth(), 'Its mapping says it\'s now a child of the tested page');
    }

    /**
     * R13-B1: the variant entry of a winner shown to everyone is edited. Blitz doesn't refresh pages for a
     * disabled entry, so the plugin clears the test's pages.
     */
    public function testEditingAWinningVariantEntryClearsItsPages(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        \craft\helpers\Db::update('{{%abtestcraft_tests}}', [
            'status' => Test::STATUS_COMPLETED, 'serveWinner' => true, 'winnerVariant' => 'variant',
        ], ['id' => $test->id]);

        $plugin = ABTestCraft::getInstance();
        $original = $plugin->get('pageCache');
        $fake = new class extends \livehand\abtestcraft\services\PageCacheService {
            public array $cleared = [];

            public function clearTestPages(Test $test): void
            {
                $this->cleared[] = (int) $test->id;
            }
        };
        $plugin->set('pageCache', $fake);
        try {
            $variant->enabled = false;
            $variant->title .= ' edited';
            $this->assertTrue(Craft::$app->getElements()->saveElement($variant));
        } finally {
            $plugin->set('pageCache', $original);
        }

        $this->assertContains((int) $test->id, $fake->cleared);
    }

    /**
     * R15-P3: a variant entry moved below its original after the test started was mapped as one of the original's
     * child pages: visits to its own address were assigned and counted, some as the original.
     */
    public function testAVariantMovedBelowItsOriginalIsntOneOfItsChildPages(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));

        $variant->setParentId((int) $parent->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($variant));
        $cascade = ABTestCraft::getInstance()->cascade;
        $this->assertTrue($cascade->doRebuildDescendants(ABTestCraft::getInstance()->tests->getTestById((int) $test->id)));

        $this->assertNotNull($cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId), 'The child page is mapped');
        $this->assertNull($cascade->getCascadeInfo((int) $variant->id, (int) $parent->siteId), 'The variant isn\'t');
    }

    /**
     * R16-D1: switched off without any event (Craft's `disabledPlugins`, or a deploy with the package missing for a
     * while), so nothing recorded it: Blitz kept serving the tested page cached as the original after it was back. A
     * running test's page is never in Blitz while the plugin runs, so a copy of it there means it was off.
     *
     * @group needs-blitz
     */
    public function testARunningTestsPageFoundInBlitzMeansItWasOff(): void
    {
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $plugin = ABTestCraft::getInstance();
        $this->assertTrue($plugin->tests->startTest($test));

        $blitz = new class {
            public array $cached = [];
            public int $clearedAll = 0;
            public object $cacheStorage;
            public object $clearCache;
            public object $cachePurger;

            public function __construct()
            {
                $owner = $this;
                $this->cacheStorage = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function get(object $siteUri): ?string
                    {
                        return $this->owner->cached[$siteUri->siteId . ':' . $siteUri->uri] ?? null;
                    }
                };
                $this->clearCache = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function clearAll(): void
                    {
                        $this->owner->clearedAll++;
                        $this->owner->cached = [];
                    }

                    public function __call(string $name, array $arguments): void
                    {
                    }
                };
                $this->cachePurger = new class {
                    public function __call(string $name, array $arguments): void
                    {
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };
        $original = $plugin->get('pageCache');
        $plugin->set('pageCache', $service);
        $key = \livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY;
        $plugin->state->delete('switchedOffFoundAt');
        try {
            // A page script that changed since it was recorded (another test can leave it so) clears everything once
            $plugin->rules->tick();
            $blitz->clearedAll = 0;
            // Nothing in Blitz: nothing to do
            $plugin->rules->tick();
            $this->assertSame(0, $blitz->clearedAll);

            // The tested page cached as the original while it was off
            $blitz->cached[$parent->siteId . ':' . $parent->uri] = '<html>Original</html>';
            $plugin->rules->tick();
            $this->assertSame(1, $blitz->clearedAll, 'Everything cleared, as when switched back on');
            $this->assertNotSame('1', $plugin->state->get($key));

            $plugin->rules->tick();
            $this->assertSame(1, $blitz->clearedAll, 'Once');
        } finally {
            $plugin->set('pageCache', $original);
            $plugin->state->set($key, '');
        }
    }

    /**
     * R17-S1: only a running test's own page was checked, so a winner's page, a page below a tested page or a
     * variant's page cached while ABTestCraft was off stayed in Blitz once it was back
     *
     * @group needs-blitz
     */
    public function testAnyTestPageCachedWhileOffMeansItWasOff(): void
    {
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        $plugin = ABTestCraft::getInstance();
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue($plugin->tests->startTest($test));

        $this->assertSame(0, $this->clearedAfterACheck([]), 'Nothing in Blitz');
        $this->assertSame(1, $this->clearedAfterACheck([$child->siteId . ':' . $child->uri => '<html>Original</html>']), 'A page below it');
        $this->assertSame(1, $this->clearedAfterACheck([$variant->siteId . ':' . $variant->uri => '<html>Variant</html>']), "The variant's page");

        // Its winner shown to everyone: its pages are kept in Blitz, with the page script while it runs
        $test = $plugin->tests->getTestById($test->id);
        $this->assertTrue($plugin->tests->completeTest($test, $test->getVariants()[0]->key, true));
        $page = '<html><head><script>(function(){var A=window.ABTestCraft=window.ABTestCraft||{};})();</script></head></html>';
        $without = '<html><head></head>Original</html>';
        $this->assertSame(0, $this->clearedAfterACheck([$parent->siteId . ':' . $parent->uri => $page]), 'Cached with it running');
        $this->assertSame(0, $this->clearedAfterACheck([$child->siteId . ':' . $child->uri => $page]));
        $this->assertSame(1, $this->clearedAfterACheck([$parent->siteId . ':' . $parent->uri => $without]), 'Cached without it');
        $this->assertSame(1, $this->clearedAfterACheck([$child->siteId . ':' . $child->uri => $without]));

        // JSON and parts of pages never have the page script: they don't say it was off (R18-B2)
        $this->assertSame(0, $this->clearedAfterACheck([$parent->siteId . ':' . $parent->uri => '{"title":"Original"}']));
        $this->assertSame(0, $this->clearedAfterACheck([$child->siteId . ':' . $child->uri => '<header>Original</header>']));
    }

    /**
     * R18-B2: a page moved below a tested page is only handled as the test's once the queue has mapped it. Until
     * then Blitz rightly keeps it, and each check took that as "ABTestCraft was off" and emptied all of Blitz.
     *
     * @group needs-blitz
     */
    public function testAPageBelowThatIsntMappedYetDoesntMeanItWasOff(): void
    {
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $cached = [$child->siteId . ':' . $child->uri => '<html><head></head>Original</html>'];
        $this->assertSame(1, $this->clearedAfterACheck($cached), 'Mapped');

        Craft::$app->getDb()->createCommand()
            ->delete('{{%abtestcraft_test_descendants}}', ['testId' => $test->id, 'descendantEntryId' => $child->id])
            ->execute();
        $this->assertSame(0, $this->clearedAfterACheck($cached), 'Not mapped');
    }

    /**
     * R18-B3: Blitz stores a page with a query string, its page 2 and an uppercase address as copies of their own,
     * and only the plain address was looked at
     *
     * @group needs-blitz
     */
    public function testEveryCopyOfATestPageIsChecked(): void
    {
        $db = Craft::$app->getDb();
        if (!$db->tableExists('{{%blitz_caches}}')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));

        $copies = [$parent->uri . '?utm_source=news', $parent->uri . '/p2', strtoupper($parent->uri)];
        foreach ([...$copies, $parent->uri . '-other'] as $uri) {
            $db->createCommand()->insert('{{%blitz_caches}}', ['siteId' => $parent->siteId, 'uri' => $uri]
                + ($db->columnExists('{{%blitz_caches}}', 'uriHash') ? ['uriHash' => md5($uri)] : []))->execute();
        }
        try {
            foreach ($copies as $uri) {
                $this->assertSame(1, $this->clearedAfterACheck([$parent->siteId . ':' . $uri => '<html>Original</html>']), $uri);
            }
            $other = [$parent->siteId . ':' . $parent->uri . '-other' => '<html>Other</html>'];
            $this->assertSame(0, $this->clearedAfterACheck($other), "Another page's address");
        } finally {
            $db->createCommand()->delete('{{%blitz_caches}}', ['like', 'uri', $parent->uri])->execute();
            $db->createCommand()->delete('{{%blitz_caches}}', ['uri' => strtoupper($parent->uri)])->execute();
        }
    }

    /**
     * R18-X2: cron runs the checks whatever state the site is in. While an update waits for `craft up`, the site
     * answers with Craft's 503, and an emptied cache would leave visitors with nothing else.
     *
     * @group needs-blitz
     */
    public function testTheCacheIsntClearedWhileAnUpdateWaits(): void
    {
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($this->createTest($parent, $variant)));
        $cached = [$parent->siteId . ':' . $parent->uri => '<html><head></head>Original</html>'];

        $original = Craft::$app->getUpdates();
        Craft::$app->set('updates', new class extends \craft\services\Updates {
            public function getIsUpdatePending(): bool
            {
                return true;
            }
        });
        try {
            $this->assertSame(0, $this->clearedAfterACheck($cached));
        } finally {
            Craft::$app->set('updates', $original);
        }
        $this->assertSame(1, $this->clearedAfterACheck($cached), 'After the update');
    }

    /**
     * R18-B7: switching Blitz back on clears the live tests' pages: it has them as they were when it was switched off
     */
    public function testSwitchingBlitzBackOnClearsTestPages(): void
    {
        $plugin = ABTestCraft::getInstance();
        $original = $plugin->get('pageCache');
        $recorder = new class extends \livehand\abtestcraft\services\PageCacheService {
            public int $cleared = 0;

            public function clearLiveTestPages(): void
            {
                $this->cleared++;
            }
        };
        $plugin->set('pageCache', $recorder);
        try {
            foreach (['other' => 0, 'blitz' => 1] as $handle => $expected) {
                Craft::$app->getPlugins()->trigger(
                    \craft\services\Plugins::EVENT_AFTER_ENABLE_PLUGIN,
                    new \craft\events\PluginEvent(['plugin' => new \craft\base\Plugin($handle, Craft::$app)])
                );
                RequestEnd::reach();
                $this->assertSame($expected, $recorder->cleared, $handle);
            }
        } finally {
            $plugin->set('pageCache', $original);
        }
    }

    /**
     * R18-B1: Craft Cloud copies a template's `{% expires %}` into CDN-Cache-Control, which wins at its edge over
     * the `private` a test page gets: one visitor's version was kept for everyone
     */
    public function testAPrivatePageIsPrivateForACdnToo(): void
    {
        foreach (['public, max-age=3600', 'private, no-cache', 'no-store'] as $cacheControl) {
            $response = new \craft\web\Response();
            $headers = $response->getHeaders();
            $headers->set('Cache-Control', $cacheControl);
            $headers->set('CDN-Cache-Control', 'public, max-age=3600');
            $headers->set('Cloudflare-CDN-Cache-Control', 'max-age=3600');
            $headers->set('Surrogate-Control', 'max-age=3600');
            $headers->set('X-Accel-Expires', '3600');
            \livehand\abtestcraft\services\PageCacheService::makeResponsePrivate($response);

            $this->assertSame('private, no-cache', $headers->get('CDN-Cache-Control'), $cacheControl);
            $this->assertSame('private, no-cache', $headers->get('Cloudflare-CDN-Cache-Control'), $cacheControl);
            $this->assertNull($headers->get('Surrogate-Control'), $cacheControl);
            $this->assertNull($headers->get('X-Accel-Expires'), $cacheControl);
            $this->assertStringNotContainsString('public', (string) $headers->get('Cache-Control'), $cacheControl);
        }
        $response = new \craft\web\Response();
        \livehand\abtestcraft\services\PageCacheService::makeResponsePrivate($response);
        $this->assertFalse($response->getHeaders()->has('CDN-Cache-Control'), 'Not added where nothing sets it');
    }

    /**
     * R19-R1: the address of a test's page that's in the trash, switched off, scheduled or expired can belong to
     * another page. Blitz keeps that one, and each check took it for the test's and emptied all of Blitz.
     *
     * @group needs-blitz
     */
    public function testAnotherPageAtATestPagesAddressDoesntMeanItWasOff(): void
    {
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        $elements = Craft::$app->getElements();
        $without = '<html><head></head>Another page</html>';
        $make = function () {
            [$parent, $child] = $this->makeParentAndChild();
            $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
            $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($this->createTest($parent, $variant)));

            return [$parent, $child, $variant];
        };
        $at = fn(Entry $page) => [$page->siteId . ':' . $page->uri => $without];

        [$parent, $child, $variant] = $make();
        $this->assertSame(1, $this->clearedAfterACheck($at($child)), 'While it\'s the test\'s');
        $child->enabled = false;
        $this->assertTrue($elements->saveElement($child));
        $this->assertSame(0, $this->clearedAfterACheck($at($child)), 'Switched off');
        $child->enabled = true;
        $child->postDate = new \DateTime('+1 day');
        $this->assertTrue($elements->saveElement($child));
        $this->assertSame(0, $this->clearedAfterACheck($at($child)), 'Scheduled');
        $child->postDate = new \DateTime('-2 days');
        $child->expiryDate = new \DateTime('-1 day');
        $this->assertTrue($elements->saveElement($child));
        $this->assertSame(0, $this->clearedAfterACheck($at($child)), 'Expired');
        $this->assertTrue($elements->deleteElement($variant));
        $this->assertSame(0, $this->clearedAfterACheck($at($variant)), 'A variant in the trash');

        [$parent, , $variant] = $make();
        $this->assertTrue($elements->deleteElement($parent));
        $this->assertSame(0, $this->clearedAfterACheck($at($parent)), 'The original in the trash');
        $this->assertSame(0, $this->clearedAfterACheck($at($variant)), 'Its variant\'s page is an ordinary page then');
    }

    /**
     * R19-R1: if the check is ever wrong about a page, only that page is cleared from then on, not all of Blitz every
     * minute. And a test page cached while ABTestCraft was on (it has the page script) is all that needs clearing.
     *
     * @group needs-blitz
     */
    public function testBlitzIsntEmptiedAgainAndAgain(): void
    {
        if (!class_exists('putyourlightson\\blitz\\models\\SiteUriModel')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($this->createTest($parent, $variant)));
        $at = $parent->siteId . ':' . $parent->uri;
        $without = '<html><head></head>Original</html>';

        $this->assertSame(1, $this->clearedAfterACheck([$at => $without]));
        foreach ([1, 2] as $again) {
            $this->assertSame(0, $this->clearedAfterACheck([$at => $without], false), "Again ($again)");
            $this->assertSame([$parent->uri], $this->clearedUris);
        }
        ABTestCraft::getInstance()->state->set('switchedOffFoundAt', (string) (time() - 3700));
        $this->assertSame(1, $this->clearedAfterACheck([$at => $without], false), 'An hour later');

        $with = '<html><head><script>(function(){var A=window.ABTestCraft=window.ABTestCraft||{};})();</script></head></html>';
        $this->assertSame(0, $this->clearedAfterACheck([$at => $with]), 'Cached as the test started, say');
        $this->assertSame([$parent->uri], $this->clearedUris);
    }

    /**
     * R19-R5: Blitz switched off and on by a deploy fires no plugin event, and it still had the live tests' pages
     */
    public function testBlitzSwitchedBackOnByADeployIsNoticedByTheCheck(): void
    {
        $service = new class extends \livehand\abtestcraft\services\PageCacheService {
            public bool $on = true;
            public int $cleared = 0;

            protected function getBlitz(): ?object
            {
                return $this->on ? new \stdClass() : null;
            }

            public function clearLiveTestPages(): void
            {
                $this->cleared++;
            }
        };
        $state = ABTestCraft::getInstance()->state;
        $before = $state->get('blitzOn');
        try {
            $state->delete('blitzOn');
            $seen = [];
            foreach ([true, true, false, false, true, true] as $on) {
                $service->on = $on;
                $service->clearIfBlitzIsBackOn();
                $seen[] = $service->cleared;
            }
            $this->assertSame([0, 0, 0, 0, 1, 1], $seen);
        } finally {
            $before === null ? $state->delete('blitzOn') : $state->set('blitzOn', $before);
        }
    }

    /**
     * R19-C2: `{% cache %}` blocks of a page showing a variant draft as the winner are tagged with the draft, so they
     * went on showing it after "Stop showing the variant"
     */
    public function testNoLongerShowingADraftWinnerClearsItsCachedBlocks(): void
    {
        [$parent] = $this->makeParentAndChild();
        $test = new Test();
        $test->siteId = (int) $parent->siteId;
        $test->name = 'Page cache draft test ' . StringHelper::randomString(6);
        $test->handle = 'pageCacheDraft' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $parent->id;
        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        $test->createVariantDraft = true;
        $test->goalType = Goal::TYPE_PHONE;
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;
        (new GoalRecord(['testId' => $test->id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true]))->save(false);
        $this->assertTrue($tests->startTest($test));
        $this->assertTrue($tests->completeTest($test, $test->getVariants()[0]->key, true));
        $draft = $test->getVariantEntry();
        $this->assertNotNull($draft);

        $cache = Craft::$app->getCache();
        $cache->set('r19-c2', 'the variant', 60, new TagDependency(['tags' => ["element::{$draft->id}"]]));
        $this->assertTrue($tests->setServeWinner($tests->getTestById((int) $test->id), false));
        $this->assertFalse($cache->get('r19-c2'));
    }

    /**
     * R19-C1: what ESI needs stays on a tested page: without it visitors got Blitz's and Craft Cloud's bare
     * <esi:include> tags. And headers that still let a cache keep the page go (R19-C6, C7).
     */
    public function testAPrivatePageKeepsItsEsiAndNothingThatCachesIt(): void
    {
        $after = function (array $set): array {
            $response = new \craft\web\Response();
            foreach ($set as $name => $values) {
                foreach ((array) $values as $value) {
                    $response->getHeaders()->add($name, $value);
                }
            }
            \livehand\abtestcraft\services\PageCacheService::makeResponsePrivate($response);

            return array_map(fn($values) => implode(' + ', $values), $response->getHeaders()->toArray());
        };
        $private = ['cache-control' => 'private, no-cache'];

        foreach (['content="ESI/1.0"', ['content="ESI/1.0"', 'content="ESI/1.0"'], 'max-age=3600, content="ESI/1.0"'] as $value) {
            $this->assertSame(['surrogate-control' => 'no-store, content="ESI/1.0"'] + $private, $after(['Surrogate-Control' => $value]));
        }
        $this->assertSame($private, $after(['Surrogate-Control' => 'max-age=3600, stale-while-revalidate=30']));
        $this->assertSame($private, $after(['X-LiteSpeed-Cache-Control' => 'public, max-age=3600']));
        $this->assertSame($private, $after(['Expires' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT']));
        $this->assertSame($private, $after(['Cache-Control' => 'private="Set-Cookie", s-maxage=3600']));
        $this->assertSame($private, $after(['Cache-Control' => 'private, s-maxage=3600']));
        foreach (['no-store', 'private, max-age=60', 'private'] as $kept) {
            $this->assertSame(['cache-control' => $kept], $after(['Cache-Control' => $kept]));
        }
    }

    /**
     * R19-C5: a site module setting the header on Yii's response class had the last word, and a shared cache kept one
     * visitor's version for everyone
     */
    public function testATestedPageStaysPrivateWhateverAModuleSets(): void
    {
        $public = function (Event $event) {
            $event->sender->getHeaders()->set('Cache-Control', 'public, max-age=3600');
        };
        $general = Craft::$app->getConfig()->getGeneral();
        $caching = $general->enableTemplateCaching;
        Event::on(\yii\web\Response::class, \yii\web\Response::EVENT_AFTER_PREPARE, $public);
        $seen = [];
        $cache = function (Event $event) use (&$seen) {
            $seen[] = $event->sender->getHeaders()->get('Cache-Control');
        };
        Event::on(\craft\web\Response::class, \yii\web\Response::EVENT_AFTER_PREPARE, $cache);
        $pageCache = new \livehand\abtestcraft\services\PageCacheService();
        try {
            $pageCache->excludeCurrentRequest();
            $response = new \craft\web\Response();
            $response->getHeaders()->set('Cache-Control', 'public, max-age=60');
            $response->trigger(\yii\web\Response::EVENT_AFTER_PREPARE);
            $this->assertSame('private, no-cache', $response->getHeaders()->get('Cache-Control'));
            $this->assertSame(['private, no-cache'], $seen, 'A page cache written in PHP looks here (R20-C3)');
        } finally {
            Event::off(\yii\web\Response::class, \yii\web\Response::EVENT_AFTER_PREPARE, $public);
            Event::off(\craft\web\Response::class, \yii\web\Response::EVENT_AFTER_PREPARE, $cache);
            $general->enableTemplateCaching = $caching;
            $blitz = class_exists('putyourlightson\\blitz\\Blitz') ? \putyourlightson\blitz\Blitz::$plugin : null;
            if ($blitz !== null) {
                $blitz->generateCache->options->cachingEnabled = true;
                (new \ReflectionProperty($pageCache, 'keptOutOfBlitz'))->setValue($pageCache, false);
            }
        }
    }

    /**
     * R19-R6: finding every cached copy of a test's pages took seconds with many of both
     *
     * @group needs-blitz
     */
    public function testEveryCachedCopyOfAPageIsFound(): void
    {
        $db = Craft::$app->getDb();
        if (!$db->tableExists('{{%blitz_caches}}')) {
            $this->markTestSkipped('Needs Blitz installed');
        }
        $siteId = (int) Craft::$app->getSites()->getPrimarySite()->id;
        $base = 'r19-r6-' . strtolower(StringHelper::randomString(6));
        $copies = [$base, "$base?a=1", strtoupper($base) . '?b=2', "$base/p2", "$base/p34?c=3", strtoupper("$base/p5")];
        $others = ["$base/press", "$base/p2x", "$base-2", "$base/below", "$base/below/p2", "other/$base", "other?x=$base"];
        $hasHash = $db->columnExists('{{%blitz_caches}}', 'uriHash');
        $general = Craft::$app->getConfig()->getGeneral();
        $trigger = $general->pageTrigger;
        foreach ([...$copies, ...$others] as $uri) {
            $db->createCommand()->insert('{{%blitz_caches}}', ['siteId' => $siteId, 'uri' => $uri]
                + ($hasHash ? ['uriHash' => md5($uri)] : []))->execute();
        }
        try {
            $find = new \ReflectionMethod(\livehand\abtestcraft\services\PageCacheService::class, 'withCachedVariants');
            $found = $find->invoke(new \livehand\abtestcraft\services\PageCacheService(), $siteId, [$base, "$base-none"]);
            $this->assertEqualsCanonicalizing([...$copies, "$base-none"], $found);

            // A page trigger with a letter outside ASCII (R20-R5)
            $uri = "$base/straße2";
            $db->createCommand()->insert('{{%blitz_caches}}', ['siteId' => $siteId, 'uri' => $uri]
                + ($hasHash ? ['uriHash' => md5($uri)] : []))->execute();
            $general->pageTrigger = 'straße';
            $found = $find->invoke(new \livehand\abtestcraft\services\PageCacheService(), $siteId, [$base]);
            $this->assertContains($uri, $found);
        } finally {
            $general->pageTrigger = $trigger;
            $db->createCommand()->delete('{{%blitz_caches}}', ['like', 'lower([[uri]])', $base])->execute();
        }
    }

    /**
     * How often everything was cleared in one once-a-minute check, with Blitz holding $cached ("siteId:uri" => HTML)
     *
     * @param array<string, string> $cached
     */
    private function clearedAfterACheck(array $cached, bool $forget = true): int
    {
        $plugin = ABTestCraft::getInstance();
        $blitz = new class {
            public array $cached = [];
            public int $clearedAll = 0;
            public array $clearedUris = [];
            public object $cacheStorage;
            public object $clearCache;
            public object $cachePurger;

            public function __construct()
            {
                $owner = $this;
                $this->cacheStorage = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function get(object $siteUri): ?string
                    {
                        return $this->owner->cached[$siteUri->siteId . ':' . $siteUri->uri] ?? null;
                    }
                };
                $this->clearCache = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function clearAll(): void
                    {
                        $this->owner->clearedAll++;
                        $this->owner->cached = [];
                    }

                    public function clearUris(array $siteUris): void
                    {
                        foreach ($siteUris as $siteUri) {
                            $this->owner->clearedUris[] = $siteUri->uri;
                        }
                    }

                    public function __call(string $name, array $arguments): void
                    {
                    }
                };
                $this->cachePurger = new class {
                    public function __call(string $name, array $arguments): void
                    {
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };
        $original = $plugin->get('pageCache');
        $plugin->set('pageCache', $service);
        try {
            // A page script that changed since it was recorded (another test can leave it so) clears everything once
            $plugin->rules->tick();
            $blitz->clearedAll = 0;
            $blitz->clearedUris = [];
            $blitz->cached = $cached;
            if ($forget) {
                $plugin->state->delete('switchedOffFoundAt');
            }
            $plugin->rules->tick();
        } finally {
            $plugin->set('pageCache', $original);
            $plugin->state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
        }

        $this->clearedUris = $blitz->clearedUris;

        return $blitz->clearedAll;
    }

    /**
     * R16-D2: uninstalling left Blitz serving pages with the page script (posting to actions that are gone) and a
     * winner shown at the original's address; reinstalling left pages cached while it was gone without the script
     */
    public function testInstallingAndUninstallingClearEverything(): void
    {
        $plugin = ABTestCraft::getInstance();
        $fake = new class extends \livehand\abtestcraft\services\PageCacheService {
            public int $cleared = 0;

            public function clearEverything(): void
            {
                $this->cleared++;
            }
        };
        $original = $plugin->get('pageCache');
        $plugin->set('pageCache', $fake);
        try {
            foreach (['afterInstall', 'afterUninstall'] as $i => $hook) {
                (new \ReflectionMethod($plugin, $hook))->invoke($plugin);
                $this->assertSame($i + 1, $fake->cleared, $hook);
            }
        } finally {
            $plugin->set('pageCache', $original);
        }
    }

    /**
     * R14-P5: a page below a tested one is mapped for the test's site only. One added to that site later (saved, not
     * moved) was never mapped. Now any save of an unmapped page below it maps it; a mapped one rebuilds nothing.
     */
    public function testAPageBelowATestedOneIsMappedWhenSavedUnmapped(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $rowIds = fn() => array_map('intval', (new \craft\db\Query())->select(['id'])
            ->from('{{%abtestcraft_test_descendants}}')->where(['testId' => $test->id])->column());
        $before = $rowIds();
        $this->assertNotSame([], $before);

        // A mapped page saved: the same rows
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
        $this->assertSame($before, $rowIds(), 'Not rebuilt for an ordinary save');

        // Its row gone, as for a page that wasn't on the test's site: saving it maps it
        \craft\helpers\Db::delete('{{%abtestcraft_test_descendants}}', ['descendantEntryId' => $child->id]);
        $this->assertNull(ABTestCraft::getInstance()->cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId));
        $child = Entry::find()->id($child->id)->siteId($parent->siteId)->status(null)->one();
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
        $this->assertNotNull(
            ABTestCraft::getInstance()->cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId),
            'Mapped once saved'
        );
    }

    /**
     * R19-Q8: a child page saved or moved while the mappings were locked stayed out of the test until its next save.
     * The save still goes on without waiting; the queue maps it.
     */
    public function testAPageSavedWhileTheMappingsAreLockedIsMappedByTheQueue(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        \craft\helpers\Db::delete('{{%abtestcraft_test_descendants}}', ['descendantEntryId' => $child->id]);
        $other = Entry::find()->id($variant->id)->siteId($parent->siteId)->status(null)->one();
        \craft\helpers\Db::insert('{{%abtestcraft_test_descendants}}', [
            'testId' => $test->id, 'controlEntryId' => $parent->id, 'descendantEntryId' => $other->id,
            'variantAncestorId' => $variant->id, 'depth' => 1, 'siteId' => $parent->siteId,
        ]);
        $description = 'Rebuilding A/B test cascade mappings';
        \craft\helpers\Db::delete('{{%queue}}', ['description' => $description]);

        $db = Craft::$app->getDb();
        $lock = new \PDO($db->dsn, $db->username, $db->password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $lock->beginTransaction();
        $table = $db->getSchema()->getRawTableName('{{%abtestcraft_test_descendants}}');
        $lock->query($db->getIsPgsql()
            ? "LOCK TABLE $table IN EXCLUSIVE MODE"
            : "SELECT * FROM $table WHERE testId = {$test->id} FOR UPDATE");
        try {
            $child = Entry::find()->id($child->id)->siteId($parent->siteId)->status(null)->one();
            $this->assertTrue(Craft::$app->getElements()->saveElement($child), 'The save goes on');
        } finally {
            $lock->rollBack();
        }
        $cascade = ABTestCraft::getInstance()->cascade;
        $this->assertNull($cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId));

        $jobs = (new \craft\db\Query())->select(['job'])->from('{{%queue}}')->where(['description' => $description])->column();
        \craft\helpers\Db::delete('{{%queue}}', ['description' => $description]);
        $this->assertCount(1, $jobs, 'Left to the queue');
        $queue = Craft::$app->getQueue();
        $queue->serializer->unserialize(is_resource($jobs[0]) ? stream_get_contents($jobs[0]) : $jobs[0])->execute($queue);
        $this->assertNotNull($cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId), 'Mapped');
    }

    /**
     * R19-Q4: a page rendered by a queue job that a visitor's browser runs isn't that visitor's: it got the variant
     * they were assigned, and counted a page view
     */
    public function testAPageRenderedByAQueueJobIsTheOriginal(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $asked = new \ArrayObject();
        $fake = new class($asked) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private \ArrayObject $asked)
            {
                parent::__construct();
            }

            public function excludeCurrentRequest(): void
            {
                $this->asked[] = 'a visitor of the test';
            }

            // (so the visitor isn't really assigned)
            public function isCacheGeneratorRequest(): bool
            {
                return true;
            }
        };
        $plugin = ABTestCraft::getInstance();
        $cache = $plugin->get('pageCache');
        $plugin->set('pageCache', $fake);
        $urls = Craft::$app->getUrlManager();
        $matched = $urls->getMatchedElement();
        $urls->setMatchedElement($parent);
        $render = fn() => $plugin->routing->handleBeforeRender(new \craft\events\TemplateEvent(['template' => 'x', 'variables' => ['entry' => $parent]]));
        $queue = Craft::$app->getQueue();
        $event = new \yii\queue\ExecEvent(['id' => 'r19', 'ttr' => 300, 'attempt' => 1]);
        try {
            $queue->trigger(\yii\queue\Queue::EVENT_BEFORE_EXEC, $event);
            try {
                $render();
            } finally {
                $queue->trigger(\yii\queue\Queue::EVENT_AFTER_EXEC, $event);
            }
            $this->assertCount(0, $asked, 'In a job');
            $render();
            $this->assertCount(1, $asked, 'Not in a job');
        } finally {
            $plugin->set('pageCache', $cache);
            $urls->setMatchedElement($matched);
        }
    }

    /**
     * Blitz's generator renders a page for no one: a winner shown to everyone is what it stores; a winner shown only to
     * the test's group gets the original, and the page is kept out of Blitz (by device too when the group is a device).
     * The baseline for the VersionDecider refactor (docs/internal/edge-p1/DESIGN.md).
     */
    public function testBlitzsGeneratorGetsAWinnerShownToEveryoneButNotOneShownToAGroup(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $plugin = ABTestCraft::getInstance();
        $cache = $plugin->get('pageCache');
        $routing = $plugin->get('routing');
        $urls = Craft::$app->getUrlManager();
        $matched = $urls->getMatchedElement();
        $seen = [];
        try {
            foreach (['everyone' => false, 'group' => true] as $label => $toGroup) {
                [$parent] = $this->makeParentAndChild();
                $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
                $test = $this->createTest($parent, $variant);
                $test->targeting = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];
                $this->assertTrue($tests->saveTest($test));
                $this->assertTrue($tests->startTest($test));
                $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id), Test::VARIANT_VARIANT, true, $toGroup));

                $asked = new \ArrayObject();
                $plugin->set('pageCache', new class($asked) extends PageCacheService {
                    public function __construct(private \ArrayObject $asked)
                    {
                        parent::__construct();
                    }

                    public function excludeCurrentRequest(): void
                    {
                        $this->asked[] = 'kept out';
                    }

                    public function varyByDevice(): void
                    {
                        $this->asked[] = 'by device';
                    }

                    public function isCacheGeneratorRequest(): bool
                    {
                        return true;
                    }
                });
                $plugin->set('routing', new \livehand\abtestcraft\services\RoutingService());
                $urls->setMatchedElement($parent);
                $event = new \craft\events\TemplateEvent(['template' => 'x', 'variables' => ['entry' => $parent]]);
                $plugin->routing->handleBeforeRender($event);
                $seen[$label] = [(int) $event->variables['entry']->id === (int) $variant->id ? 'winner' : 'original', $asked->getArrayCopy()];
            }
        } finally {
            $plugin->set('pageCache', $cache);
            $plugin->set('routing', $routing);
            $urls->setMatchedElement($matched);
        }

        $this->assertSame(['winner', []], $seen['everyone'], 'Shown to everyone: what Blitz stores');
        $this->assertSame(['original', ['kept out', 'by device']], $seen['group'], 'Shown to a group: the original, kept out');
    }

    /**
     * R14-P7: "Move to section" (Craft 5.3+) takes a page out of its structure without a structure event, so a page
     * below a tested one moved into a channel stayed mapped as its child page
     */
    public function testAPageMovedToAnotherSectionIsNoLongerAChildPage(): void
    {
        if (!defined(\craft\services\Entries::class . '::EVENT_AFTER_MOVE_TO_SECTION')) {
            // Craft before 5.3 can't move an entry to another section, so there's nothing to follow
            $this->addToAssertionCount(1);

            return;
        }
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $cascade = ABTestCraft::getInstance()->cascade;
        $this->assertNotNull($cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId));

        // What Craft's move does to the structure (its sections need entry types in common, which this site's may
        // not have), then its event
        Craft::$app->getStructures()->remove((int) $child->structureId, $child);
        Craft::$app->getEntries()->trigger(
            constant(\craft\services\Entries::class . '::EVENT_AFTER_MOVE_TO_SECTION'),
            new \craft\events\MoveEntryEvent(['entry' => $child, 'section' => $child->getSection()]),
        );

        $this->assertNull($cascade->getCascadeInfo((int) $child->id, (int) $parent->siteId));
    }

    /**
     * R14-P10: with more than 50 pages below a tested one, every page an import added below it queued its own
     * rebuild and cleared the test's pages. A rebuild that's queued and hasn't started covers them all.
     */
    public function testPagesAddedBelowABigTestedPageShareOneQueuedRebuild(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        for ($i = 0; $i < 50; $i++) {
            $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $parent->id);
        }
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $queue = Craft::$app->getQueue();
        $lastId = (int) (new \craft\db\Query())->from('{{%queue}}')->max('id');
        $rebuilds = function() use ($lastId, $queue, $test): array {
            $ids = [];
            $rows = (new \craft\db\Query())->select(['id', 'job'])->from('{{%queue}}')->where(['>', 'id', $lastId])->all();
            foreach ($rows as $row) {
                $job = $queue->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);
                if ($job instanceof \livehand\abtestcraft\jobs\RebuildCascadeJob && $job->testId === (int) $test->id) {
                    $ids[] = (int) $row['id'];
                }
            }
            return $ids;
        };
        try {
            $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
            $this->assertCount(1, $rebuilds(), 'Starting the test queues the rebuild');

            // No other test starts on a child page in the meantime: it ran on the same page once they were mapped
            $childTest = $this->createTest($child, $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId));
            $message = ABTestCraft::getInstance()->tests->startTest($childTest);
            $this->assertIsString($message);
            $this->assertStringContainsString($test->name, $message);

            $this->invalidatedTags = [];
            for ($i = 0; $i < 3; $i++) {
                $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $parent->id);
            }
            $this->assertCount(1, $rebuilds(), 'Pages added while it waits share it');
            $this->assertNotContains("element::{$parent->id}", $this->invalidatedTags, 'No purge per page');

            // Once it has started, a page added after it read the structure queues another
            (new \livehand\abtestcraft\jobs\RebuildCascadeJob(['testId' => (int) $test->id, 'clearPageCache' => true]))
                ->execute($queue);
            $this->invalidatedTags = [];
            $added = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $parent->id);
            $this->assertCount(2, $rebuilds());
            $this->assertContains("element::{$parent->id}", $this->invalidatedTags);
            $this->assertNull(ABTestCraft::getInstance()->cascade->getCascadeInfo((int) $added->id, (int) $parent->siteId), 'Mapped by the next run');

            // Switched off since: one that came up then did nothing, so another is queued (R44-R-1)
            ABTestCraft::getInstance()->cascade->rebuildAllLive();
            $this->assertCount(3, $rebuilds());
        } finally {
            \craft\helpers\Db::delete('{{%queue}}', ['id' => $rebuilds()]);
            ABTestCraft::getInstance()->state->set(\livehand\abtestcraft\services\CascadeService::QUEUED_REBUILD_KEY . $test->id, '');
        }
    }

    /**
     * Child pages that aren't mapped yet (a queue job does it for a big tested page) overlap the test above them just
     * as mapped ones do: at every level, but not its own variant entries, or the pages below a "Change this page" test
     */
    public function testChildPagesOverlapBeforeTheyAreMapped(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $below = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $child->id);
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest($parent, $variant);
        $this->assertTrue($plugin->tests->startTest($test));
        $variant->setParentId((int) $parent->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($variant));

        $overlapping = function(Entry $page): ?int {
            $new = new Test();
            $new->siteId = (int) $page->siteId;
            $new->controlEntryId = (int) $page->id;
            $new->variantType = Test::VARIANT_TYPE_ENTRY;
            return ABTestCraft::getInstance()->tests->getOverlappingRunningTest($new)?->id;
        };
        $mapped = array_map($overlapping, [$child, $below, $variant]);
        $plugin->cascade->clearDescendants((int) $test->id);
        $this->assertSame([], $this->mappedIds((int) $test->id));

        $this->assertSame([(int) $test->id, (int) $test->id, null], array_map($overlapping, [$child, $below, $variant]));
        $this->assertSame($mapped, array_map($overlapping, [$child, $below, $variant]), 'As once they are');

        // A "Change this page" test doesn't cover the pages below its own
        \livehand\abtestcraft\records\TestRecord::updateAll(
            ['variantType' => Test::VARIANT_TYPE_DRAFT],
            ['id' => $test->id],
        );
        $this->assertNull($overlapping($child));
    }

    /**
     * Saving a page asked for each running test whether the page is below its page
     */
    public function testSavingAPageAsksOnceHoweverManyTestsRun(): void
    {
        [$page] = $this->makeParentAndChild();
        $start = function (): void {
            [$parent] = $this->makeParentAndChild();
            $test = $this->createTest($parent, $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId));
            $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        };
        $save = function () use ($page): void {
            $entry = Entry::find()->id($page->id)->siteId($page->siteId)->status(null)->one();
            $this->assertTrue(Craft::$app->getElements()->saveElement($entry));
        };
        $start();
        $one = Statements::ofThePlugin($save);
        $this->assertNotSame([], $one);
        $start();
        $start();

        $this->assertCount(count($one), Statements::ofThePlugin($save));
    }

    /**
     * A new page is a draft until it's published, and Craft saves it every few seconds while someone writes it. Below
     * a tested page that changes nothing yet: no pages are mapped again, and none of the cached ones cleared.
     */
    public function testWritingANewPageBelowATestedOneChangesNothingUntilItsPublished(): void
    {
        [$parent] = $this->makeParentAndChild();
        $test = $this->createTest($parent, $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId));
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $testId = (int) $test->id;
        $mapped = $this->mappedIds($testId);

        $new = new Entry();
        $new->sectionId = $parent->sectionId;
        $new->typeId = $parent->typeId;
        $new->siteId = $parent->siteId;
        $new->title = 'A new page';
        $new->setAuthorIds([(int) $this->admin->id]);
        $new->setParentId((int) $parent->id);
        $drafts = Craft::$app->getDrafts();
        $draft = fn(): Entry => Entry::find()->id($new->id)->drafts()->siteId($parent->siteId)->status(null)->one();
        $cleared = $this->testsClearedDuring(function () use ($new, $drafts, $draft): void {
            $this->assertTrue($drafts->saveElementAsDraft($new, (int) $this->admin->id));
            $this->pageIds[] = (int) $new->id;
            $autosaved = $draft();
            $this->assertTrue($autosaved->getIsUnpublishedDraft());
            $this->assertNotNull($autosaved->structureId);
            $autosaved->title = 'A new page, a few words later';
            $this->assertTrue(Craft::$app->getElements()->saveElement($autosaved));
        });
        $this->assertSame([], $cleared);
        $this->assertSame($mapped, $this->mappedIds($testId));

        $cleared = $this->testsClearedDuring(fn() => $drafts->applyDraft($draft()));
        $this->assertSame([$testId], array_values(array_unique($cleared)), 'Published');
        $this->assertContains((int) $new->id, $this->mappedIds($testId));
    }

    /**
     * An unpublished page can have published ones below it: moved below a tested page, it takes them along
     */
    public function testAnUnpublishedPageMovedBelowATestedOneBringsThePagesBelowIt(): void
    {
        [$parent] = $this->makeParentAndChild();
        $test = $this->createTest($parent, $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId));
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));

        $new = new Entry();
        $new->sectionId = $parent->sectionId;
        $new->typeId = $parent->typeId;
        $new->siteId = $parent->siteId;
        $new->title = 'Not published yet';
        $new->setAuthorIds([(int) $this->admin->id]);
        $this->assertTrue(Craft::$app->getDrafts()->saveElementAsDraft($new, (int) $this->admin->id));
        $this->pageIds[] = (int) $new->id;
        $below = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $new->id);
        $this->assertNotContains((int) $below->id, $this->mappedIds((int) $test->id));

        $draft = Entry::find()->id($new->id)->drafts()->siteId($parent->siteId)->status(null)->one();
        $this->assertTrue($draft->getIsUnpublishedDraft());
        $this->assertTrue(Craft::$app->getStructures()->append((int) $draft->structureId, $draft, $parent));

        $this->assertContains((int) $below->id, $this->mappedIds((int) $test->id));
    }

    /**
     * R15-P2: a "Change this page" test on a parent page was refused when a test on a child page had started first
     * (started the other way round, both ran). Its child pages aren't in it, so the two don't overlap.
     */
    public function testAChangeThisPageTestDoesntOverlapATestBelowIt(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $childTest = $this->createTest($child, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($childTest));

        $parentTest = new Test();
        $parentTest->siteId = (int) $parent->siteId;
        $parentTest->controlEntryId = (int) $parent->id;
        $parentTest->variantType = Test::VARIANT_TYPE_DRAFT;
        $this->assertNull(ABTestCraft::getInstance()->tests->getOverlappingRunningTest($parentTest));

        // A "Use a different entry" test there does take its child pages, so it still overlaps
        $parentTest->variantType = Test::VARIANT_TYPE_ENTRY;
        $this->assertSame((int) $childTest->id, (int) ABTestCraft::getInstance()->tests->getOverlappingRunningTest($parentTest)?->id);
    }

    /**
     * R13-B3: switched off and on again by a project config deploy, which fires no plugin events. Pages are
     * cleared as it goes off, and by the first check once it's back.
     */
    public function testADeploySwitchingThePluginOffAndOnClearsTestedPages(): void
    {
        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $test = $this->createTest($parent, $variant);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));

        $plugin = ABTestCraft::getInstance();
        $original = $plugin->get('pageCache');
        $fake = new class extends \livehand\abtestcraft\services\PageCacheService {
            public array $cleared = [];

            public function clearTestPages(Test $test): void
            {
                $this->cleared[] = (int) $test->id;
            }
        };
        $plugin->set('pageCache', $fake);
        $state = $plugin->state;
        try {
            Craft::$app->getProjectConfig()->trigger(\craft\services\ProjectConfig::EVENT_UPDATE_ITEM, new \craft\events\ConfigEvent([
                // As Craft reports a deploy's change: for the whole plugin, not its `enabled` key (R15-P1)
                'path' => 'plugins.abtestcraft',
                'oldValue' => ['edition' => 'standard', 'enabled' => true, 'schemaVersion' => '1'],
                'newValue' => ['edition' => 'standard', 'enabled' => false, 'schemaVersion' => '1'],
            ]));
            $this->assertContains((int) $test->id, $fake->cleared, 'Cleared as it goes off');
            $this->assertSame('1', $state->get(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY));

            $fake->cleared = [];
            $plugin->rules->tick();
            $this->assertContains((int) $test->id, $fake->cleared, 'Cleared again once it\'s back');
            $fake->cleared = [];
            $plugin->rules->tick();
            $this->assertNotContains((int) $test->id, $fake->cleared, 'Only once');
        } finally {
            $plugin->set('pageCache', $original);
            $state->set(\livehand\abtestcraft\services\PageCacheService::SWITCHED_OFF_KEY, '');
        }
    }

    /**
     * R13-B6: a new action trigger changes the URL the cached beacon posts to, so it clears; and a clear that
     * failed is tried again at the next check
     */
    public function testAFailedClearIsRetriedAndTheActionTriggerCounts(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $saved = $state->get('pageScriptFingerprint');
        $blitz = new class {
            public bool $fail = false;
            public int $cleared = 0;
            public object $clearCache;
            public object $cachePurger;

            public function __construct()
            {
                $owner = $this;
                $this->clearCache = new class ($owner) {
                    public function __construct(private object $owner)
                    {
                    }

                    public function clearAll(): void
                    {
                        if ($this->owner->fail) {
                            throw new \RuntimeException('Disk full');
                        }
                        $this->owner->cleared++;
                    }
                };
                $this->cachePurger = new class {
                    public function purgeAll(): void
                    {
                    }
                };
            }
        };
        $service = new class ($blitz) extends \livehand\abtestcraft\services\PageCacheService {
            public function __construct(private object $fakeBlitz)
            {
                parent::__construct();
            }

            protected function getBlitz(): ?object
            {
                return $this->fakeBlitz;
            }
        };
        $general = Craft::$app->getConfig()->getGeneral();
        $trigger = $general->actionTrigger;
        // (without the consent script: a site that requires consent and never recorded the script clears once, as
        // pages from before 1.3.0 lack it)
        $settings = ABTestCraft::getInstance()->getSettings();
        $requireConsent = $settings->requireConsent;
        $settings->requireConsent = false;

        try {
            // Never recorded, as on a new site: the first check records it, so the change below is seen
            \craft\helpers\Db::delete('{{%abtestcraft_state}}', ['key' => 'pageScriptFingerprint']);
            $this->assertFalse($service->clearAllIfPageScriptChanged(), 'Nothing changed yet');
            $this->assertNotNull($state->get('pageScriptFingerprint'), 'Recorded');
            $this->assertFalse($service->clearAllIfPageScriptChanged());

            $general->actionTrigger = 'api';
            $blitz->fail = true;
            $this->assertFalse($service->clearAllIfPageScriptChanged(), 'Changed, but the clear failed');
            $blitz->fail = false;
            $this->assertTrue($service->clearAllIfPageScriptChanged(), 'Tried again');
            $this->assertFalse($service->clearAllIfPageScriptChanged(), 'Then left alone');
        } finally {
            $general->actionTrigger = $trigger;
            $settings->requireConsent = $requireConsent;
            if ($saved === null) {
                \craft\helpers\Db::delete('{{%abtestcraft_state}}', ['key' => 'pageScriptFingerprint']);
            } else {
                $state->set('pageScriptFingerprint', $saved);
            }
        }
    }

    /**
     * R13-A3, A4, A8: a variant entry in the tested page's place has its place in the structure (children and
     * parent as element queries, its level) and its versions on the other sites
     */
    public function testAVariantEntryTakesThePagesPlace(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $original = Entry::find()->id($parent->id)->siteId($parent->siteId)->status(null)->one();

        $routing = ABTestCraft::getInstance()->routing;
        (fn() => $this->takePlaceOf($variant, $original))->call($routing);

        $children = $variant->getChildren();
        $this->assertInstanceOf(\craft\elements\db\ElementQueryInterface::class, $children, 'Still a query');
        $this->assertSame([(int) $child->id], array_map('intval', $children->status(null)->ids()));
        $this->assertSame($original->level, $variant->level);
        $this->assertSame($original->uri, $variant->uri);
        $this->assertSame(
            array_map(fn($e) => [(int) $e->id, (int) $e->siteId], $original->getLocalized()->all()),
            array_map(fn($e) => [(int) $e->id, (int) $e->siteId], $variant->getLocalized()->all()),
            'The page\'s other sites'
        );
        // Still an element query to templates: a language switcher's entry.localized.siteId(x).one() (R14-A1)
        $localized = $variant->getLocalized();
        $this->assertSame(
            array_map('intval', $original->getLocalized()->status(null)->ids()),
            array_map('intval', $localized->status(null)->ids())
        );
        $this->assertSame($original->getLocalized()->exists(), $localized->exists());
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $this->assertSame(
                $original->getLocalized()->siteId($site->id)->status(null)->one()?->id,
                $localized->siteId($site->id)->status(null)->one()?->id,
                "Site {$site->handle}"
            );
        }
        // The page it stands for, for templates that look things up by the page (R14-A2, A3)
        $variable = new \livehand\abtestcraft\variables\ABTestCraftVariable();
        $this->assertSame($original, $variable->page($variant));
        $this->assertSame($original, $variable->page($original), 'Any other entry is itself');
        // Its siblings are the page's: Craft leaves out the entry by the variant's ID, so the original must be too
        $siblings = array_map('intval', $variant->getSiblings()->status(null)->ids());
        $this->assertNotContains((int) $original->id, $siblings, 'The page isn\'t its own sibling');
        $this->assertSame(
            array_values(array_diff(array_map('intval', $original->getSiblings()->status(null)->ids()), [(int) $variant->id])),
            $siblings
        );
    }

    /** @return int[] The tests whose cached pages $work clears */
    private function testsClearedDuring(callable $work): array
    {
        $plugin = ABTestCraft::getInstance();
        $original = $plugin->get('pageCache');
        $fake = new class extends PageCacheService {
            public array $cleared = [];

            public function clearTestPages(Test $test): void
            {
                $this->cleared[] = (int) $test->id;
            }
        };
        $plugin->set('pageCache', $fake);
        try {
            $work();
        } finally {
            $plugin->set('pageCache', $original);
        }

        return $fake->cleared;
    }

    /** @return int[] */
    private function mappedIds(int $testId): array
    {
        return array_map('intval', (new \craft\db\Query())->select(['descendantEntryId'])
            ->from('{{%abtestcraft_test_descendants}}')->where(['testId' => $testId])->column());
    }

    /**
     * Blitz is told before routing that a tested page isn't to be cached: it looked for a copy and recorded the
     * elements the page used, then threw it all away when the plugin said no during the render. The pages are the
     * ones RoutingService::handleBeforeRender() and SeoService::injectSeoProtection() always keep out, and no others.
     */
    public function testTestedPagesAreKnownBeforeRouting(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $other = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $siteId = (int) $parent->siteId;
        $tested = fn(Entry $page) => PageCacheService::isTestedPageUri($siteId, (string) $page->uri);
        $tests = ABTestCraft::getInstance()->tests;

        $test = $this->createTest($parent, $variant);
        $this->assertFalse($tested($parent), 'Not before it starts');

        $this->assertTrue($tests->startTest($test));
        $this->assertTrue($tested($parent), 'The tested page');
        $this->assertTrue($tested($child), 'A page below it');
        $this->assertTrue(
            PageCacheService::isTestedPageUri($siteId, strtoupper((string) $parent->uri)),
            'In any case: Craft matches the address that way too'
        );
        $this->assertTrue($tested($variant), 'The variant entry\'s own page: it carries the test\'s noindex');
        $this->assertFalse($tested($other));
        $this->assertFalse(PageCacheService::isTestedPageUri($siteId + 1000, (string) $parent->uri), 'Only on its site');

        $this->assertTrue($tests->pauseTest($tests->getTestById((int) $test->id)));
        $this->assertFalse($tested($parent), 'Paused: Blitz may cache it again at once');
        $this->assertFalse($tested($child));
        $this->assertFalse($tested($variant));
    }

    /**
     * A winner shown only to the test's group depends on the visitor, so its pages stay out of Blitz; a winner shown
     * to everyone is the same page for all, and Blitz caches it. The winner's own page carries the noindex either way.
     */
    public function testOnlyAWinnerShownToItsGroupStaysKnownAsTested(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $shown = [];
        foreach (['everyone' => false, 'group' => true] as $label => $toGroup) {
            [$parent, $child] = $this->makeParentAndChild();
            $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
            $test = $this->createTest($parent, $variant);
            $test->targeting = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];
            $this->assertTrue($tests->saveTest($test));
            $this->assertTrue($tests->startTest($test));
            $this->assertTrue($tests->completeTest(
                $tests->getTestById((int) $test->id),
                Test::VARIANT_VARIANT,
                true,
                $toGroup
            ));
            $this->assertSame($toGroup, $tests->getTestById((int) $test->id)->isServingWinnerToGroup(), $label);
            $shown[$label] = [
                PageCacheService::isTestedPageUri((int) $parent->siteId, (string) $parent->uri),
                PageCacheService::isTestedPageUri((int) $parent->siteId, (string) $child->uri),
                PageCacheService::isTestedPageUri((int) $parent->siteId, (string) $variant->uri),
            ];
        }

        $this->assertSame([false, false, true], $shown['everyone'], 'Shown to everyone: Blitz caches it');
        $this->assertSame([true, true, true], $shown['group'], 'Shown to its group: kept out, and the pages below it');
    }

    public function testTheWinnersOwnPageCanBeCachedWhenTheOriginalIsOffline(): void
    {
        [$parent] = $this->makeParentAndChild();
        $winner = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest($parent, $winner);
        $this->assertTrue($tests->startTest($test));
        $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id), Test::VARIANT_VARIANT, true));

        foreach ([true, false, true] as $enabled) {
            $parent->enabled = $enabled;
            $this->assertTrue(Craft::$app->getElements()->saveElement($parent));
            PageCacheService::forgetTestedPages();
            $this->assertSame($enabled, PageCacheService::isTestedPageUri((int) $winner->siteId, (string) $winner->uri));
        }
    }

    /**
     * A test above a very large structure doesn't make the map that's read on every request large: the tested page
     * first, then the pages below it, nearest first. The rest behave as before (kept out during their render).
     */
    public function testTheMapOfTestedPagesHasALimit(): void
    {
        [$parent, $child] = $this->makeParentAndChild();
        $grandchild = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId, (int) $child->id);
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $siteId = (int) $parent->siteId;
        $limit = new \ReflectionProperty(PageCacheService::class, 'testedPagesLimit');
        $was = $limit->getValue();

        try {
            $tests = ABTestCraft::getInstance()->tests;
            $this->assertTrue($tests->startTest($this->createTest($parent, $variant)));
            // Room for every tested and variant page on the site and every page one level below a tested page (other
            // tests may be running on the test site): this test's child fits, its grandchild doesn't
            $first = [];
            $withPages = [];
            foreach ([...$tests->getActiveTests($siteId), ...$tests->getServingTests()] as $other) {
                if ((int) $other->siteId !== $siteId) {
                    continue;
                }
                if ($other->isRunning() || $other->isServingWinnerToGroup()) {
                    $withPages[] = (int) $other->id;
                    $first[(int) $other->controlEntryId] = true;
                }
                foreach ($other->getVariants() as $version) {
                    $shown = $other->isRunning() || ($other->isServingWinner() && $version->key === $other->winnerVariant);
                    if ($shown && $version->entryId) {
                        $first[(int) $version->entryId] = true;
                    }
                }
            }
            $levelOne = (new \craft\db\Query())
                ->select(['descendantEntryId'])
                ->from('{{%abtestcraft_test_descendants}}')
                ->where(['testId' => $withPages, 'siteId' => $siteId])
                ->groupBy(['descendantEntryId'])
                ->having(new \yii\db\Expression('MIN([[depth]]) = 1'))
                ->column();
            $limit->setValue(null, count($first) + count(array_diff(array_map('intval', $levelOne), array_keys($first))));
            PageCacheService::forgetTestedPages();

            $this->assertTrue(PageCacheService::isTestedPageUri($siteId, (string) $parent->uri));
            $this->assertTrue(PageCacheService::isTestedPageUri($siteId, (string) $child->uri), 'Nearest first');
            $this->assertFalse(PageCacheService::isTestedPageUri($siteId, (string) $grandchild->uri), 'Past the limit');
        } finally {
            $limit->setValue(null, $was);
            PageCacheService::forgetTestedPages();
        }
    }

    /**
     * A map made while a test is saved, from what was there before the save committed, isn't kept: the map is made
     * out of date again once the save's transaction commits
     */
    public function testTheMapIsForgottenAgainWhenTheSaveCommits(): void
    {
        $cache = Craft::$app->getCache();
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            PageCacheService::forgetTestedPages();
            $during = $cache->get(PageCacheService::TESTED_PAGES_GENERATION_KEY);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        $this->assertIsString($during);
        $this->assertNotSame($during, $cache->get(PageCacheService::TESTED_PAGES_GENERATION_KEY));
    }

    /**
     * Blitz asks as the app starts, for every request: the answer comes from the request's path as Craft's router
     * sees it, and is no for anything but a site page's GET
     */
    public function testTheRequestIsCheckedByItsPath(): void
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof \craft\web\Request) {
            $this->assertFalse(PageCacheService::isTestedPageRequest(), 'Never for console requests');

            return;
        }

        [$parent] = $this->makeParentAndChild();
        $variant = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $other = $this->makePage($parent->sectionId, $parent->typeId, $parent->siteId);
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($this->createTest($parent, $variant)));
        $sites = Craft::$app->getSites();
        $site = $sites->getCurrentSite();
        $sites->setCurrentSite((int) $parent->siteId);

        $path = new \ReflectionProperty(\craft\web\Request::class, '_path');
        $was = $path->getValue($request);
        try {
            $path->setValue($request, (string) $parent->uri);
            $this->assertSame(
                $request->getIsSiteRequest() && $request->getIsGet() && !$request->getIsActionRequest(),
                PageCacheService::isTestedPageRequest()
            );
            $path->setValue($request, (string) $other->uri);
            $this->assertFalse(PageCacheService::isTestedPageRequest(), 'A page in no test');
        } finally {
            $path->setValue($request, $was);
            $sites->setCurrentSite($site);
        }
    }

    private function makeParentAndChild(): array
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $found = null;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $siteSettings = $section->getSiteSettings()[$site->id] ?? null;
            if ($section->type !== Section::TYPE_STRUCTURE || !$siteSettings?->hasUrls) {
                continue;
            }
            foreach ($section->getEntryTypes() as $type) {
                if ($type->hasTitleField) {
                    $found = [$section, $type];
                    break 2;
                }
            }
        }
        if (!$found) {
            $this->markTestSkipped('Needs a structure section with URLs and an entry type with a title field');
        }
        [$section, $type] = $found;

        $parent = $this->makePage((int) $section->id, (int) $type->id, (int) $site->id);
        $child = $this->makePage((int) $section->id, (int) $type->id, (int) $site->id, (int) $parent->id);

        return [$parent, $child];
    }

    private function makePage(int $sectionId, int $typeId, int $siteId, ?int $parentId = null): Entry
    {
        $page = new Entry();
        $page->sectionId = $sectionId;
        $page->typeId = $typeId;
        $page->siteId = $siteId;
        $page->title = 'Page cache page ' . StringHelper::randomString(6);
        $page->slug = 'page-cache-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $this->admin->id]);
        $page->enabled = true;
        if ($parentId) {
            $page->setParentId($parentId);
        }
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
    }

    private function createTest(Entry $page, Entry $variant): Test
    {
        $test = new Test();
        $test->siteId = (int) $page->siteId;
        $test->name = 'Page cache test ' . StringHelper::randomString(6);
        $test->handle = 'pageCache' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $page->id;
        $test->variantType = Test::VARIANT_TYPE_ENTRY;
        $test->getFirstVariant()->entryId = (int) $variant->id;
        $test->goalType = Goal::TYPE_PHONE;
        if (!ABTestCraft::getInstance()->tests->saveTest($test)) {
            $this->fail('Couldn\'t save the test: ' . json_encode($test->getErrors()));
        }
        $this->testIds[] = (int) $test->id;

        $goal = new GoalRecord();
        $goal->testId = $test->id;
        $goal->goalType = Goal::TYPE_PHONE;
        $goal->isEnabled = true;
        $goal->save(false);

        return $test;
    }
}
