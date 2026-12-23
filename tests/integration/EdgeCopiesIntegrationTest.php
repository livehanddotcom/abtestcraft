<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\TrackController;
use livehand\abtestcraft\edge\EdgeCheck;
use livehand\abtestcraft\edge\EdgeCopies;
use livehand\abtestcraft\edge\EdgeOutput;
use livehand\abtestcraft\edge\EdgeRules;
use livehand\abtestcraft\edge\EdgeSetup;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\ConsentService;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\tests\Support\TestVariants;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionDiagnostics;
use livehand\abtestcraft\versioncache\VersionKey;
use livehand\abtestcraft\versioncache\VersionSupport;
use putyourlightson\blitz\drivers\purgers\CloudflarePurger;
use yii\base\Configurable;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\web\Cookie;

require_once dirname(__DIR__) . '/_support/EdgeOutput.php';

/**
 * Copies of tested pages at Cloudflare, from the server's side: who's told of one, and what may become one.
 * tests/cloudflare tests the whole way.
 */
class EdgeCopiesIntegrationTest extends Unit
{
    private const HOST = 'https://www.example.com';
    private const PAGE = self::HOST . '/pricing';

    private ABTestCraft $plugin;
    private EdgeCopies $copies;
    private Test $test;
    private Site $site;
    private string $visitorId;
    /** @var \Closure[] */
    private array $restore = [];

    protected function _before(): void
    {
        $app = Craft::$app;
        $this->plugin = ABTestCraft::getInstance();
        foreach (['request', 'response', 'cache'] as $name) {
            $was = $app->get($name);
            $this->restore[] = static fn() => $app->set($name, $was);
        }
        foreach (['edgeCheck', 'assignment'] as $name) {
            $was = $this->plugin->get($name);
            $this->restore[] = fn() => $this->plugin->set($name, $was);
        }
        $this->configure($this->plugin->getSettings(), [
            'cloudflareCopies' => true, 'versionCache' => true, 'requireConsent' => false,
        ]);
        $this->configure($app->getConfig()->getGeneral(), [
            'omitScriptNameInUrls' => true, 'addTrailingSlashesToUrls' => false,
        ]);
        $globals = [$_COOKIE, $_GET, $_REQUEST, $_SERVER];
        $this->restore[] = static function () use ($globals) {
            [$_COOKIE, $_GET, $_REQUEST, $_SERVER] = $globals;
        };
        $this->site = $app->getSites()->getPrimarySite();
        $base = $this->site->getBaseUrl(false);
        $this->restore[] = fn() => $this->site->setBaseUrl($base);
        $this->site->setBaseUrl(self::HOST . '/');
        $app->set('cache', new ArrayCache());
        $transaction = $app->getDb()->beginTransaction();
        $this->restore[] = static fn() => $transaction->rollBack();

        EdgeOutput::start();
        $_COOKIE = [];
        $this->visitorId = StringHelper::UUID();
        $this->test = $this->createTest();
        $this->plugin->set('edgeCheck', new EdgeCheck());
        $this->plugin->set('assignment', $this->plugin->assignment::class);
        $this->copies = new EdgeCopies();
        $this->visit('/pricing');
    }

    protected function _after(): void
    {
        foreach (array_reverse($this->restore) as $undo) {
            $undo();
        }
        $this->restore = [];
        Event::off(Configurable::class, Response::EVENT_AFTER_PREPARE);
        EdgeOutput::stop();
    }

    public function testAVisitorGetsTheNameOnceThePageHasPassed(): void
    {
        $this->joinAs('variant');
        $this->copies->reported($this->marker('variant'), self::PAGE, false);
        self::assertSame([['/pricing', '']], $this->pointers(), 'Nothing is known about the page yet');

        $this->pass(self::PAGE);
        $this->copies->reported($this->marker('variant'), self::PAGE . '?utm_source=x#top', false);

        [[$path, $value]] = $this->pointers();
        self::assertSame('/pricing', $path);
        self::assertMatchesRegularExpression('/^1~c[a-f0-9]{19}~$/D', $value);
        self::assertSame(0, $this->views('variant'), 'The server counted that view itself');

        // With a slash at the end it's another address, with its own check
        $this->copies->reported($this->marker('variant'), self::PAGE . '/', false);
        self::assertSame([['/pricing/', '']], $this->pointers());
        $this->pass(self::PAGE . '/');
        $this->copies->reported($this->marker('variant'), self::PAGE . '/', false);
        self::assertStringStartsWith('2-~c', $this->pointers()[0][1]);
    }

