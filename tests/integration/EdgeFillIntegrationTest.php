<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use livehand\abtestcraft\tests\Support\EdgeCase;
use craft\events\TemplateEvent;
use craft\web\Response;
use craft\web\Session;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
use livehand\abtestcraft\edge\EdgeBundle;
use livehand\abtestcraft\edge\EdgeFill;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgeOutput;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\RoutingService;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionKey;
use yii\base\ExitException;
use yii\web\Cookie;

final class EdgeFillIntegrationTest extends EdgeCase
{
    private const PAGE = '/fr/page';
    private const SEGMENT = '__abtestcraft-9-control-123456789abc-g0123456789abcdef0123456789abcdef-acde';

    public function testRejectedCaptureEndsWithPrivateEmptyResponse(): void
    {
        if ($this->blitz) {
            $this->requireBlitz();
        }
        $wire = self::PAGE . '?__abtc=' . self::SEGMENT;
        foreach ([
            'extra' => $wire . '&a=1', 'uncounted' => str_replace('control', 'control-u', $wire),
            'label' => str_replace('control', 'variant4', $wire), 'key' => $wire . 'z',
            'wrong signature' => $wire, 'unsigned' => $wire, 'stale' => $wire, 'off' => $wire,
        ] as $case => $url) {
            $this->web($url);
            $this->settings->edgeMode = $case !== 'off';
            if ($case !== 'unsigned') {
                $signed = $case === 'wrong signature' ? $url . '1' : $url;
                $this->request->headers->set(EdgeProtocol::HEADER,
                    $this->signature('copy', $signed, self::PAGE, $case === 'stale' ? -301 : 0));
            }
            // Stop at send(), before Yii can end the entire Codeception process.
            $response = new class extends Response {
                public function send(): void
                {
                    throw new ExitException(0);
                }
            };
            $response->cookies->add(new Cookie(['name' => 'discard', 'value' => '1']));
            Craft::$app->set('response', $response);
            $app = Craft::$app;
            $state = $app->state;
            $app->state = $app::STATE_INIT;
            $cache = $this->cacheAttempt([]);
            try {
                EdgeFill::capture($this->request, $cache);
                self::fail($case);
            } catch (ExitException) {
                self::assertNull($cache->fill);
                self::assertSame(404, $response->statusCode, $case);
                self::assertSame('', $response->content);
                self::assertCount(0, $response->cookies);
                self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
            } finally {
                $app->state = $state;
            }
        }
    }

    /** @group needs-blitz */
    public function testCaptureRemovesTransportBeforeRendering(): void
    {
        $this->requireBlitz();
        $wire = self::PAGE . '?__abtc=' . self::SEGMENT;
        $this->web($wire);
        $_SERVER['HTTP_X_ABTESTCRAFT_EDGE'] = $this->signature('copy', $wire, self::PAGE);
        $this->request->headers->set(EdgeProtocol::HEADER, $_SERVER['HTTP_X_ABTESTCRAFT_EDGE']);
        $this->snapshot([$this->request->getPathInfo()]);
        $cache = $this->cacheAttempt([]);
        $general = Craft::$app->getConfig()->getGeneral();
        $caching = $general->enableTemplateCaching;
        $general->enableTemplateCaching = true;
        try {
            EdgeFill::capture($this->request, $cache);
            self::assertFalse($general->enableTemplateCaching, 'A fill must not read or write {% cache %} blocks');
        } finally {
            $general->enableTemplateCaching = $caching;
        }
        self::assertSame(self::SEGMENT, $cache->fill->segment);
        self::assertSame('control', $cache->fill->label);
        self::assertSame(self::PAGE, $cache->fill->page);
        self::assertSame([], $_GET);
        self::assertSame([], $_REQUEST);
        self::assertSame(self::PAGE, $_SERVER['REQUEST_URI']);
        self::assertSame('', $_SERVER['QUERY_STRING']);
        self::assertSame([], $this->request->getQueryParams());
        self::assertSame(self::PAGE, $this->request->getUrl());
        self::assertFalse($this->request->headers->has(EdgeProtocol::HEADER));
        self::assertArrayNotHasKey('HTTP_X_ABTESTCRAFT_EDGE', $_SERVER);
    }

