<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use craft\elements\User;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\CloudflareLogin;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\edge\EdgeSync;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\EdgeCase;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use Psr\Http\Message\RequestInterface;

/** @group needs-blitz */
final class CloudflareLoginIntegrationTest extends EdgeCase
{
    private FakeCloudflare $cloud;
    /** @var \Closure(string): string */
    private \Closure $fetch;

    protected function _before(): void
    {
        parent::_before();
        $this->requireBlitz();
        CloudflareLogin::forget();
        $this->plugin->state->delete(EdgeSync::STATE_KEY);
        // Running tests in the test site's own content would add their pages
        TestRecord::updateAll(['status' => 'paused'], ['status' => 'running']);
        putenv(EdgeSync::TOKEN);
        putenv('ABTESTCRAFT_EDGE_SECRET');
        putenv('ABTESTCRAFT_CLOUDFLARE_CLIENT=our-app');
        $this->web('/admin/actions/abtestcraft/edge/sign-in', 'POST');
        $this->request->setIsCpRequest(true);
        $this->configure(Craft::$app->getConfig()->getGeneral(), ['baseCpUrl' => 'https://cp.edge.test/']);
        Craft::$app->getUser()->setIdentity(new User(['id' => 1, 'admin' => true]));
        $this->cloud = new FakeCloudflare();
        $this->fetch = static function (string $url): string {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            return (string)EdgeSync::answer($query['id']);
        };
    }

    protected function _after(): void
    {
        CloudflareLogin::forget();
        putenv('ABTESTCRAFT_CLOUDFLARE_CLIENT');
        parent::_after();
    }

    private function edgeSync(): EdgeSync
    {
        return new EdgeSync($this->plugin, $this->cloud->client(), $this->fetch, static fn(int $id) => 'Verified.', 0);
    }

    /** @return array The question Cloudflare gets */
    private function start(): array
    {
        $url = CloudflareLogin::start();
        self::assertStringStartsWith('https://dash.cloudflare.com/oauth2/auth?', $url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $asked);
        return $asked;
    }

    /** Approve it at Cloudflare and come back */
    private function signIn(): void
    {
        $asked = $this->start();
        $this->cloud->codes['the-code'] = $asked['code_challenge'];
        $verifier = CloudflareLogin::verifier($asked['state']);
        $this->edgeSync()->connect(static fn(CloudflareLogin $login) => $login->finish('the-code', $verifier));
    }

