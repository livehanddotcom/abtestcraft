<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;

/**
 * Visits to a site that keeps tested pages ready (ReadyPagesService)
 */
trait ReadyVisits
{
    use SiteVisits {
        _after as private leaveSite;
    }

    private const PAGE = '/pages/original-page';

    /** @var string[] Templates written for a test */
    private array $templates = [];

    protected function _after(): void
    {
        array_map('unlink', array_filter($this->templates, 'is_file'));
        @unlink($this->clock());
        $this->leaveSite();
    }

    /** @param array<string, mixed> $settings */
    private function keepReady(array $settings = [], string $code = ''): void
    {
        // (Every full and half hour ready pages are made again: five minutes after one, whenever the test runs)
        file_put_contents($this->clock(), 1800 - time() % 1800 + 300);
        $cache = Craft::$app->getCache();
        $before = sprintf(
            '$cache = %s; require_once %s; %s',
            var_export(['cachePath' => $cache->cachePath, 'keyPrefix' => $cache->keyPrefix], true),
            var_export(CRAFT_TESTS_PATH . '/_support/site/ready-pages.php', true),
            $code,
        );
        $this->useSiteConfig($settings + ['versionCache' => true], $before);
    }

    /** Ready pages go by a clock that's this much further on from now on */
    private function later(int $seconds): void
    {
        file_put_contents($this->clock(), (int) @file_get_contents($this->clock()) + $seconds);
    }

    private function clock(): string
    {
        return CRAFT_TESTS_PATH . '/_output/later';
    }

    /** What the seeded pages' template includes from now on, near the end of the page */
    private function addToPage(string $twig, string $template = '_extras'): void
    {
        $file = CRAFT_ROOT_PATH . "/templates/$template.twig";
        file_put_contents($file, $twig);
        // (Twig only sees a change in a later second than the one it last read the template in)
        touch($file, time() + 1 + count($this->templates));
        $this->templates[] = $file;
    }

    /**
     * A visitor opens a page
     *
     * @param int $who Each has a network of their own
     * @param array<string, string> $cookies
     * @param string[] $headers
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function visit(
        int $who,
        array $cookies = [],
        string $path = self::PAGE,
        string $browser = self::BROWSER,
        array $headers = [],
    ): array {
        $ip = 20 + $who % 100 . '.' . intdiv($who, 100) . '.0.1';

        return $this->request('GET', $path, [], $cookies, $browser, ["X-Forwarded-For: $ip", ...$headers]);
    }

    private static function isReady(array $response): bool
    {
        return ($response['headers']['x-abtestcraft-page'] ?? null) === 'ready';
    }

    /**
     * What it takes for a page to be there for everyone: three visitors, the first a minute earlier. And one before
     * them, in case the cache is new: when things on the page last changed can be told from then on.
     *
     * @param string[] $headers
     * @return array<string, mixed> What the first of them got, made for them
     */
    private function makeReady(string $path = self::PAGE, string $browser = self::BROWSER, array $headers = []): array
    {
        $made = $this->visit(100, [], $path, $browser, $headers);
        $this->assertFalse(self::isReady($made), 'Nobody has seen it yet');
        $this->visit(101, [], $path, $browser, $headers);
        $this->later(61);
        $this->visit(102, [], $path, $browser, $headers);
        $this->visit(103, [], $path, $browser, $headers);

        return $made;
    }
}
