<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Craft;
use craft\web\Request;
use livehand\abtestcraft\tests\Support\EdgeSigning;
use yii\web\HeaderCollection;
use Codeception\Test\Unit;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\models\Settings;

final class EdgeProtocolTest extends Unit
{
    use EdgeSigning;

    private mixed $original;

    protected function _before(): void
    {
        if (!class_exists(Craft::class)) {
            // Loading the CMS here would alias Craft::$app to the minimal Yii console app for
            // every subsequent unit test. Keep the site stub in its own nullable slot instead.
            class_alias(EdgeUnitContext::class, Craft::class);
        }
        $this->startSigning();
        $this->original = Craft::$app;
    }

    protected function _after(): void
    {
        Craft::$app = $this->original;
        $this->stopSigning();
    }

    public function testOptInAndLimits(): void
    {
        $settings = new Settings();
        self::assertFalse($settings->edgeMode);
        self::assertSame(30, $settings->edgeMinutes);
        foreach ([0 => false, 1 => true, 120 => true, 121 => false] as $minutes => $valid) {
            $settings->edgeMinutes = $minutes;
            self::assertSame($valid, $settings->validate(['edgeMinutes']));
        }
    }

    public function testCanonicalEncoding(): void
    {
        self::assertSame('-_8', EdgeProtocol::encode("\xfb\xff"));
        self::assertSame(43, strlen(EdgeProtocol::encode(str_repeat('x', 32))));
    }

    private function request(string $wire): Request
    {
        $_SERVER['REQUEST_URI'] = $wire;
        $request = $this->getMockBuilder(Request::class)->disableOriginalConstructor()
            ->onlyMethods(['getHeaders', 'getHostInfo', 'getRawBody', 'getIsGet'])->getMock();
        $request->method('getHeaders')->willReturn(new HeaderCollection());
        $request->method('getHostInfo')->willReturnCallback(fn() => 'https://' . $this->host);
        $request->method('getRawBody')->willReturnCallback(fn() => $_POST ? 'body' : '');
        $request->method('getIsGet')->willReturnCallback(fn() => $_SERVER['REQUEST_METHOD'] === 'GET');
        // The minimal unit application has no Sites service. No Craft database is needed here.
        Craft::$app = new class {
            public int $id = 7;

            public function getSites(): self
            {
                return $this;
            }

            public function getCurrentSite(): self
            {
                return $this;
            }

            public function getBaseUrl(): string
            {
                return 'https://edge.test/fr/';
            }
        };
        return $request;
    }

    public function testAllThreePurposesAndTheirBindings(): void
    {
        $page = '/fr/page';
        $wire = $page . '?__abtc=example';
        $request = $this->request($wire);
        foreach (['map', 'check', 'copy'] as $purpose) {
            $ordinary = $purpose === 'copy' ? $page : '-';
            $request->headers->set(EdgeProtocol::HEADER, $this->signature($purpose, $wire, $ordinary));
            self::assertTrue(EdgeProtocol::verify($request, $purpose, $wire, $ordinary));
            self::assertFalse(EdgeProtocol::verify($request, 'other', $wire, $ordinary));
            self::assertFalse(EdgeProtocol::verify($request, $purpose, $wire, '/fr/other'));
            self::assertFalse(EdgeProtocol::verify($request, $purpose, '/fr/wrong', $ordinary));
        }
        foreach ([
            $this->signature('copy', $wire, $page, -301),
            $this->signature('copy', $wire, $page, 310),
            $this->signature('copy', $wire, $page, build: 'other'),
            $this->signature('copy', $wire, $page, kid: '2'),
            $this->signature('copy', '/fr/other', $page),
            '', '1.1.bad', $this->signature('copy', $wire, $page) . '.extra',
        ] as $bad) {
            $request->headers->set(EdgeProtocol::HEADER, $bad);
            self::assertFalse(EdgeProtocol::verify($request, 'copy', $wire, $page));
        }
    }

    public function testOnlyBareGetForTheConfiguredHost(): void
    {
        $wire = '/fr/map';
        $request = $this->request($wire);
        $request->headers->set(EdgeProtocol::HEADER, $this->signature('map', $wire, offset: 299));
        $valid = fn() => EdgeProtocol::verify($request, 'map', $wire);
        self::assertTrue($valid());
        foreach (['Cookie', 'Authorization'] as $name) {
            $request->headers->set($name, 'unexpected');
            self::assertFalse($valid());
            $request->headers->remove($name);
        }
        $_COOKIE['session'] = '1';
        self::assertFalse($valid());
        $_COOKIE = [];
        $_POST = ['x'];
        self::assertFalse($valid());
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        self::assertFalse($valid());
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertTrue($valid());
        $this->host = 'elsewhere.test';
        self::assertFalse($valid());
    }
}

final class EdgeUnitContext extends \Yii
{
    public static $app;
}
