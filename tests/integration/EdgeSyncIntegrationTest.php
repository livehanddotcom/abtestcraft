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

    private function secondSite(string $url): \craft\models\Site
    {
        $other = clone $this->site;
        $other->id = $this->siteId + 100;
        $other->setBaseUrl($url);
        $this->useSites($this->site, $other);
        return $other;
    }

    private function useSites(\craft\models\Site ...$all): void
    {
        $sites = $this->createMock(\craft\services\Sites::class);
        $sites->method('getAllSites')->willReturn($all);
        $sites->method('getSiteById')->willReturnCallback(
            static fn($id) => array_column($all, null, 'id')[(int)$id] ?? null
        );
        $sites->method('getPrimarySite')->willReturn($all[0]);
        $sites->method('getCurrentSite')->willReturn($all[0]);
        Craft::$app->set('sites', $sites);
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
        self::assertContains($this->address(), $this->cloud->patterns($state['worker']));
    }

    public function testTheProofIsAnsweredOnlyForTheValueAskedFor(): void
    {
        self::assertNull(EdgeSync::answer(hash('sha256', '')));
        $key = 'cloudflareProof.' . substr(hash('sha256', 'abc'), 0, 16);
        $this->plugin->state->set($key, 'abc|' . time());
        self::assertNull(EdgeSync::answer(hash('sha256', 'other')));
        self::assertNotNull(EdgeSync::answer(hash('sha256', 'abc')));
        $this->plugin->state->set($key, 'abc|' . (time() - 121));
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
        self::assertStringContainsString('try again later', $this->edgeSync()->sync()[0]);
        self::assertSame([], $this->cloud->patterns());
        $this->edgeSync()->sync(true);
        self::assertCount(2, $this->cloud->patterns());
        self::assertEmpty(EdgeSync::state()['error']);
    }

    public function testNoPageRoutesUntilTheWorkerAnswers(): void
    {
        $this->experiment();
        $silent = static fn(int $id) => throw new \RuntimeException('Worker proof missing.');
        $this->refuses(fn() => $this->edgeSync($silent)->connect(), 'didn\'t answer on');
        self::assertSame([$this->host . $this->base . '_abtc-edge-check'], $this->cloud->patterns());
        $this->edgeSync()->sync(true);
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
        $this->edgeSync()->sync(true);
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
        $this->secondSite('https://elsewhere.test/');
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

    public function testAnotherCopyOnTheSameDatabaseChangesNothing(): void
    {
        $this->experiment();
        $this->edgeSync()->connect();
        $changes = $this->cloud->changes;
        $state = $this->plugin->state->get(EdgeSync::STATE_KEY);
        // The live site answers with its own settings; this copy has delivery off
        $live = $this->fetch;
        $this->fetch = function(string $url) use ($live): string {
            $this->settings->edgeMode = true;
            try {
                return $live($url);
            } finally {
                $this->settings->edgeMode = false;
            }
        };
        $this->settings->edgeMode = false;
        foreach (['connect', 'sync', 'disconnect'] as $action) {
            $this->refuses(fn() => $this->edgeSync()->$action(), 'set up differently');
        }
        // ... and with an address of its own
        $this->settings->edgeMode = true;
        $url = $this->site->getBaseUrl();
        $this->fetch = function(string $asked) use ($live, $url): string {
            $own = $this->site->getBaseUrl();
            $this->site->setBaseUrl(str_contains($asked, '//staging.') ? $own : $url);
            try {
                return $live($asked);
            } finally {
                $this->site->setBaseUrl($own);
            }
        };
        $this->site->setBaseUrl('https://staging.edge.test/');
        self::assertStringContainsString('connect again', EdgeSync::summary());
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'isn\'t the one that was connected');
        foreach (['connect', 'disconnect'] as $action) {
            $this->refuses(fn() => $this->edgeSync()->$action(), 'uses the same database');
        }
        self::assertSame($changes, $this->cloud->changes);
        self::assertSame($state, $this->plugin->state->get(EdgeSync::STATE_KEY));
    }

    public function testTakesOverThePagesOfAnEarlierConnection(): void
    {
        $test = $this->experiment();
        $this->edgeSync()->connect();
        $old = EdgeSync::state()['worker'];
        $this->cloud->add('https://' . $this->host . '/not-ours', $old);
        // Restored from a backup made before connecting, and one test ended since
        $this->plugin->state->delete(EdgeSync::STATE_KEY);
        TestRecord::findOne($test->id)->updateAttributes(['status' => 'paused']);
        $this->experiment(1);
        // Stops after the Check route, which is what shows the earlier Worker
        $puts = 0;
        $this->cloud->before = static function(RequestInterface $request) use (&$puts): ?Response {
            $isRoute = str_contains($request->getUri()->getPath(), '/routes') && $request->getMethod() !== 'GET';
            return $isRoute && ++$puts > 1 ? FakeCloudflare::error(429, 971, 'Rate limited') : null;
        };
        $this->refuses(fn() => $this->edgeSync()->connect(), 'limiting requests');
        $this->cloud->before = null;
        $this->edgeSync()->sync(true);
        $new = EdgeSync::state()['worker'];
        self::assertNotSame($old, $new);
        $expected = [$this->host . $this->base . '_abtc-edge-check', $this->address(1)];
        sort($expected);
        self::assertSame($expected, $this->cloud->patterns($new));
        self::assertNotContains($this->address(), $this->cloud->patterns());
        self::assertArrayHasKey($old, $this->cloud->workers);
        self::assertSame([], EdgeSync::state()['former']);
    }

    public function testOneSiteThatFailsDoesntHoldBackTheOthers(): void
    {
        $test = $this->experiment();
        $other = $this->secondSite("https://{$this->host}/other/");
        $this->edgeSync()->connect();
        $check = $this->host . '/other/_abtc-edge-check';
        self::assertContains($check, $this->cloud->patterns());
        $live = $this->fetch;
        $this->fetch = static fn(string $url): string => str_contains($url, '/other/') ? '' : $live($url);
        TestRecord::findOne($test->id)->updateAttributes(['status' => 'paused']);
        $this->experiment(1);
        $this->refuses(fn() => $this->edgeSync()->sync(), '/other/ is left as it was');
        self::assertContains($this->address(1), $this->cloud->patterns());
        self::assertNotContains($this->address(), $this->cloud->patterns());
        self::assertContains($check, $this->cloud->patterns());
        self::assertGreaterThan(time(), EdgeSync::state()['retryAt']);

        // Deleted for good: its routes go, and the rest is current again
        $this->useSites($this->site);
        $this->edgeSync()->sync(true);
        self::assertNotContains($check, $this->cloud->patterns());
        self::assertEmpty(EdgeSync::state()['error']);
        self::assertSame(['Nothing changed.'], $this->edgeSync()->sync());
    }

    public function testRemovesBeforeAddingInAFullDomain(): void
    {
        $test = $this->experiment();
        $this->edgeSync()->connect();
        $this->cloud->limit = 2;
        TestRecord::findOne($test->id)->updateAttributes(['status' => 'paused']);
        $this->experiment(1);
        $this->edgeSync()->sync();
        self::assertContains($this->address(1), $this->cloud->patterns());
        self::assertNotContains($this->address(), $this->cloud->patterns());
    }

    public function testRoutesAreHttpsOnly(): void
    {
        $this->experiment();
        $this->cloud->add('http://' . $this->host . '/*', 'their-redirect');
        $this->edgeSync()->connect();
        self::assertContains($this->address(), $this->cloud->patterns());
        $ours = array_filter($this->cloud->routes, static fn($route) => $route['script'] !== 'their-redirect');
        self::assertCount(2, $ours);
        foreach ($ours as $route) {
            self::assertStringStartsWith('https://', $route['pattern']);
        }
    }

    public function testABrokenTokenIsRefusedWithoutQuotingIt(): void
    {
        foreach (["token-value\ntoken-value", 'token-value token-value', 'token-value"'] as $token) {
            putenv(EdgeSync::TOKEN . '=' . $token);
            $this->refuses(fn() => $this->edgeSync()->connect(), 'no token has');
        }
        try {
            (new \livehand\abtestcraft\edge\CloudflareApi("token-value\nx"))->routes('z1');
            self::fail('Expected a refusal.');
        } catch (CloudflareException $e) {
            self::assertStringNotContainsString('token-value', (string)$e);
        }
        self::assertSame(0, $this->cloud->requests);
    }

    public function testATokenThatSeesMoreLaterAddsTheSite(): void
    {
        $this->experiment();
        $this->secondSite('https://elsewhere.test/');
        $this->edgeSync()->connect();
        self::assertArrayHasKey('elsewhere.test/', EdgeSync::state()['skipped']);
        $this->cloud->before = static function(RequestInterface $request): ?Response {
            parse_str($request->getUri()->getQuery(), $query);
            $zone = ['id' => 'z1', 'name' => 'elsewhere.test', 'status' => 'active', 'account' => ['id' => 'a1']];
            return ($query['name'] ?? '') === 'elsewhere.test'
                ? new Response(200, [], json_encode(['success' => true, 'result' => [$zone]])) : null;
        };
        $this->edgeSync()->sync(true);
        self::assertContains('elsewhere.test/_abtc-edge-check', $this->cloud->patterns());
        self::assertSame([], EdgeSync::state()['skipped']);
    }

    public function testDoesntPileUpJobsOrGoBackAndForth(): void
    {
        $this->experiment();
        $this->edgeSync()->connect();
        $this->experiment(1);
        self::assertTrue(EdgeSync::queueIfNeeded($this->plugin));
        // Still waiting long after: one is enough
        $queued = json_decode((string)$this->plugin->state->get('cloudflareQueued'), true);
        self::assertNotEmpty($queued['job']);
        $this->plugin->state->set('cloudflareQueued', json_encode(['at' => time() - 3600] + $queued));
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
        $this->edgeSync()->sync();
        self::assertNull($this->plugin->state->get('cloudflareQueued'));
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));

        // The web server sees another cache than the queue: its view is taken over, and it calms down
        for ($i = 0; $i < 3; $i++) {
            $state = EdgeSync::state();
            $this->plugin->state->set(EdgeSync::STATE_KEY, json_encode(['signature' => "other $i"] + $state));
            self::assertTrue(EdgeSync::queueIfNeeded($this->plugin));
            self::assertSame(['Nothing changed.'], $this->edgeSync()->sync());
        }
        $this->plugin->state->set(EdgeSync::STATE_KEY, json_encode(['signature' => 'other'] + EdgeSync::state()));
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
    }

    public function testAnEnvironmentWithoutANameIsNoReasonToRefuse(): void
    {
        $this->experiment();
        $live = $this->fetch;
        $before = $_SERVER;
        $web = '';
        // Craft reads $_SERVER first
        $name = static function(string $value): void {
            unset($_SERVER['ENVIRONMENT']);
            $_SERVER['CRAFT_ENVIRONMENT'] = $value;
            self::assertSame($value, (string)\craft\helpers\App::env('CRAFT_ENVIRONMENT'));
        };
        $this->fetch = static function(string $url) use ($live, &$web, $name): string {
            $here = $_SERVER['CRAFT_ENVIRONMENT'];
            $name($web);
            try {
                return $live($url);
            } finally {
                $name($here);
            }
        };
        try {
            foreach ([['', ''], ['production', ''], ['', 'production'], ['production', 'production']] as [$web, $here]) {
                $name($here);
                $this->edgeSync()->connect();
                self::assertContains($this->address(), $this->cloud->patterns());
            }
            $web = 'production';
            $name('dev');
            $changes = $this->cloud->changes;
            $this->refuses(fn() => $this->edgeSync()->sync(true), 'set up differently');
            self::assertSame($changes, $this->cloud->changes);
            self::assertStringContainsString('set up differently', EdgeSync::summary());
        } finally {
            $_SERVER = $before;
        }
    }

    public function testRemembersTheEarlierWorkerUntilTheSiteIsDone(): void
    {
        $test = $this->experiment();
        $this->edgeSync()->connect();
        $old = EdgeSync::state()['worker'];
        $this->plugin->state->delete(EdgeSync::STATE_KEY);
        TestRecord::findOne($test->id)->updateAttributes(['status' => 'paused']);
        $this->experiment(1);
        $silent = static fn(int $id) => throw new \RuntimeException('Worker proof missing.');
        $this->refuses(fn() => $this->edgeSync($silent)->connect(), 'didn\'t answer on');
        self::assertContains($old, EdgeSync::state()['former']);
        self::assertContains($this->address(), $this->cloud->patterns($old));
        $this->edgeSync()->sync(true);
        self::assertSame([], $this->cloud->patterns($old));
        self::assertContains($this->address(1), $this->cloud->patterns(EdgeSync::state()['worker']));
    }

    public function testAFailureBeforeTheProofLeavesTheConnectionAlone(): void
    {
        $this->experiment();
        $this->edgeSync()->connect();
        $state = $this->plugin->state->get(EdgeSync::STATE_KEY);
        $this->experiment(1);
        self::assertTrue(EdgeSync::queueIfNeeded($this->plugin));
        $this->fetch = static fn(string $url): string => '';
        $this->refuses(fn() => $this->edgeSync()->sync(), 'didn\'t answer as this install');
        self::assertSame($state, $this->plugin->state->get(EdgeSync::STATE_KEY));
        self::assertStringContainsString('Refused ', EdgeSync::summary());
        // The next try waits, although nothing was written to the connection
        self::assertFalse(EdgeSync::queueIfNeeded($this->plugin));
    }

    public function testTwoInstallsNeverShareAWorkerAfterASplit(): void
    {
        $this->experiment();
        $this->secondSite("https://{$this->host}/other/");
        $this->edgeSync()->connect();
        $first = EdgeSync::state()['worker'];
        $check = $this->host . '/other/_abtc-edge-check';
        self::assertContains($check, $this->cloud->patterns($first));
        // Another install, started from a copy of this database, runs /other/ now
        $live = $this->fetch;
        $this->fetch = static fn(string $url): string => str_contains($url, '/other/') ? EdgeSync::NOT_ASKED : $live($url);
        $changes = $this->cloud->changes;
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'Another install answers');
        self::assertSame($changes, $this->cloud->changes);
        $copied = $this->plugin->state->get(EdgeSync::STATE_KEY);

        $this->edgeSync()->disconnect();
        self::assertSame([$check], $this->cloud->patterns($first));
        self::assertArrayHasKey($first, $this->cloud->workers);
        self::assertNull(EdgeSync::state());

        $this->plugin->state->set(EdgeSync::STATE_KEY, $copied);
        $this->edgeSync()->connect();
        self::assertNotSame($first, EdgeSync::state()['worker']);
        self::assertSame([$check], $this->cloud->patterns($first));
        self::assertContains($this->address(), $this->cloud->patterns(EdgeSync::state()['worker']));
    }

    public function testDisconnectsAfterTheTokenIsGone(): void
    {
        foreach (['', '=revoked-token'] as $token) {
            putenv(EdgeSync::TOKEN . '=good-token');
            $this->experiment();
            $this->edgeSync()->connect();
            $worker = EdgeSync::state()['worker'];
            putenv(EdgeSync::TOKEN . $token);
            self::assertStringContainsString("$worker is still there", $this->edgeSync()->disconnect()[0]);
            self::assertNull(EdgeSync::state());
        }
        // Cloudflare being down is another matter: then it can still be done properly later
        putenv(EdgeSync::TOKEN . '=good-token');
        $this->edgeSync()->connect();
        $this->cloud->before = static fn(RequestInterface $request): ?Response => new Response(503);
        $this->refuses(fn() => $this->edgeSync()->disconnect(), '503');
        self::assertNotNull(EdgeSync::state());
    }
}
