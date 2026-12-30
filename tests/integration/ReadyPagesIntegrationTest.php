<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\TestRulesService;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Tested pages kept ready (ReadyPagesService), over HTTP: who gets a page that's already made, that it's the same as
 * one made for them, and that nobody gets one that isn't theirs or isn't right any more.
 */
final class ReadyPagesIntegrationTest extends Unit
{
    use ReadyVisits;

    public function testAPageIsReadyOnceThreeNetworksGotTheSame(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        // (So that the cache can tell when things last changed)
        $this->visit(100);
        Craft::$app->getElements()->invalidateCachesForElement($this->pages['original-page']);

        $this->assertFalse(self::isReady($this->visit(1)));
        $this->assertFalse(self::isReady($this->visit(2)), 'Only one visitor got it');
        $this->later(60);
        $this->assertFalse(self::isReady($this->visit(3)), 'The page could show the time');
        $this->assertTrue(self::isReady($this->visit(3)));
        $this->assertTrue(self::isReady($this->visit(4)));
    }

    public function testAReadyPageIsTheSameAsOneMadeForTheVisitor(): void
    {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        $made = $this->makeReady();
        $this->assertSame('Variant page', $this->title($made));

        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($made['body'], $ready['body']);
        $this->assertSame(200, $ready['status']);
        $ignored = array_flip(['date', 'x-abtestcraft-page', 'content-length']);
        $this->assertEquals(array_diff_key($made['headers'], $ignored), array_diff_key($ready['headers'], $ignored));
        $this->assertPrivate($ready);
        $this->assertEquals(array_keys($made['newCookies']), array_keys($ready['newCookies']));
        $this->assertContains($this->cookieFor($test, Test::VARIANT_VARIANT), $ready['newCookies']);

        // Counted like the others
        $this->assertSame(5, $this->visitorCount($test));
        $this->assertSame(['control' => 0, 'variant' => 5], $this->dailyVisitors($test));
        $this->assertSame(5, $this->impressions($test));

        // Back again: the same page, one more view and no new visitor
        $again = $this->visit(1, $ready['cookies']);
        $this->assertTrue(self::isReady($again));
        $this->assertSame($made['body'], $again['body']);
        $this->assertSame(5, $this->visitorCount($test));
        $this->assertSame(['control' => 0, 'variant' => 5], $this->dailyVisitors($test));
        $this->assertSame(6, $this->impressions($test));
    }

    /**
     * The plugin's checks run once a minute in someone's page view, and can queue a job. That's not the page's doing.
     */
    public function testThePluginsOwnChecksDontCountAsThePages(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        foreach ([100, 101, 102, 103] as $i => $who) {
            $this->makeChecksDue();
            $this->later($i === 2 ? 61 : 0);
            $this->visit($who);
        }
        $this->makeChecksDue();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertGreaterThan(time() - 30, (int) ABTestCraft::getInstance()->state->get(TestRulesService::TICK_STATE_KEY));
    }

    // ========================================
    // Who gets which version
    // ========================================

