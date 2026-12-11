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
            $page = Entry::find()->id($id)->site('*')->status(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
        }
    }

    public function recordInvalidatedTags(InvalidateElementCachesEvent $event): void
    {
        array_push($this->invalidatedTags, ...$event->tags);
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

        foreach ([Plugins::EVENT_AFTER_ENABLE_PLUGIN, Plugins::EVENT_BEFORE_DISABLE_PLUGIN] as $eventName) {
            $this->invalidatedTags = [];
            Event::trigger(Plugins::class, $eventName, new PluginEvent(['plugin' => ABTestCraft::getInstance()]));

            $this->assertContains("element::{$running->id}", $this->invalidatedTags, $eventName);
            $this->assertContains("element::{$won->id}", $this->invalidatedTags, $eventName);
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
            $state->set('pageScriptFingerprint', $saved ?? '');
        }
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * @return array{Entry, Entry}
     */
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
