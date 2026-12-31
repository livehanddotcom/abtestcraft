<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\elements\User;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Tested pages kept ready (ReadyPagesService): visits that aren't a plain view of the page, and pages that do more than
 * show something, go the way they always went
 */
final class ReadyPagesVisitsIntegrationTest extends Unit
{
    use ReadyVisits;

    /** @dataProvider otherRequests */
    public function testOnlyAPlainViewOfThePageIsAnsweredFromTheCache(
        string $path,
        string $method = 'GET',
        array $headers = [],
    ): void {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        if (str_contains($path, 'TOKEN')) {
            $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_PREVIEW, null);
            $path = str_replace('TOKEN', $link->token, $path);
        }
        $ask = fn(int $who): array => $this
            ->request($method, $path, [], [], self::BROWSER, ["X-Forwarded-For: 70.$who.0.1", ...$headers]);
        $before = $ask(1);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
        $visitors = $this->visitorCount($test);
        $after = $ask(2);

        $this->assertFalse(self::isReady($after));
        $this->assertSame($before['status'], $after['status']);
        $this->assertSame($before['body'], $after['body']);
        $this->assertSame(array_keys($before['newCookies']), array_keys($after['newCookies']));
        $this->assertSame($before['newCookies'] === [] ? 0 : 1, $this->visitorCount($test) - $visitors);
    }

    /** @return array<string, array{0: string, 1?: string, 2?: string[]}> */
    public static function otherRequests(): array
    {
        return [
            'the second page of a list' => [self::PAGE . '/p2'],
            'a parameter the site may use' => [self::PAGE . '?color=red'],
            'only its headers' => [self::PAGE, 'HEAD'],
            'a form sent to it' => [self::PAGE, 'POST'],
            'fetched ahead' => [self::PAGE, 'GET', ['Sec-Purpose: prefetch']],
            'a preview link' => [self::PAGE . '?abtestcraft-preview=TOKEN'],
            'a preview link that is none' => [self::PAGE . '?abtestcraft-preview=x'],
            'an editor looking at the original' => [self::PAGE . '?abtestcraft-original=1'],
            'its address in capitals' => ['/pages/Original-Page'],
            'its address with index.php' => ['/index.php/pages/original-page'],
            'its address in a parameter' => ['/index.php?p=pages/original-page'],
            'its address with escapes' => ['/pages/%6Friginal-page'],
            'its address with another slash' => ['//pages/original-page'],
            'another page' => ['/pages/contact'],
            'no page' => ['/pages/original-page/none'],
        ];
    }

    public function testSomeoneSignedInGetsTheirOwnPage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ currentUser.username ?? "nobody" }}</p>');
        $this->assertSame('nobody', $this->extra($this->makeReady()));
        /** @var User $user */
        [$cookies, $user] = $this->editorSession();
        try {
            foreach ([1, 1] as $who) {
                $response = $this->visit($who, $cookies);
                $this->assertFalse(self::isReady($response));
                $this->assertSame($user->username, $this->extra($response));
            }
            $response = $this->visit(1);
            $this->assertTrue(self::isReady($response));
            $this->assertSame('nobody', $this->extra($response));
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    public function testAVisitorWithSomethingInTheirSessionGetsTheirOwnPage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            {% if craft.app.request.rawCookies.getValue('start') %}{% do craft.app.session.set('name', 'Jane') %}{% endif %}
            <p id="extra">{{ craft.app.session.get('name') ?? 'nobody' }}</p>
            TWIG);
        $this->assertSame('nobody', $this->extra($this->makeReady()));
        $cookies = $this->visit(1, ['start' => 'yes'])['cookies'];
        unset($cookies['start']);
        foreach ([1, 1] as $who) {
            $response = $this->visit($who, $cookies);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('Jane', $this->extra($response));
        }
        $response = $this->visit(1);
        $this->assertTrue(self::isReady($response));
        $this->assertSame('nobody', $this->extra($response));
    }

    /**
     * A CDN can send a secret with every request, that the site's server lets nobody in without. It looks like an ID of
     * the visitor's, and with only one from each visitor no page would ever be ready.
     */
    public function testWhatEveryRequestHasTheSameSetsNoVisitorApart(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.app.request.headers.get("X-Origin-Verify") ?? "none" }}</p>');
        $secret = md5('of the CDN');
        $through = ["X-Origin-Verify: $secret"];
        foreach ([1, 2, 3] as $who) {
            $this->assertSame($secret, $this->extra($this->visit($who, headers: $through)));
        }
        $this->makeReady(headers: $through);
        $response = $this->visit(4, headers: $through);
        $this->assertTrue(self::isReady($response));
        $this->assertSame($secret, $this->extra($response));

        // Someone with none, or with another, never gets a page made with this one
        foreach ([5 => 'none', 6 => md5('of someone else')] as $who => $other) {
            $response = $this->visit($who, headers: $other === 'none' ? [] : ["X-Origin-Verify: $other"]);
            $this->assertFalse(self::isReady($response));
            $this->assertSame($other, $this->extra($response));
        }
    }

    public function testAnIdOfEachVisitorsOwnInAHeaderGivesThemTheirOwnPage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.app.request.headers.get("X-Customer") }}</p>');
        foreach (range(1, 15) as $who) {
            $this->later($who === 8 ? 61 : 0);
            $id = md5((string) ($who % 13));
            $response = $this->visit($who, headers: ["X-Customer: $id"]);
            $this->assertFalse(self::isReady($response));
            $this->assertSame($id, $this->extra($response));
        }
    }

    // ========================================
    // Pages that aren't just shown
    // ========================================

    /** @dataProvider busyPages */
    public function testAPageThatDoesMoreIsMadeForEachVisitor(string $twig, string $code = ''): void
    {
        $this->keepReady([], $code);
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage($twig);
        foreach ([1, 2, 3, 4, 5, 6] as $who) {
            $this->later($who === 4 ? 61 : 0);
            $this->assertFalse(self::isReady($this->visit($who)));
        }
    }

    /** @return array<string, string[]> */
    public static function busyPages(): array
    {
        $write = 'UPDATE {{%systemmessages}} SET [[subject]] = [[subject]] WHERE 1 = 0';
        $form = '<form method="post">{{ csrfInput() }}</form>';
        $private = "{% header 'Cache-Control: private' %}";

        return [
            'it counts its views' => ["{% do craft.app.db.createCommand('$write').execute() %}"],
            'it keeps something for the visitor' => ["{% do craft.app.session.set('seen', 'yes') %}"],
            'it leaves the visitor a message' => ["{% do craft.app.session.setNotice('Hello') %}"],
            // (It doesn't wait for the answer, as nobody's there)
            'it asks another server' => ["{% do craft.app.api.client.getAsync('http://127.0.0.1:9') %}"],
            'the database picks by chance' => [
                "{% do craft.app.db.createCommand('SELECT ' ~ (craft.app.db.isMysql ? 'RAND()' : 'RANDOM()')).queryScalar() %}",
            ],
            'it reads another database' => [
                "{% do craft.app.get('shop').createCommand('SELECT 1').queryScalar() %}",
                '$db = Craft::$app->getDb(); Craft::$app->set("shop", ["class" => \yii\db\Connection::class,
                    "dsn" => $db->dsn, "username" => $db->username, "password" => $db->password]);',
            ],
            'it ends early' => ['{% exit %}'],
            'it says it is missing' => ['{% do craft.app.response.setStatusCode(404) %}'],
            'it is no HTML' => ["{% header 'Content-Type: application/xhtml+xml' %}"],
            'it says it is for one visitor' => [$private],
            // (Craft's form token has headers of its own, which take the place of those from above it)
            '... below its form' => [$form . $private],
            '... above its form' => [$private . $form],
            '... in other words' => ["{% do craft.app.response.headers.set('cache-control', 'no-store') %}$form"],
            '... in Craft\'s words, below its form' => [$form . '{% do craft.app.response.setNoCacheHeaders() %}'],
        ];
    }

    public function testViewsInALogOfThemAreAllInIt(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->createTable('{{%logs}}', ['id' => 'pk', 'page' => 'string']);
        $this->addToPage("{% do craft.app.db.createCommand().insert('{{%logs}}', {page: 'original'}).execute() %}");
        foreach ([1, 2, 3, 4, 5, 6] as $who) {
            $this->later($who === 4 ? 61 : 0);
            $this->visit($who);
        }
        $this->assertSame(6, (int) (new Query())->from('{{%logs}}')->count());
    }

    public function testVisitorsWhoAreSentElsewhereAreEachTime(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("{% if craft.app.request.isMobileBrowser %}{% redirect 'pages/contact' %}{% endif %}");
        $this->makeReady();
        foreach ([1, 2, 3, 4] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $this->assertSame(302, $this->visit($who, browser: self::PHONE)['status']);
            $this->assertTrue(self::isReady($this->visit($who)));
        }
    }

    /**
     * Everyone is sent elsewhere from now on, and nobody told Craft
     */
    public function testOnceAVisitorIsSentElsewhereTheStoredPageGoes(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("{% if craft.app.cache.get('abtestcraft.test.moved') %}{% redirect 'pages/contact' %}{% endif %}");
        Craft::$app->getCache()->delete('abtestcraft.test.moved');
        $this->makeReady();
        Craft::$app->getCache()->set('abtestcraft.test.moved', true, 60);
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->checkEveryone();
        $this->assertSame(302, $this->visit(2)['status']);
        $this->checkEveryone(false);
        $this->assertSame(302, $this->visit(3)['status']);
        Craft::$app->getCache()->delete('abtestcraft.test.moved');
    }

    /**
     * A page is only watched to learn from it: it's served, and tested, all the same when that fails
     *
     * @dataProvider failures
     */
    public function testAPageIsServedAsUsualWhenWatchingItFails(string $code): void
    {
        $this->keepReady([], $code);
        $test = $this->createTest(['trafficSplit' => 100]);
        foreach ([1, 2, 3, 4] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $response = $this->visit($who);
            $this->assertSame(200, $response['status'], substr($response['body'], 0, 500));
            $this->assertSame('Variant page', $this->title($response));
            $this->assertFalse(self::isReady($response));
        }
        $this->assertSame(4, $this->visitorCount($test));
    }

    /** @return array<string, array{string}> Something breaks in the middle of it, as when the plugin is just updated */
    public static function failures(): array
    {
        return [
            'once the page is made' => [
                self::BROKEN_WATCH,
            ],
            'once the response is ready' => [
                'Craft::$app->getPlugins()->on("afterLoadPlugins", static fn() =>
                    \livehand\abtestcraft\ABTestCraft::getInstance()->set(
                        "pageCache",
                        new class extends \livehand\abtestcraft\services\PageCacheService {
                            public function getBlitzCacheControl(): ?string { throw new \Error("Class not found"); }
                        },
                    ));',
            ],
        ];
    }

    /** @return array<string, array{int}> After how many messages Craft writes out its log */
    public static function logsWrittenOut(): array
    {
        return ['in the end' => [1000], 'at once' => [1]];
    }

    /**
     * A picture that can't be made just then isn't on the page: the next visitor may get it whole
     *
     * @dataProvider logsWrittenOut
     */
    public function testAPageOnWhichSomethingFailedIsntKeptAtOnce(int $after): void
    {
        // (What fails at every start has nothing to do with the page)
        $this->keepReady([], "Craft::getLogger()->flushInterval = $after; Craft::error('No connection', 'newsletter');");
        $this->createTest(['trafficSplit' => 100]);
        $this->failOnPage();
        foreach ([1, 2, 3, 4] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('', $this->extra($response));
        }
        $this->failOnPage(false);
        $this->assertSame('A picture', $this->extra($this->makeReady()));
        $response = $this->visit(5);
        $this->assertTrue(self::isReady($response));
        $this->assertSame('A picture', $this->extra($response));
    }

    /** Craft's queue makes the sizes of a new picture in a minute or so. Until then each view puts jobs in it. */
    public function testAPageIsReadySoonOnceItsImagesAreMade(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $cache = Craft::$app->getCache();
        $cache->set('abtestcraft.test.images', 'to be made');
        $this->addToPage("{% if craft.app.cache.get('abtestcraft.test.images') %}"
            . "{% do craft.app.db.createCommand('UPDATE {{%queue}} SET [[priority]] = 1 WHERE 1 = 0').execute() %}"
            . "<img src=\"{{ actionUrl('assets/generate-transform', {transformId: 1}) }}\">"
            . '{% else %}<img src="/uploads/_320/picture.jpg">{% endif %}');
        foreach (range(1, 8) as $who) {
            $this->assertFalse(self::isReady($this->visit($who)));
        }
        $cache->delete('abtestcraft.test.images');
        $this->makeReady();
        $this->assertFalse(self::isReady($this->visit(9)), 'It was left alone after that');

        $this->later(240);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(10)));
    }

    /** Many a site has an error of long ago in its log at each visit: that's what the page is like */
    public function testAPageOnWhichSomethingAlwaysFailsIsReadyLater(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->failOnPage();
        $this->makeReady();
        $this->later(480);
        $this->assertFalse(self::isReady($this->visit(1)));
        $this->later(61);
        $this->assertFalse(self::isReady($this->visit(2)));
        $this->assertTrue(self::isReady($this->visit(3)));

        // ... for five minutes at a time, as someone may put it right
        $this->later(301);
        $this->assertFalse(self::isReady($this->visit(4)));
        $this->assertTrue(self::isReady($this->visit(5)));
        // (For a minute after that others would get the old one, while the visitor before still has a new one made)
        $this->later(361);
        $this->failOnPage(false);
        $response = $this->visit(6);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('A picture', $this->extra($response));
        $this->assertFalse(self::isReady($this->visit(7)), 'It goes by what the last visitor got');
    }

    /** Whether a picture on the page can't be made from now on */
    private function failOnPage(bool $isOn = true): void
    {
        $fails = 'abtestcraft.test.fails';
        Craft::$app->getCache()->set($fails, $isOn);
        if ($isOn) {
            $this->addToPage("<p id=\"extra\">{% if craft.app.cache.get('$fails') %}"
                . "{% do craft.app.log.logger.log('Not writeable', 1, 'pictures') %}{% else %}A picture{% endif %}</p>");
        }
    }

    // ========================================
    // The site around it
    // ========================================

    /** @dataProvider obstacles */
    public function testSomeSitesKeepNoneReady(string $code, array $settings = []): void
    {
        $this->keepReady($settings, $code);
        $this->createTest(['trafficSplit' => 100]);
        foreach ([1, 2, 3, 4, 5] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('Variant page', $this->title($response));
        }
    }

    /** @return array<string, array{0: string, 1?: array<string, mixed>}> */
    public static function obstacles(): array
    {
        return [
            'it is switched off' => ['', ['versionCache' => false]],
            'dev mode' => ['Craft::$app->getConfig()->getGeneral()->devMode = true;'],
            'a cache that keeps nothing' => ['Craft::$app->set("cache", new \yii\caching\DummyCache());'],
            'code that knows the visitor\'s IP address' => [
                '$isOffice = ($_SERVER["REMOTE_ADDR"] ?? "") === "203.0.113.7";',
            ],
            'a setting of its own that depends on it' => [
                '$office = ["remoteIp" => Craft::$app->getRequest()->getUserIP() === "203.0.113.7"];',
            ],
            'code that tells another server' => [
                'if (false) { curl_exec(curl_init("https://stats.example.com/hit")); }',
            ],
            'code of its own before each page' => [
                '\yii\base\Event::on(\craft\controllers\TemplatesController::class, "beforeAction", fn() => null);',
            ],
        ];
    }

    /**
     * Behind a proxy a site says which header has the visitor's IP address, and other plugins have settings with such
     * names: nobody asks for the address there
     *
     * @dataProvider mentions
     */
    public function testToSayWhereTheIpAddressIsIsNotToAskForIt(string $code): void
    {
        $this->keepReady([], $code);
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
    }

    /** @return array<string, string[]> */
    public static function mentions(): array
    {
        return [
            'config/general.php' => [
                '\craft\config\GeneralConfig::create()->ipHeaders(["CF-Connecting-IP", "X-Real-IP"])->devMode(false);',
            ],
            'config/app.web.php' => [
                '$request = ["trustedHosts" => ["10.0.0.0/8" => ["X-Forwarded-For"], "any"], "cookies" => []];'
                    . '$request["ipHeaders"] = array("Client-IP", "X-Forwarded-For");',
            ],
            'another plugin\'s settings' => ['$retour = ["recordRemoteIp" => true, \'strip_user_ip\' => false];'],
            'a comment' => ['/* The visitor\'s address (REMOTE_ADDR) is the proxy\'s here */'],
        ];
    }

    /**
     * A page made for the office can't be told from any other by who got it so far, and what the site's code tells
     * another server about each visitor is lost with a stored page. The site can say that this isn't so.
     *
     * @dataProvider harmless
     */
    public function testASiteCanSayThatCodeLikeThatIsntForItsPages(string $what, string $code): void
    {
        $this->keepReady(['versionCacheIgnore' => $what], $code);
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
    }

    /** @return array<string, string[]> */
    public static function harmless(): array
    {
        $obstacles = self::obstacles();

        return [
            'the IP address' => ['ip', $obstacles['code that knows the visitor\'s IP address'][0]],
            'another server' => ['call', $obstacles['code that tells another server'][0]],
        ];
    }

    /**
     * Blitz keeps the site's other pages, and never one of a test's: everyone would get the same version
     *
     * @group needs-blitz
     */
    public function testBlitzKeepsTheOtherPagesAndNoReadyOne(): void
    {
        $this->keepReady([], '\yii\base\Event::on(\craft\services\Plugins::class, "afterLoadPlugins", function () {
            $blitz = \putyourlightson\blitz\Blitz::$plugin;
            $blitz->settings->cachingEnabled = true;
            $blitz->settings->includedUriPatterns = [["siteId" => "", "uriPattern" => ".*"]];
            $blitz->set("cacheStorage", ["class" => \putyourlightson\blitz\drivers\storage\YiiCacheStorage::class]);
        });');
        $test = $this->createTest();
        $other = '/' . $this->guidePage('Another page')->uri;
        $isFromBlitz = static fn(array $response): bool => str_contains($response['headers']['x-powered-by'] ?? '', 'Blitz');
        $this->visit(1, path: $other);
        $this->assertTrue($isFromBlitz($this->visit(2, path: $other)));

        $got = [];
        for ($who = 1; $who <= 30; $who++) {
            $this->later(31);
            $response = $this->visit($who);
            $this->assertFalse($isFromBlitz($response));
            $this->assertPrivate($response);
            $got[$this->title($response)][] = self::isReady($response);
        }
        $this->assertSame(30, $this->visitorCount($test));
        $this->assertContains(true, $got['Original page']);
        $this->assertContains(true, $got['Variant page']);
        $this->assertTrue($isFromBlitz($this->visit(3, path: $other)));
    }

    public function testAnOfflineSiteIsOffline(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $config = Craft::$app->getProjectConfig();
        $setLive = static function (bool $isLive) use ($config): void {
            $config->set('system.live', $isLive);
            $config->saveModifiedConfigData();
        };
        $setLive(false);
        try {
            $response = $this->request('GET', self::PAGE, [], [], self::BROWSER, ['X-Forwarded-For: 21.0.0.1'], true);
            $this->assertSame(503, $response['status']);
        } finally {
            $setLive(true);
        }
    }

    /**
     * The visitor can't be counted now, and mustn't wait for it: the page as it is without the plugin
     */
    public function testALockOnThePluginsTablesDoesntHoldThePageUp(): void
    {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $db = Craft::$app->getDb();
        $table = $db->quoteTableName($db->getSchema()->getRawTableName('{{%abtestcraft_visitors}}'));
        $other = new \PDO($db->dsn, $db->username, $db->password);
        $other->exec($db->getIsPgsql() ? 'BEGIN' : "LOCK TABLES $table WRITE");
        if ($db->getIsPgsql()) {
            $other->exec("LOCK TABLE $table IN ACCESS EXCLUSIVE MODE");
        }
        $started = microtime(true);
        try {
            $response = $this->visit(1);
        } finally {
            $waited = microtime(true) - $started;
            $other->exec($db->getIsPgsql() ? 'ROLLBACK' : 'UNLOCK TABLES');
        }
        $this->assertSame(200, $response['status']);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('Original page', $this->title($response));
        $this->assertLessThan(8, $waited);
        $this->assertSame(4, $this->visitorCount($test));
        $this->assertTrue(self::isReady($this->visit(1)), 'Everything as before');
    }
}
