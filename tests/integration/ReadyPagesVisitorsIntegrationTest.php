<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Who a ready page is for (SeenPages, Questions): only someone it would have been made for. Pages that choose what they
 * show in ways that once sent a visitor another one's.
 */
final class ReadyPagesVisitorsIntegrationTest extends Unit
{
    use ReadyVisits;

    /** For everyone who didn't come from an ad or in the site's app, until they close it */
    private const POPUP = "{{ %s or craft.app.request.rawCookies.getValue('popup') ? 'nothing' : 'the popup' }}";

    private const CLOSED = ['cookies' => ['popup' => 'closed']];
    private const IN_APP = ['headers' => ['X-Site-App: 1']];

    /**
     * Each thing about the new visitor was seen before, with a page that isn't theirs
     *
     * @dataProvider choices
     * @param string $twig What the page shows, chosen by things about the visitor
     * @param list<array{array<string, mixed>, string}> $known Kinds of visitors who came, and what they see
     * @param array<string, mixed> $new One who hasn't
     * @param string $theirs What they see
     * @param string $code The site's own, run as the plugin starts
     */
    public function testAPageIsForThoseItWouldBeMadeFor(
        string $twig,
        array $known,
        array $new,
        string $theirs,
        string $code = '',
    ): void {
        $this->keepReady([], $code);
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage($twig);
        $who = 0;
        for ($round = 1; $round <= 5; $round++) {
            $this->later($round === 3 ? 61 : 0);
            foreach ($known as [$kind, $sees]) {
                $response = $this->visitAs($kind, ++$who);
                $this->assertStringContainsString("[$sees]", $response['body']);
                $this->assertTrue($round < 5 || self::isReady($response), "There's one for them ($sees)");
            }
        }
        for ($i = 0; $i < 3; $i++) {
            $this->assertStringContainsString("[$theirs]", $this->visitAs($new, ++$who)['body']);
        }
    }

