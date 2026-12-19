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
use livehand\abtestcraft\services\VisitorFilterService;
use craft\events\TemplateEvent;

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
        // render, Craft's template caching: put back after each test
        $this->global = [
            'events' => (new \ReflectionProperty(\yii\base\Event::class, '_events'))->getValue(),
            'templateCaching' => Craft::$app->getConfig()->getGeneral()->enableTemplateCaching,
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
        $plugin->assignment->forgetUncountedVisitors();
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
        }
        (new \ReflectionProperty($plugin, 'renderFailed'))->setValue($plugin, false);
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
        $back = ABTestCraft::getInstance()->assignment->findVisitor($test);
        $this->assertSame([true, Test::VARIANT_VARIANT], [$back->hasRow, $back->rowVersion], 'Read, not written');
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
     * Two requests of one new visitor decided at once (the page and a second tab): the second commit gets the
     * version the first one stored, whatever the split would have given it
     */
    public function testTheSecondOfTwoParallelCommitsGetsTheFirstsVersion(): void
    {
        [$page, $test] = $this->runningTest();
        $decider = ABTestCraft::getInstance()->decider;
        $_COOKIE['_abtestcraft_vid'] = StringHelper::UUID();
        $first = $decider->decide($page);
        $second = $decider->decide($page);

        $this->assertSame(Test::VARIANT_VARIANT, $decider->commit($first)->version);
        // The split now sends everyone new to the original
        Db::update('{{%abtestcraft_variants}}', ['trafficShare' => 0], ['testId' => $test->id]);
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
        $late = $second->with(['test' => ABTestCraft::getInstance()->tests->getTestById((int) $test->id)]);

        $this->assertSame(Test::VARIANT_VARIANT, $decider->commit($late)->version);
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
            $decision = $plugin->routing->getDecision();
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
     * Deciding for a visitor with cookies that aren't valid logs nothing (the visitor is read when committing) and,
     * with the real request checks, writes no cache entry, cookie or header (review finding 10)
     */
    public function testDecidingLogsAndCachesNothing(): void
    {
        [$page, $test] = $this->runningTest();
        $this->onSite($page, function (ABTestCraft $plugin) use ($page, $test) {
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
            $this->forgetCookies();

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
        });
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
