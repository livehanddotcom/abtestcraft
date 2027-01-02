<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\controllers\TemplatesController;
use craft\elements\Entry;
use craft\events\InvalidateElementCachesEvent;
use craft\queue\jobs\FindAndReplace;
use craft\services\Elements;
use craft\web\Application as WebApplication;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\ReadyPageController;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\CommittedChanges;
use livehand\abtestcraft\readypages\KnownVersion;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\readypages\PageLearner;
use livehand\abtestcraft\readypages\PageRequest;
use livehand\abtestcraft\readypages\PageStore;
use livehand\abtestcraft\readypages\Questions;
use livehand\abtestcraft\readypages\ReadyPage;
use livehand\abtestcraft\readypages\RenderWatch;
use livehand\abtestcraft\readypages\Report;
use livehand\abtestcraft\readypages\SitesTurn;
use livehand\abtestcraft\readypages\StartUp;
use livehand\abtestcraft\readypages\WatchedCommand;
use yii\base\ActionEvent;
use yii\base\Application;
use yii\base\Controller as BaseController;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\caching\DummyCache;
use yii\db\Exception as DbException;
use yii\queue\ExecEvent;
use yii\queue\Queue;
use yii\web\Controller;
use yii\web\HttpException;
use yii\web\Response as BaseResponse;

/**
 * Tested pages kept ready: a version of a page that visitors were seen to get the same is sent from Craft's cache,
 * without making it again.
 *
 * - prepare(), before Craft looks up the page: is there a page this visitor could get? If so, ReadyPageController
 *   answers. If not, the page is made the ordinary way and watched (RenderWatch).
 * - respond(): decides and counts the visitor as on any tested page (VersionDecider), then sends the page.
 * - finish(), once a watched page has been sent: learn from it (PageLearner).
 *
 * In doubt a visitor gets the page the ordinary way. See docs/internal/page-base/DESIGN.md.
 */
class ReadyPagesService extends Component
{
    private const ROUTE = 'abtestcraft/ready-page/render';

    /** Where names that send visitors the ordinary way are noted, whatever their version */
    public const ANY_VERSION = '*';

    /** What's known at an address that isn't about one of the test's versions */
    public const NO_VERSIONS = [self::ANY_VERSION, Decision::UNCOUNTED];

    /** What can rule it out (obstacle()) */
    public const DEV_MODE = 'devMode';
    public const NO_CACHE = 'noCache';
    public const OWN_RULES = 'ownRules';
    public const OWN_CODE = 'ownCode';
    public const PRELOADED = 'preloaded';

    /** Answers that mean there's no page for this visitor, and those for nobody (any more): its entry expired, say */
    private const NO_PAGE = [401, 403, ...self::GONE];
    private const GONE = [404, 410];

    /** What ruled it out when a tested page was last viewed (obstacleOnSite()) */
    private const FOUND_OBSTACLE = 'abtestcraft.readyPages.obstacle';
    private const FOUND_FOR = 900;

    /** One in this many visitors gets a page that's ready made again, to see that it's still the same (0: none) */
    public int $spotCheckEvery = 100;

    private ?PageRequest $view = null;
    private ?PageStore $store = null;
    private ?RenderWatch $watch = null;

    /** Which version the page being watched is; false for one that teaches nothing, null while it isn't decided */
    private string|false|null $version = null;

    private ?Test $test = null;

    /**
     * As early as the plugin can: a page may be made from what's asked about the visitor from now on, and from what's
     * read from the database. (Static: the plugin's services aren't used before Craft is ready.)
     */
    public static function listenToQuestions(): void
    {
        $request = Craft::$app->getRequest();
        $settings = ABTestCraft::getInstance()?->getSettings();
        $isOn = $settings instanceof Settings && $settings->versionCache
            && !Craft::$app->getConfig()->getGeneral()->devMode;
        if ($isOn && $request instanceof Request && $request->getIsSiteRequest() && $request->getIsGet()) {
            Questions::listen($request);
            StartUp::listen();
        }
    }