    public function testTheCookieIsOnlyForTheServer(): void
    {
        $this->joinAs('control');
        $this->pass(self::PAGE);
        $this->copies->reported($this->marker('control'), self::PAGE, false);

        $cookie = EdgeOutput::$cookies[0];
        self::assertSame(EdgeRules::COOKIE, $cookie['name']);
        self::assertTrue($cookie['options']['httponly']);
        self::assertTrue($cookie['options']['secure']);
        self::assertSame('Lax', $cookie['options']['samesite']);
        self::assertEqualsWithDelta(time() + 86400, $cookie['options']['expires'], 5);
    }

    public function testACopysViewIsCountedInTheVersionThatWasShown(): void
    {
        $this->joinAs('variant');
        $this->pass(self::PAGE);

        $this->copies->reported($this->marker('variant'), self::PAGE, true);

        self::assertSame(1, $this->views('variant'));
        self::assertSame(0, $this->views('control'));
        self::assertStringContainsString('~c', $this->pointers()[0][1]);
        self::assertSame(1, (int) VisitorRecord::find()->where(['testId' => $this->test->id])->count());
    }

    public function testACopyOfAnotherVersionIsNotCountedAndStopsThePagesCopies(): void
    {
        $this->joinAs('variant');
        $this->pass(self::PAGE);

        $this->copies->reported($this->marker('control'), self::PAGE, true);

        self::assertSame(0, $this->views('control') + $this->views('variant'));
        self::assertSame([['/pricing', '']], $this->pointers());
        self::assertFalse($this->plugin->edgeCheck->passed(self::PAGE));
    }

    public function testSomeoneInNoVersionIsNotCountedAndNobodysFault(): void
    {
        $this->pass(self::PAGE);

        $this->copies->reported($this->marker('variant'), self::PAGE, true);

        self::assertSame(0, $this->views('variant'));
        self::assertSame([['/pricing', '']], $this->pointers());
        self::assertTrue($this->plugin->edgeCheck->passed(self::PAGE));
        self::assertSame(0, (int) VisitorRecord::find()->where(['testId' => $this->test->id])->count());
    }

    /** On any address below the page too, where the browser also sends its cookie: PHP refuses a path with a comma */
    public function testWithdrawingConsentTakesThePagesCopyAway(): void
    {
        $this->configure($this->plugin->getSettings(), ['requireConsent' => true]);
        foreach (['/pricing' => [['/pricing', '']], '/pricing/a,b' => [], '/pricing/a;b?x=1' => []] as $url => $expected) {
            $this->visit($url);
            $_COOKIE = [ConsentService::CONSENT_COOKIE => '0', EdgeRules::COOKIE => '1~c0123456789abcdef012~'];

            $this->plugin->consent->removeCookiesWithoutConsent();

            self::assertSame($expected, $this->pointers(), $url);
            self::assertSame([ConsentService::CONSENT_COOKIE => '0'], $_COOKIE);
        }
    }

    public function testTheWithdrawalAPageReportsTakesItsCopyAway(): void
    {
        $this->configure($this->plugin->getSettings(), ['requireConsent' => true]);
        foreach ([[true, [['/pricing', '']]], [false, []]] as [$isOn, $expected]) {
            $this->plugin->getSettings()->cloudflareCopies = $isOn;
            $this->visit('/actions/abtestcraft/track/page');
            // The browser doesn't send the page's own cookie here
            $_COOKIE = [ConsentService::CONSENT_COOKIE => '0', AssignmentService::MARKER_COOKIE => '1'];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            Craft::$app->getRequest()->setBodyParams(['url' => self::PAGE . '?utm_source=x']);

            $answer = (new TrackController('track', $this->plugin))->runAction('page');

            self::assertSame(['success' => false], $answer->data);
            self::assertSame($expected, $this->pointers());
            self::assertArrayNotHasKey(AssignmentService::MARKER_COOKIE, $_COOKIE);
        }
    }

