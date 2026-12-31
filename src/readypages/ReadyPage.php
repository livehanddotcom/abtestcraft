<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\queue\Queue;
use craft\web\Response;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\LastHandler;
use livehand\abtestcraft\readypages\own\ScriptNonce;
use yii\web\ResponseFormatterInterface;

/**
 * A stored page on its way to a visitor, with what's their own put in. It's there as late as one made the ordinary way
 * is: once the response is made ready.
 *
 * What the site's code does to every response (Response::EVENT_AFTER_PREPARE), it does to this one too. If it changed
 * this page when that was made, that's in it already, and what it takes may not be there now (RenderWatch): then the
 * page goes out as it was stored, whatever is done to it here.
 */
final class ReadyPage implements ResponseFormatterInterface
{
    /**
     * Neither Craft's for a page whose template is still to be rendered, nor Yii's for HTML, which no page of Craft's
     * has: the site's code can look for either
     */
    private const FORMAT = 'abtestcraft';

    /** Where a stored page has room for the plugin's own (Mark, JoinScript) */
    private const PLACES = ['mark' => true, 'join' => true];

    /** In the script Craft adds to have the browser run its queue */
    private const RUNS_QUEUE = '~queue(?:/|%2F|\\\\/)run\b~i';

    private readonly ScriptNonce $nonces;
    private readonly string $html;

    /**
     * @param array<string, mixed> $page As PageLearner gave it to PageStore
     * @param ResponseHeaders $before What the response said before anything was done for the page
     */
    public function __construct(private readonly array $page, private readonly ResponseHeaders $before)
    {
        $this->nonces = new ScriptNonce($before->policies());
        $this->html = (new OwnValues($this->nonces))->putIn($page['html'], $page['values']);
    }

    /**
     * A stored page with something more in its HTML. The places further on in it move along: what a visitor's own page
     * has there, as a form's token, would end up in the middle of a word otherwise.
     *
     * @param array<string, mixed> $page As PageLearner gave it to PageStore, or no more than its HTML (`html`)
     * @return array<string, mixed>
     */
    public static function withMore(array $page, int $at, string $more): array
    {
        $moved = static fn(int $place): int => $place < $at ? $place : $place + strlen($more);
        $page['html'] = substr_replace($page['html'], $more, $at, 0);
        $page['values'] = array_map(static fn(array $value) => [$moved($value[0])] + $value, $page['values'] ?? []);

        return array_map($moved, array_filter(array_intersect_key($page, self::PLACES), 'is_int')) + $page;
    }

    public function putIn(Response $response): void
    {
        $response->formatters[self::FORMAT] = $this;
        $response->format = self::FORMAT;
        // When a page made the ordinary way has its headers too: what a site adds once a response is ready, comes after
        $response->on(Response::EVENT_AFTER_PREPARE, function () use ($response): void {
            // (The visitor is counted, and their page is there)
            try {
                $this->putHeaders($response);
            } catch (\Throwable $e) {
                FailOpen::log('Sending a ready page', $e);
            }
            if ($this->page['isChanged']) {
                LastHandler::add($response, 'Sending a ready page', fn() => $this->putBack($response));
            }
        }, null, false);
    }

    /** @param Response $response */
    public function format($response): void
    {
        $response->content = $this->html;
        $response->getHeaders()->setDefault('content-type', "text/html; charset=$response->charset");
    }

    private function putHeaders(Response $response): void
    {
        foreach ($this->page['headers'] as $name => $lines) {
            self::removeHeader($response, $name);
            foreach ($lines as $line) {
                $response->getHeaders()->add($name, $this->nonces->inPolicy($line));
            }
        }
        $config = Craft::$app->getConfig()->getGeneral();
        if ($config->sendPoweredByHeader) {
            $response->getHeaders()->set('X-ABTestCraft-Page', 'ready');
        }
        if ($config->sendContentLengthHeader) {
            $response->getHeaders()->setDefault('content-length', (string) strlen((string) $response->content));
        }
    }

    private function putBack(Response $response): void
    {
        // (The browser has the page already, or the site's code sends this visitor away)
        if ($response->getStatusCode() !== 200 || $response->stream !== null) {
            return;
        }
        $says = ResponseHeaders::now();
        $changed = (string) $says->uncompressed((string) $response->content);
        $response->content = $this->html;
        foreach (array_keys(array_diff_key($says->ofPage($this->before), $this->page['headers'])) as $name) {
            self::removeHeader($response, $name);
        }
        $this->putHeaders($response);

        // A job was queued in this very request
        $queue = Craft::$app->getQueue();
        $isToRunIt = preg_match(self::RUNS_QUEUE, $changed) === 1 && preg_match(self::RUNS_QUEUE, $this->html) !== 1;
        if ($isToRunIt && $queue instanceof Queue) {
            $queue->handleResponse();
        }
        if ($says->get('content-encoding') === 'gzip') {
            $response->content = (string) gzencode((string) $response->content);
        } else {
            self::removeHeader($response, 'content-encoding');
        }
        if ($response->getHeaders()->has('content-length')) {
            $response->getHeaders()->set('content-length', (string) strlen((string) $response->content));
        }
    }

    private static function removeHeader(Response $response, string $name): void
    {
        if (!headers_sent()) {
            header_remove($name);
        }
        $response->getHeaders()->remove($name);
    }
}