    /**
     * A version that's there sooner than the other would seem to be the better one. So until both are ready, everyone
     * gets theirs made. And someone new gets the version picked for them all the same, or the ready one would get
     * more visitors than its share.
     */
    public function testNoVersionIsSentBeforeTheOtherIsReady(): void
    {
        $this->keepReady();
        $test = $this->createTest();
        $titles = [Test::VARIANT_CONTROL => 'Original page', Test::VARIANT_VARIANT => 'Variant page'];
        $inVariant = [];
        for ($who = 100; count($inVariant) < 3; $who++) {
            $response = $this->visit($who);
            if ($this->title($response) === 'Variant page') {
                $inVariant[$who] = $response['cookies'];
            }
        }
        // From here on only the variant's visitors are seen
        Craft::$app->getElements()->invalidateCachesForElement($this->pages['original-page']);
        foreach ($inVariant as $who => $cookies) {
            $this->visit($who, $cookies);
            $this->later(31);
        }

        $before = $this->visitorCount($test);
        $got = ['Original page' => 0, 'Variant page' => 0];
        $isOriginalReady = false;
        for ($who = 1; $who <= 60; $who++) {
            // (A minute after the original's first visitor, its next one is the last it takes)
            $this->later($who === 31 ? 61 : 0);
            $response = $this->visit($who);
            $title = $this->title($response);
            $got[$title]++;
            $this->assertSame($isOriginalReady, self::isReady($response), $title);
            $isOriginalReady = $isOriginalReady || ($who > 30 && $title === 'Original page');
            $version = (string) array_search($title, $titles, true);
            $this->assertContains($this->cookieFor($test, $version), $response['newCookies']);
        }
        $this->assertTrue($isOriginalReady);
        $this->assertGreaterThan(12, $got['Original page']);
        $this->assertGreaterThan(12, $got['Variant page']);
        $this->assertSame($before + 60, $this->visitorCount($test), 'Each counted once');
        $this->assertSame($before + 60, array_sum($this->dailyVisitors($test)));
        $this->assertSame($before + 63, $this->impressions($test));
    }

    /**
     * ... and with a version that never is, as it's another one each time, the other isn't sent either
     */
    public function testAVersionThatCantBeKeptIsntTheSlowerOne(): void
    {
        $this->keepReady();
        $test = $this->createTest();
        $this->addToPage("{% if craft.abtestcraft.getActiveVariant() == 'variant' %}"
            . "{% set n = (craft.app.cache.get('abtestcraft.test.n') ?: 0) + 1 %}"
            . "{% do craft.app.cache.set('abtestcraft.test.n', n, 60) %}<p>No. {{ n }}</p>{% endif %}");
        $inOriginal = $this->in($test, Test::VARIANT_CONTROL);
        foreach (range(1, 9) as $who) {
            $this->visit($who, $this->in($test, Test::VARIANT_VARIANT));
            $this->visit(10 + $who, $inOriginal);
            $this->later(15);
        }
        foreach ([1, 2, 3] as $who) {
            $response = $this->visit($who, $inOriginal);
            $this->assertSame('Original page', $this->title($response));
            $this->assertFalse(self::isReady($response));
        }

        // Those who aren't in the test have nothing to do with it
        $bot = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $this->makeReady(browser: $bot);
        $this->assertTrue(self::isReady($this->visit(1, browser: $bot)));
        $this->assertFalse(self::isReady($this->visit(1, $inOriginal)));
    }

    public function testThoseWhoArentCountedGetTheOriginalWithoutTheScript(): void
    {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        $bot = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $this->makeReady();
        $this->makeReady(browser: $bot);

        $forBot = $this->visit(1, browser: $bot);
        $this->assertTrue(self::isReady($forBot));
        $this->assertSame('Original page', $this->title($forBot));
        $this->assertStringNotContainsString('ABTestCraftConfig =', $forBot['body']);
        $this->assertSame([], $this->abtestcraftCookies($forBot));
        $visitor = $this->visit(2);
        $this->assertTrue(self::isReady($visitor));
        $this->assertSame('Variant page', $this->title($visitor));
        $this->assertSame(5, $this->visitorCount($test));
        $this->assertSame(5, $this->impressions($test));
    }

