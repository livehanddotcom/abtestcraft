<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use craft\web\Response;
use putyourlightson\blitz\services\CacheRequestService;
use putyourlightson\blitz\services\GenerateCacheService;
use yii\base\Event;

/** Only the scoped lookup may see a version. Never let Blitz prepare the visitor's response. */
final class BlitzCopies
{
    public bool $denyPlain = false;
    private ?VersionKey $reading = null;
    private ?Response $temporary = null;
    private bool $found = false;
    private ?VersionKey $writing = null;
    private ?string $output = null;
    private ?\Closure $allowsCopy = null;
    private bool $prepared = false;
    private bool $stored = false;

    public function __construct(private object $blitz)
    {
    }

    public function register(): void
    {
        Event::on(CacheRequestService::class, 'beforeGetResponse', [$this, 'beforeGet']);
        Event::on(CacheRequestService::class, 'afterGetResponse', [$this, 'afterGet']);
        Event::on(CacheRequestService::class, 'beforeSaveAndPrepareResponse', [$this, 'beforeSave']);
        Event::on(GenerateCacheService::class, 'beforeSaveCache', [$this, 'beforeSave']);
        Event::on(GenerateCacheService::class, 'afterSaveCache', [$this, 'afterSave']);
    }

    public function beforeGet(Event $event): void
    {
        if (
            $this->reading && $this->reading->matches($event->siteUri) && !$this->temporary
            && $event->sender === $this->blitz->cacheRequest && $event->isValid
        ) {
            $event->response = $this->temporary = new Response();
            $event->handled = true;
        } elseif ($this->denyPlain || VersionKey::reserved($event->siteUri->uri)) {
            $event->isValid = false;
            $event->handled = true;
        }
    }

    public function afterGet(Event $event): void
    {
        if ($this->reading && $this->reading->matches($event->siteUri) && $this->temporary === $event->response) {
            $this->found = $event->isValid;
            VersionGuard::makePrivate($event->response);
        }
    }

    public function beforeSave(Event $event): void
    {
        if (
            $this->writing && $this->writing->matches($event->siteUri) && $event->isValid
            && $this->allowsCopy && ($this->allowsCopy)()
            && $this->temporary && VersionGuard::refusal($this->temporary, '') === null
        ) {
            if (
                $event->sender === $this->blitz->cacheRequest && !$this->prepared
                && $event->response === $this->temporary && $event->response->content === $this->output
            ) {
                $this->prepared = true;
                $event->handled = true;
                return;
            }
            if (
                $event->sender === $this->blitz->generateCache && $this->prepared
                && $event->output === $this->output && !VersionGuard::hasNonce($event->output)
            ) {
                $this->prepared = false;
                $event->allowEncoding = false;
                $event->handled = true;
                return;
            }
        }
        if ($this->denyPlain || VersionKey::reserved($event->siteUri->uri)) {
            $event->isValid = false;
            $event->handled = true;
        }
    }

    public function afterSave(Event $event): void
    {
        if ($this->writing?->matches($event->siteUri) && $event->output === $this->output) {
            $this->stored = true;
        }
    }

    public function save(VersionKey $key, Response $response, \Closure $allowsCopy): bool
    {
        $service = $this->blitz->cacheRequest;
        $options = $this->blitz->generateCache->options;
        if (
            !$response->content || !$options->cachingEnabled || !$service->getIsCacheableResponse($response)
            || !$service->getIsCacheableSiteUri($key->model()) || VersionGuard::refusal($response)
            || $response->headers->has('Content-Encoding')
            || !str_starts_with(strtolower((string)$response->headers->get('Content-Type')), 'text/html')
        ) {
            return false;
        }
        $this->writing = $key;
        $this->allowsCopy = $allowsCopy;
        $this->temporary = new Response();
        $this->temporary->content = $this->output = $response->content;
        $this->temporary->headers->set('Content-Type', 'text/html');
        $previous = [$options->tags, $options->paginate, $options->outputComments];
        try {
            $options->addTags([VersionKey::tag($key->testId), 'abtc-versions']);
            // A site can add vetoes while rendering. Run the exact-key checks after those, never undo them.
            $guards = [
                CacheRequestService::class => 'beforeSaveAndPrepareResponse',
                GenerateCacheService::class => 'beforeSaveCache',
            ];
            foreach ($guards as $class => $name) {
                Event::off($class, $name, [$this, 'beforeSave']);
                Event::on($class, $name, [$this, 'beforeSave']);
            }
            $options->paginate = null;
            $options->outputComments = false;
            $service->saveAndPrepareResponse($this->temporary, $key->model());
            return $this->stored;
        } finally {
            [$options->tags, $options->paginate, $options->outputComments] = $previous;
            $this->temporary = null;
            $this->output = null;
            $this->writing = null;
            $this->allowsCopy = null;
            $this->prepared = $this->stored = false;
        }
    }

    public function read(VersionKey $key): ?string
    {
        $options = $this->blitz->generateCache->options;
        $comments = $options->outputComments;
        $options->outputComments = false;
        $this->reading = $key;
        try {
            Event::off(CacheRequestService::class, 'beforeGetResponse', [$this, 'beforeGet']);
            Event::on(CacheRequestService::class, 'beforeGetResponse', [$this, 'beforeGet']);
            $response = $this->blitz->cacheRequest->getCachedResponse($key->model());
            if (
                !$this->found || !$response || $this->temporary !== $response
                || $response->headers->has('Content-Encoding') || VersionGuard::refusal($response)
            ) {
                return null;
            }
            return $response->content ?: null;
        } finally {
            $this->reading = null;
            $this->temporary = null;
            $this->found = false;
            $options->outputComments = $comments;
        }
    }
}
