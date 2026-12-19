<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use craft\web\Response;
use craft\web\TemplateResponseFormatter;
use livehand\abtestcraft\helpers\LockWait;
use yii\web\ResponseFormatterInterface;

/** One real template render. Craft assigns '' after a cancelled before-page event. */
final class VersionFormatter implements ResponseFormatterInterface
{
    public function __construct(private VersionCache $cache, private TemplateResponseFormatter $original)
    {
    }

    public function format($response): void
    {
        $response->formatters[TemplateResponseFormatter::FORMAT] = $this->original;
        $this->cache->formatting = true;
        try {
            $this->original->format($response);
            if ($response instanceof Response && $this->cache->hit !== null) {
                $response->content = $this->cache->hit;
                $response->headers->remove('Content-Length');
                $response->headers->set('Content-Type', 'text/html; charset=' . $response->charset);
                LockWait::bounded(fn() => $this->cache->settle($response));
            }
        } catch (\Throwable $e) {
            $this->cache->failed();
            throw $e;
        } finally {
            $this->cache->formatting = false;
        }
    }
}