    /**
     * A Worker's old map can still ask for a page whose test has ended. Nothing may render: Blitz or a Twig
     * `{% cache %}` block would keep the old version for the page's next ordinary visitor (R38 E-1, R39).
     *
     * @group needs-blitz
     */
    public function testOldMapFillEndsBeforeThePageRenders(): void
    {
        $this->requireBlitz();
        $this->snapshot([]);
        $wire = self::PAGE . '?__abtc=' . self::SEGMENT;
        $this->web($wire);
        $this->request->headers->set(EdgeProtocol::HEADER, $this->signature('copy', $wire, self::PAGE));
        $response = new class extends Response {
            public function send(): void
            {
                throw new ExitException(0);
            }
        };
        Craft::$app->set('response', $response);
        $app = Craft::$app;
        $state = $app->state;
        $app->state = $app::STATE_INIT;
        $general = $app->getConfig()->getGeneral();
        $caching = $general->enableTemplateCaching;
        $general->enableTemplateCaching = true;
        // Use the real startup state. The normal fixture preemptively blocks plain copies.
        $cache = new \livehand\abtestcraft\versioncache\VersionCache($this->plugin, $this->blitz);
        $cache->register();
        try {
            EdgeFill::capture($this->request, $cache);
            self::fail('The old fill went on to render');
        } catch (ExitException) {
            self::assertNull($cache->fill);
            self::assertSame(404, $response->statusCode);
            self::assertSame('', $response->content);
            self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
            self::assertTrue($general->enableTemplateCaching, 'The refusal ends the request instead');
        } finally {
            $app->state = $state;
            $general->enableTemplateCaching = $caching;
        }
    }

    /** A declined fill never reaches Twig: nothing renders, so nothing is left in the site's caches (R39). */
    public function testDeclinedFillSkipsTheRender(): void
    {
        $test = $this->experiment();
        $page = $this->page();
        $this->web(EdgeMap::path(EdgeProtocol::site(), $page->uri));
        Craft::$app->set('urlManager', clone Craft::$app->getUrlManager());
        Craft::$app->getUrlManager()->setMatchedElement($page);
        $key = VersionKey::forEdgeCopy(new Decision(Decision::IN_TEST, $test, 'control'), $this->siteId, $page->uri,
            Generations::read($test->id));
        $property = new \ReflectionProperty($this->plugin, 'versionCache');
        $previous = $property->getValue($this->plugin);
        try {
            foreach (['untested page', 'refused before render', 'no key', 'cold copy'] as $case) {
                $cache = $this->cacheAttempt(['page' => $page, 'uri' => $page->uri]);
                $cache->fill = new EdgeFill('/x', basename($key->uri), 'control');
                $event = new TemplateEvent(['template' => '_page', 'templateMode' => View::TEMPLATE_MODE_SITE,
                    'variables' => ['entry' => $page]]);
                if ($case === 'untested page') {
                    // Through the plugin's own hook, as Craft calls it before rendering the page.
                    $property->setValue($this->plugin, $cache);
                    $this->plugin->beforeRenderPage($event);
                } else {
                    if ($case !== 'no key') {
                        (new \ReflectionProperty($cache, 'key'))->setValue($cache, $key);
                    }
                    if ($case === 'refused before render') {
                        $cache->cancel('session');
                    }
                    $cache->skipDeclinedFill($event);
                }
                self::assertSame($case === 'cold copy', $event->isValid, $case);
            }
        } finally {
            $property->setValue($this->plugin, $previous);
        }
    }

    public function testCleanRefusesStateAndTransportLeaks(): void
    {
        $r = $this->response;
        $r->content = str_repeat('x', 524288);
        self::assertTrue(EdgeFill::clean($r));
        $r->content .= 'x';
        self::assertFalse(EdgeFill::clean($r));
        $r->content = 'prefix __AbTc suffix';
        self::assertFalse(EdgeFill::clean($r));
        $r->content = 'ok';
        foreach (['Location', 'Set-Cookie'] as $header) {
            $r->headers->set($header, 'unexpected');
            self::assertFalse(EdgeFill::clean($r));
            $r->headers->remove($header);
        }
        $r->cookies->add(new Cookie(['name' => 'x', 'value' => '1']));
        self::assertFalse(EdgeFill::clean($r));
        $r->cookies->removeAll();
        self::assertTrue(EdgeFill::clean($r));
        $session = $this->createMock(Session::class);
        $session->method('getIsActive')->willReturn(true);
        Craft::$app->set('session', $session);
        self::assertFalse(EdgeFill::clean($r));
    }

