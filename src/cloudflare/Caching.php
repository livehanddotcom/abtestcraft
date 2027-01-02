<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use craft\web\Response;
use livehand\abtestcraft\readypages\ResponseHeaders;

/**
 * What a response tells Cloudflare about keeping it. The second rule (Rules) goes by nothing else.
 */
final class Caching
{
    /** Cloudflare's own, so that Cache-Control can tell browsers something else */
    public const HEADER = 'Cloudflare-CDN-Cache-Control';

    /** Response headers about the page, which a copy keeps. Another could be about the visitor who asked for it. */
    private const PAGE_HEADERS = [
        'content-type', 'content-encoding', 'content-language', 'content-security-policy',
        'content-security-policy-report-only',
        'cross-origin-embedder-policy', 'cross-origin-opener-policy', 'cross-origin-resource-policy',
        'feature-policy', 'link', 'nel', 'origin-agent-cluster', 'permissions-policy', 'referrer-policy', 'report-to',
        'reporting-endpoints', 'speculation-rules', 'strict-transport-security', 'vary', 'x-content-type-options',
        'x-dns-prefetch-control', 'x-frame-options', 'x-permitted-cross-domain-policies', 'x-powered-by',
        'x-robots-tag', 'x-ua-compatible', 'x-xss-protection',
    ];

    /** With nothing but the page in the response. Browsers ask again each time: only Cloudflare keeps it. */
    public static function allow(Response $response, string $howLong): void
    {
        $response->getCookies()->removeAll();
        $response->getRawCookies()->removeAll();
        $headers = $response->getHeaders();
        foreach (array_keys(ResponseHeaders::now()->values) as $name) {
            if (!in_array($name, self::PAGE_HEADERS, true)) {
                $headers->remove($name);
                if (!headers_sent()) {
                    header_remove($name);
                }
            }
        }
        $headers->set('Cache-Control', 'private, no-cache')->set(self::HEADER, $howLong);
    }

    /** Whoever answers this request: it's sent with PHP's own function, so it's there in any case */
    public static function forbid(): void
    {
        if (!headers_sent()) {
            header(self::HEADER . ': no-store');
        }
    }
}
