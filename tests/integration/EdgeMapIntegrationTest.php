<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use livehand\abtestcraft\tests\Support\EdgeCase;
use craft\mutex\Mutex;
use livehand\abtestcraft\edge\EdgeBundle;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgePolicy;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\edge\EdgeRefusals;
use livehand\abtestcraft\records\TestDescendantRecord;
use livehand\abtestcraft\services\CascadeService;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\versioncache\Generations;
use yii\caching\ArrayCache;
use yii\mutex\FileMutex;

final class EdgeMapIntegrationTest extends EdgeCase
{
    /** @group needs-blitz */
    public function testEveryPolicyGate(): void
    {
        $this->requireBlitz();
        $active = fn() => EdgePolicy::effective($this->plugin);
        foreach (['edgeMode' => false, 'versionCache' => false, 'edgeMinutes' => 0] as $key => $bad) {
            $old = $this->settings->$key;
            $this->settings->$key = $bad;
            self::assertFalse($active(), $key);
            $this->settings->$key = $old;
        }
        $this->settings->edgeMinutes = 121;
        self::assertFalse($active());
        $this->settings->edgeMinutes = 120;
        self::assertTrue($active());
        putenv('ABTESTCRAFT_EDGE_SECRET');
        self::assertFalse($active());
        putenv('ABTESTCRAFT_EDGE_SECRET=' . self::encoded(random_bytes(31)));
        self::assertFalse($active());
        putenv('ABTESTCRAFT_EDGE_SECRET=' . self::encoded($this->key));
        $this->site->setBaseUrl('http://edge.test/');
        self::assertFalse($active());
        $this->site->setBaseUrl('https://edge.test/fr/');
        $routing = $this->plugin->routing;
        try {
            $this->plugin->set('routing', new class extends RoutingService {});
            self::assertFalse($active());
        } finally {
            $this->plugin->set('routing', $routing);
        }
        $this->blitz->settings->esiEnabled = true;
        self::assertFalse($active());
        $this->blitz->settings->esiEnabled = false;
        self::assertTrue($active());
    }

    public function testDirectThenNearestThenAncestor(): void
    {
        $child = $this->page(4)->id;
        $owner = fn() => EdgeMap::owner($this->plugin, $child, $this->siteId)?->id;
        self::assertNull($owner());
        foreach ([2 => 0, 1 => 2] as $depth => $index) {
            $test = $this->experiment($index);
            $link = new TestDescendantRecord();
            $link->testId = $test->id;
            $link->siteId = $this->siteId;
            $link->controlEntryId = $test->controlEntryId;
            $link->variantAncestorId = $this->page($index + 1)->id;
            $link->descendantEntryId = $child;
            $link->depth = $depth;
            self::assertTrue($link->save(false));
            self::assertSame($test->id, $owner());
        }
        self::assertSame($this->experiment(4)->id, $owner());
        self::assertNull(EdgeMap::owner($this->plugin, $this->page(1)->id, $this->siteId));
    }

    private function body(): ?string
    {
        return EdgeMap::body($this->plugin, EdgeProtocol::site());
    }

