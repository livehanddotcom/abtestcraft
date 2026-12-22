<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use livehand\abtestcraft\tests\Support\EdgeCase;
use craft\elements\User;
use craft\services\Sites;
use craft\services\Config;
use yii\web\MethodNotAllowedHttpException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\controllers\EdgeController;
use livehand\abtestcraft\edge\EdgeBundle;
use livehand\abtestcraft\edge\EdgeOutput;
use livehand\abtestcraft\edge\EdgeProtocol;
use yii\web\BadRequestHttpException;
use yii\web\HttpException;

final class EdgeControllerIntegrationTest extends EdgeCase
{
    private function controller(): EdgeController
    {
        return new EdgeController('edge', $this->plugin);
    }

    private function mapPath(): string
    {
        return $this->base . Craft::$app->getConfig()->getGeneral()->actionTrigger . '/abtestcraft/edge/map';
    }

    public function testMapDenialsAreIndistinguishable(): void
    {
        $path = $this->mapPath();
        $this->snapshot();
        foreach (['missing', 'wrong', 'off'] as $case) {
            $this->web($path);
            if ($case !== 'missing') {
                $this->request->headers->set(EdgeProtocol::HEADER, $this->signature($case === 'off' ? 'map' : 'check', $path));
            }
            $this->settings->edgeMode = $case !== 'off';
            $response = $this->controller()->actionMap();
            self::assertSame(404, $response->statusCode);
            self::assertSame('', $response->data);
            self::assertFalse($response->headers->has('X-ABTestCraft-Proof'));
            self::assertSame('private, no-cache, no-store', $response->headers->get('Cache-Control'));
        }
    }

    /** @group needs-blitz */
    public function testMapProofBindsFreshNonceAndExactJson(): void
    {
        $this->requireBlitz();
        $this->snapshot();
        $path = $this->mapPath();
        $previous = null;
        for ($i = 0; $i < 2; $i++) {
            $this->web($path);
            $signed = $this->signature('map', $path);
            $this->request->headers->set(EdgeProtocol::HEADER, $signed);
            $response = $this->controller()->actionMap();
            self::assertSame(200, $response->statusCode);
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            self::assertSame('private, no-cache, no-store', $response->headers->get('Cache-Control'));
            self::assertSame($this->host, json_decode($response->data, true, flags: JSON_THROW_ON_ERROR)['host']);
            self::assertFalse(Craft::$app->getSession()->getIsActive());
            self::assertCount(0, $response->cookies);
            self::assertFalse($response->headers->has('Set-Cookie'));
            $proof = $response->headers->get('X-ABTestCraft-Proof');
            self::assertSame($this->mac(['ABTC1/map-result', explode('.', $signed)[3], $this->host,
                $this->siteId, $this->base, 'abtc1.1', '1', hash('sha256', $response->data)]), $proof);
            self::assertNotSame($previous, $proof);
            $previous = $proof;
        }
    }

    private function cp(bool $admin, bool $cp, string $method): EdgeController
    {
        $this->web('/admin/actions/abtestcraft/edge/check', $method);
        $this->request->setIsCpRequest($cp);
        Craft::$app->getUser()->setIdentity(new User(['id' => 1, 'admin' => $admin]));
        return $this->controller();
    }

    public function testAdminCpAndPostRequired(): void
    {
        $this->onlyRoute('127.0.0.1');
        foreach (['actionDownload', 'actionCheck', 'actionConnect', 'actionSync', 'actionDisconnect', 'actionSignIn',
            'actionConnected'] as $method) {
            foreach ([[true, false, 400], [false, true, 403]] as [$admin, $cp, $status]) {
                try {
                    $this->cp($admin, $cp, 'POST')->$method();
                    self::fail($method);
                } catch (HttpException $e) {
                    self::assertSame($status, $e->statusCode);
                }
            }
        }
        $this->expectException(MethodNotAllowedHttpException::class);
        $this->cp(true, true, 'GET')->actionCheck();
    }

