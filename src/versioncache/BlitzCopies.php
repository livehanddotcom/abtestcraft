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

    public function __construct(private object $blitz)
    {
    }

    public function register(): void
    {
        Event::on(CacheRequestService::class, 'beforeGetResponse', [$this, 'beforeGet']);
        Event::on(CacheRequestService::class, 'afterGetResponse', [$this, 'afterGet']);
        Event::on(CacheRequestService::class, 'beforeSaveAndPrepareResponse', [$this, 'beforeSave']);
        Event::on(GenerateCacheService::class, 'beforeSaveCache', [$this, 'beforeSave']);
    }

    public function beforeGet(Event $event): void
    {
        if ($this->reading && $this->reading->matches($event->siteUri) && !$this->temporary && $event->isValid) {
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
        if ($this->denyPlain || VersionKey::reserved($event->siteUri->uri)) {
            $event->isValid = false;
            $event->handled = true;
        }
    }

    public function read(VersionKey $key): ?string
    {
        $options = $this->blitz->generateCache->options;
        $comments = $options->outputComments;
        $options->outputComments = false;
        $this->reading = $key;
        try {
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