    /** In every request, queue job and command: what changes on the site drops the pages it's on */
    public function listenToChanges(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        if (!$settings instanceof Settings || !$settings->versionCache) {
            return;
        }
        WatchedCommand::install();
        Event::on(
            Elements::class,
            Elements::EVENT_INVALIDATE_CACHES,
            static fn(InvalidateElementCachesEvent $event) => CommittedChanges::ofElements($event),
        );
        foreach ([Queue::EVENT_AFTER_EXEC, Queue::EVENT_AFTER_ERROR] as $end) {
            Event::on(Queue::class, $end, static function (ExecEvent $event): void {
                // Craft's utility "Find and Replace" changes titles and fields without telling (one that fails, some)
                if ($event->job instanceof FindAndReplace) {
                    TestedPages::forget();
                }
                SitesTurn::isOver();
            });
        }
        // A plugin that deletes the images it has made, say (a command, or a button in the control panel): their
        // addresses are on the pages, and it tells nobody
        $forget = static function (ActionEvent $event): void {
            if (self::isClearing($event->action->getUniqueId())) {
                TestedPages::forget();
            }
        };
        Event::on(BaseController::class, BaseController::EVENT_AFTER_ACTION, $forget);
    }

    /** Whether an action clears a cache of some kind, by its name */
    private static function isClearing(string $action): bool
    {
        $request = Craft::$app->getRequest();
        // (Visitors have carts and lists to clear)
        $isOnSite = $request instanceof Request && $request->getIsSiteRequest();

        return preg_match('/\b(?:clear|clean|flush|purge)/', $action) === 1
            && (!$isOnSite || str_contains($action, 'cache'));
    }

    /** On the site: a tested page that's ready is sent before Craft looks the page up */
    public function registerEvents(): void
    {
        // On Yii's class: after a site's own start-up code
        Event::on(Application::class, Application::EVENT_BEFORE_REQUEST, fn() => $this->prepare());
    }

    /** What about the site rules out keeping pages ready, although it's switched on. Null: nothing. */
    public function obstacle(): ?string
    {
        $plugin = ABTestCraft::getInstance();
        $cache = Craft::$app->getCache();
        $hasOwnRules = $plugin->decider::class !== VersionDecider::class
            || $plugin->routing::class !== RoutingService::class;

        return match (true) {
            Craft::$app->getConfig()->getGeneral()->devMode => self::DEV_MODE,
            $cache instanceof DummyCache, $cache instanceof ArrayCache => self::NO_CACHE,
            $hasOwnRules => self::OWN_RULES,
            // (PHP doesn't say which of that code a page used)
            (string) ini_get('opcache.preload') !== '' => self::PRELOADED,
            // What a module does before Craft shows a page, it wouldn't do before a stored one
            Event::hasHandlers(TemplatesController::class, Controller::EVENT_BEFORE_ACTION)
                !== Event::hasHandlers(ReadyPageController::class, Controller::EVENT_BEFORE_ACTION) => self::OWN_CODE,
            default => null,
        };
    }

    /**
     * The same, as visitors of the site have it: a module's code can be there only when it shows a page. In the
     * control panel that's what a view of a tested page found, up to a quarter of an hour ago, unless it was gone when
     * a later one was made.
     */
    public function obstacleOnSite(): ?string
    {
        $found = Craft::$app->getCache()->get(self::FOUND_OBSTACLE);

        return $this->obstacle() ?? (is_string($found) ? $found : null);
    }

    /**
     * How many of the running tests' own pages are ready now, for the settings page
     *
     * @return array{ready: int, copies: int, forNew: int, all: int}|null Null when it's off, or can't be told
     */
    public function summary(): ?array
    {
        try {
            return Report::summary();
        } catch (\Throwable $e) {
            FailOpen::log('Counting the ready pages', $e);

            return null;
        }
    }

    /** Before Craft looks up the page. (Not FailOpen::run(): that would run database statements on every page.) */
    public function prepare(): void
    {
        try {
            $settings = ABTestCraft::getInstance()->getSettings();
            $isOn = $settings instanceof Settings && $settings->versionCache
                && !Craft::$app->getConfig()->getGeneral()->devMode;
            $view = $isOn ? PageRequest::current($settings->versionCacheIgnore) : null;
            $obstacle = $view === null ? null : $this->obstacle();
            // (Not add(): see RoutingService::noteTemplateUse())
            if ($obstacle !== null && Craft::$app->getCache()->get(self::FOUND_OBSTACLE) !== $obstacle) {
                Craft::$app->getCache()->set(self::FOUND_OBSTACLE, $obstacle, self::FOUND_FOR);
            }
            if ($view === null || $view->refusal !== null || $obstacle !== null) {
                self::stopListening();
            }
            if ($view === null || $obstacle !== null) {
                return;
            }
            $this->view = $view;
            $this->store = new PageStore(
                Craft::$app->getCache(),
                Craft::$app->getMutex(),
                $this->view->key,
                $this->view->salt,
                static fn(mixed $change): bool => OtherCaches::hasMissedOne($change),
            );
            if ($this->view->refusal !== null) {
                $this->noteRefusal($this->view->refusal);
            } elseif ($this->hasPageFor($this->view, $this->store) && !$this->isSpotCheck()) {
                Craft::$app->catchAll = [self::ROUTE];
            } else {
                $this->startWatching();
            }
        } catch (\Throwable $e) {
            $this->view = null;
            self::stopListening();
            FailOpen::log('Looking for a ready page', $e);
        }
    }