    public function testLiveAnswersOnlyTheValueInItsOwnDatabase(): void
    {
        $this->web('/actions/abtestcraft/edge/live');
        $response = $this->controller()->actionLive(hash('sha256', 'mine'));
        self::assertSame([404, 'other'], [$response->statusCode, $response->data]);
        $this->plugin->state->set('cloudflareProof.' . substr(hash('sha256', 'mine'), 0, 16), 'mine|' . time());
        $response = $this->controller()->actionLive(hash('sha256', 'mine'));
        self::assertSame(200, $response->statusCode);
        self::assertStringStartsWith(hash('sha256', 'abtc-live|mine') . '.', $response->data);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(404, $this->controller()->actionLive('')->statusCode);
    }

    public function testSignInAndTheWayBack(): void
    {
        $this->configure(Craft::$app->getConfig()->getGeneral(), ['baseCpUrl' => 'https://cp.edge.test/', 'omitScriptNameInUrls' => true]);
        // As in Craft's own configuration
        Craft::$app->getSession()->attachBehavior('session', \craft\behaviors\SessionBehavior::class);
        $answer = $this->cp(true, true, 'POST')->actionSignIn();
        self::assertStringContainsString('HTTPS', $answer->data['message']);
        putenv('ABTESTCRAFT_CLOUDFLARE_CLIENT=our-app');
        try {
            $answer = $this->cp(true, true, 'POST')->actionSignIn();
            self::assertStringStartsWith('https://dash.cloudflare.com/oauth2/auth?', $answer->data['url']);
            $response = $this->cp(true, true, 'GET')->actionConnected('a-code', 'a-state-nobody-asked-for');
            self::assertSame(302, $response->statusCode);
            self::assertStringContainsString('/settings/plugins/abtestcraft', $response->headers->get('Location'));
            self::assertStringNotContainsString('a-code', $response->headers->get('Location'));
            self::assertStringContainsString('wasn\'t asked for here', (string)Craft::$app->getSession()->getError());
            self::assertFalse(\livehand\abtestcraft\edge\CloudflareLogin::exists());
        } finally {
            putenv('ABTESTCRAFT_CLOUDFLARE_CLIENT');
        }
    }

    public function testCheckRejectsMissingCsrfBeforeDispatch(): void
    {
        $controller = $this->cp(true, true, 'POST');
        $this->request->enableCsrfValidation = true;
        $this->request->setBodyParams([]);
        self::assertTrue($controller->enableCsrfValidation);
        $this->expectException(BadRequestHttpException::class);
        $controller->beforeAction($controller->createAction('check'));
    }

    private function onlyRoute(string $host): void
    {
        $this->site->setBaseUrl("https://$host/fr/path_1-x/");
        $sites = $this->createMock(Sites::class);
        $sites->method('getAllSites')->willReturn([$this->site]);
        $sites->method('getSiteByHandle')->willReturn($this->site);
        $sites->method('getPrimarySite')->willReturn($this->site);
        $sites->method('getSiteById')->willReturn($this->site);
        $sites->method('getCurrentSite')->willReturn($this->site);
        Craft::$app->set('sites', $sites);
    }

    public function testDownloadEmbedsJsonAndRejectsNonCanonicalHost(): void
    {
        $controller = $this->cp(true, true, 'GET');
        $this->onlyRoute('xn--bcher-kva.test');
        $script = file_get_contents(dirname(__DIR__, 2) . '/src/resources/edge/worker.mjs');
        [$start, $end] = explode('__ABTC_ROUTES__', $script);
        $bundle = $controller->actionDownload()->content;
        self::assertStringStartsWith($start, $bundle);
        self::assertStringEndsWith($end, $bundle);
        $json = substr($bundle, strlen($start), -strlen($end));
        $routes = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('xn--bcher-kva.test', $routes[0]['host']);
        self::assertSame('/fr/path_1-x/', $routes[0]['base']);
        self::assertSame((string)$this->siteId, $routes[0]['site']);
        $this->site->setBaseUrl('https://bücher.test/');
        $this->expectExceptionMessage('Use a canonical HTTPS site URL.');
        EdgeBundle::render();
    }

