<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;
use craft\base\Element;
use craft\elements\Entry;
use craft\events\TemplateEvent;
use craft\web\Application;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\TemplateResponseFormatter;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeFill;
use livehand\abtestcraft\edge\EdgeGrant;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\edge\EdgeRefusals;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\services\VisitorFilterService;
use putyourlightson\blitz\services\CacheRequestService;
use yii\base\Event;
use yii\web\NotFoundHttpException;

/** A single opportunity to replace Twig with a stored document, never a decision memo. */
final class VersionCache
{
    private static ?\WeakMap $attempts = null;
    private BlitzCopies $copies;
    private ?string $uri = null;
    private int $siteId = 0;
    private bool $approved = false;
    private bool $started = false;
    private bool $protected = false;
    private ?Decision $decision = null;
    private ?VersionKey $key = null;
    private ?string $generation = null;
    private ?string $template = null;
    private ?Entry $page = null;
    private ?Response $response = null;
    private array $protectedCacheControl = [];
    private ?string $reason = null;
    private ?string $rendered = null;
    private ?string $revision = null;
    private bool $reported = false;
    public bool $formatting = false;
    public ?string $hit = null;
    public ?EdgeFill $fill = null;
    private ?string $savedBody = null;

    public function __construct(private ABTestCraft $plugin, private object $blitz)
    {
        $this->copies = new BlitzCopies($blitz);
    }

    public function register(): void
    {
        Event::on(Application::class, Application::EVENT_INIT, [$this, 'reservePath'], null, false);
        Event::on(CacheRequestService::class, 'isCacheableRequest', [$this, 'onRequest']);
        Event::on(CacheRequestService::class, 'getCacheableSiteUri', [$this, 'onUri']);
        Event::on(CacheRequestService::class, 'beforeGetResponse', [$this, 'approvePlain']);
        $this->copies->register();
    }

