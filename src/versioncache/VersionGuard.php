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
        // A template or module can open a session after the initial request check.
        if (Craft::$app->getSession()->getIsActive()) {
            return 'session';
        }
        $control = implode(', ', $headers->get('Cache-Control', [], false));
        if ($control !== $startupHeader && preg_match('/no-store/i', $control)) {
            return 'no-store';
        }
        if (preg_match('/cookie|authorization|\*/i', implode(', ', $headers->get('Vary', [], false)))) {
            return 'vary';
        }
        $policies = array_merge(
            $headers->get('Content-Security-Policy', [], false),
            $headers->get('Content-Security-Policy-Report-Only', [], false),
            headers_list()
        );
        return self::hasNonce((string)$response->content, $policies) ? 'nonce' : null;
    }

    public static function makePrivate(Response $response): void
    {
        PageCacheService::makeResponsePrivate($response);
        $headers = $response->getHeaders();
        $strict = stripos(implode(', ', $headers->get('Cache-Control', [], false)), 'no-store') !== false;
        $headers->set('Cache-Control', 'private, no-cache' . ($strict ? ', no-store' : ''));
    }
}