    /** No page is going to be watched */
    private static function stopListening(): void
    {
        Questions::$listener = null;
        StartUp::stop();
    }

    /** The answer to a request prepare() found a page for; null for any other */
    public function respond(): ?BaseResponse
    {
        [$view, $store, $response] = [$this->view, $this->store, Craft::$app->getResponse()];
        $isAsked = $view !== null && $store !== null && (Craft::$app->catchAll[0] ?? null) === self::ROUTE;
        if (!$isAsked || !$response instanceof Response) {
            return null;
        }
        $page = null;
        try {
            $page = LockWait::bounded(fn() => $this->pageFor($view, $store, $response));
        } catch (DbException $e) {
            // The plugin's tables are out of reach (locked, say): the page as it is, without waiting for them again
            ABTestCraft::getInstance()->leavePageAsItIs($e);
            $this->view = null;
        } catch (\Throwable $e) {
            FailOpen::log('Sending a ready page', $e);
        }

        return $page ?? $this->makeThePage();
    }

    /** A page template is about to render: the page being watched, or another one in the same request */
    public function pageBegins(): void
    {
        $this->watch?->pageBegins();
    }

    /** The version was chosen (RoutingService), and the page's template renders next */
    public function decided(Decision $decision, Entry $page): void
    {
        try {
            $this->noteVersion($decision, $page);
        } catch (\Throwable $e) {
            // (The visitor is counted already, and gets what was chosen)
            FailOpen::log('Watching a page being made', $e);
            $this->cancel();
        }
    }

    private function noteVersion(Decision $decision, Entry $page): void
    {
        if ($this->watch === null || $this->view === null || $this->version !== null) {
            return;
        }
        $test = $decision->test;
        $label = $decision->sharedAs();
        $isThisPage = $test !== null
            && (int) $test->id === abs($this->view->testId)
            && $decision->isCascaded() === ($this->view->testId < 0)
            && !$page->getIsDraft() && !$page->getIsRevision();
        $isInVain = $isThisPage && $label !== null && $label !== Decision::UNCOUNTED
            && !$this->store?->isWorthWatchingInEach(self::versionsOf($test), $this->view->visitor, $this->view->now);
        if ($isInVain) {
            $this->cancel();

            return;
        }
        $this->watch->versionChosen();
        $hasCart = $this->besidesThePage(static fn() => ShoppingCart::exists());
        $this->version = $label !== null && $isThisPage && !$hasCart ? $label : false;
        $this->test = $test;
    }

    /**
     * Do something in this request that isn't part of the page (the plugin's own checks, once a minute)
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public function besidesThePage(\Closure $do): mixed
    {
        [$ofDatabase, $ofVisitor] = [WatchedCommand::$listener, Questions::$listener];
        WatchedCommand::$listener = Questions::$listener = null;
        try {
            return $do();
        } finally {
            [WatchedCommand::$listener, Questions::$listener] = [$ofDatabase, $ofVisitor];
        }
    }

    /** The plugin failed, and the page is served without it: nothing to learn from that */
    public function cancel(): void
    {
        $this->watch?->stop();
        $this->watch = null;
    }

