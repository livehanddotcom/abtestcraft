<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;
use craft\base\Element;
use craft\elements\Entry;
use craft\events\TemplateEvent;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\TemplateResponseFormatter;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\services\VisitorFilterService;
use putyourlightson\blitz\services\CacheRequestService;
use yii\base\Event;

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
    private ?string $reason = null;
    public bool $formatting = false;
    public ?string $hit = null;

    public function __construct(private ABTestCraft $plugin, private object $blitz)
    {
        $this->copies = new BlitzCopies($blitz);
    }

    public function register(): void
    {
        Event::on(CacheRequestService::class, 'isCacheableRequest', [$this, 'onRequest']);
        Event::on(CacheRequestService::class, 'getCacheableSiteUri', [$this, 'onUri']);
        Event::on(CacheRequestService::class, 'beforeGetResponse', [$this, 'approvePlain']);
        $this->copies->register();
    }

    public function onRequest(Event $event): void
    {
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
    }

    public function approvePlain(Event $event): void
    {
        // Reaching this point proves Blitz accepted both the request and its original, unkeyed URI.
        if ($this->uri !== null && !$this->started && $event->siteUri->uri === $this->uri) {
            $this->approved = $event->isValid && (int)$event->siteUri->siteId === $this->siteId
                && $this->blitz->generateCache->options->cachingEnabled;
        }
    }

    public function beforeSend(Event $event): void
    {
        $response = $event->sender;
        $format = TemplateResponseFormatter::FORMAT;
        if (
            !$this->approved || $this->reason || $this->started || $response !== $this->response
            || $response->format !== $format
            || ($response->formatters[$format] ?? null) !== TemplateResponseFormatter::class
            || VersionGuard::refusal($response, $this->blitz->settings->defaultCacheControlHeader)
        ) {
            $this->cancel('uri-policy');
            return;
        }
        $response->formatters[$format] = new VersionFormatter($this, new TemplateResponseFormatter());
    }

    public function begin(TemplateEvent $event, Entry $page): void
    {
        if (!$this->response || $this->reason) {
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
            if (!$this->generation || !$this->response || !$this->copies->denyPlain) {
                return false;
            }
            // Replace Blitz's startup default, just as excludeCurrentRequest() does on a render.
            $this->response->headers->set('Cache-Control', 'private, no-cache');
            VersionGuard::makePrivate($this->response);
            Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = false;
            $enforce = static function (Event $event) {
                if ($event->sender instanceof Response) {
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
            $this->key = VersionKey::fromDecision($this->decision, $this->siteId, $this->uri, $this->generation);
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
            if ($body !== null && $this->generation === Generations::read($this->key->testId)) {
                $this->hit = $body;
                $event->isValid = false;
                $event->handled = true;
            }
        } catch (\Throwable $e) {
            $this->cancel('storage');
            FailOpen::log('Looking up a version copy', $e);
        }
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
}