    private function refuses(\Closure $work, string $message): void
    {
        try {
            $work();
            self::fail("Expected: $message");
        } catch (CloudflareException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** Lets the access token run out */
    private function expire(): void
    {
        $this->cloud->access = [];
        $read = new \ReflectionMethod(CloudflareLogin::class, 'read');
        $write = new \ReflectionMethod(CloudflareLogin::class, 'write');
        $write->invoke(null, ['until' => time() + 30] + $read->invoke(null));
    }

    public function testAsksForWhatItNeedsAndKeepsTheVerifier(): void
    {
        $asked = $this->start();
        self::assertSame(['code', 'our-app', 'S256'], [
            $asked['response_type'], $asked['client_id'], $asked['code_challenge_method'],
        ]);
        self::assertSame('workers-scripts.write workers-routes.write zone.read offline_access', $asked['scope']);
        $state = json_decode(base64_decode(strtr($asked['state'], '-_', '+/')), true);
        self::assertStringStartsWith('https://cp.edge.test/', $state['to']);
        self::assertStringContainsString('actions/abtestcraft/edge/connected', $state['to']);
        $verifier = CloudflareLogin::verifier($asked['state']);
        self::assertStringNotContainsString($verifier, json_encode($asked) . json_encode($state));
        self::assertSame(EdgeProtocol::encode(hash('sha256', $verifier, true)), $asked['code_challenge']);
    }

    public function testAnApprovalWorksOnceForWhoAskedAndNotTooLate(): void
    {
        $asked = $this->start();
        CloudflareLogin::verifier($asked['state']);
        $this->refuses(fn() => CloudflareLogin::verifier($asked['state']), 'wasn\'t asked for here');
        $asked = $this->start();
        $this->refuses(fn() => CloudflareLogin::verifier('another'), 'wasn\'t asked for here');
        // One wrong answer ends it
        $this->refuses(fn() => CloudflareLogin::verifier($asked['state']), 'wasn\'t asked for here');
        $this->refuses(fn() => CloudflareLogin::verifier(''), 'wasn\'t asked for here');
        $asked = $this->start();
        Craft::$app->getUser()->setIdentity(new User(['id' => 2, 'admin' => true]));
        $this->refuses(fn() => CloudflareLogin::verifier($asked['state']), 'wasn\'t asked for here');
        $asked = $this->start();
        $kept = Craft::$app->getSession()->get('abtestcraft.cloudflareLogin');
        Craft::$app->getSession()->set('abtestcraft.cloudflareLogin', ['at' => time() - 601] + $kept);
        $this->refuses(fn() => CloudflareLogin::verifier($asked['state']), 'took too long');
    }

    public function testConnectsRenewsAndDisconnects(): void
    {
        $this->experiment();
        self::assertFalse(EdgeProtocol::available());
        $this->signIn();
        self::assertTrue(EdgeProtocol::available());
        self::assertCount(2, $this->cloud->patterns());
        $stored = (string)$this->plugin->state->get(CloudflareLogin::STATE_KEY);
        foreach (['access-', 'refresh-'] as $secret) {
            self::assertStringNotContainsString($secret, $stored);
            self::assertStringNotContainsString($secret, (string)base64_decode($stored));
        }

        // Runs out: renewed once, with a new refresh token kept each time
        for ($i = 0; $i < 2; $i++) {
            $this->expire();
            $asked = count($this->cloud->signIns);
            $this->edgeSync()->sync(true);
            self::assertCount($asked + 1, $this->cloud->signIns);
        }
        // Not all servers send a new one
        $this->cloud->rotates = false;
        for ($i = 0; $i < 2; $i++) {
            $this->expire();
            $this->edgeSync()->sync(true);
        }
        $this->edgeSync()->disconnect();
        self::assertSame('revoke', end($this->cloud->signIns)['what']);
        self::assertSame([], $this->cloud->refresh);
        self::assertFalse(CloudflareLogin::exists());
        self::assertFalse(EdgeProtocol::available());
        self::assertSame([], $this->cloud->workers);
    }

    public function testACopyNeverRenewsNorEndsTheLiveSitesAccess(): void
    {
        $this->experiment();
        $this->signIn();
        $this->expire();
        $login = $this->plugin->state->get(CloudflareLogin::STATE_KEY);
        $asked = $this->cloud->signIns;
        $live = $this->fetch;
        foreach ([EdgeSync::NOT_ASKED, ''] as $answer) {
            $this->fetch = static fn(string $url): string => $answer;
            foreach (['sync' => [true], 'connect' => [], 'disconnect' => []] as $action => $with) {
                $this->refuses(fn() => $this->edgeSync()->$action(...$with), 'didn\'t answer as this install');
            }
        }
        self::assertSame($login, $this->plugin->state->get(CloudflareLogin::STATE_KEY));
        // With its own address, it forgets its copy without ending the access
        $this->fetch = static fn(string $url): string => str_contains($url, '//staging.') ? $live($url) : EdgeSync::NOT_ASKED;
        $this->site->setBaseUrl('https://staging.edge.test/');
        $this->edgeSync()->disconnect();
        self::assertFalse(CloudflareLogin::exists());
        self::assertSame($asked, $this->cloud->signIns);
        self::assertCount(1, $this->cloud->refresh);
    }

    public function testAnEndedAccessKeepsDeliveryAndAsksToConnectAgain(): void
    {
        $this->experiment();
        $this->signIn();
        $secret = EdgeProtocol::forWorker();
        $this->expire();
        // A fault at Cloudflare isn't the end of it
        $this->cloud->before = static fn(RequestInterface $request): ?Response =>
            str_contains((string)$request->getUri(), 'oauth2') ? new Response(503) : null;
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'answered 503');
        $this->cloud->before = null;
        $this->edgeSync()->sync(true);

        $this->expire();
        $this->cloud->refresh = [];
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'Connect again');
        $this->refuses(fn() => $this->edgeSync()->sync(true), 'Connect again');
        self::assertStringContainsString('Connect again', EdgeSync::summary());
        self::assertSame($secret, EdgeProtocol::forWorker());
        self::assertCount(2, $this->cloud->patterns());
        $worker = EdgeSync::state()['worker'];
        $this->signIn();
        self::assertSame($worker, EdgeSync::state()['worker']);
        self::assertEmpty(EdgeSync::state()['error']);
    }

