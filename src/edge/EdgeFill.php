<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\versioncache\VersionCache;
use livehand\abtestcraft\versioncache\VersionGuard;
use yii\base\Event;

/** Request-local transport. A missing or aborted render must never become a successful fill. */
final class EdgeFill
{
    private const MARKER = ' data-abtc-edge="1"';

    /** The response check. VersionCache moves it after a cold save, which it schedules during the render. */
    public ?\Closure $accept = null;
    public bool $rendered = false;

    public function __construct(
        public readonly string $page,
        public readonly string $segment,
        public readonly string $label,
    ) {
    }

    public static function capture(Request $request, ?VersionCache $cache): void
    {
        $wire = $_SERVER['REQUEST_URI'] ?? '';
        if (!isset($_GET['__abtc'])) {
            return;
        }
        $pattern = '~^(/[a-zA-Z0-9_./-]*)\?__abtc=(__abtestcraft-[1-9]\d*-(control|variant[23]?)'
            . '-[a-f0-9]{12}-g[a-f0-9]{32}-[a-f0-9]{1,16})$~D';
        if (
            !$cache || !preg_match($pattern, $wire, $match) || $request->getIsActionRequest()
            || !EdgePolicy::effective(ABTestCraft::getInstance())
            || !EdgeProtocol::verify($request, 'copy', $wire, $match[1])
            || $request->getQueryParamsWithoutPath() !== ['__abtc' => $match[2]]
            || !self::stillTested($request)
        ) {
            /** @var Response $response */
            $response = Craft::$app->getResponse();
            self::reject($response);
            Craft::$app->end();
            return;
        }

        $params = $request->getQueryParams();
        unset($params['__abtc'], $_GET['__abtc'], $_REQUEST['__abtc'], $_SERVER['HTTP_X_ABTESTCRAFT_EDGE']);
        $_SERVER['REQUEST_URI'] = $match[1];
        $_SERVER['QUERY_STRING'] = '';
        $request->setQueryParams($params);
        $request->setUrl($match[1]);
        $request->headers->remove(EdgeProtocol::HEADER);
        // Craft stores `{% cache %}` blocks by URL, and a fill renders one version for every visitor's copy.
        // A protected render turns them off too, but a fill can stop before protection (R39).
        Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = false;
        $cache->fill = new self($match[1], $match[2], $match[3]);
        $cache->fill->accept = static function (Event $event) use ($cache) {
            $response = $event->sender;
            if ($response instanceof Response && !$cache->acceptFill($response)) {
                self::reject($response);
            }
        };
        Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $cache->fill->accept);
    }

    /** Only the transport gets a marker. The shared Blitz object stays usable by PHP. */
    public function seal(Response $response, ABTestCraft $plugin): bool
    {
        $site = EdgeProtocol::site();
        $body = (string)$response->content;
        $beacon = $plugin->pageVisits->getBeaconScript();
        if (
            !$site || !str_starts_with($beacon, '<script>') || substr_count($body, $beacon) !== 1
            || str_contains($body, 'data-abtc-edge') || $response->headers->has('Content-Encoding')
            || !str_starts_with(strtolower((string)$response->headers->get('Content-Type')), 'text/html')
        ) {
            return false;
        }
        $marked = str_replace($beacon, '<script' . self::MARKER . '>' . substr($beacon, 8), $body);
        if (strlen($marked) > EdgeProtocol::LIMIT) {
            return false;
        }
        $minted = time();
        $wire = $this->page . '?__abtc=' . $this->segment;
        $proof = EdgeProtocol::mac([
            'ABTC1/copy-result', EdgeProtocol::KID, $site['host'], $site['id'], $site['base'],
            EdgeProtocol::BUILD, $this->page, $wire, $minted, 120, hash('sha256', $marked),
        ]);
        $response->content = $marked;
        foreach (['Content-Length', 'ETag', 'Last-Modified'] as $name) {
            $response->headers->remove($name);
        }
        $response->headers->set('X-ABTestCraft-Proof', $proof);
        $response->headers->set('X-ABTestCraft-Minted', (string)$minted);
        VersionGuard::makePrivate($response);
        return true;
    }

    public static function clean(Response $response): bool
    {
        return self::refusal($response) === null;
    }

    public static function refusal(Response $response): ?string
    {
        $reason = VersionGuard::refusal($response);
        if (
            $response->headers->has('Location') || $response->headers->has('X-Redirect')
            || preg_grep('/^location:/i', headers_list())
        ) {
            return 'redirect';
        }
        if ($reason !== null) {
            // A stream or a Content-Disposition header can also make the guard return 'status'.
            return $reason === 'status' && $response->getStatusCode() === 200 ? 'response' : $reason;
        }
        if (
            $response->cookies->count() || $response->headers->has('Set-Cookie')
            || preg_grep('/^set-cookie:/i', headers_list())
        ) {
            return 'cookie';
        }
        if (!is_string($response->content) || stripos($response->content, '__abtc') !== false) {
            return 'response';
        }
        $size = strlen($response->content);
        if ($size > EdgeProtocol::LIMIT) {
            return 'size';
        }
        // Only the transport carries this extra markup.
        if (
            $size + strlen(self::MARKER) > EdgeProtocol::LIMIT
            && str_contains($response->content, ABTestCraft::getInstance()->pageVisits->getBeaconScript())
        ) {
            return 'size';
        }
        return null;
    }

    /**
     * A Worker can keep a map from before its test ended. That page mustn't render at all: Twig could keep the old
     * version in a `{% cache %}` block, and the page's next ordinary visitor would see it (R39).
     */
    private static function stillTested(Request $request): bool
    {
        try {
            $site = (int)Craft::$app->getSites()->getCurrentSite()->id;
            return PageCacheService::isTestedPageUri($site, $request->getPathInfo());
        } catch (\Throwable) {
            return false;
        }
    }

    private static function reject(Response $response): void
    {
        $response->cookies->removeAll();
        $response->headers->removeAll();
        if (!headers_sent()) {
            header_remove('Set-Cookie');
            header_remove('Location');
        }
        $response->format = Response::FORMAT_RAW;
        $response->data = $response->content = '';
        $response->stream = null;
        $response->setStatusCode(404);
        VersionGuard::makePrivate($response);
    }
}
