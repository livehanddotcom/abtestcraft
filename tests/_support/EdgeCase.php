<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgeOutput;
use livehand\abtestcraft\edge\EdgePolicy;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\VisitorFilterService;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionCache;
use livehand\abtestcraft\services\CascadeService;
use livehand\abtestcraft\services\PageCacheService;
use yii\base\Event;
use yii\caching\ArrayCache;

abstract class EdgeCase extends Unit
{
    use EdgeSigning;

    protected ABTestCraft $plugin;
    protected Settings $settings;
    protected Site $site;
    protected Request $request;
    protected Response $response;
    protected ?object $blitz;
    private array $restore = [];
    private array $pages = [];

    protected function _before(): void
    {
        require_once __DIR__ . '/EdgeOutput.php';
        $this->startSigning();
        $app = Craft::$app;
        $this->plugin = ABTestCraft::getInstance();
        $this->settings = $this->plugin->getSettings();
        $this->configure($this->settings, [
            'edgeMode' => true, 'versionCache' => true, 'edgeMinutes' => 30, 'requireConsent' => false,
        ]);
        $this->blitz = $app->getPlugins()->getPlugin('blitz');
        if ($this->blitz) {
            // FileStorage memoizes site paths. Scope both the directory and memo to this case.
            $storage = $this->blitz->cacheStorage;
            $paths = new \ReflectionProperty($storage, 'sitePaths');
            $saved = $paths->isInitialized($storage) ? $paths->getValue($storage) : null;
            $temp = sys_get_temp_dir() . '/abtc-edge-' . bin2hex(random_bytes(12));
            $paths->setValue($storage, [$app->getSites()->getPrimarySite()->id => $temp]);
            $this->restore[] = function() use ($paths, $storage, $saved, $temp) {
                $paths->setValue($storage, $saved);
                if (is_dir($temp)) {
                    \yii\helpers\FileHelper::removeDirectory($temp);
                }
            };
            $this->configure($this->blitz->settings, [
                'cachingEnabled' => true, 'esiEnabled' => false, 'ssiEnabled' => false,
                'excludedUriPatterns' => [], 'onlyCacheLowercaseUris' => false,
                'includedUriPatterns' => [['uriPattern' => '.*']],
            ]);
        }
        $sites = $app->getSites();
        $old = $sites->getCurrentSite();
        $this->site = $sites->getPrimarySite();
        $url = $this->site->getBaseUrl(false);
        $this->restore[] = function() use ($sites, $old, $url) {
            $this->site->setBaseUrl($url);
            $sites->setCurrentSite($old);
        };
        $this->site->setBaseUrl('https://' . $this->host . $this->base);
        $sites->setCurrentSite($this->site);
        $this->siteId = (int)$this->site->id;

        $events = new \ReflectionProperty(Event::class, '_events');
        $before = $events->getValue();
        $this->restore[] = fn() => $events->setValue(null, $before);
        $this->configure($app->getConfig()->getGeneral(), ['enableTemplateCaching' => true]);
        foreach (['request', 'response', 'cache', 'mutex', 'session', 'user', 'sites', 'urlManager'] as $name) {
            $component = $app->get($name);
            $this->restore[] = fn() => $app->set($name, $component);
        }
        $filter = $this->plugin->visitorFilter;
        $this->restore[] = fn() => $this->plugin->set('visitorFilter', $filter);
        $this->plugin->set('visitorFilter', new VisitorFilterService());
        $app->set('cache', new ArrayCache());
        $app->set('user', clone $app->getUser());
        $app->getUser()->setIdentity(null);
        // Another integration test can leave a closed session's ID in the same PHP process, which
        // VersionGuard treats as a session. Each case starts as a fresh guest: the rest of the
        // session stays real (its name and status are PHP's own).
        $session = $this->createPartialMock(\craft\web\Session::class, ['getId']);
        $session->method('getId')->willReturnCallback(
            static fn() => session_status() === PHP_SESSION_ACTIVE ? (string)session_id() : ''
        );
        $app->set('session', $session);
        $transaction = $app->getDb()->beginTransaction();
        $this->restore[] = fn() => $transaction->rollBack();
        $this->plugin->state->delete('edgeRefusals.' . $this->siteId);
        $this->web($this->base);
    }

    protected function configure(object $target, array $values): void
    {
        foreach ($values as $name => $value) {
            $old = $target->$name;
            $this->restore[] = fn() => $target->$name = $old;
            $target->$name = $value;
        }
    }