    /**
     * With "Require consent" on, only those who said yes are in the test. Each has their own banner cookie, with an ID
     * and when they chose in it (Cookiebot's).
     */
    public function testOnlyThoseWhoConsentedAreInATestThatNeedsIt(): void
    {
        $this->keepReady(['requireConsent' => true]);
        $test = $this->createTest(['trafficSplit' => 100]);
        $said = static fn(int $who, string $yes): array => $yes === '' ? [] : [
            'CookieConsent' => sprintf("{stamp:'%s==',necessary:true,preferences:%s,statistics:%2\$s,marketing:%2\$s,"
                . "method:'explicit',ver:1,utc:%d,region:'us-06'}", md5("$who"), $yes, 1_798_466_000_000 + $who * 7919),
        ];
        foreach (['', 'false', 'true'] as $kind => $yes) {
            foreach ([0, 1, 2, 3] as $i) {
                $this->later($i === 2 ? 61 : 0);
                $who = 100 * $kind + $i;
                $this->visit($who, $said($who, $yes));
            }
        }
        $this->assertSame(4, $this->visitorCount($test));

        foreach (['', 'false'] as $yes) {
            $response = $this->visit(301, $said(301, $yes));
            $this->assertTrue(self::isReady($response));
            $this->assertSame('Original page', $this->title($response));
            $this->assertSame([], $this->abtestcraftCookies($response));
        }
        $this->assertSame(4, $this->visitorCount($test));
        $response = $this->visit(301, $said(301, 'true'));
        $this->assertTrue(self::isReady($response));
        $this->assertSame('Variant page', $this->title($response));
        $this->assertSame(5, $this->visitorCount($test));
        $this->assertSame(5, $this->impressions($test));

        // ... until they take it back
        $response = $this->visit(301, $said(301, 'false') + $response['cookies']);
        $this->assertTrue(self::isReady($response));
        $this->assertSame('Original page', $this->title($response));
        $this->assertSame(['CookieConsent'], array_keys(array_filter($response['cookies'])), 'The plugin\'s are gone');
        $this->assertSame(5, $this->impressions($test));
    }

    public function testATestForPhonesOnlyLeavesOthersOut(): void
    {
        $this->keepReady();
        $targeting = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];
        $test = $this->createTest(['trafficSplit' => 100, 'targeting' => $targeting]);
        $this->makeReady();
        $this->makeReady(browser: self::PHONE);