    public function testHttpSiteClearsEarlierSuccessAndDoesNotBlockOtherChecks(): void
    {
        $controller = $this->cp(true, true, 'POST');
        $bad = clone $this->site;
        $bad->id = $this->siteId + 10;
        $bad->name = 'Newsroom';
        $bad->setBaseUrl('http://news.example.test/');
        $this->site->setBaseUrl('https://192.168.1.1/');
        $sites = $this->createMock(Sites::class);
        $sites->method('getAllSites')->willReturn([$bad, $this->site]);
        $sites->method('getCurrentSite')->willReturn($this->site);
        $sites->method('getSiteById')->willReturnCallback(fn($id) => $id === $bad->id ? $bad : $this->site);
        Craft::$app->set('sites', $sites);
        foreach ([$this->siteId, $bad->id] as $id) {
            Craft::$app->getCache()->set("abtc.check.$id", 'Two versions verified.');
        }
        $message = $controller->actionCheck()->data['message'];
        self::assertStringContainsString('Newsroom', $message);
        self::assertStringContainsString('HTTPS', $message);
        self::assertStringContainsString("Site $this->siteId. Check failed. Verify the route", $message);
        self::assertStringContainsString('unavailable', EdgeBundle::summary($bad->id));
        self::assertStringNotContainsString('Newsroom', EdgeBundle::summary($bad->id, true));
        $bad->setBaseUrl('https://news.example.test/');
        foreach ([$this->siteId, $bad->id] as $id) {
            self::assertStringNotContainsString('Two versions verified', EdgeBundle::summary($id));
        }
    }

    public function testHttpSiteExplainsWhyTheWorkerCannotBeDownloaded(): void
    {
        $controller = $this->cp(true, true, 'GET');
        $this->onlyRoute('edge.test');
        $this->site->setBaseUrl('http://edge.test/');
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('HTTPS');
        $controller->actionDownload();
    }

    public function testDownloadRefusesChangedBytes(): void
    {
        $controller = $this->cp(true, true, 'GET');
        // The bundle must still be checked first, even when a site's address also needs fixing.
        $this->onlyRoute('edge.test');
        $this->site->setBaseUrl('http://edge.test/');
        EdgeOutput::$changeBundle = true;
        $this->expectExceptionMessage('Worker bundle mismatch.');
        $controller->actionDownload();
    }

    public function testCheckRejectsPrivateAddress(): void
    {
        $this->onlyRoute('192.168.1.1');
        $this->expectExceptionMessage('Use a public HTTPS hostname.');
        EdgeBundle::check($this->siteId);
    }