    public function testNotOfferedWithoutOurAppOrHttps(): void
    {
        $this->configure(Craft::$app->getConfig()->getGeneral(), ['baseCpUrl' => 'http://cp.edge.test/']);
        $this->refuses(fn() => CloudflareLogin::start(), 'HTTPS');
        putenv('ABTESTCRAFT_CLOUDFLARE_CLIENT');
        self::assertFalse(CloudflareLogin::isOffered());
    }

    public function testAWrongCodeConnectsNothing(): void
    {
        $asked = $this->start();
        $verifier = CloudflareLogin::verifier($asked['state']);
        $this->cloud->codes['theirs'] = 'another-challenge';
        $this->refuses(fn() => $this->edgeSync()->connect(
            static fn(CloudflareLogin $login) => $login->finish('theirs', $verifier)
        ), 'didn\'t accept the approval');
        self::assertFalse(CloudflareLogin::exists());
        self::assertSame([], $this->cloud->changes);
    }

    public function testTheWrongAccountKeepsWhatWorked(): void
    {
        $this->experiment();
        $this->cloud->zone = 'theirs.test';
        $this->refuses(fn() => $this->signIn(), 'can\'t see an active Cloudflare domain');
        self::assertFalse(CloudflareLogin::exists());
        self::assertSame('revoke', end($this->cloud->signIns)['what']);

        $this->cloud->zone = 'edge.test';
        $this->signIn();
        $login = $this->plugin->state->get(CloudflareLogin::STATE_KEY);
        [$access, $refresh] = [$this->cloud->access, $this->cloud->refresh];
        $this->cloud->zone = 'theirs.test';
        $this->refuses(fn() => $this->signIn(), 'can\'t see an active Cloudflare domain');
        self::assertSame($login, $this->plugin->state->get(CloudflareLogin::STATE_KEY));
        $this->cloud->zone = 'edge.test';
        [$this->cloud->access, $this->cloud->refresh] = [$access, $refresh];
        $this->edgeSync()->sync(true);
        self::assertEmpty(EdgeSync::state()['error']);
    }

    public function testAnEndedAccessCanBeDisconnected(): void
    {
        $this->experiment();
        $this->signIn();
        $worker = EdgeSync::state()['worker'];
        $this->expire();
        $this->cloud->refresh = [];
        self::assertStringContainsString("$worker is still there", $this->edgeSync()->disconnect()[0]);
        self::assertNull(EdgeSync::state());
        self::assertFalse(CloudflareLogin::exists());

        // Nor does a changed security key hold it up
        $this->signIn();
        $this->configure(Craft::$app->getConfig()->getGeneral(), ['securityKey' => 'another-key']);
        self::assertStringContainsString('is still there', $this->edgeSync()->disconnect()[0]);
        self::assertFalse(CloudflareLogin::exists());

        // Cloudflare being down does: then it can still be done properly later
        $this->signIn();
        $this->cloud->before = static fn(RequestInterface $request): ?Response => new Response(503);
        $this->refuses(fn() => $this->edgeSync()->disconnect(), '503');
        self::assertNotNull(EdgeSync::state());
    }