        foreach ([[self::BROWSER, 'Original page'], [self::PHONE, 'Variant page']] as [$browser, $title]) {
            $response = $this->visit(1, browser: $browser);
            $this->assertTrue(self::isReady($response));
            $this->assertSame($title, $this->title($response));
        }
        $this->assertSame(5, $this->visitorCount($test));
    }

    /**
     * "Use a different entry": the pages below the tested one show it as their parent
     */
    public function testPagesBelowTheTestedOneAreReadyToo(): void
    {
        $this->keepReady();
        $original = $this->guidePage('Original guide');
        $variant = $this->guidePage('Variant guide');
        $child = $this->guidePage('Child guide', $original);
        $this->pages['original-page'] = $original;
        $this->pages['variant-page'] = $variant;
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        $path = '/' . $child->uri;
        $made = $this->makeReady($path);
        $this->assertStringContainsString('<p id="page-parent">Variant guide</p>', $made['body']);

        $ready = $this->visit(1, path: $path);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($made['body'], $ready['body']);
        $this->assertSame('Child guide', $this->title($ready));
        $this->assertSame(5, $this->visitorCount($test));
        $this->assertFalse(self::isReady($this->visit(2, path: '/' . $original->uri)), 'Another page');
    }

    // ========================================
    // What's different for some visitors
    // ========================================

    /**
     * @dataProvider differences
     * @param array<string, mixed> $first One kind of visitor
     * @param array<string, mixed> $second Another kind
     */
    public function testVisitorsWhoGetAnotherPageGetIt(string $twig, array $first, string $a, array $second, string $b): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">' . $twig . '</p>');
        foreach ([1 => [$first, $a], 2 => [$second, $b]] as $round => [$kind, $expected]) {
            foreach ([100, 101, 102, 103, 104] as $i => $who) {
                $this->later($i === 2 ? 61 : 0);
                $response = $this->visitAs($kind, $who * $round);
                $this->assertSame($expected, $this->extra($response));
            }
            $this->assertTrue(self::isReady($response), "Ready for them ($expected)");
        }
        foreach ([[$first, $a], [$second, $b], [$first, $a]] as $i => [$kind, $expected]) {
            $response = $this->visitAs($kind, 1 + $i);
            $this->assertTrue(self::isReady($response));
            $this->assertSame($expected, $this->extra($response));
        }
    }

    /** @return array<string, array{string, array<string, mixed>, string, array<string, mixed>, string}> */
    public static function differences(): array
    {
        $header = fn(string $name) => "{{ craft.app.request.headers.get('$name') ?: 'none' }}";

        return [
            'phones' => [
                "{{ craft.app.request.isMobileBrowser ? 'phone' : 'computer' }}",
                [],
                'computer',
                ['browser' => self::PHONE],
                'phone',
            ],
            'language' => [
                "{{ craft.app.request.acceptableLanguages|first|default('none') }}",
                ['headers' => ['Accept-Language: de-DE,de;q=0.9']],
                'de-DE',
                ['headers' => ['Accept-Language: fr-FR,fr;q=0.9']],
                'fr-FR',
            ],
            'country' => [
                $header('CF-IPCountry'),
                ['headers' => ['CF-IPCountry: DE']],
                'DE',
                ['headers' => ['CF-IPCountry: FR']],
                'FR',
            ],
            'where they came from' => [
                "{{ craft.app.request.referrer ?: 'nowhere' }}",
                [],
                'nowhere',
                ['headers' => ['Referer: https://partner.example/offer']],
                'https://partner.example/offer',
            ],
            'campaign' => [
                "{{ craft.app.request.getQueryParam('utm_campaign') ?: 'none' }}",
                [],
                'none',
                ['query' => '?utm_source=mail&utm_campaign=spring'],
                'spring',
            ],
            'a choice the site keeps in a cookie' => [
                "{{ craft.app.request.rawCookies.getValue('banner') ?: 'open' }}",
                [],
                'open',
                ['cookies' => ['banner' => 'closed']],
                'closed',
            ],
            // (With an ID and a time of the visitor's own, as consent banners keep them)
            'what they told the consent banner' => [
                "{{ 'marketing:true' in craft.app.request.rawCookies.getValue('CookieConsent') ? 'video' : 'none' }}",
                ['cookies' => ['CookieConsent' => "{stamp:'%s',necessary:true,marketing:false,utc:1798466%d}"]],
                'none',
                ['cookies' => ['CookieConsent' => "{stamp:'%s',necessary:true,marketing:true,utc:1798466%d}"]],
                'video',
            ],
        ];
    }

    /**
     * What's on the page is only this visitor's, or the site keeps something about them that can't be read: it's made
     * for each of them, as it always was
     *
     * @dataProvider personalPages
     * @param string[] $headers With %d for a number of the visitor's own
     * @param array<string, string> $cookies
     */
    public function testAPageForOneVisitorIsMadeForEach(string $twig, array $headers = [], array $cookies = [], string $query = ''): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">' . $twig . '</p>');
        foreach ([1, 2, 3, 4, 1, 2, 3, 4] as $i => $who) {
            $own = fn(string $text) => str_replace('%d', (string) (10_000_000 + $who), $text);
            $this->later($i === 4 ? 61 : 0);
            $response = $this->visit(
                $who,
                array_map($own, $cookies),
                self::PAGE . $own($query),
                headers: array_map($own, $headers),
            );
            $this->assertFalse(self::isReady($response));
            $this->assertSame('Variant page', $this->title($response));
        }
    }

    /** @return array<string, array<int, mixed>> */
    public static function personalPages(): array
    {
        return [
            'their IP address' => ['{{ craft.app.request.userIP }}'],
            'whether it is the office\'s' => ["{{ craft.app.request.userIP == '1.2.3.4' ? 'office' : 'other' }}"],
            'an ID of the site\'s own' => ['x', [], ['customer' => 'c-%d']],
            'an address with an ID in it' => ['x', [], [], '?invite=%d'],
            'an address with a search in it' => ["{{ craft.app.request.getQueryParam('q') }}", [], [], '?q=shoes'],
            'who signed in at the proxy' => ['x', ['X-Forwarded-User: someone%d@example.com']],
            'the time' => ["{{ now|date('U.u') }}"],
            'a number by chance' => ['{{ random(1000000) }}'],
            'an order by chance' => ["{{ shuffle(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'])|join }}"],
            'a private page' => ["x{% header 'Cache-Control: private' %}"],
            'a page no cache may keep' => ['x{% do craft.app.response.setNoCacheHeaders() %}'],
            'a page that depends on the cookies' => ["x{% header 'Vary: Cookie' %}"],
            'a page with a cookie of its own' => ["x{% do craft.app.response.rawCookies.add(create({
                class: 'yii\\\\web\\\\Cookie', name: 'seen', value: '1' })) %}"],
        ];
    }

    /**
     * An offer's click ID, say: nothing about the page changes, unless it's printed on it
     */
    public function testAnAdsClickIdChangesNothingUnlessItsOnThePage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $visit = fn(int $who) => $this->visit($who, path: self::PAGE . '?gclid=Cj0KCQiA' . md5((string) $who));
        foreach ([1, 2, 3, 4] as $i => $who) {
            $this->later($i === 2 ? 61 : 0);
            $visit($who);
        }
        $this->assertTrue(self::isReady($visit(5)));
        $this->addToPage('<p id="extra">{{ craft.app.request.getQueryParam(\'gclid\') }}</p>');
        foreach ([1, 1, 1, 2, 3, 4] as $i => $who) {
            $this->later($i === 2 ? 61 : 0);
            $response = $visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertStringEndsWith(md5((string) $who), $this->extra($response));
        }
    }

    /**
     * A site's module can start PHP's row of chance numbers itself: from today's date, for a tip that's the same for
     * everyone
     */
    public function testATipOfTheDayIsTheSameForEveryone(): void
    {
        $seed = 'mt_srand(20270104);';
        $this->addToPage('<p id="extra">{{ random(1, 1000000) }}</p>');
        $this->keepReady(['versionCache' => false], $seed);
        $this->createTest(['trafficSplit' => 100]);
        $this->makeChecksDue();
        $tip = $this->extra($this->visit(1));
        $this->assertSame($tip, $this->extra($this->visit(2)));

        $this->keepReady([], $seed);
        $this->assertSame($tip, $this->extra($this->makeReady(visitors: 6)));
        foreach ([1, 2, 3] as $who) {
            $this->assertSame($tip, $this->extra($this->visit($who)));
        }
    }

    /** ... or say what guests may ask for, by the names of Craft's own actions */
    public function testASiteThatOnlyLetsGuestsSeePagesLetsThemSeeReadyOnes(): void
    {
        $this->keepReady([], <<<'PHP'
            \yii\base\Event::on(\craft\web\Controller::class, 'beforeAction', static function ($event) {
                $names = [$event->action->getUniqueId(), Craft::$app->controller->getRoute(), Craft::$app->requestedRoute];
                if (array_diff($names, ['templates/render']) !== [] && Craft::$app->getUser()->getIsGuest()) {
                    throw new \yii\web\ForbiddenHttpException(implode(' ', $names));
                }
            });
            PHP);
        $this->createTest(['trafficSplit' => 100]);
        $made = $this->makeReady();
        $ready = $this->visit(1);
        $this->assertSame([200, $made['body']], [$ready['status'], $ready['body']]);
        $this->assertTrue(self::isReady($ready));
    }

    private function makeChecksDue(): void
    {
        Craft::$app->getCache()->delete('abtestcraft_rules_tick');
        ABTestCraft::getInstance()->state->delete(TestRulesService::TICK_STATE_KEY);
    }
}