    private function map(): array
    {
        $body = $this->body();
        self::assertNotNull($body);
        self::assertLessThanOrEqual(524288, strlen($body));
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testWorkerEnvelopeAndConsentAliases(): void
    {
        $this->settings->consentCookie = 'custom';
        $this->settings->consentCookieName = 'choice.analytics';
        $this->snapshot();
        $map = $this->map();
        $config = Craft::$app->getConfig()->getGeneral();
        foreach ([
            'protocol' => 1, 'kid' => '1', 'build' => 'abtc1.1', 'plugin' => $this->plugin->version,
            'host' => $this->host, 'site' => (string)$this->siteId, 'base' => $this->base,
            'cp' => "/fr/$config->cpTrigger/", 'action' => "/fr/$config->actionTrigger/",
            'paths' => [], 'tests' => [], 'truncated' => false,
        ] as $key => $value) {
            self::assertSame($value, $map[$key], $key);
        }
        self::assertIsInt($map['issued']);
        self::assertLessThanOrEqual(time(), $map['issued']);
        self::assertGreaterThan(time(), $map['validUntil']);
        self::assertSame(60, $map['validUntil'] - $map['issued']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $map['policy']);
        $cookies = $map['cookies'];
        self::assertNotEmpty($cookies['session']);
        self::assertNotEmpty($cookies['identity']);
        self::assertSame(30, $cookies['minutes']);
        self::assertSame($this->settings->cookieDuration, $cookies['days']);
        self::assertContains('choice.analytics', $cookies['consent']);
        self::assertContains('choice_analytics', $cookies['consent']);
    }

    /** @group needs-blitz */
    public function testOnlyCacheablePathsAndBoundedOwners(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $uri = $this->page()->uri;
        $uris = [$uri, $this->page(1)->uri, 'x?bad', '__abtestcraft-x', 'no/such/page'];
        $this->snapshot($uris);
        $map = $this->map();
        $path = EdgeMap::path(EdgeProtocol::site(), $uri);
        self::assertSame([$path => (string)$test->id], $map['paths']);
        self::assertSame([
            'code' => substr(str_replace('-', '', $test->uid), 0, 12),
            'cookie' => "_abtestcraft_{$this->siteId}_{$test->handle}",
            'labels' => ['control', 'variant'], 'g' => Generations::read($test->id),
            'updated' => dechex($test->dateUpdated->getTimestamp()),
        ], $map['tests'][$test->id]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $map['tests'][$test->id]['g']);

        // Put a single real row on either side of the byte budget without creating thousands of entries.
        $build = new \ReflectionMethod(EdgeMap::class, 'build');
        foreach ([520000 => false, 524100 => true] as $length => $full) {
            $result = $build->invoke(null, $this->plugin, EdgeProtocol::site(), [$uri => true],
                ['padding' => str_repeat('x', $length)]);
            self::assertSame($full, $result['truncated']);
            self::assertCount($full ? 0 : 1, (array)$result['paths']);
        }
        $this->configure($this->blitz->settings, ['excludedUriPatterns' => [
            ['uriPattern' => '.*__abtestcraft-.*'],
        ]]);
        $this->snapshot([$uri]);
        self::assertSame([], $this->map()['paths']);
    }

    /** @group needs-blitz */
    public function testMixedCaseAddressUsesOnlyTheCanonicalSpelling(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $uri = 'shop/CaMpaign';
        Craft::$app->db->createCommand()->update('{{%elements_sites}}', ['uri' => $uri],
            ['elementId' => $this->page()->id, 'siteId' => $this->siteId])->execute();
        $this->snapshot([strtolower($uri)]);
        self::assertSame([EdgeMap::path(EdgeProtocol::site(), $uri) => (string)$test->id], $this->map()['paths']);
    }

    public function testDiagnosticsExplainsTheQueueWaitUntilTheJobStarts(): void
    {
        $this->snapshot();
        $key = CascadeService::QUEUED_REBUILD_KEY . '12';
        $this->plugin->state->set($key, '{}');
        self::assertNull($this->body());
        self::assertStringContainsString('Run the Craft queue', EdgeBundle::summary($this->siteId));
        $this->plugin->state->set($key, '');
        self::assertStringNotContainsString('Run the Craft queue', EdgeBundle::summary($this->siteId));
    }

    /** @group needs-blitz */
    public function testDisabledLabelAndEndedOwnerLeaveTheMap(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $this->snapshot([$this->page()->uri]);
        $first = $this->map()['tests'][$test->id];
        Craft::$app->db->createCommand()->update('{{%abtestcraft_variants}}',
            ['disabledAt' => gmdate('Y-m-d H:i:s')], ['testId' => $test->id])->execute();
        $this->plugin->variants->forget($test->id);
        Generations::rotate($test->id);
        $second = $this->map()['tests'][$test->id];
        self::assertSame(['control'], $second['labels']);
        self::assertNotSame($first['g'], $second['g']);
        Craft::$app->db->createCommand()->update('{{%abtestcraft_tests}}',
            ['status' => 'completed'], ['id' => $test->id])->execute();
        Generations::rotate($test->id);
        self::assertSame([], $this->map()['paths']);
    }

    /** @group needs-blitz */
    public function testRefusalExpiresByClockOrGenerationAndLeavesNeighboursAlone(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $child = $this->page(4);
        $link = new TestDescendantRecord();
        $link->testId = $test->id;
        $link->siteId = $this->siteId;
        $link->controlEntryId = $test->controlEntryId;
        $link->variantAncestorId = $this->page(1)->id;
        $link->descendantEntryId = $child->id;
        $link->depth = 1;
        self::assertTrue($link->save(false));
        $this->snapshot([$this->page()->uri, $child->uri]);
        $all = $this->map()['paths'];
        self::assertCount(2, $all);
        $path = EdgeMap::path(EdgeProtocol::site(), $child->uri);
        $key = 'edgeRefusals.' . $this->siteId;
        $state = $this->plugin->state;
        $remember = fn() => EdgeRefusals::remember($this->siteId, $path, $test->id, Generations::read($test->id), 'session');
        $start = time();
        $remember();
        $row = json_decode($state->get($key), true);
        self::assertGreaterThanOrEqual($start + 3600, $row[$path]['until']);
        self::assertLessThanOrEqual(time() + 3600, $row[$path]['until']);
        self::assertSame(array_diff_key($all, [$path => true]), $this->map()['paths']);
        $row[$path]['until'] = time();
        $state->set($key, json_encode($row));
        self::assertSame($all, $this->map()['paths']);
        $remember();
        self::assertCount(1, $this->map()['paths']);
        Generations::rotate($test->id);
        self::assertSame($all, $this->map()['paths']);
        self::assertStringNotContainsString($path, EdgeBundle::summary($this->siteId));
    }

    /** @group needs-blitz */
    public function testRefusedLastPathStillAllowsOtherTestsForTheSameVisitor(): void
    {
        $this->requireBlitz();
        $first = $this->experiment();
        $this->experiment(2);
        $this->snapshot([$this->page()->uri, $this->page(2)->uri]);
        $all = $this->map();
        self::assertCount(2, $all['paths']);
        $path = EdgeMap::path(EdgeProtocol::site(), $this->page()->uri);
        EdgeRefusals::remember($this->siteId, $path, $first->id, Generations::read($first->id), 'session');
        $filtered = $this->map();
        self::assertSame(array_diff_key($all['paths'], [$path => true]), $filtered['paths']);
        // Worker select() validates every assignment in a visitor's grant, even on another test's page.
        self::assertSame($all['tests'], $filtered['tests']);
    }

    public function testRefusalCapDropsOldestAndIsPerSite(): void
    {
        $this->snapshot();
        $g = Generations::read(1);
        $state = $this->plugin->state;
        $key = 'edgeRefusals.' . $this->siteId;
        $rows = [];
        foreach (range(1, 500) as $i) {
            $rows["/a$i"] = ['test' => 1, 'g' => $g, 'reason' => 'cookie', 'until' => time() + $i + 60];
        }
        $state->set($key, json_encode($rows));
        EdgeRefusals::remember($this->siteId, '/A501', 1, $g, 'session');
        $rows = json_decode($state->get($key), true);
        self::assertCount(500, $rows);
        self::assertArrayNotHasKey('/a1', $rows);
        self::assertArrayHasKey('/A501', $rows);
        self::assertSame([], EdgeRefusals::active($this->siteId + 1));
    }

    public function testSnapshotLimit(): void
    {
        $uris = array_map(fn($i) => "missing-edge/$i", range(1, 2000));
        $this->snapshot($uris);
        self::assertTrue($this->map()['truncated']);
        array_pop($uris);
        $this->snapshot($uris);
        self::assertFalse($this->map()['truncated']);
    }

    public function testPendingRebuildStaleConfigurationAndMidBuildRevision(): void
    {
        $cache = new class extends ArrayCache {
            public bool $failConfig = false;
            public bool $rotate = false;
            public int $maps = 0;

            public function set($key, $value, $duration = null, $dependency = null): bool
            {
                if ($this->failConfig && $key === 'abtestcraft.version.configuration') {
                    return false;
                }
                if (str_starts_with($key, 'abtc.edge.')) {
                    $this->maps++;
                }
                return parent::set($key, $value, $duration, $dependency);
            }

            public function get($key): mixed
            {
                if ($this->rotate && str_starts_with($key, 'abtc.edge.')) {
                    $this->rotate = false;
                    Generations::rotate();
                }
                return parent::get($key);
            }
        };
        Craft::$app->set('cache', $cache);
        $this->snapshot();
        $old = $this->map();
        $queued = CascadeService::QUEUED_REBUILD_KEY . '1';
        $this->plugin->state->set($queued, '{}');
        self::assertNull($this->body());
        // RebuildCascadeJob clears the value, leaving the row in place.
        $this->plugin->state->set($queued, '');
        self::assertSame($old['policy'], $this->map()['policy']);
        $this->snapshot();
        $this->settings->edgeMinutes++;
        $cache->failConfig = true;
        self::assertNull($this->body());
        $cache->failConfig = false;
        $cache->rotate = true;
        self::assertNull($this->body());
        self::assertSame(1, $cache->maps);
        self::assertNotSame($old['policy'], $this->map()['policy']);
        self::assertSame(2, $cache->maps);
    }

    public function testOnlyOneColdBuilderPerSite(): void
    {
        $this->snapshot();
        $dir = sys_get_temp_dir() . '/abtc-' . bin2hex(random_bytes(8));
        $driver = fn() => new FileMutex(['mutexPath' => $dir, 'autoRelease' => false]);
        $other = $driver();
        $mutex = new Mutex(['mutex' => $driver(), 'autoRelease' => false]);
        Craft::$app->set('mutex', $mutex);
        $lock = 'abtestcraft-edge-map-' . $this->siteId;
        try {
            self::assertTrue($other->acquire($lock));
            self::assertNull($this->body());
            self::assertNull($this->body(), 'A blocked builder must not populate the cache');
            self::assertTrue($other->release($lock));
            $cold = $this->map();
            // Craft defers releases until the transaction ends. Flush only its queued releases.
            $mutex->releaseQueuedLocks();
            self::assertTrue($other->acquire($lock), 'Builder released the lock');
            self::assertSame($cold['policy'], $this->map()['policy']);
        } finally {
            $other->release($lock);
            if ($mutex->isAcquired($lock)) {
                $mutex->release($lock);
                $mutex->releaseQueuedLocks();
            }
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }
}