    /** @return array<string, array{0: string, 1: list<array{array<string, mixed>, string}>, 2: array<string, mixed>, 3: string, 4?: string}> */
    public static function choices(): array
    {
        $popup = static fn(string $isNotFor): string => '[' . sprintf(self::POPUP, $isNotFor) . ']';
        $fromAnAd = ['query' => '?gclid=Cj0KCQiA%s'];
        $fromPartner = ['headers' => ['Referer: https://partner.example/']];
        $inFrench = ['headers' => ['Accept-Language: fr-FR,fr;q=0.9']];
        $ask = 'Craft::$app->params["isApp"] = ';

        return [
            'an ad, and whether they closed it' => [
                $popup("craft.app.request.getQueryParam('gclid')"),
                [[$fromAnAd, 'nothing'], [self::CLOSED, 'nothing']],
                [],
                'the popup',
            ],
            'where they came from, and whether they closed it' => [
                $popup("'partner.example' not in craft.app.request.referrer ?? ''"),
                [[[], 'nothing'], [$fromPartner + self::CLOSED, 'nothing']],
                $fromPartner,
                'the popup',
            ],
            'a header of their browser, and whether they closed it' => [
                $popup("craft.app.request.headers.get('Sec-GPC') == '1'"),
                [[['headers' => ['Sec-GPC: 1']], 'nothing'], [self::CLOSED, 'nothing']],
                [],
                'the popup',
            ],
            'their device, their language, and whether they closed it' => [
                $popup("not craft.app.request.isMobileBrowser or craft.app.request.acceptableLanguages|first != 'fr-FR'"),
                [
                    [[], 'nothing'],
                    [['browser' => self::PHONE], 'nothing'],
                    [$inFrench, 'nothing'],
                    [['browser' => self::PHONE] + $inFrench + self::CLOSED, 'nothing'],
                ],
                ['browser' => self::PHONE] + $inFrench,
                'the popup',
            ],
            'asked by the site\'s code' => [
                $popup('craft.app.params.isApp'),
                [[self::IN_APP, 'nothing'], [self::CLOSED, 'nothing']],
                [],
                'the popup',
                'Craft::$app->getPlugins()->on("afterLoadPlugins", function () {
                    ' . $ask . 'Craft::$app->getRequest()->getHeaders()->has("X-Site-App");
                });',
            ],
            // (Modules start before plugins do)
            'asked before the plugin starts' => [
                $popup('craft.app.params.isApp'),
                [[self::IN_APP, 'nothing'], [self::CLOSED, 'nothing']],
                [],
                'the popup',
                $ask . 'Craft::$app->getRequest()->getHeaders()->has("X-Site-App");',
            ],
            'their device, asked before the plugin starts' => [
                $popup('craft.app.params.isApp'),
                [[['browser' => self::PHONE], 'nothing'], [self::CLOSED, 'nothing']],
                [],
                'the popup',
                $ask . 'Craft::$app->getRequest()->isMobileBrowser();',
            ],
            'asked past Craft' => [
                $popup('craft.app.params.isApp'),
                [[self::IN_APP, 'nothing'], [self::CLOSED, 'nothing']],
                [],
                'the popup',
                $ask . 'isset($_SERVER["HTTP_X_SITE_APP"]);',
            ],
            // (It's the name of an element, like the ones many templates make by chance)
            'an ID that looks random' => [
                "{% set form = craft.app.request.getQueryParam('utm_campaign') == 'trade' ? '7c1f3a52-88aa' : 'e2b9d417-11bb' %}"
                    . '<div id="{{ form }}"></div><script>showForm("[{{ form }}]")</script>',
                [[[], 'e2b9d417-11bb']],
                ['query' => '?utm_campaign=trade'],
                '7c1f3a52-88aa',
            ],
            'a campaign\'s number' => [
                "[{{ craft.app.request.getQueryParam('gad_campaignid') == '21904837561' ? 'boots' : 'chairs' }}]",
                [[['query' => '?gad_campaignid=21904837561'], 'boots']],
                ['query' => '?gad_campaignid=21904837999'],
                'chairs',
            ],
            'what they allowed' => [
                "{% set said = craft.app.request.rawCookies.getValue('borlabs-cookie')|json_decode %}"
                    . "[{{ said.consents.marketing is defined ? 'the video' : 'a picture' }}]",
                [[['cookies' => ['borlabs-cookie' => '{"consents":{"a":["x"],"marketing":["tube"]},"uid":"%s"}']], 'the video']],
                ['cookies' => ['borlabs-cookie' => '{"consents":{"a":["x"]},"uid":"%s"}']],
                'a picture',
            ],
        ];
    }

    /**
     * Craft signs the cookies a site sets with it, so that nobody can write one themselves
     */
    public function testACookieTypedByHandIsntTheOneTheSiteGave(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.app.request.cookies.getValue("access") == "granted" ? "prices" : "locked" }}</p>');
        $security = Craft::$app->getSecurity();
        $key = Craft::$app->getConfig()->getGeneral()->securityKey;
        $members = ['access' => $security->hashData(serialize(['access', 'granted']), $key)];
        $others = ['access' => 'granted'];
        foreach ([[$members, 'prices'], [$others, 'locked']] as $i => [$cookies, $sees]) {
            foreach ([1, 2, 3, 4, 5] as $who) {
                $this->later($who === 3 ? 61 : 0);
                $response = $this->visit(100 * $i + $who, $cookies);
                $this->assertSame($sees, $this->extra($response));
            }
            $this->assertTrue(self::isReady($response));
        }
        $this->assertSame('prices', $this->extra($this->visit(10, $members)));
        $this->assertSame('locked', $this->extra($this->visit(11, $others)));
        $this->assertSame('locked', $this->extra($this->visit(12)));
    }

    /**
     * An ID says who someone is: what the page shows them can be theirs alone, however it's written there
     *
     * @dataProvider looksAtAnId
     */
    public function testAPageThatLooksAtAnIdIsMadeForEachWhoHasOne(string $twig): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">' . $twig . '</p>');
        foreach ([1, 2, 3, 4, 5] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $response = $this->visit($who, ['_ga' => "GA1.1.123456781$who.170000001$who"]);
            $this->assertFalse(self::isReady($response));
            $this->assertNotSame('new', $this->extra($response));
        }
        $this->assertSame('new', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));
        $response = $this->visit(6, ['_ga' => 'GA1.1.1234567816.1700000016']);
        $this->assertFalse(self::isReady($response));
        $this->assertNotSame('new', $this->extra($response));
    }

    /** @return array<string, string[]> */
    public static function looksAtAnId(): array
    {
        return [
            'whether they have one' => ["{{ craft.app.request.rawCookies.has('_ga') ? 'back' : 'new' }}"],
            'a part of it' => ["{{ (craft.app.request.rawCookies.getValue('_ga') ?? '')|slice(8, 8) ?: 'new' }}"],
        ];
    }

    /**
     * Someone's page has something of theirs on it, written so that it isn't found. It's the same page wherever they are.
     */
    public function testOnePersonInManyPlacesIsOnePerson(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<script>lead = "{{ craft.app.request.getQueryParam("gclid")|e("js") }}"</script>');
        $visit = fn(int $where, string $id): array => $this->visit($where, path: self::PAGE . "?gclid=Cj0KCQiA1-6sBhA_x.9y-Zq$id");
        foreach ([100, 101, 202, 303, 404] as $i => $where) {
            $this->later($i === 2 ? 61 : 0);
            $response = $visit($where, 'ANN');
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString('ANN"', $response['body']);
        }
        $this->assertStringContainsString('BOB"', $visit(1, 'BOB')['body']);
    }

    /**
     * What a browser doesn't send by itself when someone opens a page: whoever does could have a page made that the
     * others get too, with what they like on it
     *
     * @dataProvider oddRequests
     * @param array<string, string> $form
     * @param string[] $headers
     */
    public function testAnOddRequestTeachesNothing(string $query, array $form = [], array $headers = []): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.app.request.getParam("q") }} {{ craft.app.request.absoluteUrl }}</p>');
        foreach ([1, 2, 3, 4] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $from = "X-Forwarded-For: 7$who.0.0.1";
            $response = $this->request('GET', self::PAGE . $query, $form, [], self::BROWSER, [$from, ...$headers]);
            // (The header is only looked at by some versions of Craft. For the others it's a view like any other.)
            $this->assertTrue($headers !== [] || !self::isReady($response));
        }
        foreach ([11, 12, 13, 14, 15] as $who) {
            $this->later($who === 13 ? 61 : 0);
            $response = $this->visit($who);
            $this->assertStringEndsWith(self::PAGE, $this->extra($response));
        }
        $this->assertTrue(self::isReady($response));
    }

    /** @return array<string, array{0: string, 1?: array<string, string>, 2?: string[]}> */
    public static function oddRequests(): array
    {
        return [
            'a form sent as if to open the page' => ['', ['q' => 'ODD']],
            'a parameter without a name' => ['?=ODD'],
            'a parameter PHP can\'t name' => ['?+=ODD'],
            'a parameter that is a list' => ['?utm_source[]=ODD'],
            'a parameter that\'s there twice' => ['?utm_source=ODD&utm_source='],
            'the page in a parameter, twice' => ['?p=ODD&p=pages/original-page'],
            'empty parameters' => ['?&&&utm_source=ODD'],
            // (Craft 5.0 goes by it)
            'another address in a header' => ['', [], ['X-Rewrite-Url: ' . self::PAGE . '?q=ODD']],
        ];
    }
}
