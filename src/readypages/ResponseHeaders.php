<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;

/**
 * What the response says so far, apart from the page itself: Craft's headers and cookies, and those a template or
 * module sent with PHP's own header()
 */
final class ResponseHeaders
{
    /**
     * Not part of a page: worked out anew for each visitor (what caches may do), about the connection or the server, or
     * another each time without the page being another
     */
    private const NOT_KEPT = '/^(?:set-cookie|cache-control|pragma|expires|surrogate-(?:control|key)|edge-control'
        . '|cache-tag|x-accel-expires|x-litespeed-cache-control|.*cdn-cache-control|content-(?:length|type|encoding)'
        . '|date|age|etag|x-powered-by|x-served-by|x-backend(?:-server)?|x-debug-.*|server-timing|x-runtime'
        . '|x-(?:response|render|execution)-time|(?:.*-)?request-?id|(?:.*-)?trace-?id|traceparent)$/';

    /** In Surrogate-Control: what has a CDN fill in the page's dynamic parts (`content="ESI/1.0"`) */
    private const FILLED_IN = '/\bcontent\s*=\s*("[^"]*"|[^\s,;]+)/i';

    /** What PHP sends by itself once a session is opened (`session.cache_limiter`), whatever the page is */
    private const OF_SESSIONS = [
        'cache-control: no-store, no-cache, must-revalidate',
        'expires: thu, 19 nov 1981 08:52:00 gmt',
        'pragma: no-cache',
    ];

    /**
     * @param array<string, string[]> $values By name in lower case
     * @param string[] $cookies The names of the cookies set
     */
    private function __construct(public readonly array $values, public readonly array $cookies)
    {
    }

    public static function now(): self
    {
        $response = Craft::$app->getResponse();
        $values = [];
        foreach ($response->getHeaders()->toArray() as $name => $lines) {
            $values[strtolower((string) $name)] = array_map('strval', array_values((array) $lines));
        }
        $cookies = [
            ...array_keys($response->getCookies()->toArray()),
            ...array_keys($response->getRawCookies()->toArray()),
        ];
        foreach (headers_list() as $line) {
            if (in_array(strtolower($line), self::OF_SESSIONS, true)) {
                continue;
            }
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $values[strtolower($name)][] = trim($value);
            if (strtolower($name) === 'set-cookie') {
                $cookies[] = urldecode(trim(explode('=', $value, 2)[0]));
            }
        }

        return new self($values, array_values(array_unique(array_map('strval', $cookies))));
    }

    /** All of a header's lines as one */
    public function get(string $name): string
    {
        return implode(', ', $this->values[$name] ?? []);
    }

    /** How long a Cache-Control header says that a cache may keep the page, in seconds, if it does */
    public static function ageIn(string $cacheControl): ?int
    {
        preg_match_all('/\b(?:s-)?max-?age\s*=\s*"?(\d+)/i', $cacheControl, $ages);
        $ages = array_filter(array_map('intval', $ages[1]));

        return $ages === [] ? null : min($ages);
    }

    /**
     * @param bool $isEnforced Whether to leave out those that only report
     * @return string[] Content Security Policies
     */
    public function policies(bool $isEnforced = false): array
    {
        return [
            ...($this->values['content-security-policy'] ?? []),
            ...($isEnforced ? [] : $this->values['content-security-policy-report-only'] ?? []),
        ];
    }

    /** @return array<string, string[]> The headers set since then that belong to the page */
    public function ofPage(self $before): array
    {
        $ofPage = array_filter(
            $this->values,
            static fn(array $lines, string $name) => $lines !== ($before->values[$name] ?? null)
                && preg_match(self::NOT_KEPT, $name) !== 1,
            ARRAY_FILTER_USE_BOTH,
        );
        if (preg_match(self::FILLED_IN, $this->get('surrogate-control'), $says) === 1) {
            // (As PageCacheService leaves it)
            $ofPage['surrogate-control'] = ["no-store, $says[0]"];
        }
        ksort($ofPage);

        return $ofPage;
    }

    /** Whether they say the same about a page as others do. (Whatever compresses it adds a Vary.) */
    public function saySameAs(self $others, self $before): bool
    {
        $without = static fn(self $headers): array => array_diff_key($headers->ofPage($before), ['vary' => true]);

        return $without($this) === $without($others);
    }

    /** What's sent with them, uncompressed. Null when that can't be told. */
    public function uncompressed(string $content): ?string
    {
        return match (strtolower($this->get('content-encoding'))) {
            '' => $content,
            'gzip' => @gzdecode($content) ?: null,
            default => null,
        };
    }

    /** The other way round, for something that uncompressed() gave */
    public function compressed(string $content): string
    {
        return $this->get('content-encoding') === '' ? $content : (string) gzencode($content);
    }
}