    public function testOnlyOneBeaconAndIndependentWorkerProof(): void
    {
        $fill = new EdgeFill(self::PAGE, self::SEGMENT, 'control');
        $beacon = $this->plugin->pageVisits->getBeaconScript();
        $r = $this->response;
        foreach (['plain', $beacon . $beacon, 'data-abtc-edge' . $beacon] as $bad) {
            $r->content = $bad;
            self::assertFalse($fill->seal($r, $this->plugin));
        }
        $r->content = '<body>' . $beacon . '</body>';
        $r->headers->set('ETag', 'old');
        self::assertTrue($fill->seal($r, $this->plugin));
        self::assertSame('<body><script data-abtc-edge="1">' . substr($beacon, 8) . '</body>', $r->content);
        self::assertFalse($r->headers->has('ETag'));
        $minted = $r->headers->get('X-ABTestCraft-Minted');
        self::assertLessThan(10, abs(time() - (int)$minted));
        self::assertSame($this->mac(['ABTC1/copy-result', '1', $this->host, $this->siteId, $this->base,
            'abtc1.1', self::PAGE, self::PAGE . '?__abtc=' . self::SEGMENT, $minted, 120, hash('sha256', $r->content)]),
            $r->headers->get('X-ABTestCraft-Proof'));
    }

    public function testMismatchedSegmentPathGenerationAndRevision(): void
    {
        $test = $this->experiment();
        $page = $this->page();
        $path = EdgeMap::path(EdgeProtocol::site(), $page->uri);
        $initial = new Decision(Decision::VISITOR, $test);
        $choice = new Decision(Decision::IN_TEST, $test, 'control');
        $generation = Generations::read($test->id);
        $key = VersionKey::forEdgeCopy($choice, $this->siteId, $page->uri, $generation);
        $segment = basename($key->uri);
        foreach (['valid', 'wrong segment', 'unmapped', 'stale revision', 'stale generation'] as $case) {
            $cache = $this->cacheAttempt(['page' => $page, 'uri' => $page->uri]);
            $cache->fill = new EdgeFill($case === 'unmapped' ? '/fr/other' : $path,
                $case === 'wrong segment' ? str_replace('control', 'variant', $segment) : $segment, 'control');
            if ($case === 'stale revision') {
                Generations::rotate($test->id + 1);
            } elseif ($case === 'stale generation') {
                Generations::rotate($test->id);
                $cache = $this->cacheAttempt(['page' => $page, 'uri' => $page->uri, 'fill' => $cache->fill]);
            }
            self::assertSame($case !== 'stale revision', $cache->protect($initial));
            $result = $cache->fillDecision($initial);
            self::assertSame($case === 'valid' ? Decision::IN_TEST : Decision::NONE, $result->kind, $case);
            self::assertFalse($result->counted);
        }
    }

    /** @group needs-blitz */
    public function testFillRoutesToRequestedCopyWithoutSettlementOrStorageChanges(): void
    {
        $this->route(true);
    }

    /** @group needs-blitz */
    public function testEdgeOffStillServesAndCountsLayerOneHitWithoutAGrant(): void
    {
        $this->route(false);
    }

    /**
     * @group needs-blitz
     * A cold fill's body exists only once VersionCache saves it, during Yii's response listeners. The fill's own
     * check is registered when the request starts, so it must be moved after that save.
     */
    public function testColdFillIsCheckedAfterItsSave(): void
    {
        $this->renderFill();
    }

    /** @group needs-blitz */
    public function testColdBlitzListenerCanDeclineBeforeTwig(): void
    {
        $this->renderFill('read-no-store');
    }

    /** @group needs-blitz */
    public function testWarmBlitzListenerCanDeclineBeforeTwig(): void
    {
        $this->renderFill('read-session');
    }

    public static function pageRefusals(): array
    {
        return [
            ['session', 'starts a session'], ['cookie', 'sets a cookie'],
            ['private', 'private'], ['no-store', 'no-store'], ['nonce', 'nonce'],
            ['vary', 'Vary'], ['size', 'too large'], ['marker', 'too large'], ['redirect', 'redirect'],
            ['status', 'status'], ['exception', null], ['generation', null], ['revision', null],
            ['queue', null], ['transport', null],
        ];
    }

    /**
     * @group needs-blitz
     * @dataProvider pageRefusals
     */
    public function testOnlyPageRefusalsAreRemembered(string $case, ?string $text): void
    {
        $this->renderFill($case, $text);
    }