    /** @group needs-blitz */
    public function testDiagnosticsSayWhetherCloudflareIsUsedAndHowMuch(): void
    {
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        if (!$blitz) {
            self::markTestSkipped('Requires Blitz');
        }
        $this->configure($blitz->settings, [
            'cachingEnabled' => true, 'includedUriPatterns' => [['siteId' => '', 'uriPattern' => '.*']],
        ]);
        self::assertNull(VersionSupport::reason($blitz));
        $summary = fn() => VersionDiagnostics::summary((int) $this->site->id);
        self::assertStringContainsString('check: not checked yet', $summary());
        $this->joinAs('variant');
        $this->pass(self::PAGE);
        $this->copies->reported($this->marker('variant'), self::PAGE, true);

        self::assertStringContainsString('Cloudflare copies on, check: passed on ', $summary());
        self::assertStringContainsString('1 views from Cloudflare', $summary());
        self::assertStringNotContainsString('example.com', $summary());
        $this->plugin->getSettings()->cloudflareCopies = false;
        self::assertStringNotContainsString('Cloudflare', $summary());
    }

    /** @dataProvider reasonsForNone */
    public function testNoCopyFor(string $why): void
    {
        $this->joinAs('variant');
        $this->pass(self::PAGE);
        $marker = $this->marker('variant');
        $url = self::PAGE;
        $settings = $this->plugin->getSettings();
        match ($why) {
            'a marker nobody signed' => $marker = str_repeat('0', 64) . "{$this->test->id}.variant.pricing",
            'an empty one' => $marker = '',
            'a paused test' => $this->setTest(['status' => Test::STATUS_PAUSED]),
            'a session' => $_COOKIE[EdgeRules::personalCookies()[0]] = 'x',
            'a remembered login' => $_COOKIE[md5('x') . '_identity'] = 'x',
            'the setting off' => $settings->cloudflareCopies = false,
            'the copies themselves off' => $settings->versionCache = false,
            'another page than the marker’s' => $url = self::HOST . '/contact',
            'another spelling of the address' => $url = self::HOST . '/%70ricing',
            'another host than the site’s' => $this->visit('/actions/track', 'https://other.example.com'),
        };

        $this->copies->reported($marker, $url, false);

        $path = EdgeCopies::pathOf($url);
        self::assertSame([[$path, '']], $this->pointers());
    }

    public static function reasonsForNone(): array
    {
        $reasons = [
            'a marker nobody signed', 'an empty one', 'a paused test', 'a session', 'a remembered login',
            'the setting off', 'the copies themselves off', 'another page than the marker’s',
            'another spelling of the address', 'another host than the site’s',
        ];

        return array_combine($reasons, array_map(static fn(string $why) => [$why], $reasons));
    }

    public function testTheServerOnlyEverNamesTheCurrentCopy(): void
    {
        $this->joinAs('variant');
        $this->pass(self::PAGE);
        $marker = $this->marker('variant');
        $names = [];
        foreach ([null, 'cleared', 'saved'] as $change) {
            if ($change === 'cleared') {
                Generations::rotate((int) $this->test->id);
            } elseif ($change === 'saved') {
                $this->setTest(['dateUpdated' => Db::prepareDateForDb(new \DateTime('+1 minute'))]);
            }
            // From a page that was shown before the change, too
            $this->copies->reported($marker, self::PAGE, false);
            $name = explode('~', $this->pointers()[0][1])[1];
            $names[] = $name;
            self::assertSame($change === null, $this->mayShare($names[0]), 'The first name, after: ' . $change);
            self::assertTrue($this->mayShare($name));
        }
        self::assertCount(3, array_unique($names));
    }