    public function testCheckRequiresProofAndReportsEachStatusWithoutNetworking(): void
    {
        // TEST-NET-1 avoids DNS. Inject at the config boundary, including on Craft 5.0.
        $host = '192.0.2.1';
        $this->onlyRoute($host);
        $status = '';
        $tried = null;
        $handler = function($request, array $options) use (&$status, &$tried, $host) {
            $base = '/fr/path_1-x/';
            self::assertSame("https://$host" . $base . '_abtc-edge-check', (string)$request->getUri());
            self::assertFalse($options['allow_redirects']);
            self::assertSame('', $options['proxy']);
            self::assertSame(["$host:443:$host"], $options['curl'][CURLOPT_RESOLVE]);
            [, , $time, $nonce, $mac] = explode('.', $request->getHeaderLine(EdgeProtocol::HEADER));
            self::assertSame($this->mac(['ABTC1', 'check', '1', $time, $nonce, 'GET', 'https', $host,
                $this->siteId, $base, $base . '_abtc-edge-check', '-', 'abtc1.1']), $mac);
            $body = json_encode(['status' => $status, 'tried' => $tried, 'age' => 3, 'bytes' => 502, 'count' => 2]);
            $proof = $this->mac(['ABTC1/check-result', $nonce, $host, $this->siteId, $base,
                'abtc1.1', '1', hash('sha256', $body)]);
            $headers = $status === 'missing' ? [] : ['X-ABTestCraft-Proof' => $status === 'wrong' ? 'bad' : $proof];
            return new FulfilledPromise(new Response(200, $headers, $body));
        };
        $original = Craft::$app->getConfig();
        $config = $this->createMock(Config::class);
        $config->method('getGeneral')->willReturn($original->getGeneral());
        $config->method('getConfigFromFile')->willReturnCallback(
            fn($name) => $name === 'guzzle' ? ['handler' => $handler] : $original->getConfigFromFile($name)
        );
        Craft::$app->set('config', $config);
        try {
            self::assertSame($handler, Craft::createGuzzleClient()->getConfig('handler'));
            foreach (['missing', 'wrong'] as $status) {
                try {
                    EdgeBundle::check($this->siteId);
                    self::fail($status);
                } catch (\RuntimeException $e) {
                    self::assertSame('Worker proof missing.', $e->getMessage());
                }
                self::assertFalse(Craft::$app->getCache()->get('abtc.check.' . $this->siteId));
            }
            foreach ([
                'verified' => 'Two versions verified.',
                'second-failed' => "Second copy failed. Set Cloudflare's Caching Level to Standard and check again.",
                'no-pair' => 'No page with two active versions. Delivery unverified.',
                'failed' => 'Copy unavailable. Check Blitz and page eligibility.',
            ] as $status => $message) {
                self::assertSame("abtc1.1 Key 1. Map age 3s, 502 bytes, 2 paths. $message", EdgeBundle::check($this->siteId));
                self::assertStringContainsString($message, EdgeBundle::summary($this->siteId));
            }
            $this->snapshot();
            $path = '/fr/path_1-x/cart';
            $good = '/fr/path_1-x/News';
            $generation = \livehand\abtestcraft\versioncache\Generations::read(7);
            \livehand\abtestcraft\edge\EdgeRefusals::remember($this->siteId, $path, 7, $generation, 'session');
            $tried = [$path, $good];
            $status = 'verified';
            $result = EdgeBundle::check($this->siteId);
            self::assertStringContainsString('Two versions verified.', $result);
            self::assertStringContainsString($good, $result);
            self::assertStringContainsString($path, $result);
            self::assertStringNotContainsString('No page with two versions', $result);
            self::assertStringNotContainsString($good, EdgeBundle::summary($this->siteId, true));
            foreach (['no-pair' => [], 'fill-failed' => [$path], 'second-failed' => [$good]] as $status => $tried) {
                $result = EdgeBundle::check($this->siteId);
                self::assertStringContainsString('No page with two versions that can be copied', $result);
                self::assertStringContainsString($path, $result);
                self::assertStringContainsString('starts a session', $result);
            }
            $status = 'incomplete';
            self::assertStringNotContainsString('No page with two versions', EdgeBundle::check($this->siteId));
            $status = 'verified';
            EdgeBundle::check($this->siteId);
            $status = 'missing';
            $result = $this->cp(true, true, 'POST')->actionCheck();
            self::assertStringContainsString("Site $this->siteId. Check failed", $result->data['message']);
            $summary = EdgeBundle::summary($this->siteId);
            self::assertStringContainsString('Check failed', $summary);
            self::assertStringNotContainsString('Two versions verified', $summary);
        } finally {
            Craft::$app->set('config', $original);
        }
    }

    public function testDiagnosticsStaySilentWhenOffAndNeverIncludeSecret(): void
    {
        $summary = EdgeBundle::summary($this->siteId);
        self::assertStringContainsString('Edge abtc1.1', $summary);
        self::assertFalse(str_contains($summary, self::encoded($this->key)) || str_contains($summary, $this->key));
        $this->settings->edgeMode = false;
        self::assertSame('', EdgeBundle::summary($this->siteId));
    }
}