    private function renderFill(string $case = '', ?string $text = null): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $page = $this->page();
        $this->snapshot([$page->uri]);
        $map = fn() => json_decode(EdgeMap::body($this->plugin, EdgeProtocol::site()), true)['paths'];
        self::assertNotEmpty($map());
        $decision = new Decision(Decision::IN_TEST, $test, 'variant');
        $key = VersionKey::forEdgeCopy($decision, $this->siteId, $page->uri, Generations::read($test->id));
        $path = EdgeMap::path(EdgeProtocol::site(), $page->uri);
        $this->web($path);
        $cache = $this->cacheAttempt(['uri' => $page->uri]);
        $cache->fill = new EdgeFill($path, basename($key->uri), 'variant');
        $accepted = null;
        // As EdgeFill::capture() registers it, before the render.
        $cache->fill->accept = static function (\yii\base\Event $event) use ($cache, &$accepted) {
            $accepted = $cache->acceptFill($event->sender);
        };
        \yii\base\Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $cache->fill->accept);
        $storage = $this->blitz->cacheStorage;
        $this->configure($this->blitz->generateCache->options, ['cachingEnabled' => true]);
        $this->response->attachBehavior(TemplateResponseBehavior::NAME, new TemplateResponseBehavior(['template' => '_page']));
        Craft::$app->set('urlManager', clone Craft::$app->getUrlManager());
        Craft::$app->getUrlManager()->setMatchedElement($page);
        $event = new TemplateEvent(['template' => '_page', 'templateMode' => View::TEMPLATE_MODE_SITE,
            'variables' => ['entry' => $page]]);
        $cache->formatting = true;
        $cache->begin($event, $page);
        $router = $this->plugin->routing;
        $assignment = $this->plugin->assignment;
        $this->plugin->set('assignment', new \livehand\abtestcraft\services\AssignmentService());
        $this->plugin->set('routing', new RoutingService());
        try {
            $this->plugin->routing->handleBeforeRender($event);
            if (str_starts_with($case, 'read-')) {
                if ($case === 'read-session') {
                    $storage->save('warm', $key->model(), null, false);
                }
                $read = false;
                $listener = function() use ($case, &$read) {
                    $read = true;
                    if ($case === 'read-session') {
                        $session = $this->createPartialMock(Session::class, ['getId']);
                        $session->method('getId')->willReturn('opened');
                        Craft::$app->set('session', $session);
                    } else {
                        $this->response->headers->add('Cache-Control', 'no-store');
                    }
                };
                $this->blitz->cacheRequest->on('beforeGetResponse', $listener);
                try {
                    $cache->lookup($event);
                    $cache->skipDeclinedFill($event);
                    self::assertTrue($read);
                    self::assertFalse($event->isValid);
                    self::assertNull($cache->hit);
                } finally {
                    $this->blitz->cacheRequest->off('beforeGetResponse', $listener);
                }
                return;
            }
            $cache->lookup($event);
            self::assertNull($cache->hit);
            $output = '<html>cold variant' . $this->plugin->pageVisits->getBeaconScript() . '</html>';
            switch ($case) {
                case 'session':
                    $session = $this->createPartialMock(Session::class, ['getId']);
                    $session->method('getId')->willReturn('closed');
                    Craft::$app->set('session', $session);
                    break;
                case 'cookie':
                    $this->response->cookies->add(new Cookie(['name' => 'cart', 'value' => '1']));
                    break;
                case 'private':
                case 'no-store':
                    $this->response->headers->set('Cache-Control', $case);
                    break;
                case 'vary':
                    $this->response->headers->set('Vary', 'Cookie');
                    break;
                case 'nonce':
                    $output .= '<script nonce="example"></script>';
                    break;
                case 'size':
                    $output .= str_repeat('x', EdgeProtocol::LIMIT);
                    break;
                case 'marker':
                    $output = str_pad($output, EdgeProtocol::LIMIT);
                    break;
                case 'redirect':
                    $this->response->headers->set('Location', '/other');
                    $this->response->setStatusCode(302);
                    break;
                case 'status':
                    $this->response->setStatusCode(410);
                    break;
                case 'generation':
                case 'revision':
                    Generations::rotate($case === 'generation' ? $test->id : $test->id + 1);
                    $this->response->headers->set('Cache-Control', 'no-store');
                    break;
                case 'queue':
                    $this->plugin->state->set(\livehand\abtestcraft\services\CascadeService::QUEUED_REBUILD_KEY . $test->id, '{}');
                    $this->response->headers->set('Cache-Control', 'no-store');
                    break;
                case 'exception':
                    $cache->failed();
                    $this->response->setStatusCode(500);
                    break;
                case 'transport':
                    $output .= '__abtc';
                    break;
            }
            $event->output = $output;
            $cache->rendered($event);
            $this->response->content = $output;
            // Craft's and then Yii's class listeners, in their real order.
            $this->response->trigger(Response::EVENT_AFTER_PREPARE);
            if ($case !== '') {
                self::assertFalse($accepted);
                $summary = EdgeBundle::summary($this->siteId);
                if ($text === null) {
                    self::assertStringNotContainsString('served by your server', $summary);
                    self::assertNull($this->plugin->state->get('edgeRefusals.' . $this->siteId));
                    return;
                }
                self::assertStringContainsString("$path: served by your server", $summary);
                self::assertStringContainsString($text, $summary);
                self::assertStringContainsString('until ', $summary);
                self::assertStringNotContainsString($path, EdgeBundle::summary($this->siteId, true));
                self::assertSame([], $map(), 'Even the warm map immediately drops the page');
                self::assertFalse(VisitorRecord::find()->where(['testId' => $test->id])->exists());
                self::assertFalse(DailyStatsRecord::find()->where(['testId' => $test->id])->exists());
                return;
            }
            self::assertSame($output, $storage->get($key->model()));
            self::assertTrue($accepted);
            self::assertStringContainsString('data-abtc-edge="1"', $this->response->content);
        } finally {
            \yii\base\Event::off(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $cache->fill->accept);
            $this->plugin->routing->leaveViewUncounted();
            $this->plugin->set('assignment', $assignment);
            $this->plugin->set('routing', $router);
        }
    }

    private function route(bool $fill): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $page = $this->page();
        $decision = new Decision(Decision::IN_TEST, $test, 'variant');
        $key = VersionKey::forEdgeCopy($decision, $this->siteId, $page->uri, Generations::read($test->id));
        $path = EdgeMap::path(EdgeProtocol::site(), $page->uri);
        $this->web($path);
        $cache = $this->cacheAttempt(['uri' => $page->uri]);
        if ($fill) {
            $cache->fill = new EdgeFill($path, basename($key->uri), 'variant');
        } else {
            $this->settings->edgeMode = false;
            $this->member($test, 'variant');
        }
        $plain = '<html>variant' . $this->plugin->pageVisits->getBeaconScript() . '</html>';
        $storage = $this->blitz->cacheStorage;
        $storage->save($plain, $key->model(), null, false);
        $this->configure($this->blitz->generateCache->options, ['cachingEnabled' => true]);
        $this->response->attachBehavior(TemplateResponseBehavior::NAME, new TemplateResponseBehavior(['template' => '_page']));
        Craft::$app->set('urlManager', clone Craft::$app->getUrlManager());
        Craft::$app->getUrlManager()->setMatchedElement($page);
        $event = new TemplateEvent(['template' => '_page', 'templateMode' => View::TEMPLATE_MODE_SITE,
            'variables' => ['entry' => $page]]);
        $cache->formatting = true;
        $cache->begin($event, $page);
        $router = $this->plugin->routing;
        $assignment = $this->plugin->assignment;
        $this->plugin->set('assignment', new \livehand\abtestcraft\services\AssignmentService());
        $this->plugin->set('routing', new RoutingService());
        EdgeOutput::$cookies = [];
        try {
            $this->plugin->routing->handleBeforeRender($event);
            self::assertSame('variant', $this->plugin->routing->getActiveVariant());
            self::assertSame($this->page(1)->id, $event->variables['entry']->id);
            $cache->lookup($event);
            self::assertSame($plain, $cache->hit);
            $this->response->content = $cache->hit;
            $cache->settle($this->response);
            $cache->report(new \yii\base\Event(['sender' => $this->response]));
            if (!$fill) {
                self::assertSame($plain, $this->response->content);
                self::assertSame($plain, $storage->get($key->model()));
                self::assertStringContainsString('private', $this->response->headers->get('Cache-Control'));
                self::assertSame([], EdgeOutput::$cookies);
                self::assertSame(1, (int)DailyStatsRecord::find()->where(['testId' => $test->id, 'variant' => 'variant'])->sum('impressions'));
                self::assertSame(1, (int)VisitorRecord::find()->where(['testId' => $test->id])->count());
                return;
            }
            self::assertTrue($cache->acceptFill($this->response));
            self::assertStringContainsString('data-abtc-edge="1"', $this->response->content);
            self::assertSame($plain, $storage->get($key->model()));
            self::assertSame([], $_COOKIE);
            self::assertSame([], EdgeOutput::$cookies);
            self::assertCount(0, $this->response->cookies);
            self::assertFalse(VisitorRecord::find()->where(['testId' => $test->id])->exists());
            self::assertFalse(DailyStatsRecord::find()->where(['testId' => $test->id])->exists());
            $this->response->content = $plain;
            Generations::rotate($test->id + 1);
            self::assertFalse($cache->acceptFill($this->response));
        } finally {
            $this->plugin->routing->leaveViewUncounted();
            $this->plugin->set('assignment', $assignment);
            $this->plugin->set('routing', $router);
        }
    }
}
