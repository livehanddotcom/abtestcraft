<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\KnownNames;
use livehand\abtestcraft\readypages\Traits;

/**
 * What about a visit could change its page: too little here, and someone could get a page made for someone else.
 */
final class TraitsTest extends Unit
{
    private const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) '
        . 'Chrome/131.0.0.0 Safari/537.36';
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 '
        . '(KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    /** @param array<string, string> $headers */
    private function traits(array $headers = [], array $cookies = [], array $query = [], mixed ...$more): Traits
    {
        return new Traits($headers + [
            'user-agent' => self::CHROME,
            'accept' => 'text/html,*/*;q=0.8',
            'accept-language' => 'en-US,en;q=0.9',
        ], $cookies, $query, ...$more);
    }

    public function testAValueThatWasChosenCountsAsItIs(): void
    {
        foreach (['closed', '1', 'de', 'en_US', 'EUR', 'b2b', 'accepted-v2', '{"theme":"dark","size":"large"}'] as $value) {
            $this->assertTrue(Traits::isPlain($value), $value);
        }
        $generated = [
            '1703700000', 'GA1.1.1234567890.1703700000', '5f3a9c1e', '2026-12-27', 'aBcDeFgHiJkL', 'x7QpLmNoPqRsT',
            str_repeat('a', 65),
        ];
        foreach ($generated as $value) {
            $this->assertFalse(Traits::isPlain($value), $value);
        }

        $visit = $this->traits([], ['popup' => 'closed', 'store' => '1204']);
        $this->assertNull($visit->refusal, 'A short number too: a store, a currency');
        $this->assertSame($visit->values, $this->traits([], ['store' => '1204', 'popup' => 'closed'])->values);
        foreach ([[], ['popup' => 'closed'], ['popup' => 'open', 'store' => '1204']] as $cookies) {
            $this->assertNotSame($visit->values, $this->traits([], $cookies)->values);
        }
    }

    /**
     * A cookie notice only for visitors from Germany, until they've answered it: made for one of these four only
     */
    public function testWhatASiteDecidesOnTogetherCountsByTwos(): void
    {
        $visit = fn(string $country, array $cookies) => $this->traits(['cf-ipcountry' => $country], $cookies)->values;
        $answered = ['notice' => 'done'];
        $new = $visit('DE', []);
        $seen = [$visit('US', []), $visit('US', $answered), $visit('DE', $answered)];

        $unseen = array_filter(
            $new,
            fn(string $value, string $name) => !in_array($value, array_column($seen, $name), true),
            ARRAY_FILTER_USE_BOTH,
        );
        $this->assertSame(['place and cookies'], array_keys($unseen));

        // ... and so for the device and the campaign
        $agents = [self::CHROME, self::IPHONE];
        $visit = fn(int $agent, array $query) => $this->traits(['user-agent' => $agents[$agent]], [], $query)->values;
        $seen = [$visit(0, ['utm_source' => 'app']), $visit(1, [])];
        $this->assertNotContains($visit(1, ['utm_source' => 'app'])['platform and campaign'], array_column($seen, 'platform and campaign'));
    }

    public function testAnalyticsCountAsBeingThereAndMustNotBeInThePage(): void
    {
        $visit = $this->traits([], ['_ga' => 'GA1.1.1234567890.1703700000', '_gat' => '1']);
        $other = $this->traits([], ['_ga' => 'GA1.1.9999999999.1703711111', '_gat' => '1']);

        $this->assertNull($visit->refusal);
        $this->assertSame($visit->values, $other->values);
        $this->assertArrayHasKey('cookie _ga', $visit->values);
        $this->assertContains('GA1.1.1234567890.1703700000', $visit->secrets);
    }

    public function testAnIdNobodyKnowsSendsTheVisitorTheOrdinaryWay(): void
    {
        $this->assertSame('cookie customer', $this->traits([], ['customer' => '8f3b21c9d0'])->refusal);
        $this->assertSame('cookie list', $this->traits([], ['list' => ['a']])->refusal);
        $this->assertSame('parameter category', $this->traits([], [], ['category' => 'shoes'])->refusal);
        $this->assertSame('header x-customer', $this->traits(['x-customer' => '8f3b21c9d0'])->refusal);

        $harmless = $this->traits(
            ['x-customer' => '8f3b21c9d0'],
            ['customer' => '8f3b21c9d0'],
            ['category' => 'shoes'],
            harmless: ['x-cust*', 'customer', 'category'],
        );
        $this->assertNull($harmless->refusal, 'Unless the site says it changes nothing');
        $this->assertSame('shoes', $harmless->values['parameter category']);
    }

    /**
     * Proxies that sign people in pass their name on in headers that look like any other of theirs
     */
    public function testWhoIsSignedInAtAProxyIsNeverIgnored(): void
    {
        $names = [
            'x-forwarded-user', 'x-forwarded-email', 'x-forwarded-groups', 'x-forwarded-access-token', 'x-remote-user',
            'x-amzn-oidc-identity', 'x-amzn-oidc-data', 'x-ms-client-principal-name', 'x-ms-client-principal',
            'x-goog-authenticated-user-email', 'x-goog-iap-jwt-assertion', 'cf-access-authenticated-user-email',
            'cf-access-jwt-assertion', 'x-forwarded-client-cert', 'x-arr-clientcert', 'ssl-client-s-dn', 'remote-user',
        ];
        foreach ($names as $name) {
            $this->assertFalse(KnownNames::isNetworkHeader($name), $name);
            $this->assertFalse(KnownNames::isBrowserHeader($name), $name);
        }
        $this->assertSame('header x-amzn-oidc-data', $this->traits(['x-amzn-oidc-data' => 'eyJ0eXAi0123.abc'])->refusal);
        $visit = $this->traits(['x-forwarded-user' => 'jane']);
        $this->assertSame('jane', $visit->values['header x-forwarded-user']);
    }

    public function testWhatHostsAddToEveryRequestDoesNotSetVisitorsApart(): void
    {
        $headers = fn(string $id, string $ip) => [
            'cf-ray' => "$id-IAD", 'x-forwarded-for' => "$ip, 10.0.0.1", 'x-request-id' => $id, 'cf-connecting-ip' => $ip,
            'x-forwarded-proto' => 'https', 'x-varnish' => (string) hexdec(substr($id, 0, 4)), 'cdn-loop' => 'cloudflare',
        ];
        $visit = $this->traits($headers('8f3b21c9d0e1', '203.0.113.7'), ip: '203.0.113.7');
        $other = $this->traits($headers('9a4c32d0e1f2', '198.51.100.23'), ip: '198.51.100.23');

        $this->assertNull($visit->refusal);
        $this->assertSame($visit->values, $other->values);
        $this->assertContains('203.0.113.7', $visit->secrets);
        $this->assertContains('8f3b21c9d0e1', $visit->secrets);
        $this->assertContains(self::CHROME, $visit->secrets);
    }

    public function testAProxyRepeatingTheAddressSaysNothingNew(): void
    {
        $proxied = ['x-forwarded-host' => 'shop24.example.com', 'x-original-url' => '/sale'];
        $address = ['shop24.example.com', '/sale'];

        $direct = $this->traits(address: $address);
        $this->assertSame($direct->values, $this->traits($proxied, address: $address)->values);
        $this->assertSame($direct->secrets, $this->traits($proxied, address: $address)->secrets);

        // Another host than the one asked for: it can choose what's on the page, and the page can link there
        $other = $this->traits($proxied, address: ['www.example.com', '/sale']);
        $this->assertNotSame($direct->values, $other->values);
    }

    public function testEachPartOfAListAProxySendsIsTheVisitorsOwn(): void
    {
        $visit = $this->traits(['x-forwarded-for' => '203.0.113.24, 198.51.100.7', 'forwarded' => 'for="[2001:db8::17]"']);

        foreach (['203.0.113.24', '198.51.100.7', '203.0.113.24, 198.51.100.7'] as $own) {
            $this->assertContains($own, $visit->secrets);
        }
        $this->assertNull($visit->refusal);
    }

    public function testWhatTheWebServersOwnRulesAddCounts(): void
    {
        $from = fn(array $server) => $this->traits(server: $server);
        $usual = ['SERVER_PROTOCOL' => 'HTTP/2.0', 'REMOTE_PORT' => '51234', 'SSL_PROTOCOL' => 'TLSv1.3', 'APP' => 'site'];
        $later = ['SERVER_PROTOCOL' => 'HTTP/1.1', 'REMOTE_PORT' => '99', 'HTTPS' => 'on', 'APP' => 'site', 'URL' => '/'];

        $this->assertSame($from($usual)->values, $from($later + ['REQUEST_TIME' => 1767000000])->values);
        // `SetEnvIf Remote_Addr ... OFFICE=yes`, which Apache renames once it has gone to index.php itself
        $this->assertNotSame($from($usual)->values, $from($usual + ['OFFICE' => 'yes'])->values);
        $this->assertSame($from(['OFFICE' => 'yes'])->values, $from(['REDIRECT_REDIRECT_OFFICE' => 'yes'])->values);
        // Another each time: no rule gives that
        $this->assertSame($from($usual)->values, $from($usual + ['TRACE' => '7f3a9c1e5b2d4f60'])->values);
    }

    public function testWhoSignedInAtTheWebServerCounts(): void
    {
        foreach (['REMOTE_USER', 'REDIRECT_REMOTE_USER', 'SSL_CLIENT_S_DN', 'Shib-Session-ID'] as $name) {
            $visit = $this->traits(server: [$name => 'someone12345@example.com']);
            $this->assertNotSame($this->traits()->values, $visit->values, $name);
            $this->assertNotSame($this->traits(server: [$name => 'other67890@example.com'])->values, $visit->values);
            $this->assertContains('someone12345@example.com', $visit->secrets);
        }
    }

    public function testDevicesBrowsersAndAppsDiffer(): void
    {
        $agents = [
            self::CHROME,
            self::IPHONE,
            str_replace(['17.5', '17_5'], ['16.4', '16_4'], self::IPHONE),
            str_replace('iPhone;', 'iPad;', self::IPHONE),
            // A site's own app, which its pages can leave the header out for
            str_replace('Version/17.5 Mobile/15E148 Safari/604.1', 'Mobile/15E148 ShopApp/3.2', self::IPHONE),
            str_replace('Version/17.5 Mobile/15E148 Safari/604.1', 'Mobile/15E148 [FBAN/FBIOS;FBAV/463.0]', self::IPHONE),
            str_replace('131', '99', self::CHROME),
            self::CHROME . ' Edg/131.0.0.0',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
            'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) '
                . 'Chrome/131.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            '',
        ];
        $devices = array_map(fn(string $agent) => $this->traits(['user-agent' => $agent])->values['device'], $agents);
        $this->assertCount(count($agents), array_unique($devices), implode("\n", $devices));

        // The same phone model by model, and a browser's small updates, are one kind
        $phone = 'Mozilla/5.0 (Linux; Android 13; %s) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/%s Mobile Safari/537.36';
        $this->assertSame(
            $this->traits(['user-agent' => sprintf($phone, 'SM-S918B', '131.0.6778.39')])->values['device'],
            $this->traits(['user-agent' => sprintf($phone, 'Pixel 7', '132.0.6834.79')])->values['device'],
        );
    }

    public function testWhereAVisitorIsAndTheirLanguageCountTogether(): void
    {
        $place = fn(array $headers, array $server = []) => $this
            ->traits($headers, server: $server, languages: ['en-US', 'de'])->values['platform and place'];

        $all = [
            $place([]),
            $place(['accept-language' => 'de-CH,de;q=0.9,en;q=0.8']),
            $place(['accept-language' => 'fr,en;q=0.5,de;q=0.9']),
            $place(['accept-language' => 'fr,de;q=0.5,en;q=0.9']),
            $place(['cf-ipcountry' => 'CH']),
            $place(['cf-ipcountry' => 'DE']),
            $place(['accept-language' => 'de-CH,de;q=0.9,en;q=0.8', 'cf-ipcountry' => 'CH']),
            $place(['cloudfront-viewer-country-region' => 'ZH']),
            $place(['x-geo-city' => 'Bern']),
            $place([], ['GEOIP_COUNTRY_CODE' => 'CH']),
            $place([], ['MM_COUNTRY_CODE' => "\xC3\x28"]),
            $place([], ['MM_COUNTRY_CODE' => "\xA0\xA1"]),
        ];
        $this->assertCount(count($all), array_unique($all));

        $this->assertSame($place([]), $place([], ['GEOIP_ADDR' => '203.0.113.7', 'HTTP_CF_IPCOUNTRY' => 'DE']));
        $this->assertSame($place(['accept-language' => 'en-us']), $place(['accept-language' => 'en-US,fr;q=0.4']));
        $this->assertSame(
            $place(['cf-ipcity' => 'Bern', 'cf-iplatitude' => '46.94']),
            $place(['cf-ipcity' => 'Bern', 'cf-iplatitude' => '46.95']),
        );
    }

    public function testOfAnAdOnlyItsCampaignCounts(): void
    {
        $from = fn(array $query) => $this->traits([], [], $query);
        $visit = $from(['utm_source' => 'news', 'utm_campaign' => 'spring', 'gclid' => 'Cj0KCQiA1234567890']);

        $this->assertNull($visit->refusal);
        $this->assertContains('Cj0KCQiA1234567890', $visit->secrets);
        $this->assertSame(
            $visit->values,
            $from(['gclid' => 'EAIaIQob0987654321', 'utm_campaign' => 'spring', 'utm_source' => 'news'])->values,
        );
        $this->assertNotSame(
            $visit->values,
            $from(['utm_source' => 'news', 'utm_campaign' => 'winter', 'gclid' => 'Cj0KCQiA1234567890'])->values,
        );
        $this->assertNotSame($visit->values, $from(['utm_source' => 'news', 'utm_campaign' => 'spring'])->values);
    }

    public function testTheReferrerCountsWithoutAnAdsId(): void
    {
        $referrer = fn(string $address) => $this->traits(['referer' => $address]);

        $this->assertSame('https://example.com/a?b=c', $referrer('https://example.com/a?b=c#d')->values['referrer']);
        $this->assertNotSame($referrer('https://example.com/a')->values, $referrer('')->values);
        $first = $referrer('https://example.com/a?gclid=Cj0KCQiA1234567890&x=1');
        $second = $referrer('https://example.com/a?gclid=EAIaIQob0987654321&x=1');
        $this->assertSame($first->values, $second->values);
        $this->assertNotSame($first->values, $referrer('https://example.com/a?x=1')->values);
        $this->assertContains('https://example.com/a?gclid=Cj0KCQiA1234567890&x=1', $first->secrets);
    }

    public function testOfAConsentBannerOnlyTheAnswersCount(): void
    {
        $answers = fn(string $name, string $value) => $this->traits([], [$name => $value]);
        $cookiebot = fn(string $id, string $statistics) => "{stamp:'$id',necessary:true,statistics:$statistics,utc:1703700000000}";
        $yes = $answers('CookieConsent', $cookiebot('aB3dE5gH7==', 'true'));

        $this->assertNull($yes->refusal);
        $this->assertSame($yes->values, $answers('CookieConsent', $cookiebot('zY9xW7vU5==', 'true'))->values);
        $this->assertNotSame($yes->values, $answers('CookieConsent', $cookiebot('aB3dE5gH7==', 'false'))->values);

        $oneTrust = fn(string $groups) => $answers('OptanonConsent', "datestamp=Sat+Dec+27+2026&consentId=8f3b21c9&groups=$groups");
        $this->assertNotSame($oneTrust('C0001:1,C0002:0')->values, $oneTrust('C0001:1,C0002:1')->values);
        $list = fn(string $categories, string $id) => $answers('cc_cookie', '{"categories":[' . $categories . '],"consentId":"' . $id . '"}');
        $this->assertSame($list('"necessary"', '8f3b21c9')->values, $list('"necessary"', '9a4c32d0')->values);
        $this->assertNotSame($list('"necessary"', '8f3b21c9')->values, $list('"necessary","analytics"', '8f3b21c9')->values);

        // An analytics tool's flags aren't answers
        $session = fn(string $value) => $answers('_hjSession_123', $value)->values;
        $this->assertSame($session('{"id":"8f3b21c9","s":0,"r":1}'), $session('{"id":"9a4c32d0","s":1,"r":0}'));
    }

    public function testCookiesHandledElsewhereAndOurOwnAreLeftOut(): void
    {
        $cookies = ['CraftSessionId' => '8f3b21c9d0e1f2a3', '_abtestcraft_vid' => '6b713d02-b1c0-4607-8888-fdc35943b474'];
        $visit = $this->traits([], $cookies, handled: ['CraftSessionId']);

        $this->assertNull($visit->refusal);
        $this->assertSame($this->traits()->values, $visit->values);
    }
}