    public function testTheNameIsTakenOutOfTheAddressBeforeAnyoneReadsIt(): void
    {
        $name = 'c' . str_repeat('a', 19);
        $this->visit("/pricing?__abtc=$name");

        $this->copies->begin();

        $request = Craft::$app->getRequest();
        self::assertSame('/pricing', $request->getUrl());
        self::assertSame(['/pricing', ''], [$_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING']]);
        self::assertSame([[], [], []], [$request->getQueryParams(), $_GET, $_REQUEST]);
        self::assertTrue($this->copies->isAsked());
        self::assertSame([EdgeCopies::HEADER . ': no-store'], EdgeOutput::$headers, 'Unless it becomes a copy');
        self::assertSame([['/pricing', '']], $this->pointers());

        // The rest of a query string stays, for a link someone made to a copy
        $this->visit("/pricing?a=1&__abtc=$name&b[]=2");
        $this->copies->begin();
        self::assertSame('/pricing?a=1&b[]=2', $request = Craft::$app->getRequest()->getUrl());
        self::assertSame(['a' => '1', 'b' => ['2']], $_GET);
    }

    public function testAnOrdinaryRequestIsLeftAlone(): void
    {
        $this->visit('/pricing?utm_source=x');

        $this->copies->begin();

        self::assertFalse($this->copies->isAsked());
        self::assertSame([[], []], [EdgeOutput::$headers, EdgeOutput::$cookies]);
        self::assertSame(['utm_source' => 'x'], $_GET);
    }

    /**
     * An owner's cache rule can keep any answer to the check at the page's own address, for everyone. So it's the page.
     *
     * @dataProvider checks
     */
    public function testTheCheckIsAnsweredWithThePage(
        string $name,
        string $said,
        ?string $edge,
        string $browser,
        bool $isCopy = false,
        int $status = 200,
    ): void {
        $this->visit('/pricing' . ($name === '' ? '' : "?__abtc=$name"));
        $this->askAsCheck('www.example.com/pricing');
        $this->copies->begin();
        self::assertSame(['/pricing', []], [Craft::$app->getRequest()->getUrl(), $this->pointers()]);

        $response = $this->page();
        $response->setStatusCode($status);
        $response->getCookies()->add(new Cookie(['name' => 'cart']));
        $response->getHeaders()->set('Cache-Control', $browser)->set('X-Visitor', 'Ann')->set('Content-Encoding', 'gzip');
        $before = $response->content;
        // A listener of the site's, on the class that comes last
        $theirs = static fn(Event $event) => $event->sender->getHeaders()->set('X-Late', '1');
        Event::on(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $theirs);
        $response->trigger(Response::EVENT_AFTER_PREPARE);
        Event::off(\yii\web\Response::class, Response::EVENT_AFTER_PREPARE, $theirs);

        $headers = $response->getHeaders();
        self::assertSame($before, $response->content);
        self::assertMatchesRegularExpression('/^' . sprintf($said, $name) . '$/D', $headers->get('X-ABTestCraft-Check'));
        self::assertSame($edge, $headers->get(EdgeCopies::HEADER));
        self::assertSame($name === '' ? $browser : 'private, no-cache', $headers->get('Cache-Control'));
        self::assertSame('gzip', $headers->get('Content-Encoding'), 'It’s how the page is written');
        self::assertSame($isCopy ? 0 : 1, $response->getCookies()->getCount());
        self::assertSame([!$isCopy, !$isCopy], [$headers->has('X-Visitor'), $headers->has('X-Late')]);
    }

    public static function checks(): array
    {
        [$mayBeKept, $mayNot] = ['e' . str_repeat('1', 19), 'f' . str_repeat('1', 19)];
        $kept = 'public, max-age=30, stale-if-error=0';

        return [
            'one to keep' => [$mayBeKept, '%s\.[a-f0-9]{16}\.private', $kept, 'private, no-cache', true],
            'one to keep, of a page for everyone' => [$mayBeKept, '%s\.[a-f0-9]{16}', $kept, 'public, s-maxage=9', true],
            'one not to' => [$mayNot, '%s\.[a-f0-9]{16}\.private', 'no-store', 'no-store'],
            'an error is never kept' => [$mayBeKept, '%s\.[a-f0-9]{16}', 'no-store', 'public', false, 503],
            'without the first rule' => ['', '%s\.[a-f0-9]{16}\.private', null, 'private'],
        ];
    }

    public function testOnlyTheSiteItselfCanCheckAPage(): void
    {
        foreach (['', 'www.example.com/pricing', EdgeCopies::sign('www.example.com/contact')] as $seal) {
            $this->visit('/pricing?__abtc=e' . str_repeat('1', 19));
            Craft::$app->getRequest()->getHeaders()->set('X-ABTestCraft-Check', $seal);
            $this->copies->begin();

            $response = $this->page();
            $response->trigger(Response::EVENT_AFTER_PREPARE);
            self::assertSame(['content-type'], array_keys($response->getHeaders()->toArray()), $seal);
            self::assertSame([EdgeCopies::HEADER . ': no-store'], EdgeOutput::$headers);
        }
    }

    public function testEachHostIsCheckedWithATestedPageThatOpens(): void
    {
        $page = static fn(array $values) => new Entry($values + ['enabled' => true, 'postDate' => new \DateTime('-1 day')]);
        $pages = [
            $page(['uri' => 'off', 'enabled' => false]),
            $page(['uri' => 'later', 'postDate' => new \DateTime('+1 day')]),
            null,
            $page(['uri' => 'pricing']),
            $page(['uri' => 'contact']),
        ];
        foreach ([[$pages, self::PAGE], [array_slice($pages, 0, 3), self::HOST . '/']] as [$tested, $expected]) {
            $this->haveRunningTests($tested, (int) $this->site->id);

            self::assertSame($expected, EdgeSetup::hosts()['www.example.com']);
        }
    }

    public function testASiteThatIsSwitchedOffHasNothingToCheck(): void
    {
        // As Craft has one: known in the control panel and the console, and not to visitors
        Craft::$app->set('request', new \craft\console\Request());
        $sites = Craft::$app->getSites();
        $known = new \ReflectionProperty($sites, '_allSitesById');
        $was = $known->getValue($sites);
        $this->restore[] = static fn() => $known->setValue($sites, $was);
        $later = new Site(['id' => 9999, 'handle' => 'later', 'language' => 'de', 'hasUrls' => true, 'enabled' => false]);
        $later->setBaseUrl('https://later.example.com/');
        $known->setValue($sites, $was + [$later->id => $later]);
        self::assertSame('https://later.example.com/preise', EdgeCopies::address($later->id, 'preise'));

        $page = new Entry(['uri' => 'preise', 'enabled' => true, 'postDate' => new \DateTime('-1 day')]);
        $this->haveRunningTests([$page], $later->id);

        self::assertArrayNotHasKey('later.example.com', EdgeSetup::hosts());
        self::assertArrayHasKey('www.example.com', EdgeSetup::hosts());
    }

    /** @param array<Entry|null> $pages The tested pages, one for each test */
    private function haveRunningTests(array $pages, int $siteId): void
    {
        $was = $this->plugin->tests;
        $this->restore[] = fn() => $this->plugin->set('tests', $was);
        $this->plugin->set('tests', new class ($pages, $siteId) extends TestsService {
            public function __construct(private readonly array $pages, private readonly int $siteId)
            {
                parent::__construct();
            }

            public function getActiveTests(int|string|null $siteId = null): array
            {
                return array_map(fn(?Entry $page) => new class ($page, $this->siteId) extends Test {
                    public function __construct(private readonly ?Entry $page, int $siteId)
                    {
                        parent::__construct(['siteId' => $siteId]);
                    }

                    public function getControlEntry(): ?Entry
                    {
                        return $this->page;
                    }
                }, $this->pages);
            }
        });
    }

    public function testACopyHasNothingOfTheVisitorWhoAskedForIt(): void
    {
        $response = $this->page();
        $headers = $response->getHeaders();
        $headers->set('Content-Language', 'en')->set('X-Visitor', 'Ann')->set('ETag', 'x')->set('X-Robots-Tag', 'none');
        EdgeOutput::$headers = ['Set-Cookie: _abtestcraft_vid=1; path=/', 'X-Debug: Ann', 'Link: </a.css>; rel=preload'];

        self::assertTrue($this->copies->share($response, $this->key('variant')));

        self::assertEqualsCanonicalizing(
            ['content-type', 'content-language', 'x-robots-tag', 'cache-control', strtolower(EdgeCopies::HEADER)],
            array_keys($headers->toArray()),
        );
        self::assertSame(['Link: </a.css>; rel=preload'], EdgeOutput::$headers);
        self::assertSame('private, no-cache', $headers->get('Cache-Control'));
        // The last: or Cloudflare goes on with an old copy for as long as the site answers with errors
        self::assertSame(
            'public, max-age=60, stale-while-revalidate=600, stale-if-error=0',
            $headers->get(EdgeCopies::HEADER),
        );
        self::assertSame(1, preg_match('/<script data-abtc-copy="([^"]+)" data-abtc-view>/', $response->content, $match));
        self::assertSame("{$this->test->id}.variant.pricing", EdgeCopies::signed(htmlspecialchars_decode($match[1])));
    }

    /** @dataProvider privateResponses */
    public function testWhatNeverBecomesACopy(\Closure $change): void
    {
        $response = $this->page();
        $change($response);
        $before = [$response->content, $response->getHeaders()->toArray(), EdgeOutput::$headers];

        self::assertFalse($this->copies->share($response, $this->key('variant')));

        self::assertSame($before, [$response->content, $response->getHeaders()->toArray(), EdgeOutput::$headers]);
    }

    public static function privateResponses(): array
    {
        return [
            'another cookie' => [static fn(Response $r) => $r->getCookies()->add(new Cookie(['name' => 'cart']))],
            'a raw cookie' => [static fn(Response $r) => $r->getRawCookies()->add(new Cookie(['name' => 'cart']))],
            'a cookie header' => [static fn(Response $r) => $r->getHeaders()->set('Set-Cookie', 'cart=1')],
            'a cookie sent by PHP' => [static fn() => EdgeOutput::$headers = ['Set-Cookie: cart=1; path=/']],
            'compressed' => [static fn(Response $r) => $r->getHeaders()->set('Content-Encoding', 'gzip')],
            'compressed by PHP' => [static fn() => EdgeOutput::$headers = ['Content-Encoding: gzip']],
            'printed by a listener' => [static fn() => EdgeOutput::$printed = 'Hello Ann'],
            'not a page' => [static fn(Response $r) => $r->getHeaders()->set('Content-Type', 'application/json')],
            'without the script' => [static fn(Response $r) => $r->content = '<html><body>No script</body></html>'],
        ];
    }

    /** @dataProvider addresses */
    public function testTheAddressOfAPage(?string $expected, string $base, string $page): void
    {
        $this->site->setBaseUrl($base);

        self::assertSame($expected, EdgeCopies::address((int) $this->site->id, $page));
    }

    public static function addresses(): array
    {
        return [
            ['https://www.example.com/pricing', 'https://www.example.com/', 'pricing'],
            ['https://www.example.com/', 'https://www.example.com/', ''],
            ['https://www.example.com/', 'https://WWW.Example.com', ''],
            ['https://www.example.com:8443/nl/prijzen/zakelijk', 'https://www.example.com:8443/nl/', 'prijzen/zakelijk'],
            ['https://www.example.com/caf%C3%A9', 'https://www.example.com/', 'café'],
            'six levels' => ['https://www.example.com/a/b/c/d/e/f', 'https://www.example.com/', 'a/b/c/d/e/f'],
            'seven' => [null, 'https://www.example.com/', 'a/b/c/d/e/f/g'],
            'a host only the request knows' => [null, '/', 'pricing'],
            'no scheme' => [null, '//www.example.com/', 'pricing'],
            'an address the rule can’t hold' => [null, 'https://www.example.com/', 'a;b'],
        ];
    }

    public function testAHostThatOnlyTheRequestKnowsGetsNone(): void
    {
        Craft::$app->getRequest()->isWebAliasSetDynamically = true;
        $general = Craft::$app->getConfig()->getGeneral();
        $this->configure($general, ['aliases' => ['@abtcTest' => '@web', '@abtcFixed' => self::HOST] + $general->aliases]);
        Craft::setAlias('@abtcTest', self::HOST);
        Craft::setAlias('@abtcFixed', self::HOST);
        putenv('ABTC_TEST_URL=@web');
        try {
            foreach (['@web/', '$ABTC_TEST_URL/', '@abtcTest/'] as $base) {
                $this->site->setBaseUrl($base);
                self::assertNull(EdgeCopies::address((int) $this->site->id, 'pricing'), $base);
            }
            $this->site->setBaseUrl('@abtcFixed/');
            self::assertSame(self::PAGE, EdgeCopies::address((int) $this->site->id, 'pricing'));
        } finally {
            putenv('ABTC_TEST_URL');
            // Craft 5.0.0 can't take an alias away with setAlias(…, null)
            unset(Craft::$aliases['@abtcTest'], Craft::$aliases['@abtcFixed']);
        }
    }

    public function testAPagesShape(): void
    {
        $shapes = [
            '/' => '1-', '/a' => '1', '/a/' => '2-', '/a/b' => '2', '/a/b/' => '3-', '/a/b/c/d/e/f' => '6',
            '/a/b/c/d/e/f/' => null, '' => null, 'a' => null, '//a' => null, '/a//b' => null, '/a/../b' => null,
            '/a/.' => null, '/a;b' => null, '/a,b' => null, '/a b' => null, "/a\n" => null, '/%C3%A9' => '1',
            '/' . str_repeat('a', 1000) => null,
        ];
        foreach ($shapes as $path => $shape) {
            self::assertSame($shape, EdgeRules::shape((string) $path), (string) $path);
        }
    }

    public function testTheRulesFitWhatCloudflareTakes(): void
    {
        foreach ([EdgeRules::rewriteWhen(['OneMore', 'AndAnother']), EdgeRules::rewriteTo(), EdgeRules::cacheWhen()] as $text) {
            self::assertLessThan(4096, strlen($text));
            self::assertSame(substr_count($text, '('), substr_count($text, ')'));
        }
        self::assertSame(
            ['AndAnother', 'OneMore', '_identity'],
            array_values(array_diff(
                EdgeRules::cookiesIn(EdgeRules::rewriteWhen(['OneMore', 'AndAnother'])),
                [Craft::$app->getConfig()->getGeneral()->phpSessionName],
            )),
        );
    }

    /** @group needs-blitz */
    public function testAPurgerIsToldWhereCloudflareKeepsAStoredVersion(): void
    {
        if (!Craft::$app->getPlugins()->getPlugin('blitz')) {
            self::markTestSkipped('Requires Blitz');
        }
        $key = $this->key('variant');
        $plain = ['siteId' => (int) $this->site->id, 'uri' => 'contact'];

        // Visitors are at either address, whichever form the site's links have
        foreach ([false, true] as $hasSlashes) {
            Craft::$app->getConfig()->getGeneral()->addTrailingSlashesToUrls = $hasSlashes;
            [$bare, $slash, $other] = EdgeCopies::purged([$key->model(), $plain]);

            self::assertSame($plain, $other);
            self::assertSame(1, preg_match('~^(.+)\?__abtc=(c[a-f0-9]{19})$~D', $bare->getUrl(), $match));
            self::assertSame([self::PAGE, self::PAGE . "/?__abtc=$match[2]"], [$match[1], $slash->getUrl()]);
        }
        $this->pass(self::PAGE);
        self::assertTrue($this->mayShare($match[2]));

        $home = VersionKey::forVersion($this->test, 'variant', '', (string) Generations::read((int) $this->test->id));
        $purged = EdgeCopies::purged([$home->model()]);
        self::assertCount(1, $purged);
        self::assertStringStartsWith(self::HOST . '/?__abtc=c', $purged[0]->getUrl());
        // Where no copies are handed out, there's nothing else to clear
        $this->site->setBaseUrl('/');
        self::assertEquals([$home->model()], EdgeCopies::purged([$home->model()]));
    }

    /** @group needs-blitz */
    public function testBlitzCanClearAWholeSiteByItsTag(): void
    {
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        if (!$blitz || !property_exists(CloudflarePurger::class, 'purgeBySiteTag')) {
            self::markTestSkipped('Requires a Blitz that can');
        }
        $was = $blitz->get('cachePurger');
        $this->restore[] = static fn() => $blitz->set('cachePurger', $was);
        foreach ([true, false] as $isByTag) {
            $blitz->set('cachePurger', $purger = new CloudflarePurger(['purgeBySiteTag' => $isByTag]));
            $response = $this->page();

            self::assertTrue($this->copies->share($response, $this->key('variant')));

            self::assertSame(
                $isByTag ? $purger->getSiteCacheTag((int) $this->site->id) : null,
                $response->getHeaders()->get('Cache-Tag'),
            );
        }
    }

    private function configure(object $settings, array $values): void
    {
        foreach ($values as $name => $value) {
            $was = $settings->$name;
            $this->restore[] = static fn() => $settings->$name = $was;
            $settings->$name = $value;
        }
    }

    private function createTest(): Test
    {
        $ids = (new Query())->select(['id'])->from('{{%elements}}')->limit(2)->column();
        $record = new TestRecord();
        $record->siteId = $this->site->id;
        $record->name = 'Copies';
        $record->handle = 'copies' . StringHelper::randomString(8);
        $record->status = Test::STATUS_RUNNING;
        $record->controlEntryId = (int) $ids[0];
        $record->goalType = Goal::TYPE_PHONE;
        $record->save(false);
        TestVariants::add($record->id, (int) $ids[1]);

        return $this->plugin->tests->getTestById((int) $record->id);
    }

    private function setTest(array $values): void
    {
        Db::update('{{%abtestcraft_tests}}', $values, ['id' => $this->test->id], updateTimestamp: false);
        $this->plugin->variants->forget((int) $this->test->id);
        $this->test = $this->plugin->tests->getTestById((int) $this->test->id);
    }

    private function key(string $version): VersionKey
    {
        return VersionKey::forVersion($this->test, $version, 'pricing', Generations::read((int) $this->test->id));
    }

    private function marker(string $version): string
    {
        return EdgeCopies::sign("{$this->test->id}.$version.pricing");
    }

    private function joinAs(string $version): void
    {
        $record = new VisitorRecord();
        $record->testId = $this->test->id;
        $record->visitorId = $this->visitorId;
        $record->variant = $version;
        $record->converted = false;
        $record->save(false);
        $_COOKIE["_abtestcraft_{$this->site->id}_{$this->test->handle}"] = $version;
        $_COOKIE['_abtestcraft_vid'] = $this->visitorId;
        $_COOKIE['_abtestcraft_on'] = '1';
    }

    private function visit(string $url, string $host = self::HOST): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $url, 'HTTPS' => 'on'] + $_SERVER;
        $_SERVER['QUERY_STRING'] = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($_SERVER['QUERY_STRING'], $_GET);
        $_REQUEST = $_GET;
        $request = new Request(['cookieValidationKey' => 'x', 'isConsoleRequest' => false]);
        $request->setHostInfo($host);
        $request->setUrl($url);
        $request->isWebAliasSetDynamically = false;
        Craft::$app->set('request', $request);
        Craft::$app->set('response', new Response());
        EdgeOutput::$headers = EdgeOutput::$cookies = [];
    }