    public function testTwoProcessesThatRenewAtOnce(): void
    {
        $this->experiment();
        $this->signIn();
        $this->expire();
        $slow = false;
        $this->cloud->before = function(RequestInterface $request) use (&$slow): ?Response {
            if (!$slow && str_contains((string)$request->getUri(), 'oauth2/token')) {
                $slow = true; // The other one is first, and Cloudflare replaces the refresh token
                (new CloudflareLogin($this->cloud->client()))->token();
            }
            return null;
        };
        $this->edgeSync()->sync(true);
        self::assertTrue($slow);
        self::assertEmpty(EdgeSync::state()['error']);
        self::assertCount(1, $this->cloud->refresh);
    }

    public function testACopyWithItsOwnAddressMustSignInItself(): void
    {
        $this->experiment();
        $this->signIn();
        $this->expire();
        $asked = $this->cloud->signIns;
        $changes = $this->cloud->changes;
        $live = $this->fetch;
        $this->fetch = static fn(string $url): string => str_contains($url, '//staging.') ? $live($url) : EdgeSync::NOT_ASKED;
        $this->site->setBaseUrl('https://staging.edge.test/');
        $this->refuses(fn() => $this->edgeSync()->connect(), 'Connect to Cloudflare again');
        self::assertSame($asked, $this->cloud->signIns);
        self::assertSame($changes, $this->cloud->changes);
    }

    public function testDisconnectingOneOfTwoInstallsKeepsTheOthersAccess(): void
    {
        $this->experiment();
        $other = clone $this->site;
        $other->id = $this->siteId + 100;
        $other->setBaseUrl("https://{$this->host}/other/");
        $sites = $this->createMock(\craft\services\Sites::class);
        $sites->method('getAllSites')->willReturn([$this->site, $other]);
        $sites->method('getSiteById')->willReturnCallback(fn($id) => (int)$id === $this->siteId ? $this->site : $other);
        $sites->method('getPrimarySite')->willReturn($this->site);
        $sites->method('getCurrentSite')->willReturn($this->site);
        Craft::$app->set('sites', $sites);
        $this->signIn();
        $live = $this->fetch;
        $this->fetch = static fn(string $url): string => str_contains($url, '/other/') ? EdgeSync::NOT_ASKED : $live($url);
        $this->edgeSync()->disconnect();
        self::assertFalse(CloudflareLogin::exists());
        self::assertNotContains('revoke', array_column($this->cloud->signIns, 'what'));
        self::assertCount(1, $this->cloud->workers);
    }

    public function testAnApprovalIsNeverLostToARunningUpdate(): void
    {
        $asked = $this->start();
        $verifier = CloudflareLogin::verifier($asked['state']);
        $mutex = $this->createMock(\yii\mutex\Mutex::class);
        $mutex->expects(self::once())->method('acquire')->with(self::anything(), 60)->willReturn(false);
        Craft::$app->set('mutex', $mutex);
        $this->refuses(fn() => $this->edgeSync()->connect(
            static fn(CloudflareLogin $login) => $login->finish('the-code', $verifier)
        ), 'Another Cloudflare update is running');
    }

    public function testFollowsTheActionTriggerAndRefusesStrictCookies(): void
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $this->configure($config, ['actionTrigger' => 'do']);
        $state = json_decode(base64_decode(strtr($this->start()['state'], '-_', '+/')), true);
        self::assertStringContainsString('do/abtestcraft/edge/connected', $state['to']);
        $this->configure($config, ['sameSiteCookieValue' => 'Strict']);
        $this->refuses(fn() => CloudflareLogin::start(), 'Use a token');
    }
}
