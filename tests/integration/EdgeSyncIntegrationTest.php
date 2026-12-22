<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\edge\EdgeSync;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\EdgeCase;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use Psr\Http\Message\RequestInterface;

/** @group needs-blitz */
final class EdgeSyncIntegrationTest extends EdgeCase
{
    private FakeCloudflare $cloud;
    /** @var \Closure(string): string */
    private \Closure $fetch;
    private int $checks = 0;

    protected function _before(): void
    {
        parent::_before();
        $this->requireBlitz();
        $this->plugin->state->delete(EdgeSync::STATE_KEY);
        // Running tests in the test site's own content would add their pages
        TestRecord::updateAll(['status' => 'paused'], ['status' => 'running']);
        putenv(EdgeSync::TOKEN . '=good-token');
        $this->cloud = new FakeCloudflare();
        $this->fetch = static function(string $url): string {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            return (string)EdgeSync::answer($query['id']);
        };
    }

    protected function _after(): void
    {
        putenv(EdgeSync::TOKEN);
        parent::_after();
    }

    private function edgeSync(?\Closure $check = null): EdgeSync
    {
        return new EdgeSync($this->plugin, $this->cloud->client(), $this->fetch, $check ?? function(int $id): string {
            $this->checks++;
            return 'Two versions verified.';
        }, 0);
    }

    private function address(int $page = 0): string
    {
        return $this->host . $this->base . $this->page($page)->uri;
    }

    private function refuses(\Closure $work, string $message): void
    {
        try {
            $work();
            self::fail("Expected: $message");
        } catch (CloudflareException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringNotContainsString('token-value', $e->getMessage());
        }
    }

    public function testConnectsAndFollowsTests(): void
    {
        $test = $this->experiment();
        $this->edgeSync()->connect();
        $check = $this->host . $this->base . '_abtc-edge-check';
        $expected = [$check, $this->address()];
        sort($expected);
        self::assertSame($expected, $this->cloud->patterns());
        self::assertNotContains(false, array_column($this->cloud->routes, 'request_limit_fail_open'));
        $worker = array_key_first($this->cloud->workers);
        self::assertStringStartsWith('abtestcraft-', $worker);
        self::assertStringContainsString('"secret_text"', $this->cloud->workers[$worker]);
        self::assertStringContainsString((string)EdgeProtocol::forWorker(), $this->cloud->workers[$worker]);
        self::assertSame(1, $this->checks);

        // Nothing changed: no request at all
        $before = $this->cloud->requests;
        self::assertSame(['Nothing changed.'], $this->edgeSync()->sync());
        self::assertSame($before, $this->cloud->requests);

        $this->experiment(1);
        $this->edgeSync()->sync();
        self::assertContains($this->address(1), $this->cloud->patterns());
        TestRecord::findOne($test->id)->updateAttributes(['status' => 'paused']);
        $this->edgeSync()->sync(true);
        self::assertNotContains($this->address(), $this->cloud->patterns());
        self::assertContains($this->address(1), $this->cloud->patterns());

        $this->settings->edgeMode = false;
        $this->edgeSync()->sync();
        self::assertSame([], $this->cloud->patterns());
        $this->edgeSync()->disconnect();
        self::assertSame([], $this->cloud->workers);
        self::assertNull(EdgeSync::state());
    }

    public function testACopyOfTheSiteChangesNothing(): void
    {
        $this->experiment();
        $this->edgeSync()->connect();
        $state = EdgeSync::state();
        $changes = $this->cloud->changes;
        // Same address, database and token, but the public address reaches another install
        $this->fetch = static fn(string $url): string => '';
        foreach (['connect', 'disconnect'] as $action) {
            $this->refuses(fn() => $this->edgeSync()->$action(), 'didn\'t answer as this install');
        }
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'didn\'t answer as this install');
        self::assertSame($changes, $this->cloud->changes);
        self::assertSame($state['worker'], EdgeSync::state()['worker']);

