<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\helpers\App;
use GuzzleHttp\Client;
use livehand\abtestcraft\tests\Support\EdgeSigning;

/**
 * Opt-in disposable Blitz fixture. The server and runner inherit a single ephemeral key.
 *
 * @group needs-blitz
 */
final class EdgeServedIntegrationTest extends Unit
{
    use EdgeSigning;

    private Client $client;
    private string $page;

    protected function _before(): void
    {
        $url = rtrim((string)App::env('ABTESTCRAFT_TEST_SITE_URL'), '/');
        $secret = getenv('ABTESTCRAFT_TEST_EDGE_SECRET');
        if (!$secret || !preg_match('~^http://(127\.0\.0\.1:\d+)(/[a-zA-Z0-9_/-]*)?$~D', $url, $parts)) {
            self::markTestSkipped('Requires a loopback edge test server and ABTESTCRAFT_TEST_EDGE_SECRET.');
        }
        $key = base64_decode(strtr($secret, '-_', '+/'), true);
        self::assertTrue(is_string($key) && strlen($key) === 32 && self::encoded($key) === $secret);
        $this->startSigning();
        $this->key = $key;
        $this->host = $parts[1];
        $this->base = ($parts[2] ?? '') . '/';
        $this->siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
        $this->page = $this->base . 'campaign';
        $this->client = new Client([
            'base_uri' => 'http://' . $this->host, 'allow_redirects' => false, 'proxy' => '',
            'http_errors' => false, 'timeout' => 15, 'headers' => ['Accept' => 'text/html', 'User-Agent' => 'Mozilla/5.0'],
        ]);
    }

    protected function _after(): void
    {
        if (isset($this->key)) {
            $this->stopSigning();
        }
    }

    public function testUnsignedFillActuallyEndsBeforeTheTemplate(): void
    {
        $url = $this->page . '?__abtc=__abtestcraft-1-control-123456789abc-g' . str_repeat('0', 32) . '-1';
        $response = $this->client->get($url);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
        self::assertStringContainsString('private', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    public function testTwigObservesPlainUrlOnBlitzMissAndHit(): void
    {
        if (!getenv('ABTESTCRAFT_TEST_EDGE_CAMPAIGN')) {
            self::markTestSkipped('Requires the cold campaign Twig probe on a disposable Blitz site.');
        }
        $path = $this->base . Craft::$app->getConfig()->getGeneral()->actionTrigger . '/abtestcraft/edge/map';
        $header = 'X-ABTestCraft-Edge';
        $response = $this->client->get($path, ['headers' => [$header => $this->signature('map', $path, scheme: 'http')]]);
        self::assertSame(200, $response->getStatusCode());
        $map = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $id = $map['paths'][$this->page];
        $row = $map['tests'][$id];
        foreach (['control', 'variant'] as $label) {
            $wire = $this->page . "?__abtc=__abtestcraft-$id-$label-{$row['code']}-g{$row['g']}-{$row['updated']}";
            $cold = null;
            foreach (['miss', 'hit'] as $expected) {
                $signature = $this->signature('copy', $wire, $this->page, scheme: 'http');
                $response = $this->client->get($wire, ['headers' => [$header => $signature]]);
                self::assertSame(200, $response->getStatusCode());
                self::assertSame($expected, $response->getHeaderLine('X-ABTestCraft-Cache'));
                self::assertFalse($response->hasHeader('Set-Cookie'));
                $body = (string)$response->getBody();
                self::assertStringContainsString("$this->page|http://$this->host$this->page||||", $body);
                self::assertStringNotContainsString('__abtc', strtolower($body));
                self::assertSame(1, substr_count($body, 'data-abtc-edge="1"'));
                $cold ??= $body;
                self::assertSame($cold, $body);
            }
        }
    }
}
