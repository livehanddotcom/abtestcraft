<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\versioncache\VersionCache;
use livehand\abtestcraft\versioncache\VersionGuard;
use yii\base\Event;

/** Request-local transport. A missing or aborted render must never become a successful fill. */
final class EdgeFill
{
    public function __construct(
        public readonly string $page,
        public readonly string $segment,
        public readonly string $label,
    ) {
    }

    public static function capture(Request $request, VersionCache $cache): void
    {
        $wire = $_SERVER['REQUEST_URI'] ?? '';
        if (!isset($_GET['__abtc']) && !$request->headers->has(EdgeProtocol::HEADER)) {
            return;
        }
        $pattern = '~^(/[a-zA-Z0-9_./-]*)\?__abtc=(__abtestcraft-[1-9]\d*-(control|variant[23]?)'
            . '-[a-f0-9]{12}-g[a-f0-9]{32}-[a-f0-9]{1,16})$~D';
        if (
            !preg_match($pattern, $wire, $match) || $request->getIsActionRequest()
            || !EdgeProtocol::verify($request, 'copy', $wire, $match[1])
            || $request->getQueryParamsWithoutPath() !== ['__abtc' => $match[2]]
        ) {
            self::reject(Craft::$app->getResponse());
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
        $cache->fill = new self($match[1], $match[2], $match[3]);
        Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, static function (Event $event) use ($cache) {
            $response = $event->sender;
            if ($response instanceof Response && !$cache->acceptFill($response)) {
                self::reject($response);
            }
        });
    }

    public static function clean(Response $response): bool
    {
        return !VersionGuard::refusal($response) && !Craft::$app->getSession()->getIsActive()
            && !$response->cookies->count() && !$response->headers->has('Set-Cookie')
            && !preg_grep('/^(set-cookie|location):/i', headers_list())
            && is_string($response->content) && strlen($response->content) <= EdgeProtocol::LIMIT
            && stripos($response->content, '__abtc') === false;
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