        // Its own address: it gets its own Worker, and the original's stays
        $this->fetch = static function(string $url): string {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            return (string)EdgeSync::answer($query['id']);
        };
        $this->site->setBaseUrl('https://staging.edge.test/');
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'isn\'t the one that was connected');
        self::assertSame($changes, $this->cloud->changes);
        $this->edgeSync()->connect();
        self::assertNotSame($state['worker'], EdgeSync::state()['worker']);
        self::assertCount(2, $this->cloud->workers);
        self::assertContains($this->address(), $this->cloud->patterns());
    }

    public function testTheProofIsAnsweredOnlyForTheValueAskedFor(): void
    {
        self::assertNull(EdgeSync::answer(hash('sha256', '')));
        $this->plugin->state->set('cloudflareProof', 'abc|' . time());
        self::assertNull(EdgeSync::answer(hash('sha256', 'other')));
        self::assertNotNull(EdgeSync::answer(hash('sha256', 'abc')));
        $this->plugin->state->set('cloudflareProof', 'abc|' . (time() - 121));
        self::assertNull(EdgeSync::answer(hash('sha256', 'abc')));
    }

    public function testLeavesTheOwnersRoutesAlone(): void
    {
        $this->experiment();
        $this->experiment(1);
        $this->cloud->add($this->address(1), 'their-worker', false);
        $theirs = $this->cloud->routes;
        $this->edgeSync()->connect();
        self::assertSame($theirs, array_intersect_key($this->cloud->routes, $theirs));
        self::assertStringContainsString('their-worker', EdgeSync::state()['skipped'][$this->address(1)]);
        self::assertContains($this->address(), $this->cloud->patterns());
        $this->edgeSync()->disconnect();
        self::assertSame($theirs, $this->cloud->routes);
    }

    public function testRemovesARouteThatWouldFailClosed(): void
    {
        $this->experiment();
        $this->cloud->forgetsFailOpen = true;
        $this->refuses(fn() => $this->edgeSync()->connect(), 'fail open');
        self::assertSame([], $this->cloud->patterns());
        self::assertNotEmpty(EdgeSync::state()['error']);
        self::assertGreaterThan(time(), EdgeSync::state()['retryAt']);
        $this->cloud->forgetsFailOpen = false;
        $this->edgeSync()->sync();
        self::assertCount(2, $this->cloud->patterns());
        self::assertEmpty(EdgeSync::state()['error']);
    }

    public function testNoPageRoutesUntilTheWorkerAnswers(): void
    {
        $this->experiment();
        $silent = static fn(int $id) => throw new \RuntimeException('Worker proof missing.');
        $this->refuses(fn() => $this->edgeSync($silent)->connect(), 'didn\'t answer on');
        self::assertSame([$this->host . $this->base . '_abtc-edge-check'], $this->cloud->patterns());
        $this->edgeSync()->sync();
        self::assertContains($this->address(), $this->cloud->patterns());
    }

    public function testStopsPartWayAndCarriesOn(): void
    {
        $this->experiment();
        $this->experiment(1);
        $posts = 0;
        $this->cloud->before = static function(RequestInterface $request) use (&$posts): ?Response {
            return $request->getMethod() === 'POST' && ++$posts === 3
                ? FakeCloudflare::error(429, 971, 'Rate limited', ['Retry-After' => '900']) : null;
        };
        $this->refuses(fn() => $this->edgeSync()->connect(), 'limiting requests');
        self::assertCount(2, $this->cloud->patterns());
        self::assertGreaterThan(time() + 890, EdgeSync::state()['retryAt']);
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
        $this->edgeSync()->sync();
        self::assertCount(3, $this->cloud->patterns());
    }

    public function testBringsBackAWorkerDeletedInTheDashboard(): void
    {
        $this->experiment();
        $this->edgeSync()->connect();
        $this->cloud->workers = $this->cloud->routes = [];
        $this->edgeSync()->sync(true);
        self::assertCount(1, $this->cloud->workers);
        self::assertCount(2, $this->cloud->patterns());
    }

    public function testBadTokenAndMissingZone(): void
    {
        putenv(EdgeSync::TOKEN . '=token-value');
        $this->refuses(fn() => $this->edgeSync()->connect(), 'refused the token');
        self::assertNull(EdgeSync::state());
        putenv(EdgeSync::TOKEN . '=good-token');
        $this->cloud->zone = 'other.test';
        $this->refuses(fn() => $this->edgeSync()->connect(), 'can\'t see an active Cloudflare domain');
        putenv(EdgeSync::TOKEN);
        $this->refuses(fn() => $this->edgeSync()->connect(), EdgeSync::TOKEN);
        self::assertSame([], $this->cloud->changes);
    }

    public function testSetsUpTheSitesItCanAndSaysWhichItLeftOut(): void
    {
        $this->experiment();
        $other = clone $this->site;
        $other->id = $this->siteId + 100;
        $other->setBaseUrl('https://elsewhere.test/');
        $sites = $this->createMock(\craft\services\Sites::class);
        $sites->method('getAllSites')->willReturn([$this->site, $other]);
        $sites->method('getSiteById')->willReturnCallback(fn($id) => (int)$id === $this->siteId ? $this->site : $other);
        $sites->method('getPrimarySite')->willReturn($this->site);
        $sites->method('getCurrentSite')->willReturn($this->site);
        Craft::$app->set('sites', $sites);
        $this->edgeSync()->connect();
        self::assertContains($this->address(), $this->cloud->patterns());
        self::assertArrayHasKey('elsewhere.test/', EdgeSync::state()['skipped']);
        self::assertSame(['Nothing changed.'], $this->edgeSync()->sync());
    }

    public function testDerivesTheSecretOnlyWithAToken(): void
    {
        $own = EdgeProtocol::forWorker();
        putenv('ABTESTCRAFT_EDGE_SECRET');
        $derived = EdgeProtocol::forWorker();
        self::assertSame(43, strlen((string)$derived));
        self::assertNotSame($own, $derived);
        self::assertStringNotContainsString((string)$derived, EdgeSync::summary());
        $this->configure(Craft::$app->getConfig()->getGeneral(), ['securityKey' => 'another-key']);
        self::assertNotSame($derived, EdgeProtocol::forWorker());
        putenv(EdgeSync::TOKEN);
        self::assertFalse(EdgeProtocol::available());
    }

    public function testQueuesOneUpdateWhenSomethingChanged(): void
    {
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
        $this->experiment();
        $this->edgeSync()->connect();
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
        $this->experiment(1);
        self::assertTrue(EdgeSync::queueIfNeeded($this->plugin));
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
    }
}
