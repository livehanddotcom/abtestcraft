<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\web\Response;
use craft\web\Session;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\versioncache\VersionDiagnostics;
use livehand\abtestcraft\versioncache\VersionGuard;
use livehand\abtestcraft\versioncache\VersionSupport;
use yii\caching\ArrayCache;

final class VersionCacheCompatibilityTest extends Unit
{
    private Session $originalSession;

    protected function _before(): void
    {
        // Another integration test can leave a closed session ID in the same PHP process.
        // Each response here starts as a fresh guest request.
        $this->originalSession = Craft::$app->getSession();
        $this->setSession(false, '');
    }

    protected function _after(): void
    {
        Craft::$app->set('session', $this->originalSession);
    }

    private function setSession(bool $active, string $id): void
    {
        $session = $this->createMock(Session::class);
        $session->method('getIsActive')->willReturn($active);
        $session->method('getId')->willReturn($id);
        Craft::$app->set('session', $session);
    }

    public function testUnsupportedBlitzNeedsNoCacheComponents(): void
    {
        $settings = new Settings();
        self::assertFalse(VersionSupport::enabled($settings));
        $settings->setAttributes(['versionCache' => '1']);
        self::assertTrue($settings->validate(['versionCache']));
        self::assertTrue(VersionSupport::enabled($settings));
        self::assertNotNull(VersionSupport::reason(null));
        foreach (['5.9.12', '5.10.0', '5.10.1', '5.12.9'] as $version) {
            self::assertStringContainsString('5.12.10', VersionSupport::reason((object)compact('version')));
        }
        $blitz = (object)['version' => '5.17.1', 'settings' => (object)['cachingEnabled' => false]];
        self::assertStringContainsString('Enable Blitz', VersionSupport::reason($blitz));
        $blitz->settings->cachingEnabled = true;
        $blitz->settings->includedUriPatterns = ['.*'];
        $blitz->cacheStorage = new \stdClass();
        self::assertStringContainsString('file storage', VersionSupport::reason($blitz));
    }

    public function testOnlyCompletePublicDocumentsCanPopulateAKey(): void
    {
        $response = new Response();
        $response->content = '<html>Welcome</html>';
        $response->headers->set('Cache-Control', 'no-store');
        self::assertNull(VersionGuard::refusal($response, 'no-store'));
        self::assertSame('no-store', VersionGuard::refusal($response));
        $response->headers->set('Cache-Control', 'public, s-maxage=86400');
        $response->headers->set('CDN-Cache-Control', 'public');
        VersionGuard::makePrivate($response);
        self::assertSame('private, no-cache', $response->headers->get('Cache-Control'));
        self::assertSame('private, no-cache', $response->headers->get('CDN-Cache-Control'));
        foreach ([201, 204, 206, 301, 302, 304, 403, 404, 410, 500] as $status) {
            $response->setStatusCode($status);
            self::assertSame('status', VersionGuard::refusal($response));
        }
        $response->setStatusCode(200);
        foreach (['Location', 'X-Redirect', 'Content-Disposition', 'Content-Range'] as $name) {
            $response->headers->set($name, 'unexpected');
            self::assertSame('status', VersionGuard::refusal($response));
            $response->headers->remove($name);
        }
        $response->headers->set('Vary', 'Accept, Cookie');
        self::assertSame('vary', VersionGuard::refusal($response));
        $response->headers->remove('Vary');
        $response->headers->set('Content-Security-Policy', "style-src 'nonce-sample'");
        self::assertSame('nonce', VersionGuard::refusal($response));
    }

    public function testSessionOpenedDuringRenderPreventsStorage(): void
    {
        $response = new Response();
        self::assertNull(VersionGuard::refusal($response));
        $this->setSession(true, '');
        self::assertSame('session', VersionGuard::refusal($response));
    }

    public function testSessionClosedBeforeSaveStillPreventsStorage(): void
    {
        $response = new Response();
        self::assertNull(VersionGuard::refusal($response));
        $this->setSession(false, 'closed');
        self::assertSame('session', VersionGuard::refusal($response));
    }

    public function testOnlyBlitzStartupLineIsExemptFromNoStore(): void
    {
        $response = new Response();
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->add('Cache-Control', 'max-age=0');
        self::assertNull(VersionGuard::refusal($response, 'no-store'));
        self::assertSame('no-store', VersionGuard::refusal($response));
        $response->headers->add('Cache-Control', 'private');
        self::assertSame('private', VersionGuard::refusal($response, 'no-store'));
        $response->headers->add('Cache-Control', 'no-store');
        self::assertSame('no-store', VersionGuard::refusal($response, 'no-store'));
    }

    public function testAppendedNoStoreSurvivesPrivateResponseEnforcement(): void
    {
        $response = new Response();
        $response->headers->set('Cache-Control', 'private, no-cache');
        $response->headers->add('Cache-Control', 'no-store');
        $reason = VersionGuard::refusal($response);
        VersionGuard::makePrivate($response);
        self::assertSame(['no-store', 'private, no-cache, no-store'], [$reason, $response->headers->get('Cache-Control')]);
    }

    public function testVaryChecksEveryHeaderLine(): void
    {
        $response = new Response();
        $response->headers->set('Vary', 'Accept-Language');
        self::assertNull(VersionGuard::refusal($response));
        $response->headers->add('Vary', 'Cookie');
        self::assertSame('vary', VersionGuard::refusal($response));
    }

    public function testDiagnosticCountsAreSeparatePerSiteAndKeepOnlyFiveReasons(): void
    {
        $original = Craft::$app->getCache();
        $cache = new ArrayCache();
        Craft::$app->set('cache', $cache);
        try {
            $response = new Response();
            foreach (['request', 'uri-policy', 'preview', 'session', 'nonce', 'form'] as $reason) {
                VersionDiagnostics::record($response, 41, 'bypass', $reason);
            }
            VersionDiagnostics::record($response, 42, 'hit', 'stored');
            VersionDiagnostics::record($response, 41, 'miss', 'cold');
            $one = $cache->get('abtestcraft.version.usage.41');
            $two = $cache->get('abtestcraft.version.usage.42');
            self::assertSame(6, $one['bypass']);
            self::assertSame(1, $one['miss']);
            self::assertSame(0, $one['hit']);
            self::assertSame(1, $two['hit']);
            self::assertCount(5, $one['recent']);
            self::assertStringEndsWith('UTC form', $one['recent'][0]);
            self::assertStringEndsWith('UTC uri-policy', $one['recent'][4]);
            self::assertSame(Craft::$app->getConfig()->getGeneral()->devMode, $response->headers->has('X-ABTestCraft-Cache'));
        } finally {
            Craft::$app->set('cache', $original);
        }
    }
}
