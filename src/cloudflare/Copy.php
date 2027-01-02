<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\web\Response;
use livehand\abtestcraft\helpers\LastHandler;
use livehand\abtestcraft\readypages\ReadyPage;
use livehand\abtestcraft\readypages\ResponseHeaders;

/**
 * A ready page as an answer that Cloudflare keeps for everyone in the visitor's version. It's only the page: nobody is
 * counted and no cookie is set. Its script reports the view (Copies::reported()).
 */
final class Copy
{
    /**
     * How long Cloudflare has it, in seconds. In the first minute it's handed out as it is. For ten more, one visitor
     * gets it at once while Cloudflare asks the server for the current one.
     */
    private const FRESH = 60;
    private const RENEWED = 600;
    public const LASTS = self::FRESH + self::RENEWED;

    /** Where ReadyPage and finish() say what a page is */
    private const SAYS = 'X-ABTestCraft-Page';

    /**
     * @param array<string, mixed> $page As PageLearner gave it to PageStore, with its Mark
     * @param ResponseHeaders $before What the response said before anything was done for the page
     * @param int $left How long the page is right, in seconds
     */
    public function __construct(
        private readonly array $page,
        private readonly ResponseHeaders $before,
        private readonly int $left,
    ) {
    }

    public function putIn(Response $response): void
    {
        (new ReadyPage($this->page, $this->before))->putIn($response);
        // (After what ReadyPage does last)
        $response->on(Response::EVENT_AFTER_PREPARE, fn() => LastHandler::add(
            $response,
            'Giving Cloudflare a page',
            fn() => $this->finish($response),
        ));
    }

    /** If the site did something to it for this visitor, it stays theirs. (Its script reports the view all the same.) */
    private function finish(Response $response): void
    {
        if ($this->isUntouched($response)) {
            $fresh = min(self::FRESH, $this->left);
            $renewed = min(self::RENEWED, $this->left - $fresh);
            // (Left to itself, Cloudflare goes on with an old one for as long as the server answers with errors)
            Caching::allow($response, "public, max-age=$fresh, stale-while-revalidate=$renewed, stale-if-error=0");
        }
        if (Craft::$app->getConfig()->getGeneral()->sendPoweredByHeader) {
            $response->getHeaders()->set(self::SAYS, 'copy');
        }
    }

    private function isUntouched(Response $response): bool
    {
        $says = ResponseHeaders::now();
        $cookies = array_filter($says->cookies, static fn(string $name) => !str_starts_with($name, '_abtestcraft_'));
        // (Whatever compresses the page adds a Vary)
        $ours = array_flip([strtolower(self::SAYS), 'vary']);

        // (What was printed goes out in front of the page)
        return !headers_sent() && trim((string) ob_get_contents()) === ''
            && $response->getStatusCode() === 200 && $response->stream === null && $cookies === []
            && $says->uncompressed((string) $response->content) === $this->page['html']
            && str_starts_with(strtolower($says->get('content-type')), 'text/html')
            && array_diff_key($says->ofPage($this->before), $ours) === array_diff_key($this->page['headers'], $ours);
    }
}