    /** Decide and count the visitor, and put their page together. Null when there's none for them after all. */
    private function pageFor(PageRequest $view, PageStore $store, Response $response): ?Response
    {
        $plugin = ABTestCraft::getInstance();
        $test = $plugin->tests->getTestById(abs($view->testId));
        if (!$test?->isRunning() || $plugin->pageCache->isCacheGeneratorRequest() || ShoppingCart::exists()) {
            return null;
        }
        // (Of the page above it, the decision only needs to know that there's one)
        $decision = $plugin->decider->decideVisitor($test, $view->testId < 0 ? ['testId' => $test->id] : null);
        if ($decision->kind === Decision::REFUSED) {
            return $this->copyAhead($test, $view, $store, $response) ? $response : null;
        }
        $expected = $this->expectedLabel($decision, $test);
        $isJoining = $decision->kind === Decision::JOINING;
        if ($isJoining && $plugin->cloudflareFirstCopies->answer($response, $view, $store, $test, (string) $expected)) {
            $plugin->pageCache->excludeCurrentRequest();

            return $response;
        }
        $page = $this->pageOf($expected, $test, $view, $store);
        if ($page === null) {
            return null;
        }

        $plugin->pageCache->excludeCurrentRequest();
        $joining = $isJoining
            ? $plugin->cloudflareFirstCopies->withScript(
                $page,
                $test,
                (string) $expected,
                $view->before->policies(isEnforced: true),
            )
            : null;
        if ($joining !== null) {
            (new ReadyPage($joining, $view->before))->putIn($response);

            return $response;
        }
        if ($plugin->cloudflareCopies->answer($response, $view, $store, $test, (string) $expected, $page)) {
            return $response;
        }
        $decision = $plugin->decider->commit($decision);
        $label = $decision->sharedAs();
        if ($label !== $expected) {
            // Someone else's request decided meanwhile, or a site's own assignment did
            $page = $this->pageOf($label, $test, $view, $store);
        }
        if ($page === null) {
            return null;
        }

        $page = $plugin->cloudflareCopies->withNext($page, $view, $store, $test, (string) $label);
        $ready = new ReadyPage($page, $view->before);
        if ($decision->counted && $decision->version !== null) {
            $plugin->assignment->countNewVisitors();
            $plugin->tracking->recordImpression($test, $decision->version);
        }
        $ready->putIn($response);

        return $response;
    }

    /**
     * A browser asks for the page before anyone has opened it: it may have a copy, which counts nobody until it's
     * shown. (Cloudflare asks for the next copy with the request of whoever gets the old one, and drops that one if
     * the answer isn't a copy.)
     */
    private function copyAhead(Test $test, PageRequest $view, PageStore $store, Response $response): bool
    {
        $plugin = ABTestCraft::getInstance();
        if (!$plugin->cloudflareCopies->isAsked() || $plugin->visitorFilter->shouldExcludeRequest()) {
            return false;
        }
        $label = $plugin->cloudflareFirstCopies->versionJoined($test, $view->testId < 0);
        if ($label !== null) {
            $isCopy = $plugin->cloudflareFirstCopies->answer($response, $view, $store, $test, $label);
        } else {
            $label = $plugin->assignment->getVisitorVariant($test);
            $page = $this->pageOf($label, $test, $view, $store);
            $isCopy = $label !== null && $page !== null
                && $plugin->cloudflareCopies->answer($response, $view, $store, $test, $label, $page);
        }
        if ($isCopy) {
            $plugin->pageCache->excludeCurrentRequest();
        }

        return $isCopy;
    }

    /**
     * @param string|null $label The version the visitor gets
     * @return array<string, mixed>|null
     */
    private function pageOf(?string $label, Test $test, PageRequest $view, PageStore $store): ?array
    {
        $isFair = $label === Decision::UNCOUNTED
            || $store->isReadyInEach(self::versionsOf($test), $view->visitor, $view->now);

        return $label !== null && $isFair ? $store->pageFor($label, $view->visitor, $view->now) : null;
    }

    /** @return string[] The versions the test's visitors get. A page is only sent ready once it is in each of them. */
    public static function versionsOf(Test $test): array
    {
        return array_keys(self::sharesOf($test));
    }

    /** @return array<string, int> The same, with each one's share of the visitors */
    public static function sharesOf(Test $test): array
    {
        return array_filter(
            array_intersect_key($test->getTrafficShares(), array_flip($test->getActiveVersionKeys())),
        );
    }

    /** The page the ordinary way after all: Craft looks it up, as if prepare() had never found one */
    private function makeThePage(): BaseResponse
    {
        try {
            $this->startWatching();
        } catch (\Throwable $e) {
            FailOpen::log('Watching a page being made', $e);
        }
        /** @var WebApplication $app */
        $app = Craft::$app;
        $app->catchAll = null;
        // (Or Craft would go on as if our controller had asked for the page)
        $app->controller = null;
        $app->requestedAction = null;
        $app->requestedParams = null;

        return $app->handleRequest($app->getRequest(), true);
    }

    /**
     * What's known about the page this request is for, in these versions
     *
     * @param string[] $labels
     * @return array<string, KnownVersion|null>
     */
    public function versionsHere(array $labels): array
    {
        $versions = $this->store?->versions() ?? [];

        return array_combine($labels, array_map(static fn(string $label) => $versions[$label] ?? null, $labels));
    }

