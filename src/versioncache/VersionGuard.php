<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\helpers\FormAnswer;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\VisitorFilterService;

final class VersionGuard
{
    public static function bypass(Request $request): ?string
    {
        if (
            !$request->getIsSiteRequest() || !$request->getIsGet() || $request->getIsActionRequest()
            || $request->getIsAjax() || VisitorRequest::inJob()
        ) {
            return 'request';
        }
        if (
            $request->getIsPreview() || $request->getToken() !== null || PageCacheService::isPreviewLinkRequest()
            || $request->getQueryParam(VisitorFilterService::PREVIEW_PARAM) !== null
        ) {
            return 'preview';
        }
        if (isset($_COOKIE[FormAnswer::COOKIE])) {
            return 'form';
        }
        foreach (['Turbo-Frame', 'HX-Request', 'HX-Preloaded', 'X-Sec-Purpose', 'Range'] as $header) {
            if ($request->headers->has($header)) {
                return 'frame';
            }
        }
        if ($request->getPageNum() !== 1 || $request->getQueryParam('page') !== null) {
            return 'pagination';
        }
        $session = Craft::$app->getSession();
        if (
            $session->getIsActive() || isset($_COOKIE[$session->getName()]) || $request->headers->has('Authorization')
            || !Craft::$app->getUser()->getIsGuest()
        ) {
            return 'session';
        }
        return null;
    }

    public static function hasNonce(string $body, array $policies = []): bool
    {
        // The page-visit script itself contains s.nonce=me.nonce on every page.
        return preg_match('/\snonce\s*=|[\'"]nonce-|&(?:apos|#39|#x27);nonce-/i', $body) !== 0
            || stripos(implode("\n", $policies), "'nonce-") !== false;
    }

    public static function refusal(Response $response, ?string $startupHeader = null): ?string
    {
        if (
            $response->getStatusCode() !== 200 || $response->stream !== null
            || Craft::$app->getErrorHandler()->exception !== null
        ) {
            return 'status';
        }
        $headers = $response->getHeaders();
        foreach (['Location', 'X-Redirect', 'WWW-Authenticate', 'Content-Range', 'Content-Disposition'] as $name) {
            if ($headers->has($name)) {
                return 'status';
            }
        }
        // close() releases the lock but leaves the session ID for the rest of the request.
        $session = Craft::$app->getSession();
        if ($session->getIsActive() || $session->getId()) {
            return 'session';
        }
        $control = self::cacheControl($response, $startupHeader === null ? [] : [$startupHeader]);
        if (stripos($control, 'no-store') !== false) {
            return 'no-store';
        }
        // Before the router installs its own private header, respect a site's private response.
        if ($startupHeader !== null && preg_match('/\bprivate\b/i', $control)) {
            return 'private';
        }
        $vary = [...$headers->get('Vary', [], false), ...self::phpValues('Vary')];
        if (preg_match('/cookie|authorization|\*/i', implode(', ', $vary))) {
            return 'vary';
        }
        $policies = array_merge(
            $headers->get('Content-Security-Policy', [], false),
            $headers->get('Content-Security-Policy-Report-Only', [], false),
            headers_list()
        );
        return self::hasNonce((string)$response->content, $policies) ? 'nonce' : null;
    }

    /** @return string[] Values sent by PHP's header() outside Yii's collection. */
    private static function phpValues(string $name): array
    {
        $values = [];
        foreach (headers_list() as $line) {
            if (stripos($line, $name . ':') === 0) {
                $values[] = trim(substr($line, strlen($name) + 1));
            }
        }
        return $values;
    }

    public static function hasNoStore(Response $response, string $startupHeader): bool
    {
        return stripos(self::cacheControl($response, [$startupHeader]), 'no-store') !== false;
    }

    public static function hasSitePrivate(Response $response, array $protectedLines): bool
    {
        // Twig can replace a line. An identical replacement is indistinguishable from our own header.
        return preg_match('/\bprivate\b/i', self::cacheControl($response, $protectedLines)) === 1;
    }

    private static function cacheControl(Response $response, array $expected = []): string
    {
        $control = $response->getHeaders()->get('Cache-Control', [], false);
        // Ignore only the exact lines in their original positions. Keep duplicates and all PHP lines.
        foreach ($expected as $index => $line) {
            if (($control[$index] ?? null) === $line) {
                unset($control[$index]);
            }
        }
        return implode(', ', [...$control, ...self::phpValues('Cache-Control')]);
    }

    public static function makePrivate(Response $response): void
    {
        PageCacheService::makeResponsePrivate($response);
        $headers = $response->getHeaders();
        $strict = stripos(self::cacheControl($response), 'no-store') !== false;
        $headers->set('Cache-Control', 'private, no-cache' . ($strict ? ', no-store' : ''));
    }
}