    public function reservePath(): void
    {
        $request = Craft::$app->getRequest();
        if (
            !$request instanceof Request || (!VersionKey::reserved($request->getFullUri())
            && !VersionKey::reserved($request->getPathInfo())
            && !VersionKey::reserved((string)($_SERVER['REQUEST_URI'] ?? '')))
        ) {
            return;
        }
        $this->copies->denyPlain = true;
        $this->plugin->pageCache->excludeCurrentRequest();
        $generator = $this->plugin->pageCache->isCacheGeneratorRequest();
        if (!$generator) {
            $response = Craft::$app->getResponse();
            $response->format = Response::FORMAT_RAW;
            $response->data = '';
            $response->setStatusCode(404);
            Craft::$app->end(0, $response);
            return;
        }
        // The outer generator action must see the inner route fail so Blitz deletes its stale copy.
        Craft::$app->on(Application::EVENT_BEFORE_ACTION, static function ($event) {
            if ($event->action->getUniqueId() === 'blitz/generator/generate') {
                return;
            }
            Craft::$app->getResponse()->setStatusCode(404);
            throw new NotFoundHttpException();
        });
        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, static function (Event $event) {
            $response = $event->sender;
            $response->setStatusCode(404);
            $response->content = '';
            $response->headers->remove('Content-Length');
            VersionGuard::makePrivate($response);
        });
    }

    public function onRequest(Event $event): void
    {
        if ($this->copies->denyPlain) {
            $event->isValid = false;
            return;
        }
        // A fill can outlive the running test. Even a rejected render must never become
        // a plain Blitz copy, especially when that page should now show a winner.
        if ($this->fill) {
            $this->copies->denyPlain = true;
        }
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return;
        }
        try {
            if (
                PageCacheService::isPreviewLinkRequest()
                || $request->getQueryParam(VisitorFilterService::PREVIEW_PARAM) !== null
            ) {
                $event->isValid = false;
            }
            if (!$request->getIsSiteRequest() || $request->getIsActionRequest()) {
                return;
            }
            $id = (int) Craft::$app->getSites()->getCurrentSite()->id;
            if (!PageCacheService::isTestedPageUri($id, $request->getPathInfo())) {
                if ($this->fill) {
                    $event->isValid = false;
                }
                return;
            }
            $this->copies->denyPlain = true;
            $this->siteId = $id;
            $response = Craft::$app->getResponse();
            if (!$response instanceof Response) {
                $event->isValid = false;
                return;
            }
            $this->response = $response;
            $this->response->on(Response::EVENT_BEFORE_SEND, [$this, 'beforeSend']);
            Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, [$this, 'report']);
            $this->reason = VersionGuard::bypass($request);
            if ($this->reason || !$event->isValid || $this->plugin->pageCache->isCacheGeneratorRequest()) {
                $event->isValid = false;
                $this->reason ??= 'request';
            }
        } catch (\Throwable $e) {
            $event->isValid = false;
            $this->cancel('request');
            FailOpen::log('Checking the version cache request', $e);
        }
    }

    public function onUri(Event $event): void
    {
        if (!$this->response || $this->reason) {
            return;
        }
        $uri = $event->siteUri;
        if (
            $this->uri !== null || (int)$uri->siteId !== $this->siteId
            || explode('?', $uri->uri, 2)[0] !== Craft::$app->getRequest()->getPathInfo()
        ) {
            $this->cancel('uri-policy');
            return;
        }
        $this->uri = $uri->uri;
        $this->revision = FailOpen::run('Reading version cache state', function () {
            return VersionInvalidation::configurationIsCurrent($this->plugin) ? Generations::revision() : null;
        });
        if ($this->revision === null) {
            $this->cancel('storage');
        }
    }

    public function approvePlain(Event $event): void
    {
        // Reaching this point proves Blitz accepted both the request and its original, unkeyed URI.
        if ($this->uri !== null && !$this->started && $event->siteUri->uri === $this->uri) {
            $this->approved = $event->isValid && (int)$event->siteUri->siteId === $this->siteId
                && $this->blitz->generateCache->options->cachingEnabled;
        }
    }

    private function retainNoStore(Response $response): void
    {
        $startup = $this->blitz->settings->defaultCacheControlHeader ?? '';
        if (VersionGuard::hasNoStore($response, $startup)) {
            // The ordinary render replaces the startup header, even when a session prevented storage.
            $response->on(Response::EVENT_AFTER_PREPARE, static function (Event $event) {
                $event->sender->getHeaders()->set('Cache-Control', 'private, no-cache, no-store');
            });
        }
    }

    public function beforeSend(Event $event): void
    {
        $response = $event->sender;
        if ($response === $this->response) {
            $this->retainNoStore($response);
        }
        $format = TemplateResponseFormatter::FORMAT;
        if (
            !$this->approved || $this->reason || $this->started || $response !== $this->response
            || $response->format !== $format
            || ($response->formatters[$format] ?? null) !== TemplateResponseFormatter::class
        ) {
            $this->cancel('uri-policy');
            return;
        }
        // A null argument to refusal() is reserved for checks after protection.
        $reason = VersionGuard::refusal($response, $this->blitz->settings->defaultCacheControlHeader ?? '');
        if ($reason !== null) {
            $this->cancel($reason);
            return;
        }
        $response->formatters[$format] = new VersionFormatter($this, new TemplateResponseFormatter());
    }

    public function begin(TemplateEvent $event, Entry $page): void
    {
        if (!$this->response) {
            return;
        }
        if ($this->reason) {
            // A session or URI refusal skips protect(). A page listener may have added no-store since beforeSend.
            $this->retainNoStore($this->response);
            return;
        }
        $behavior = $this->response->getBehavior(TemplateResponseBehavior::NAME);
        $path = explode('?', (string)$this->uri, 2)[0];
        if (
            !$this->formatting || $this->started || !$event->isValid || !$behavior instanceof TemplateResponseBehavior
            || $event->template !== $behavior->template || $event->templateMode !== View::TEMPLATE_MODE_SITE
            || ($event->variables['entry'] ?? null) !== $page || (int)$page->siteId !== $this->siteId
            || $page->uri !== ($path === '' ? Element::HOMEPAGE_URI : $path) || !$page->getIsCanonical()
            || $this->plugin->routing::class !== RoutingService::class
            || $this->plugin->pageCache::class !== PageCacheService::class
            || $this->plugin->visitorFilter::class !== VisitorFilterService::class
        ) {
            $this->cancel('route');
            return;
        }
        $this->started = true;
        $this->page = $page;
        self::$attempts ??= new \WeakMap();
        self::$attempts[$event] = $this;
    }

    public static function current(TemplateEvent $event, RoutingService $router): ?self
    {
        $attempt = self::$attempts[$event] ?? null;
        return $attempt && $attempt->plugin->routing === $router ? $attempt : null;
    }

    public function protect(Decision $decision): bool
    {
        if ($this->reason || !in_array($decision->kind, [Decision::VISITOR, Decision::EXCLUDED], true)) {
            return false;
        }
        try {
            $this->generation = Generations::read((int)$decision->test->id);
            if (
                !$this->generation || !$this->response || !$this->copies->denyPlain
                || !$this->revision || $this->revision !== Generations::revision()
            ) {
                return false;
            }
            // Class-level before-send and page listeners can run after our response instance's check.
            // Read their additions before replacing Blitz's default, even when a copy is already warm.
            $startup = $this->blitz->settings->defaultCacheControlHeader ?? '';
            if (VersionGuard::hasNoStore($this->response, $startup)) {
                $this->cancel('no-store');
            } else {
                if (VersionGuard::hasSitePrivate($this->response, [$startup])) {
                    $this->cancel('private');
                }
                $this->response->headers->set('Cache-Control', 'private, no-cache');
            }
            VersionGuard::makePrivate($this->response);
            $this->protectedCacheControl = $this->response->headers->get('Cache-Control', [], false);
            Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = false;
            $enforce = function (Event $event) {
                if ($event->sender instanceof Response) {
                    // A late page listener or an instance after-prepare listener may have changed the policy.
                    if (
                        $this->rendered !== null && $event->sender === $this->response
                        && VersionGuard::hasSitePrivate($event->sender, $this->protectedCacheControl)
                    ) {
                        $this->cancel(VersionGuard::refusal($event->sender) ?? 'private');
                    }
                    VersionGuard::makePrivate($event->sender);
                }
            };
            Event::on(Response::class, Response::EVENT_AFTER_PREPARE, $enforce, null, false);
            Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $enforce);
            $this->protected = true;
            return true;
        } catch (\Throwable) {
            $this->cancel('storage');
            return false;
        }
    }

    public function fillDecision(Decision $decision): Decision
    {
        if ($this->fill && $this->protected && $this->generation && $this->uri !== null) {
            $choice = $decision->with([
                'kind' => Decision::IN_TEST, 'version' => $this->fill->label, 'counted' => false,
            ]);
            $key = VersionKey::forEdgeCopy($choice, $this->siteId, $this->uri, $this->generation);
            $site = EdgeProtocol::site();
            if (
                $key && $site && $this->page && basename($key->uri) === $this->fill->segment
                && EdgeMap::path($site, (string)$this->page->uri) === $this->fill->page
                && !str_contains($key->uri, '?')
                && !EdgeRefusals::contains($this->siteId, $this->fill->page, $key->testId, $this->generation)
            ) {
                $this->decision = $choice;
                return $choice;
            }
        }
        $this->cancel('key');
        return new Decision(Decision::NONE);
    }

    /**
     * A fill renders only the copy it asked for. Once it's declined, Craft skips the template: the empty page is
     * refused, and a render nobody sees can't leave anything in the site's own caches or cost a full render (R39).
     */
    public function skipDeclinedFill(TemplateEvent $event): void
    {
        if ($this->fill && ($this->reason !== null || $this->key === null)) {
            $event->isValid = false;
        }
    }

    public function acceptFill(Response $response): bool
    {
        try {
            if (
                !$this->fill || !$this->key || $this->response !== $response || !$this->generation
                || $this->revision !== Generations::revision()
                || $this->generation !== Generations::read($this->key->testId)
            ) {
                return false;
            }
            $reason = EdgeFill::refusal($response) ?? $this->reason;
            if ($reason !== null) {
                if (
                    $this->fill->rendered && Craft::$app->getErrorHandler()->exception === null
                    && !in_array($this->reason, ['render', 'storage', 'changed'], true)
                ) {
                    EdgeRefusals::remember(
                        $this->siteId,
                        $this->fill->page,
                        $this->key->testId,
                        $this->generation,
                        $reason
                    );
                }
                return false;
            }
            return $response->content !== '' && $response->content === ($this->hit ?? $this->savedBody)
                && $this->fill->seal($response, $this->plugin);
        } catch (\Throwable) {
            return false;
        }
    }

    public function observe(Decision $decision): void
    {
        $this->decision = $decision;
    }

    private function matches(TemplateEvent $event): bool
    {
        $router = $this->plugin->routing;
        $decision = $this->decision;
        if (
            !$decision || !$decision->test || !$this->page || !$this->key || $router->isEditorPreview()
            || $this->page !== Craft::$app->getUrlManager()->getMatchedElement()
            || $this->response !== Craft::$app->getResponse() || $this->template !== $event->template
            || $router->getCascadeInfo() !== $decision->cascade
        ) {
            return false;
        }
        $entry = $event->variables['entry'] ?? null;
        if ($this->key->label === 'control-u') {
            return !$router->hasActiveTest() && $entry === $this->page;
        }
        if ($router->getActiveTest() !== $decision->test || $router->getActiveVariant() !== $decision->version) {
            return false;
        }
        if ($decision->version === 'control') {
            return $entry === $this->page;
        }
        $shown = $decision->isCascaded() ? $router->getVariantParent() : $entry;
        $variant = $decision->test->getVariant((string)$decision->version);
        return $shown instanceof Entry && $variant && (int)$shown->siteId === $this->siteId
            && ($decision->isCascaded() ? $entry === $this->page : $router->getControlEntry() === $this->page)
            && ($variant->draftId ? $shown->draftId === $variant->draftId : $shown->id === $variant->entryId);
    }

    public function lookup(TemplateEvent $event): void
    {
        if (self::$attempts !== null) {
            unset(self::$attempts[$event]);
        }
        if (!$this->protected || $this->reason || !$this->decision || !$this->generation || $this->uri === null) {
            return;
        }
        try {
            $this->template = $event->template;
            $this->key = $this->fill
                ? VersionKey::forEdgeCopy($this->decision, $this->siteId, $this->uri, $this->generation)
                : VersionKey::fromDecision($this->decision, $this->siteId, $this->uri, $this->generation);
            if (
                !$event->isValid || !$this->key || !$this->matches($event) || VersionGuard::refusal($this->response)
                || !$this->blitz->generateCache->options->cachingEnabled
                || !$this->blitz->cacheRequest->getIsCacheableSiteUri($this->key->model())
                || !$this->blitz->cacheStorage->getFilePaths($this->key->model())
            ) {
                $this->cancel('uri-policy');
                return;
            }
            $body = $this->copies->read($this->key);
            // A Blitz listener can make even a miss ineligible before Twig starts.
            if ($body === null && !$this->fill) {
                return;
            }
            if (!$this->stillCurrent($event) || !$this->allowsCopy()) {
                if ($this->fill) {
                    $this->cancel('changed');
                }
                return;
            }
            if ($body !== null) {
                $this->hit = $body;
                $event->isValid = false;
                $event->handled = true;
            }
        } catch (\Throwable $e) {
            $this->cancel('storage');
            FailOpen::log('Looking up a version copy', $e);
        }
    }

    /** Blitz listeners may change the visitor response while working with a separate copy. */
    private function allowsCopy(): bool
    {
        $reason = VersionGuard::refusal($this->response);
        if ($reason !== null || VersionGuard::hasSitePrivate($this->response, $this->protectedCacheControl)) {
            $this->cancel($reason ?? 'private');
        }
        return $this->reason === null;
    }

    /** Blitz callbacks can render another page or invalidate the test during the read. */
    private function stillCurrent(TemplateEvent $event): bool
    {
        return !$this->reason && $this->key && $this->matches($event)
            && $this->generation === Generations::read($this->key->testId);
    }

    public function settle(Response $response): void
    {
        VersionGuard::makePrivate($response);
        if (VersionGuard::refusal($response)) {
            $this->failed();
        } elseif ($this->decision?->counted) {
            FailOpen::run('Counting a cached view', fn() => $this->plugin->routing->countView());
        }
    }

    public function rendered(TemplateEvent $event): void
    {
        if (!$this->key || $this->reason || $this->hit !== null) {
            return;
        }
        if (!$this->formatting || $this->rendered !== null || !$this->matches($event)) {
            $this->cancel('render');
            return;
        }
        if ($this->fill) {
            $this->fill->rendered = true;
        }
        if (VersionGuard::hasSitePrivate($this->response, $this->protectedCacheControl)) {
            // Check the template's headers before the after-prepare handlers make the response private again.
            $this->cancel('private');
        } elseif (VersionGuard::hasNonce($event->output)) {
            $this->cancel('nonce');
        } else {
            $this->rendered = $event->output;
            // Yii runs the parent response handlers after Craft's. Save after both sets of site listeners,
            // then report the actual result. A hit or an earlier refusal keeps the original report handler.
            Event::off(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, [$this, 'report']);
            Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, [$this, 'afterPrepare']);
            if ($this->fill?->accept) {
                // A cold fill's body is known only once it's saved. Check the fill after the save.
                Event::off(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $this->fill->accept);
                Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $this->fill->accept);
            }
            Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, [$this, 'report']);
        }
    }

    public function afterPrepare(Event $event): void
    {
        if (
            !$this->rendered || !$this->key || !$this->response || $event->sender !== $this->response
            || $this->reason || $this->hit !== null
        ) {
            return;
        }
        $output = $this->rendered;
        $this->rendered = null;
        try {
            if ($this->response->content !== $output || $this->generation !== Generations::read($this->key->testId)) {
                $this->cancel('changed');
            } elseif ($this->fill && !EdgeFill::clean($this->response)) {
                $this->cancel('response');
            } elseif (
                $this->allowsCopy() && !$this->copies->save($this->key, $this->response, $this->allowsCopy(...))
            ) {
                $this->cancel(VersionGuard::refusal($this->response) ?? 'storage');
            } elseif ($this->fill && $this->reason === null) {
                $this->savedBody = $output;
            }
        } catch (\Throwable $e) {
            $this->cancel('storage');
            FailOpen::log('Saving a version copy', $e);
        } finally {
            // A Blitz save listener can add a native no-store after the last response listener ran.
            VersionGuard::makePrivate($this->response);
        }
    }

    public function failed(): void
    {
        $this->cancel('render');
        if ($this->protected) {
            $this->plugin->routing->leaveViewUncounted();
        }
    }

    public function cancel(string $reason): void
    {
        $this->reason ??= $reason;
    }

    public function report(Event $event): void
    {
        if ($this->reported || !$this->response || $this->response !== $event->sender) {
            return;
        }
        $this->reported = true;
        $reason = $this->reason ?? VersionGuard::refusal($this->response);
        if (!$this->key || !$this->protected) {
            $reason ??= 'decision';
        }
        $result = $reason ? 'bypass' : ($this->hit !== null ? 'hit' : 'miss');
        $reason ??= $result === 'hit' ? 'stored' : 'cold';
        VersionDiagnostics::record($this->response, $this->siteId, $result, $reason);
        if (
            !$this->fill && $this->decision && $result !== 'bypass' && $this->plugin->getSettings()->edgeMode
        ) {
            FailOpen::run('Issuing version grant', function () {
                if ($this->revision === Generations::revision()) {
                    EdgeGrant::settle($this->plugin, $this->decision, $this->response);
                }
            });
        }
    }
}