    /** Whether there's a ready page for this visitor, as far as can be told before it's decided what they get */
    private function hasPageFor(PageRequest $view, PageStore $store): bool
    {
        return $store->isReadyInEach($this->versionsSeen($store), $view->visitor, $view->now)
            || $store->isReadyInEach([Decision::UNCOUNTED], $view->visitor, $view->now)
            || ABTestCraft::getInstance()->cloudflareFirstCopies->hasPageFor($view, $store);
    }

    /** @return string[] The versions visitors of the test got here so far */
    private function versionsSeen(PageStore $store): array
    {
        return array_values(array_diff(array_keys($store->versions()), self::NO_VERSIONS));
    }

    private function isSpotCheck(): bool
    {
        return $this->spotCheckEvery > 0 && random_int(1, $this->spotCheckEvery) === 1;
    }

    /** Watch the page being made, unless all that's known here is left alone for now */
    private function startWatching(): void
    {
        $request = Craft::$app->getRequest();
        if ($this->view === null || $this->store === null || !$request instanceof Request) {
            return;
        }
        // (Whether the visitor is counted, isn't known yet: decided())
        $isWorthIt = fn(array $labels): bool => $this->store
            ->isWorthWatchingInEach($labels, $this->view->visitor, $this->view->now);
        if (!$isWorthIt($this->versionsSeen($this->store)) && !$isWorthIt([Decision::UNCOUNTED])) {
            self::stopListening();

            return;
        }
        $questions = Questions::$listener;
        if ($questions === null || !$questions->isAbout($request)) {
            $questions = Questions::listen($request);
        }
        $this->watch = new RenderWatch($this->view->before, $questions, $this->view->isHarmless('call'));
        // After everything else that waits for the end of the request: what counts views often does it there
        register_shutdown_function(fn() => register_shutdown_function(fn() => $this->finish()));
    }

    private function noteRefusal(string $name): void
    {
        $noted = $this->store?->versions()[self::ANY_VERSION] ?? null;
        if ($noted === null || $noted->noteRefused($name)) {
            $this->store?->change(
                self::ANY_VERSION,
                static fn(KnownVersion $known): bool => $known->noteRefused($name),
            );
        }
    }

    /** The request is over: learn from the page that was made */
    private function finish(): void
    {
        [$view, $store, $watch] = [$this->view, $this->store, $this->watch];
        if ($view === null || $store === null || $watch === null) {
            return;
        }
        $this->cancel();
        try {
            try {
                $this->learn($view, $store, $watch);
            } finally {
                $store->endTurn();
            }
        } catch (\Throwable $e) {
            FailOpen::log('Learning from a page', $e);
            // (Yii wrote its log before this)
            Craft::getLogger()->flush(true);
        }
    }

    private function learn(PageRequest $view, PageStore $store, RenderWatch $watch): void
    {
        $error = Craft::$app->getErrorHandler()->exception;
        $status = $error instanceof HttpException ? $error->statusCode : null;
        $isRefused = in_array($status, self::NO_PAGE, true);
        // (Any other error says nothing about the page)
        if (($error !== null && !$isRefused) || $this->version === false || $watch->isNotModified) {
            return;
        }
        $learner = new PageLearner($view, $store, $watch);
        if ($isRefused || $this->version === null || $this->test === null) {
            // (Its template can say so, too: there's no page 99 of a list. That's for those who ask for it.)
            $learner->refuseAll(isGone: $this->version === null && in_array($status, self::GONE, true));
        } else {
            $learner->learn($this->version, $this->test);
        }
        // (If something ruled it out on this site, it's gone)
        Craft::$app->getCache()->delete(self::FOUND_OBSTACLE);
    }

    /** What the visitor is about to get, before anything is written about them */
    private function expectedLabel(Decision $decision, Test $test): ?string
    {
        if ($decision->kind === Decision::EXCLUDED) {
            return Decision::UNCOUNTED;
        }
        if ($decision->kind === Decision::JOINING) {
            return $decision->version;
        }
        if ($decision->kind !== Decision::VISITOR || $decision->isFormAnswer || $decision->isFramePrefetch) {
            return null;
        }
        $plugin = ABTestCraft::getInstance();
        $mayJoin = $decision->mayJoin && !($decision->isCascaded() && $plugin->pageVisits->isGoalPage($test));
        $version = $plugin->assignment->expectedVersion($test, $mayJoin);

        return $version !== null && $test->isVersionActive($version) ? $version : Decision::UNCOUNTED;
    }
}