    private function askAsCheck(string $page): void
    {
        Craft::$app->getRequest()->getHeaders()->set('X-ABTestCraft-Check', EdgeCopies::sign($page));
    }

    private function page(): Response
    {
        $response = new Response();
        $response->getHeaders()->set('Content-Type', 'text/html; charset=UTF-8');
        $response->content = '<html><body>Prices' . $this->plugin->pageVisits->getBeaconScript() . '</body></html>';

        return $response;
    }

    private function pass(string $address): void
    {
        (new \ReflectionMethod(EdgeCheck::class, 'save'))
            ->invoke($this->plugin->edgeCheck, $address, EdgeCheck::PASSED, '');
    }

    private function mayShare(string $name): bool
    {
        $this->visit("/pricing?__abtc=$name");
        $copies = new EdgeCopies();
        $copies->begin();
        $may = $copies->mayShare($this->key('variant'));
        EdgeOutput::$cookies = [];

        return $may;
    }

    private function views(string $version): int
    {
        return (int) DailyStatsRecord::find()->where(['testId' => $this->test->id, 'variant' => $version])
            ->sum('impressions');
    }

    /** @return list<array{0: string, 1: string}> The path and value of each copy cookie sent since the last call */
    private function pointers(): array
    {
        $sent = array_filter(EdgeOutput::$cookies, static fn(array $cookie) => $cookie['name'] === EdgeRules::COOKIE);
        EdgeOutput::$cookies = [];

        return array_values(array_map(
            static fn(array $cookie) => [$cookie['options']['path'], $cookie['value']],
            $sent,
        ));
    }
}