    protected function _after(): void
    {
        try {
            foreach (array_reverse($this->restore) as $undo) {
                $undo();
            }
        } finally {
            EdgeOutput::$cookies = null;
            EdgeOutput::$changeBundle = false;
            $this->stopSigning();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy(); // A test that signs in opens one, and the next case starts as a guest
            }
        }
    }

    protected function requireBlitz(): void
    {
        if (!$this->blitz) {
            self::markTestSkipped('Requires the Blitz site and its file storage.');
        }
        self::assertTrue(EdgePolicy::effective($this->plugin));
    }

    protected function web(string $wire, string $method = 'GET'): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $wire;
        $_SERVER['QUERY_STRING'] = (string)parse_url($wire, PHP_URL_QUERY);
        parse_str($_SERVER['QUERY_STRING'], $_GET);
        $_REQUEST = $_GET;
        $r = $this->request = new Request();
        $r->cookieValidationKey = StringHelper::randomString(32);
        $r->setHostInfo('https://' . $this->host);
        $_SERVER['HTTPS'] = 'on';
        $r->setIsConsoleRequest(false);
        $r->setIsCpRequest(false);
        $r->setIsActionRequest(false);
        $r->setUrl($wire);
        $r->setQueryParams($_GET);
        $r->setRawBody('');
        $r->headers->removeAll();
        $r->headers->set('User-Agent', 'Mozilla/5.0 EdgeFixture');
        $r->headers->set('Sec-Fetch-Mode', 'navigate');
        $r->headers->set('Sec-Fetch-Dest', 'document');
        Craft::$app->set('request', $r);
        $this->response = new Response();
        $this->response->headers->set('Content-Type', 'text/html');
        Craft::$app->set('response', $this->response);
    }

    /** Borrow live entries, without saving elements or running Blitz invalidation jobs. */
    protected function page(int $index = 0): Entry
    {
        if (!$this->pages) {
            foreach (Entry::find()->siteId($this->siteId)->status(Entry::STATUS_LIVE)->limit(100)->all() as $entry) {
                if ($entry->uri && $entry->uri !== '__home__' && EdgeMap::path(EdgeProtocol::site(), $entry->uri)
                    && !array_filter($this->plugin->tests->getLiveRolesForEntry($entry->id, $this->siteId))) {
                    $this->pages[] = $entry;
                    if (count($this->pages) === 5) {
                        break;
                    }
                }
            }
        }
        self::assertArrayHasKey($index, $this->pages, 'Need live entries outside running experiments');
        return $this->pages[$index];
    }

    protected function experiment(int $index = 0): Test
    {
        $row = new TestRecord();
        $row->siteId = $this->siteId;
        $row->name = $row->handle = 'edge' . bin2hex(random_bytes(6));
        $row->controlEntryId = $this->page($index)->id;
        $row->status = Test::STATUS_RUNNING;
        $row->goalType = Goal::TYPE_PHONE;
        $row->variantType = Test::VARIANT_TYPE_ENTRY;
        self::assertTrue($row->save(false));
        $id = (int)$row->id;
        $this->restore[] = fn() => $this->plugin->variants->forget($id);
        // The CI upgrade fixture has just five unclaimed pages. The third owner can share a variant.
        TestVariants::add($id, $this->page($index === 4 ? 1 : $index + 1)->id);
        return $this->plugin->tests->getTestById($id);
    }

    protected function assignment(Test $test): string
    {
        return "_abtestcraft_{$test->siteId}_{$test->handle}";
    }

    protected function member(Test $test, string $label = 'control'): string
    {
        $id = $_COOKIE['_abtestcraft_vid'] ??= StringHelper::UUID();
        $_COOKIE['_abtestcraft_on'] = '1';
        $_COOKIE['_abtestcraft_consent'] = '1';
        $code = substr(str_replace('-', '', strtolower($test->uid)), 0, 12);
        $_COOKIE[$this->assignment($test)] = "$label.$code";
        $row = new VisitorRecord();
        $row->visitorId = $id;
        $row->testId = $test->id;
        $row->variant = $label;
        self::assertTrue($row->save(false));
        return "$test->id-$label-$code";
    }

    protected function cacheAttempt(array $fields): VersionCache
    {
        $cache = new VersionCache($this->plugin, $this->blitz ?? new \stdClass());
        foreach ($fields + ['siteId' => $this->siteId, 'response' => $this->response,
            'revision' => Generations::revision()] as $name => $value) {
            (new \ReflectionProperty($cache, $name))->setValue($cache, $value);
        }
        $copies = (new \ReflectionProperty($cache, 'copies'))->getValue($cache);
        $copies->denyPlain = true;
        $copies->register();
        return $cache;
    }

    protected function snapshot(array $uris = []): void
    {
        Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_state}}',
            ['like', 'key', CascadeService::QUEUED_REBUILD_KEY])->execute();
        $cache = Craft::$app->getCache();
        $cache->set(PageCacheService::TESTED_PAGES_GENERATION_KEY, 'fixture');
        $cache->set(PageCacheService::TESTED_PAGES_CACHE_KEY . $this->siteId, [
            'generation' => 'fixture', 'uris' => array_fill_keys($uris, true),
        ]);
    }
}
