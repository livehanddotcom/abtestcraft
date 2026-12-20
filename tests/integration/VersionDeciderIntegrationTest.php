<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Section;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FormAnswer;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\services\SegmentsService;
use livehand\abtestcraft\services\ShareLinksService;
use livehand\abtestcraft\services\VersionDecider;
use livehand\abtestcraft\services\VisitorFilterService;
use craft\events\TemplateEvent;
use livehand\abtestcraft\versioncache\VersionKey;

/**
 * Phase 1 (docs/internal/edge-p1/DESIGN.md, section 9.2): VersionDecider's decide() writes nothing, whatever the
 * request; commit() writes the visitor's part and gives the final decision. In-process, with the request's answers
 * (prefetch, editor preview, excluded, Blitz's generator) set directly.
 *
 * Then whole renders, as before 1.11.0 (the PR #77 review): a page rendered twice is decided twice, and a write the
 * error handling doesn't make again still happens before a lookup that fails.
 */
class VersionDeciderIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] */
    private array $pageIds = [];

    private ?User $admin = null;

    /** @var array<string, object> The plugin's services this test replaced */
    private array $replaced = [];

    private object $filter;

    private object $pageCache;

    /** @var array<string, mixed> What the renders here change for the whole process, as it was */
    private array $global = [];

    protected function _before(): void
    {
        // Response handlers (a preview link's headers, Vary, the private response), the plugin's flag for a failed
        // render, Craft's template caching, the page's meta tags: put back as they were after each test. (All class
        // handlers are put back: one registered during a test, by the code it renders, goes with it.)
        $plugin = ABTestCraft::getInstance();
        $this->global = [
            'events' => (new \ReflectionProperty(\yii\base\Event::class, '_events'))->getValue(),
            'templateCaching' => Craft::$app->getConfig()->getGeneral()->enableTemplateCaching,
            'renderFailed' => (new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin),
            'metaTags' => Craft::$app->getView()->metaTags,
        ];
        $this->admin = User::find()->admin()->status(null)->one();
        if (!$this->admin) {
            $this->markTestSkipped('Needs an admin user');
        }
        $this->filter = new class extends VisitorFilterService {
            public bool $prefetch = false;
            public ?string $preview = null;
            public bool $exclude = false;

            public function isPrefetchRequest(): bool
            {
                return $this->prefetch;
            }

            public function getEditorPreviewVariant(?Test $test = null): ?string
            {
                return $this->preview;
            }

            public function shouldExcludeRequest(): bool
            {
                return $this->exclude;
            }
        };
        $this->pageCache = new class extends PageCacheService {
            public bool $generator = false;

            public function isCacheGeneratorRequest(): bool
            {
                return $this->generator;
            }
        };
        $plugin = ABTestCraft::getInstance();
        $services = ['visitorFilter' => $this->filter, 'pageCache' => $this->pageCache, 'routing' => new RoutingService()];
        foreach ($services as $id => $service) {
            $this->replaced[$id] = $plugin->get($id);
            $plugin->set($id, $service);
        }
        $this->forgetCookies();
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        // A render without a send can still have a shutdown callback. Discard its pending
        // view and visitors before the fixture router is replaced and Craft tears down the app.
        $plugin->routing->leaveViewUncounted();
        foreach ($this->replaced as $id => $service) {
            $plugin->set($id, $service);
        }
        foreach ($this->testIds as $id) {
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        foreach (array_reverse($this->pageIds) as $id) {
            $page = Entry::find()->id($id)->site('*')->status(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
        }
        PageCacheService::forgetTestedPages();
        $this->forgetCookies();
        if ($this->global !== []) {
            (new \ReflectionProperty(\yii\base\Event::class, '_events'))->setValue(null, $this->global['events']);
            Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = $this->global['templateCaching'];
            (new \ReflectionProperty($plugin, 'renderFailed'))->setValue($plugin, $this->global['renderFailed']);
            Craft::$app->getView()->metaTags = $this->global['metaTags'];
        }
    }

    /**
     * Every outcome of a running test's page, in the order they're checked; none of them writes anything
     */
    public function testDecidingWritesNothing(): void
    {
        [$page, $test] = $this->runningTest();
        $decider = ABTestCraft::getInstance()->decider;
        $written = fn() => [$_COOKIE, $this->rows($test)];
        $kind = function (string $why) use ($decider, $page, $written): string {
            $before = $written();
            $decision = $decider->decide($page);
            $this->assertSame($before, $written(), "{$why}: nothing written");
            $this->assertTrue($decision->excluded, "{$why}: kept out of shared caches");

            return $decision->kind;
        };

        // Each answer wins over the ones after it
        $this->pageCache->generator = $this->filter->prefetch = $this->filter->exclude = true;
        $this->filter->preview = Test::VARIANT_VARIANT;
        $this->assertSame(Decision::GENERATOR, $kind('Blitz\'s generator'));
        $this->pageCache->generator = false;
        $this->assertSame(Decision::REFUSED, $kind('A prefetch'));
        $this->filter->prefetch = false;
        $this->assertSame(Decision::EDITOR_PREVIEW, $kind('An editor\'s preview'));
        $this->filter->preview = null;
        $this->assertSame(Decision::EXCLUDED, $kind('A bot'));
        $this->filter->exclude = false;

        // Someone new, then someone in the test, answering a form: still nothing until commit()
        $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
        $this->assertSame(Decision::VISITOR, $kind('Someone new'));
        $new = $decider->decide($page);
        $this->assertFalse($new->mayJoin, 'Not on a form\'s answer');
        $this->assertTrue($new->isFormAnswer);
        $this->assertSame((string) $test->id, $_COOKIE[FormAnswer::COOKIE] ?? null, 'The form answer is still there');

        unset($_COOKIE[FormAnswer::COOKIE]);
        $joined = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::IN_TEST, Test::VARIANT_VARIANT, true], [$joined->kind, $joined->version, $joined->counted]);
        $this->assertSame(Decision::VISITOR, $kind('Someone in the test'));
        $this->assertTrue($decider->decide($page)->mayJoin);
    }

    /**
     * What commit() turns a visitor into
     */
    public function testCommittingAVisitor(): void
    {
        [$page, $test] = $this->runningTest();
        $decider = ABTestCraft::getInstance()->decider;
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";

        // Someone new, on a form's answer: not joining, and the answer is used up
        $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
        $notJoining = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::NOT_JOINING, null, false], [$notJoining->kind, $notJoining->version, $notJoining->counted]);
        $this->assertArrayNotHasKey(FormAnswer::COOKIE, $_COOKIE);
        $this->assertArrayNotHasKey($cookie, $_COOKIE);
        $this->assertSame(0, $this->rows($test));

        // Their next view: they join
        $joined = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::IN_TEST, Test::VARIANT_VARIANT, true], [$joined->kind, $joined->version, $joined->counted]);
        $this->assertSame(1, $this->rows($test));
        $this->assertStringStartsWith('variant.', $_COOKIE[$cookie]);

        // Their version switched off: the original, uncounted, with their cookies kept
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime())], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $off = $decider->commit($decider->decide($page));
        $this->assertSame([Decision::SWITCHED_OFF, null, false], [$off->kind, $off->version, $off->counted]);
        $this->assertStringStartsWith('variant.', $_COOKIE[$cookie]);
        $this->assertSame(1, $this->rows($test));
    }

    /**
     * An ended test's winner shown to everyone: the winner, and the page can be cached
     */
    public function testAWinnerShownToEveryone(): void
    {
        [$page, $test] = $this->runningTest();
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id), Test::VARIANT_VARIANT, true));
        $decider = ABTestCraft::getInstance()->decider;

        $decision = $decider->decide($page);
        $this->assertSame([Decision::WINNER, Test::VARIANT_VARIANT, false, false], [$decision->kind, $decision->version, $decision->excluded, $decision->counted]);
        $this->assertSame($decision, $decider->commit($decision), 'Nothing to commit');

        $this->filter->preview = Test::VARIANT_CONTROL;
        $this->assertSame(Decision::EDITOR_ORIGINAL, $decider->decide($page)->kind);
    }

    /**
     * A page rendered again in the same request (a site's module trying again after the first ended at 404): decided
     * again, so the visitor whose row went with the first render is linked and counted (review finding 1)
     */
    public function testARenderTriedAgainIsDecidedAgain(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $response = Craft::$app->getResponse();
            $response->setStatusCode(404);
            $plugin->beforeRenderPage($this->pageEvent($page));
            $this->assertSame(1, $this->rows($test));
            $plugin->routing->countView();
            $this->assertSame(0, $this->rows($test), 'Not shown: not in the test yet');

            $response->setStatusCode(200);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->routing->countView();
            $stats = DailyStatsRecord::find()->where(['testId' => $test->id]);
            $this->assertNotEquals($page->id, $event->variables['entry']->id, 'The variant');
            $this->assertSame([1, 1, 1], [$this->rows($test), (int) $stats->sum('visitors'), (int) $stats->sum('impressions')]);
        });
    }

    /**
     * A form's answer rendered twice: the first render uses the answer up and shows the original; the second is an
     * ordinary view, and the visitor joins (as before 1.11.0, review finding 1)
     */
    public function testASecondRenderAfterAFormAnswerIsAnOrdinaryView(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
            $renders = [];
            for ($i = 0; $i < 2; $i++) {
                $event = $this->pageEvent($page);
                $plugin->beforeRenderPage($event);
                $renders[] = $event->variables['entry']->id == $page->id ? 'original' : 'variant';
                $plugin->routing->countView();
                $this->assertArrayNotHasKey(FormAnswer::COOKIE, $_COOKIE);
            }
            $impressions = (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions');
            $this->assertSame(['original', 'variant'], $renders);
            $this->assertArrayHasKey("_abtestcraft_{$test->siteId}_{$test->handle}", $_COOKIE);
            $this->assertSame([1, 1], [$this->rows($test), $impressions]);
        });
    }

    /**
     * A test paused between two renders of a request: the second shows the original (review finding 1)
     */
    public function testASecondRenderSeesATestPausedSinceTheFirst(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $this->assertNotEquals($page->id, $event->variables['entry']->id);
            $plugin->routing->countView();

            $this->assertTrue($plugin->tests->pauseTest($test));
            $roles = $plugin->tests->getLiveRolesForEntry((int) $page->id, (int) $page->siteId);
            $this->assertSame([false, false], [$roles['control'], $roles['descendant']]);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->routing->countView();
            $this->assertSame($page->id, $event->variables['entry']->id);
        });
    }

    /**
     * A page below a running test, rendered by a queue job: the original, nobody assigned, and Twig's isCascaded()
     * still says it's below the test (review finding 4)
     */
    public function testAQueueJobsPageBelowARunningTestIsStillCascaded(): void
    {
        [$page, $test] = $this->runningTest();
        $child = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        $child->setParentId((int) $page->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
        $plugin = ABTestCraft::getInstance();
        $plugin->cascade->rebuildDescendants($test);
        $this->assertSame(1, $plugin->cascade->getCascadeInfo($child->id, $page->siteId)['depth']);
        $this->onSite($child, function (ABTestCraft $plugin) use ($child, $test) {
            VisitorRequest::runLeftWork(true, function () use ($child, $plugin, $test) {
                $event = $this->pageEvent($child);
                $plugin->routing->handleBeforeRender($event);
                $this->assertSame([true, 1], [$plugin->routing->isCascaded(), $plugin->routing->getCascadeInfo()['depth'] ?? null]);
                $this->assertSame($child->id, $event->variables['entry']->id);
                $this->assertSame(0, $this->rows($test));
            });
        });
    }

    /**
     * A valid preview link whose use can't be saved: the page still has the preview's headers and state, as the
     * link's use is saved last (review finding 2)
     */
    public function testAPreviewLinkKeepsItsHeadersWhenSavingItsUseFails(): void
    {
        [$page, $test] = $this->runningTest();
        $links = new class extends ShareLinksService {
            public ?Test $test = null;
            public bool $attempted = false;

            public function findValid(mixed $token, string $type): ?array
            {
                return [new ShareLink(), $this->test];
            }

            public function markUsed(ShareLink $link): void
            {
                $this->attempted = true;
                throw new \yii\db\Exception('Simulated write failure');
            }
        };
        $links->test = $test;
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $links, $test) {
            $this->replaced['shareLinks'] = $plugin->get('shareLinks');
            $plugin->set('shareLinks', $links);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $this->assertTrue($links->attempted);
            $this->assertSame($page->id, $event->variables['entry']->id, 'The page as it is, after the failure');
            $response = Craft::$app->getResponse();
            $response->trigger(\craft\web\Response::EVENT_AFTER_PREPARE);
            $headers = $response->getHeaders();
            $this->assertSame(['noindex, nofollow', 'no-referrer'], [$headers->get('X-Robots-Tag'), $headers->get('Referrer-Policy')]);
            $this->assertTrue($plugin->routing->isClientPreview());
            $this->assertStringContainsString('private', (string) $headers->get('Cache-Control'));
            $this->assertSame(0, $this->rows($test));
        }, [ShareLinksService::PREVIEW_PARAM => 'fixture']);
    }

    /**
     * An expired preview link on a page with no winner: the decision says what the response is, kept out of shared
     * caches (review finding 9)
     */
    public function testAnInvalidPreviewLinksDecisionIsKeptOutOfCaches(): void
    {
        [$page] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page) {
            $plugin->routing->handleBeforeRender($this->pageEvent($page));
            $decision = $this->decision($plugin->routing);
            $this->assertSame(['invalid', true], [$decision?->previewLink['state'] ?? null, $decision?->excluded]);
            $this->assertStringContainsString('private', (string) Craft::$app->getResponse()->getHeaders()->get('Cache-Control'));
        }, [ShareLinksService::PREVIEW_PARAM => 'expired']);
    }

    /**
     * Reading the visitor fails on a form's answer: the answer is used up all the same, as it's used up before the
     * visitor is read (review finding 6)
     */
    public function testAFailedVisitorLookupStillUsesUpTheFormAnswer(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $assignment = new class extends AssignmentService {
                public bool $attempted = false;

                public function getVisitorId(): ?string
                {
                    $this->attempted = true;
                    throw new \RuntimeException('Simulated visitor lookup failure');
                }
            };
            $this->replaced['assignment'] = $plugin->get('assignment');
            $plugin->set('assignment', $assignment);
            $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $this->assertTrue($assignment->attempted);
            $this->assertArrayNotHasKey(FormAnswer::COOKIE, $_COOKIE);
            $this->assertSame($page->id, $event->variables['entry']->id);
            $this->assertSame(0, $this->rows($test));
        });
    }

    /**
     * Keeping the page out of shared caches fails: the visitor gets no cookies, as that comes first (review
     * finding 7)
     */
    public function testNoCookiesWhenKeepingThePageOutOfCachesFails(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $cache = new class extends PageCacheService {
                public int $attempts = 0;

                public function excludeCurrentRequest(): void
                {
                    if (++$this->attempts === 1) {
                        throw new \RuntimeException('Simulated page cache integration failure');
                    }
                    parent::excludeCurrentRequest();
                }
            };
            $plugin->set('pageCache', $cache);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $this->assertSame(2, $cache->attempts, 'Tried again by the error handling');
            $cookies = ['_abtestcraft_vid', "_abtestcraft_{$test->siteId}_{$test->handle}", '_abtestcraft_on'];
            $this->assertSame([], array_values(array_filter($cookies, fn($name) => isset($_COOKIE[$name]))));
            $this->assertSame($page->id, $event->variables['entry']->id);
            $this->assertSame(0, $this->rows($test));
        });
    }

    /**
     * A site's own assignment service that keeps someone out of the test: still asked (review finding 11)
     */
    public function testASitesOwnAssignmentServiceStillDecides(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $assignment = new class extends AssignmentService {
                public bool $called = false;

                public function getOrAssignVariant(Test $test, bool $countLater = false, bool $mayJoin = true): ?string
                {
                    $this->called = true;
                    return null;
                }
            };
            $this->replaced['assignment'] = $plugin->get('assignment');
            $plugin->set('assignment', $assignment);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->routing->countView();
            $this->assertTrue($assignment->called);
            $this->assertSame($page->id, $event->variables['entry']->id);
            $this->assertSame(0, $this->rows($test));
        });
    }

    /**
     * An assignment service written for 1.10 (assignVariant() with one argument) still loads (review finding 3)
     */
    public function testAnAssignmentServiceWrittenFor110StillLoads(): void
    {
        $service = new class extends AssignmentService {
            public function assignVariant(Test $test): string
            {
                return parent::assignVariant($test);
            }
        };
        $this->assertInstanceOf(AssignmentService::class, $service);
    }

    /**
     * A visitor who may not join (a POST), with a switched-off version's cookie and no row, whose other tab saves
     * their row meanwhile: that row's version, as it's looked for again (review finding 5)
     */
    public function testARowSavedByAnotherTabIsFoundWhenJoiningIsntAllowed(): void
    {
        [, $test] = $this->runningTest();
        $plugin = ABTestCraft::getInstance();
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime())], ['testId' => $test->id]);
        $plugin->variants->forget((int) $test->id);
        $model = new class extends Test {
            public bool $inserted = false;

            public function isVersionActive(string $key): bool
            {
                // The other tab, after the first lookup found no row and before the switched-off cookie is turned down
                if (!$this->inserted) {
                    $record = new VisitorRecord();
                    $record->testId = $this->id;
                    $record->visitorId = $_COOKIE['_abtestcraft_vid'];
                    $record->variant = Test::VARIANT_CONTROL;
                    $record->converted = false;
                    $this->inserted = $record->save(false);
                }
                return parent::isVersionActive($key);
            }
        };
        foreach (['id', 'siteId', 'handle', 'uid'] as $name) {
            $model->$name = $test->$name;
        }
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";
        $_COOKIE[$cookie] = 'variant.' . substr(str_replace('-', '', strtolower((string) $test->uid)), 0, 12);
        $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();

        $version = $plugin->assignment->getOrAssignVariant($model, true, false);
        $this->assertTrue($model->inserted);
        $this->assertSame([Test::VARIANT_CONTROL, Test::VARIANT_CONTROL], [$version, explode('.', $_COOKIE[$cookie])[0]]);
        $this->assertArrayHasKey('_abtestcraft_on', $_COOKIE);
        $this->assertSame(1, $this->rows($test));
    }

    /**
     * A winner shown to a device group, when the visitor's groups can't be worked out: the page still varies by
     * device, as that comes first (review finding 8)
     */
    public function testAGroupWinnersPageVariesByDeviceWhenTheGroupLookupFails(): void
    {
        [$page, $test] = $this->runningTest();
        $plugin = ABTestCraft::getInstance();
        $targeting = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];
        Db::update(TestRecord::tableName(), ['targeting' => json_encode($targeting)], ['id' => $test->id]);
        $this->assertTrue($plugin->tests->completeTest($plugin->tests->getTestById((int) $test->id), Test::VARIANT_VARIANT, true, true));
        $this->onSite($page, function (ABTestCraft $plugin) use ($page) {
            $segments = new class extends SegmentsService {
                public bool $called = false;

                public function getCurrentGroups(): array
                {
                    $this->called = true;
                    throw new \RuntimeException('Simulated group lookup failure');
                }
            };
            $this->replaced['segments'] = $plugin->get('segments');
            $plugin->set('segments', $segments);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $this->assertTrue($segments->called);
            $response = Craft::$app->getResponse();
            $response->trigger(\craft\web\Response::EVENT_AFTER_PREPARE);
            $vary = (string) $response->getHeaders()->get('Vary');
            $this->assertStringContainsString('User-Agent', $vary);
            $this->assertStringContainsString('Sec-CH-UA-Mobile', $vary);
            $this->assertStringContainsString('private', (string) $response->getHeaders()->get('Cache-Control'));
        });
    }

    /**
     * Deciding, with the real request checks and nothing loaded yet, writes no cache entry, cookie or header; and for
     * a visitor with cookies that aren't valid it logs nothing (the visitor is read when committing; review finding 10)
     */
    public function testDecidingLogsAndCachesNothing(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $plugin->set('visitorFilter', $this->replaced['visitorFilter']);
            $plugin->set('pageCache', $this->replaced['pageCache']);
            $cache = new class extends \yii\caching\ArrayCache {
                public int $writes = 0;

                protected function setValue($key, $value, $duration): bool
                {
                    $this->writes++;
                    return parent::setValue($key, $value, $duration);
                }
            };
            $previousCache = Craft::$app->getCache();
            $response = Craft::$app->getResponse();
            $before = [$_COOKIE, $response->getHeaders()->toArray(), $response->getCookies()->count()];
            Craft::$app->set('cache', $cache);
            try {
                $decision = $plugin->decider->decide($page);
            } finally {
                Craft::$app->set('cache', $previousCache);
            }
            $this->assertSame([Decision::VISITOR, 0, 0], [$decision->kind, $cache->writes, $this->rows($test)]);
            $this->assertSame($before, [$_COOKIE, $response->getHeaders()->toArray(), $response->getCookies()->count()]);

            $_COOKIE['_abtestcraft_vid'] = 'incomplete';
            $_COOKIE["_abtestcraft_{$test->siteId}_{$test->handle}"] = 'incomplete';
            $previous = Craft::getLogger();
            $logger = new \yii\log\Logger(['flushInterval' => 0]);
            Craft::setLogger($logger);
            try {
                $decision = $plugin->decider->decide($page);
            } finally {
                Craft::setLogger($previous);
            }
            $this->assertSame(Decision::VISITOR, $decision->kind);
            $logged = array_filter($logger->messages, fn($message) => str_ends_with((string) $message[2], 'validateCookieValue'));
            $this->assertSame([], array_values($logged));
        });
    }

    /**
     * How often choosing a visitor's version reads the visitors table, by path: as in 1.10 (review 2, A and the
     * query counts). Each case: a visitor ID, the test's cookie, their row's version, whether they may join, reads.
     */
    public function testVisitorReadsAsIn110(): void
    {
        [, $test] = $this->runningTest();
        $code = substr(str_replace('-', '', strtolower((string) $test->uid)), 0, 12);
        // (The table's schema loaded first: not counted)
        VisitorRecord::findOne(['testId' => $test->id, 'visitorId' => StringHelper::UUID()]);
        $cases = [
            'first visit' => [false, null, null, true, 1],
            'first visit, may not join' => [false, null, null, false, 0],
            'in another test' => [true, null, null, true, 2],
            'in another test, may not join' => [true, null, null, false, 1],
            'lost the test cookie' => [true, null, Test::VARIANT_CONTROL, true, 1],
            'in the test' => [true, "variant.$code", Test::VARIANT_VARIANT, true, 1],
            'no row' => [true, "variant.$code", null, true, 1],
            'lost the visitor ID' => [false, "variant.$code", null, true, 0],
            'another test\'s cookie' => [true, 'variant.000000000000', null, true, 3],
            'another test\'s cookie, may not join' => [true, 'variant.000000000000', null, false, 2],
            'a version that\'s gone' => [true, null, 'variant2', true, 2],
            'a version that\'s gone, may not join' => [true, null, 'variant2', false, 1],
        ];
        $counts = [];
        foreach ($cases as $case => [$hasId, $cookie, $row, $mayJoin]) {
            $this->forgetCookies();
            $visitorId = StringHelper::UUID();
            if ($hasId) {
                $_COOKIE['_abtestcraft_vid'] = $visitorId;
            }
            if ($cookie !== null) {
                $_COOKIE["_abtestcraft_{$test->siteId}_{$test->handle}"] = $cookie;
            }
            if ($row !== null) {
                $record = new VisitorRecord();
                $record->testId = $test->id;
                $record->visitorId = $visitorId;
                $record->variant = $row;
                $record->converted = false;
                $record->save(false);
            }
            $counts[$case] = $this->visitorReads(fn() => (new AssignmentService())->getOrAssignVariant($test, true, $mayJoin));
        }
        $this->assertSame(array_map(fn($case) => $case[4], $cases), $counts);
    }

    /**
     * A form's answer for a visitor in another test, whose other request joins this one between reads: the original,
     * uncounted, as their row wasn't there when looked for (review 2, A)
     */
    public function testAFormAnswerIsTheOriginalWhenARowAppearsAfterTheLookup(): void
    {
        [$page, $test] = $this->runningTest();
        $visitorId = $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();
        VisitorRecord::findOne(['testId' => $test->id, 'visitorId' => $visitorId]);
        $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
        $result = null;
        $this->visitorReads(function () use ($page, &$result) {
            $this->onSite($page, function (ABTestCraft $plugin) use ($page, &$result) {
                $event = $this->pageEvent($page);
                $plugin->beforeRenderPage($event);
                $plugin->routing->countView();
                $result = $event->variables['entry']->id == $page->id ? 'original' : 'variant';
            });
        }, function () use ($test, $visitorId) {
            $record = new VisitorRecord();
            $record->testId = $test->id;
            $record->visitorId = $visitorId;
            $record->variant = Test::VARIANT_VARIANT;
            $record->converted = false;
            $record->save(false);
        });
        $impressions = (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions');
        $this->assertSame(['original', false, 1, 0], [$result, isset($_COOKIE['_abtestcraft_on']), $this->rows($test), $impressions]);
    }

    /**
     * A site's assignment service that reads the test's cookie its own way: still asked (review 2, D)
     */
    public function testASitesOwnCookieReadingIsStillUsed(): void
    {
        [, $test] = $this->runningTest();
        $service = new class extends AssignmentService {
            public bool $called = false;

            public function getVisitorVariant(Test $test): ?string
            {
                $this->called = true;
                // A test cookie without a visitor ID doesn't count, on this site
                return $this->getVisitorId() === null ? null : parent::getVisitorVariant($test);
            }
        };
        $code = substr(str_replace('-', '', strtolower((string) $test->uid)), 0, 12);
        $_COOKIE["_abtestcraft_{$test->siteId}_{$test->handle}"] = "variant.$code";
        $version = $service->getOrAssignVariant($test, true, false);
        $this->assertSame([true, null, 0], [$service->called, $version, $this->rows($test)]);
    }

    /**
     * A site's assignVariant() that saves a row before asking the plugin's: the plugin's sees it, and picks nothing
     * (review 2, E)
     */
    public function testASitesOwnAssignVariantIsSeenByThePlugins(): void
    {
        [, $test] = $this->runningTest();
        $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();
        $assignment = new class extends AssignmentService {
            public int $picks = 0;

            public function assignVariant(Test $test): string
            {
                // Brings in the visitor's version from elsewhere first
                $record = new VisitorRecord();
                $record->testId = $test->id;
                $record->visitorId = $this->getVisitorId();
                $record->variant = Test::VARIANT_CONTROL;
                $record->converted = false;
                $record->save(false);
                return parent::assignVariant($test);
            }

            public function pickVersion(Test $test): string
            {
                ++$this->picks;
                return Test::VARIANT_VARIANT;
            }
        };
        $version = $assignment->getOrAssignVariant($test, true);
        $this->assertSame([Test::VARIANT_CONTROL, 0, 1], [$version, $assignment->picks, $this->rows($test)]);
    }

    /**
     * An editor's preview, then a visitor's render, in one request (a site's module): not counted, as before
     * (review 2, C)
     */
    public function testAViewAfterAnEditorsPreviewInTheSameRequestIsntCounted(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $this->filter->preview = Test::VARIANT_CONTROL;
            $plugin->beforeRenderPage($this->pageEvent($page));
            $plugin->routing->countView();
            $this->assertTrue($plugin->routing->isEditorPreview());
            $this->filter->preview = null;
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->routing->countView();
            $impressions = (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions');
            $this->assertNotEquals($page->id, $event->variables['entry']->id);
            $this->assertSame([0, 0], [$this->rows($test), $impressions]);
            $this->assertTrue($plugin->routing->isEditorPreview());
            // (The final decision says so too: review 3, finding 3)
            $decision = $this->decision($plugin->routing);
            $this->assertSame([Decision::IN_TEST, false], [$decision?->kind, $decision?->counted]);
        });
    }

    /**
     * A device group's winner, when checking for Blitz's generator fails: the page still varies by device, as that
     * comes first (review 2, F)
     */
    public function testAGroupWinnersPageVariesByDeviceWhenTheGeneratorCheckFails(): void
    {
        [$page, $test] = $this->runningTest();
        $this->groupWinner($test);
        $this->onSite($page, function (ABTestCraft $plugin) use ($page) {
            $cache = new class extends PageCacheService {
                public int $calls = 0;

                public function isCacheGeneratorRequest(): bool
                {
                    ++$this->calls;
                    throw new \RuntimeException('Simulated generator check failure');
                }
            };
            $plugin->set('pageCache', $cache);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $this->assertSame([1, true], [$cache->calls, (new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin)]);
            $response = Craft::$app->getResponse();
            $response->trigger(\craft\web\Response::EVENT_AFTER_PREPARE);
            $vary = (string) $response->getHeaders()->get('Vary');
            $this->assertStringContainsString('User-Agent', $vary);
            $this->assertStringContainsString('Sec-CH-UA-Mobile', $vary);
            $this->assertStringContainsString('private', (string) $response->getHeaders()->get('Cache-Control'));
        });
    }

    /**
     * An expired preview link on a page showing a winner to everyone: kept out of caches once, and the winner shown
     * (review 2, H)
     */
    public function testAnInvalidPreviewLinkOnAWinnersPageIsExcludedOnce(): void
    {
        [$page, $test] = $this->runningTest();
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, Test::VARIANT_VARIANT, true));
        $this->onSite($page, function (ABTestCraft $plugin) use ($page) {
            $cache = new class extends PageCacheService {
                public int $exclusions = 0;

                public function excludeCurrentRequest(): void
                {
                    if (++$this->exclusions > 1) {
                        throw new \RuntimeException('Excluded twice');
                    }
                    parent::excludeCurrentRequest();
                }
            };
            $plugin->set('pageCache', $cache);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $this->assertSame(1, $cache->exclusions);
            $this->assertNotEquals($page->id, $event->variables['entry']->id, 'The winner');
        }, [ShareLinksService::PREVIEW_PARAM => 'expired']);
    }

    /**
     * An expired preview link, when looking up the page's winner fails: the note is there all the same, as it comes
     * first (review 2, I)
     */
    public function testAnInvalidPreviewLinksNoteSurvivesAFailedWinnerLookup(): void
    {
        [$page] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page) {
            $this->replaced['tests'] = $plugin->get('tests');
            $tests = new class extends \livehand\abtestcraft\services\TestsService {
                public int $calls = 0;

                public function getServingTestByControlEntryId(int|string $entryId, int|string|null $siteId = null): ?Test
                {
                    ++$this->calls;
                    throw new \yii\db\Exception('Simulated winner lookup failure');
                }
            };
            $plugin->set('tests', $tests);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->afterRenderPage($event);
            $this->assertSame([1, true], [$tests->calls, (new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin)]);
            $response = Craft::$app->getResponse();
            $response->trigger(\craft\web\Response::EVENT_AFTER_PREPARE);
            $this->assertNotSame('', $plugin->routing->getClientPreviewBar());
            $this->assertSame('no-referrer', $response->getHeaders()->get('Referrer-Policy'));
            $this->assertSame('<main>page</main>', $event->output);
        }, [ShareLinksService::PREVIEW_PARAM => 'expired']);
    }

    /**
     * A device group's winner on a page below the tested one, for a visitor in the group: the winner as the page's
     * parent, varying by device, nobody assigned
     */
    public function testAGroupWinnerOnAPageBelowTheTestedOne(): void
    {
        [$page, $test] = $this->runningTest();
        $child = $this->childOf($page);
        $plugin = ABTestCraft::getInstance();
        $plugin->cascade->rebuildDescendants($test);
        $this->groupWinner($test);
        $this->assertSame(1, $plugin->cascade->getCascadeInfo($child->id, $child->siteId, true)['depth'] ?? null);
        $this->onSite($child, function (ABTestCraft $plugin) use ($child, $test) {
            $this->replaced['segments'] = $plugin->get('segments');
            $plugin->set('segments', new class extends SegmentsService {
                public function getCurrentGroups(): array
                {
                    return ['device' => 'mobile', 'visitorType' => 'new', 'campaign' => '', 'source' => ''];
                }
            });
            $plugin->routing->handleBeforeRender($this->pageEvent($child));
            $response = Craft::$app->getResponse();
            $response->trigger(\craft\web\Response::EVENT_AFTER_PREPARE);
            $routing = $plugin->routing;
            $this->assertSame([true, 1, Test::VARIANT_VARIANT, 0], [$routing->isCascaded(), $routing->getCascadeInfo()['depth'] ?? null, $routing->getTemplateVersion(), $this->rows($test)]);
            $this->assertStringContainsString('User-Agent', (string) $response->getHeaders()->get('Vary'));
            $this->assertStringContainsString('private', (string) $response->getHeaders()->get('Cache-Control'));
        });
    }

    /**
     * A queue job's page below a running test, itself below a page showing a winner to everyone: the winner as its
     * grandparent, cascaded at that depth, nobody assigned
     */
    public function testAQueueJobsPageBelowARunningTestAndAWinner(): void
    {
        [$top, $winner] = $this->runningTest();
        $plugin = ABTestCraft::getInstance();
        $this->assertTrue($plugin->tests->completeTest($winner, Test::VARIANT_VARIANT, true));
        [$near, $running] = $this->runningTest();
        $near->setParentId((int) $top->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($near));
        $child = $this->childOf($near);
        $plugin->cascade->rebuildDescendants($running);
        $plugin->cascade->rebuildDescendants($plugin->tests->getTestById((int) $winner->id));
        $this->assertSame(1, $plugin->cascade->getCascadeInfo($child->id, $child->siteId)['depth'] ?? null);
        $this->assertSame(2, $plugin->cascade->getCascadeInfo($child->id, $child->siteId, true)['depth'] ?? null);
        $this->onSite($child, function (ABTestCraft $plugin) use ($child, $running) {
            VisitorRequest::runLeftWork(true, function () use ($plugin, $child, $running) {
                $plugin->routing->handleBeforeRender($this->pageEvent($child));
                $routing = $plugin->routing;
                $this->assertSame([true, 2, Test::VARIANT_VARIANT, 0], [$routing->isCascaded(), $routing->getCascadeInfo()['depth'] ?? null, $routing->getTemplateVersion(), $this->rows($running)]);
            });
        });
    }

    /**
     * A site's visitor filter that leaves out visitors who come in below the tested page: it sees the page as below
     * the test when it's asked, as in 1.10, and nobody joins (review 3, finding 1)
     */
    public function testASitesFilterSeesThePageIsBelowTheTest(): void
    {
        [$page, $test] = $this->runningTest();
        $child = $this->childOf($page);
        ABTestCraft::getInstance()->cascade->rebuildDescendants($test);
        $this->onSite($child, function (ABTestCraft $plugin) use ($child, $test) {
            $filter = new class extends VisitorFilterService {
                /** @var bool[] */
                public array $seen = [];

                public function shouldExcludeRequest(): bool
                {
                    return $this->seen[] = ABTestCraft::getInstance()->routing->isCascaded();
                }
            };
            $plugin->set('visitorFilter', $filter);
            $plugin->beforeRenderPage($this->pageEvent($child));
            $plugin->routing->countView();
            $impressions = (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions');
            $this->assertFalse((new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin));
            $this->assertSame(
                [[true], true, 1, false, 0, 0],
                [$filter->seen, $plugin->routing->isCascaded(), $plugin->routing->getCascadeInfo()['depth'] ?? null,
                    isset($_COOKIE['_abtestcraft_on']), $this->rows($test), $impressions]
            );
        });
    }

    public function testImmediateRunningDecisionStillProtectsResponse(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $this->replaced['decider'] = $plugin->decider;
            $plugin->set('decider', new class extends VersionDecider {
                public function resolvePage(
                    Entry $page,
                    ?array $roles,
                    ?\Closure $found,
                    ?\Closure $variantEntry,
                ): Decision {
                    $result = parent::resolvePage($page, $roles, $found, $variantEntry);
                    return $result instanceof Decision ? $result : $result();
                }
            });
            $headers = Craft::$app->getResponse()->getHeaders();
            $headers->set('Cache-Control', 'public, max-age=900');
            Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = true;
            $plugin->beforeRenderPage($this->pageEvent($page));
            $this->assertSame('variant', $plugin->routing->getActiveVariant());
            $this->assertSame(1, $this->rows($test));
            $this->assertSame('private, no-cache', $headers->get('Cache-Control'));
            $this->assertFalse(Craft::$app->getConfig()->getGeneral()->enableTemplateCaching);
        });
    }

    public function testFilterSeesPrivateResponseBeforeDecidingParticipation(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = true;
            $plugin->set('visitorFilter', new class extends VisitorFilterService {
                public function shouldExcludeRequest(): bool
                {
                    return Craft::$app->getConfig()->getGeneral()->enableTemplateCaching
                        || Craft::$app->getResponse()->getHeaders()->get('Cache-Control') !== 'private, no-cache';
                }
            });

            $plugin->beforeRenderPage($this->pageEvent($page));
            $plugin->routing->countView();
            $this->assertSame('variant', $plugin->routing->getActiveVariant());
            $this->assertSame(1, $this->rows($test));
            $this->assertSame(1, (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions'));
        });
    }

    /**
     * A page below a running test whose render fails once the test is found: Twig's isCascaded() still says so, as in
     * 1.10 (review 3, finding 1; this was the exception G in DESIGN 10c)
     */
    public function testAFailedRenderBelowATestIsStillCascaded(): void
    {
        [$page, $test] = $this->runningTest();
        $child = $this->childOf($page);
        ABTestCraft::getInstance()->cascade->rebuildDescendants($test);
        $this->onSite($child, function (ABTestCraft $plugin) use ($child, $test) {
            $filter = new class extends VisitorFilterService {
                public int $calls = 0;

                public function shouldExcludeRequest(): bool
                {
                    ++$this->calls;
                    throw new \yii\db\Exception('Simulated filter failure');
                }
            };
            $plugin->set('visitorFilter', $filter);
            $plugin->beforeRenderPage($this->pageEvent($child));
            $this->assertSame(
                [1, true, true, 1, 0],
                [$filter->calls, (new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin),
                    $plugin->routing->isCascaded(), $plugin->routing->getCascadeInfo()['depth'] ?? null, $this->rows($test)]
            );
        });
    }

    /**
     * A site's routing service written for 1.10, with a private variantEntry() or getDecision() of its own: still
     * loads (review 3, finding 2; review 4)
     */
    public function testARoutingServiceWithItsOwnVariantEntryStillLoads(): void
    {
        $routing = new class extends RoutingService {
            public function first(Test $test): ?Entry
            {
                return $this->variantEntry($test, Test::VARIANT_VARIANT);
            }

            private function variantEntry(Test $test, string $key): ?Entry
            {
                return null;
            }

            // (Nor with a getDecision() of its own: routing adds no public method in 1.11.0, review 4)
            private function getDecision(): ?Decision
            {
                return null;
            }
        };
        [, $test] = $this->runningTest();
        $this->assertNull($routing->first($test));
    }

    /**
     * A render that fails before it decides, after one that decided: routing doesn't keep the earlier one
     * (review 3, finding 4)
     */
    public function testAFailedRenderLeavesNoEarlierDecision(): void
    {
        [$page, $test] = $this->runningTest();
        $child = $this->childOf($page);
        ABTestCraft::getInstance()->cascade->rebuildDescendants($test);
        $this->onSite($child, function (ABTestCraft $plugin) use ($child) {
            $this->pageCache->generator = true;
            $plugin->beforeRenderPage($this->pageEvent($child));
            $this->assertSame(Decision::GENERATOR, $this->decision($plugin->routing)?->kind);
            $this->replaced['tests'] = $plugin->get('tests');
            $plugin->set('tests', new class extends \livehand\abtestcraft\services\TestsService {
                public function getTestByControlEntryId(int|string $entryId, int|string|null $siteId = null): ?Test
                {
                    throw new \yii\db\Exception('Simulated test lookup failure');
                }
            });
            $plugin->beforeRenderPage($this->pageEvent($child));
            $this->assertTrue((new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin));
            $this->assertSame([null, false, null], [
                $this->decision($plugin->routing), $plugin->routing->isCascaded(), $plugin->routing->getCascadeInfo(),
            ]);
        });
    }

    /**
     * A site's module that asks FormAnswer::isFor() before the page renders uses the answer up, as in 1.10: the page
     * is then an ordinary view (review 3, finding 5)
     */
    public function testAModuleAskingAboutAFormAnswerFirstUsesItUp(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
            $this->assertTrue(FormAnswer::isFor($test));
            $this->assertArrayNotHasKey(FormAnswer::COOKIE, $_COOKIE);
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->routing->countView();
            $impressions = (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions');
            $this->assertNotEquals($page->id, $event->variables['entry']->id, 'The variant');
            $this->assertSame([1, 1], [$this->rows($test), $impressions]);
        });
    }

    /**
     * A site's page cache that uses up the form answer while the page is kept out of caches, after the decision: an
     * ordinary view then, as in 1.10, where the answer was asked for after that (review 4, finding 1)
     */
    public function testAFormAnswerUsedUpAfterDecidingIsAnOrdinaryView(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $cache = new class extends PageCacheService {
                public ?Test $test = null;
                /** @var bool[] */
                public array $answers = [];

                public function isCacheGeneratorRequest(): bool
                {
                    return false;
                }

                public function excludeCurrentRequest(): void
                {
                    $this->answers[] = FormAnswer::isFor($this->test);
                    parent::excludeCurrentRequest();
                }
            };
            $cache->test = $test;
            $plugin->set('pageCache', $cache);
            $_COOKIE[FormAnswer::COOKIE] = (string) $test->id;
            $event = $this->pageEvent($page);
            $plugin->beforeRenderPage($event);
            $plugin->routing->countView();
            $impressions = (int) DailyStatsRecord::find()->where(['testId' => $test->id])->sum('impressions');
            $this->assertFalse((new \ReflectionProperty($plugin, 'renderFailed'))->getValue($plugin));
            $this->assertSame([true], $cache->answers);
            $this->assertNotEquals($page->id, $event->variables['entry']->id, 'The variant');
            $this->assertSame([1, 1], [$this->rows($test), $impressions]);
            $this->assertArrayNotHasKey(FormAnswer::COOKIE, $_COOKIE);
        });
    }

    /**
     * A second routing service (a site's module rendering something else meanwhile) keeps its variant entries to
     * itself: the plugin's routing still has the page's (review 4, finding 2)
     */
    public function testAnotherRoutingServiceLeavesThePagesVariantEntries(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
            $plugin->beforeRenderPage($this->pageEvent($page));
            $entries = new \ReflectionProperty(RoutingService::class, 'variantEntries');
            $before = $entries->getValue($plugin->routing);
            $this->assertArrayHasKey("{$test->id}:" . Test::VARIANT_VARIANT, $before);
            Craft::$app->getUrlManager()->setMatchedElement(false);
            (new RoutingService())->handleBeforeRender($this->pageEvent($page));
            $this->assertSame($before, $entries->getValue($plugin->routing));
        });
    }

    /**
     * Reads of the visitors table while $work runs; $afterFirst runs once, just after the first one
     */
    /**
     * Layer 1: a visitor's final decision on a stored test has a version address (the stored test carries its update
     * time), and saving the test's settings moves it, with or without the version cache's hooks (a switch turned off
     * and on again in a config file registers none in between)
     */
    public function testAStoredTestsVersionAddressMovesWhenItsSettingsAreSaved(): void
    {
        [$page, $test] = $this->runningTest();
        $plugin = ABTestCraft::getInstance();
        $generation = str_repeat('a', 32);
        Db::update('{{%abtestcraft_tests}}', ['dateUpdated' => '2020-01-01 00:00:00'], ['id' => $test->id]);
        $joined = $plugin->decider->commit($plugin->decider->decide($page));
        $this->assertSame([Decision::IN_TEST, true], [$joined->kind, $joined->counted]);
        $before = VersionKey::fromDecision($joined, (int) $page->siteId, (string) $page->uri, $generation);
        $this->assertNotNull($before, 'The decided test carries its update time');

        $stored = $plugin->tests->getTestById((int) $test->id);
        $this->assertTrue($plugin->tests->saveSettings($stored));
        $again = $plugin->decider->commit($plugin->decider->decide($page));
        $after = VersionKey::fromDecision($again, (int) $page->siteId, (string) $page->uri, $generation);
        $this->assertSame($joined->version, $again->version, 'Still the same version');
        $this->assertNotSame($before->uri, $after?->uri, 'A new address after the save');
    }

    private function visitorReads(callable $work, ?callable $afterFirst = null): int
    {
        $logger = new class (['flushInterval' => 0]) extends \yii\log\Logger {
            public int $reads = 0;
            /** @var callable|null */
            public $afterFirst = null;

            public function log($message, $level, $category = 'application'): void
            {
                $isRead = is_string($message) && preg_match('/SELECT\b.*abtestcraft_visitors/is', $message) === 1;
                if ($isRead && $level === self::LEVEL_PROFILE_BEGIN) {
                    $this->reads++;
                }
                if ($isRead && $level === self::LEVEL_PROFILE_END && $this->afterFirst !== null) {
                    $afterFirst = $this->afterFirst;
                    $this->afterFirst = null;
                    $afterFirst();
                }
            }
        };
        $logger->afterFirst = $afterFirst;
        $previous = Craft::getLogger();
        $db = Craft::$app->getDb();
        $profiling = $db->enableProfiling;
        $db->enableProfiling = true;
        Craft::setLogger($logger);
        try {
            $work();
        } finally {
            Craft::setLogger($previous);
            $db->enableProfiling = $profiling;
        }
        $this->assertNull($logger->afterFirst, 'Ran after the first read');

        return $logger->reads;
    }

    /**
     * The decision for the page that routing rendered last (private: routing adds no public method)
     */
    private function decision(RoutingService $routing): ?Decision
    {
        return (new \ReflectionProperty($routing, 'decision'))->getValue($routing);
    }

    /**
     * Ends the test with its variant as the winner, shown only to mobile visitors
     */
    private function groupWinner(Test $test): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $targeting = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];
        Db::update(TestRecord::tableName(), ['targeting' => json_encode($targeting)], ['id' => $test->id]);
        $this->assertTrue($tests->completeTest($tests->getTestById((int) $test->id), Test::VARIANT_VARIANT, true, true));
    }

    private function childOf(Entry $page): Entry
    {
        $child = $this->makePage((int) $page->sectionId, (int) $page->typeId, (int) $page->siteId);
        $child->setParentId((int) $page->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));

        return $child;
    }

    /**
     * Runs $probe as a visitor's own site request for $page, with a response of its own
     *
     * @param array<string, string> $query
     */
    private function onSite(Entry $page, callable $probe, array $query = []): void
    {
        $app = Craft::$app;
        $urls = $app->getUrlManager();
        $previous = $urls->getMatchedElement();
        $request = $app->getRequest();
        $response = $app->getResponse();
        $web = new class extends \craft\web\Request {
            public function getIsSiteRequest(): bool
            {
                return true;
            }

            public function getIsConsoleRequest(): bool
            {
                return false;
            }

            public function getIsCpRequest(): bool
            {
                return false;
            }

            public function getIsPost(): bool
            {
                return false;
            }
        };
        $web->cookieValidationKey = StringHelper::randomString(32);
        $web->setQueryParams($query);
        $web->setUrl('/decider');
        $web->setHostInfo('http://localhost');
        $web->getHeaders()->set('User-Agent', 'Mozilla/5.0');
        $app->set('request', $web);
        $app->set('response', new \craft\web\Response());
        $urls->setMatchedElement($page);
        try {
            $this->assertTrue(VisitorRequest::isOwn());
            $probe(ABTestCraft::getInstance());
        } finally {
            $urls->setMatchedElement($previous);
            $app->set('request', $request);
            $app->set('response', $response);
        }
    }

    private function pageEvent(Entry $page): TemplateEvent
    {
        return new TemplateEvent(['template' => 'x', 'variables' => ['entry' => $page], 'output' => '<main>page</main>']);
    }

    /**
     * @return array{0: Entry, 1: Test} A running test that sends everyone new to its variant
     */
    private function runningTest(): array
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
        $page = $this->makePage((int) $section->id, (int) $type->id, (int) $site->id);
        $variant = $this->makePage((int) $section->id, (int) $type->id, (int) $site->id);

        $test = new Test();
        $test->siteId = (int) $page->siteId;
        $test->name = 'Decider test ' . StringHelper::randomString(6);
        $test->handle = 'decider' . StringHelper::randomString(8);
        $test->controlEntryId = (int) $page->id;
        $test->variantType = Test::VARIANT_TYPE_ENTRY;
        $test->getFirstVariant()->entryId = (int) $variant->id;
        $test->goalType = Goal::TYPE_PHONE;
        $tests = ABTestCraft::getInstance()->tests;
        if (!$tests->saveTest($test)) {
            $this->fail('Couldn\'t save the test: ' . json_encode($test->getErrors()));
        }
        $this->testIds[] = (int) $test->id;
        $goal = new GoalRecord();
        $goal->testId = $test->id;
        $goal->goalType = Goal::TYPE_PHONE;
        $goal->isEnabled = true;
        $goal->save(false);
        $this->assertTrue($tests->startTest($test));
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 100], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);

        return [$page, $tests->getTestById((int) $test->id)];
    }

    private function makePage(int $sectionId, int $typeId, int $siteId): Entry
    {
        $page = new Entry();
        $page->sectionId = $sectionId;
        $page->typeId = $typeId;
        $page->siteId = $siteId;
        $page->title = 'Decider page ' . StringHelper::randomString(6);
        $page->slug = 'decider-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $this->admin->id]);
        $page->enabled = true;
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return Entry::find()->id($page->id)->siteId($siteId)->status(null)->one();
    }

    private function rows(Test $test): int
    {
        return (int) VisitorRecord::find()->where(['testId' => $test->id])->count();
    }

    private function forgetCookies(): void
    {
        foreach (array_keys($_COOKIE) as $name) {
            if (str_starts_with((string) $name, '_abtestcraft_')) {
                unset($_COOKIE[$name]);
            }
        }
    }
}
