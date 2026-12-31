<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\KnownNames;
use livehand\abtestcraft\readypages\Questions;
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
    private function traits(array $headers = [], array $cookies = [], string $query = '', mixed ...$more): Traits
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
     * What a visitor would say if a page asked: exactly what's in the request, or nothing where only they have it
     */
    public function testWhatAVisitorWouldAnswer(): void
    {
        $visit = $this->traits(
            ['referer' => 'https://partner.example/?gclid=Cj0KCQiA1234567890', 'cf-ray' => '8f3b21c9d0e1-IAD', 'dnt' => '1'],
            ['popup' => 'closed', '_ga' => 'GA1.1.1234567890.1703700000', 'CraftSessionId' => '8f3b21c9d0e1f2a3'],
            'utm_source=news&utm_term=red%20shoes&gclid=Cj0KCQiA1234567890',
            server: ['OFFICE' => 'yes', 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_DNT' => '1'],
            ip: '203.0.113.7',
            handled: ['CraftSessionId'],
            isMobile: '01',
        );
        $answers = $visit->answers;

        $this->assertSame('closed', $answers['cookie popup']);
        $this->assertSame('1', $answers['header dnt']);
        $this->assertSame(self::CHROME, $answers['header user-agent']);
        $this->assertSame('en-US,en;q=0.9', $answers['header accept-language']);
        $this->assertSame("https://partner.example/?gclid=\0", $answers['header referer']);
        $this->assertSame('news', $answers['parameter utm_source']);
        $this->assertSame('red shoes', $answers['parameter utm_term']);
        $this->assertSame("\0", $answers['parameter gclid'], 'That it\'s there: many pages look at that');
        $this->assertSame('yes', $answers['server OFFICE']);
        $this->assertSame('01', $answers['mobile']);
        $this->assertArrayNotHasKey('cookie theme', $answers);
        foreach (['ip', 'cookie _ga', 'cookie CraftSessionId', 'header cf-ray'] as $secret) {
            $this->assertArrayHasKey($secret, $answers);
            $this->assertNull($answers[$secret], $secret);
        }
        foreach (['header *', 'cookie *', 'server *', 'parameter *', Questions::UNNOTICED] as $all) {
            $this->assertIsString($answers[$all], $all);
        }
        $other = $this->traits(['dnt' => '1'], ['popup' => 'open'], 'utm_source=news&utm_term=red%20shoes')->answers;
        $this->assertNotSame($answers['cookie *'], $other['cookie *']);
        $this->assertNotSame($answers['parameter *'], $other['parameter *']);
        $this->assertNotSame($answers[Questions::UNNOTICED], $other[Questions::UNNOTICED], 'One came from an ad');
    }

    /**
     * A copy for everyone who's new is a page that some of them got in a browser. What's sent by hand can give someone
     * another one: a part of it, one without its scripts, one whose links go to their own site.
     */
    public function testWhoIsNewAndOpenedThePageInABrowser(): void
    {
        $new = fn(array $headers = [], array $cookies = [], string $query = '', array $server = []) => $this->traits(
            $headers + ['sec-fetch-dest' => 'document'],
            $cookies,
            $query,
            server: $server,
            address: ['https://www.example.com', 'www.example.com'],
        )->new;
        $this->assertSame(['plain', 'with parameters'], [$new(), $new(query: 'utm_source=mail')]);
        $usual = [
            ['sec-fetch-mode' => 'navigate', 'sec-fetch-site' => 'none', 'sec-ch-ua-mobile' => '?1', 'dnt' => '1'],
            // (What's in between adds, and web servers)
            ['x-forwarded-host' => 'www.example.com', 'x-forwarded-port' => '443', 'front-end-https' => 'on'],
            ['x-original-host' => 'WWW.example.com:443', 'x-forwarded-port' => '80', 'content-type' => ''],
            ['x-forwarded-host' => 'www.example.com, 10.0.0.1:8080', 'cf-ray' => '8f3b21c9d0e1-IAD'],
        ];
        foreach ($usual as $headers) {
            $this->assertSame('plain', $new($headers), json_encode($headers));
        }

        $this->assertSame(['', ''], [$new(['sec-fetch-dest' => 'empty']), $new(['sec-fetch-dest' => ''])]);
        $byHand = [
            ['sec-fetch-mode' => 'cors'],
            ['x-requested-with' => 'XMLHttpRequest'], ['hx-request' => 'true'], ['turbo-frame' => 'main'],
            ['x-registered-js-files' => 'aabbccde'], ['x-craft-token' => 'abc'], ['content-type' => 'application/json'],
            ['origin' => 'https://www.example.com'], ['authorization' => 'Basic YTpi'], ['x-http-method-override' => 'HEAD'],
            ['x-forwarded-host' => 'elsewhere.example'], ['x-forwarded-host' => 'elsewhere.example, www.example.com'],
            ['x-original-host' => 'www.example.com:8443'], ['x-forwarded-port' => '8443'], ['front-end-https' => 'off'],
        ];
        foreach ($byHand as $headers) {
            $this->assertSame('', $new($headers), json_encode($headers));
            // (Those that Craft doesn't pass on, the site's own code can still see)
            $name = 'HTTP_' . strtoupper(strtr((string) key($headers), '-', '_'));
            $this->assertSame('', $new(server: [$name => current($headers)]), $name);
        }
        $this->assertSame('', $new(cookies: ['theme' => 'dark']));
        $this->assertSame('', $new(cookies: ['PHPSESSID' => '8f3b21c9d0e1']));
    }

    /** `access=granted` typed by hand isn't what the site gave a visitor who may see it */
    public function testWhatCraftSignedIsAnotherValue(): void
    {
        $given = $this->traits([], ['access' => 'granted'], signed: ['access']);
        $typed = $this->traits([], ['access' => 'granted']);

        $this->assertNotSame($given->values, $typed->values);
        $this->assertNotSame($given->answers['cookie access'], $typed->answers['cookie access']);
        $this->assertNotSame($given->answers['cookie *'], $typed->answers['cookie *']);
    }

    /** Who's the same person in another network or browser: the same analytics ID, the same link from a newsletter */
    public function testIdsTellWhoSomeoneIs(): void
    {
        $visit = $this->traits(
            ['referer' => 'https://example.com/?fbclid=IwAR0123456789'],
            ['_ga' => 'GA1.1.1234567890.1703700000', 'AWSALB' => 'kJ8s72hQ0v1n', '_gat' => '1', 'CraftSessionId' => '8f3b21c9d0e1f2a3'],
            'mc_eid=4a5b6c7d8e&utm_campaign=1234567890',
            handled: ['CraftSessionId'],
        );
        $this->assertSame([
            'fbclid=IwAR0123456789', '_ga=GA1.1.1234567890.1703700000', 'CraftSessionId=8f3b21c9d0e1f2a3', 'mc_eid=4a5b6c7d8e',
        ], $visit->ids, 'Not what many have: a server they were sent to, a campaign');

        // Everyone in the same version of a test has this one
        $this->assertSame([], $this->traits([], ['_abtestcraft_1_pricing' => 'control.3f2504e04f89', '_abtestcraft_on' => '1'])->ids);
    }

    /** Thousands of names someone makes up would make each page's list longer, for everyone */
    public function testThereIsAnEndToTraits(): void
    {
        $headers = $cookies = $query = [];
        foreach (range(1000, 3000) as $i) {
            $headers["x-b3-name$i"] = 'x';
            $headers["x-plain$i"] = 'x';
            $cookies["_ga_$i"] = 'GS1.1.1234567890';
            $cookies["plain$i"] = 'x';
            $query[] = "hsa_x$i=1";
        }
        $visit = $this->traits($headers, $cookies, implode('&', $query), harmless: ['mine*']);
        $this->assertNull($visit->refusal);
        $this->assertLessThan(20, count($visit->values));
        $this->assertArrayHasKey('cookie _ga_*', $visit->values);
        $this->assertArrayHasKey('header x-b3-*', $visit->values);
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

    /** One that isn't known sends everyone who has it the ordinary way, on every page and without a word */
    public function testTheCookiesOfCommonToolsDoNotSetVisitorsApart(): void
    {
        $cookies = static fn(string $id) => [
            // Google Analytics through Cloudflare's Zaraz: for the browser, and for its session
            'cfz_google-analytics_v4' => '{"nzcr_ga4":{"v":"' . $id . '","e":1798790400000}}',
            'cfzs_google-analytics_v4' => '{"nzcr_ga4sid":{"v":"' . $id . '"}}',
            '_lo_uid' => "$id-1767000000000-8a7b", 'mf_user' => "1$id", 'mf_7a1534bb' => "$id.-1", '_hp5_meta.1234' => $id,
            'stg_returning_visitor' => "Thu, 31 Dec 2026 10:00:00 GMT $id", 'nmstat' => $id, 'QSI_HistorySession' => "/~$id",
            'prism_90123456' => $id, '__ss_tk' => $id, 'wc_visitor' => "77812-$id", 'ubvt' => $id, 'olfsk' => "olfsk$id",
            '_ALGOLIA' => "anonymous-$id", 'muxData' => "mux_viewer_id=$id&msn=0.123456789", '_li_id.a1b2' => "$id.1767000000",
            'aws-waf-token' => "$id:EQoAx", 'TSPD_101' => $id, '__cfwaitingroom_shop' => $id, 'NSC_wjq_xxx' => $id,
            'kndctr_8AD56F28_AdobeOrg_identity' => "CiY$id", '_evga_a1b2' => '{"uuid":"' . $id . '"}', 'sliguid' => $id,
            '__q_state_37pXYrro6wCZbsU7' => "eyJ1dWlkIjoi$id", '_its.4711' => '{"vid":"' . $id . '"}', '_reb2buid' => $id,
            'cb_anonymous_id' => "\"$id\"", 'sib_cuid' => $id, '_aw_m_4711' => "4711_1767000000_$id", 'gclid' => "Cj0K$id",
        ];
        $visit = $this->traits([], $cookies('8f3b21c9d0e1'));
        $this->assertNull($visit->refusal);
        $this->assertSame($visit->values, $this->traits([], $cookies('9a4c32d0e1f2'))->values);
        $this->assertSame([], array_diff($cookies('8f3b21c9d0e1'), $visit->secrets), 'A page with one in it is theirs');
    }

    public function testAnIdNobodyKnowsSendsTheVisitorTheOrdinaryWay(): void
    {
        $this->assertSame('cookie customer', $this->traits([], ['customer' => '8f3b21c9d0'])->refusal);
        $this->assertSame('cookie list', $this->traits([], ['list' => ['a']])->refusal);
        $this->assertSame('parameter category', $this->traits([], [], 'category=shoes')->refusal);
        $this->assertSame('header x-customer', $this->traits(['x-customer' => '8f3b21c9d0'])->refusal);

        $harmless = fn(string $category) => $this->traits(
            ['x-customer' => '8f3b21c9d0'],
            ['customer' => '8f3b21c9d0'],
            "category=$category",
            harmless: ['x-cust*', 'customer', 'category'],
        );
        $this->assertNull($harmless('shoes')->refusal, 'Unless the site says it changes nothing');
        $this->assertNotSame($harmless('shoes')->values, $harmless('hats')->values, 'As short as a word it still counts');
        $this->assertSame($harmless('1234567890')->values, $harmless('9876543210')->values);
        $this->assertArrayHasKey('header x-cust*', $harmless('shoes')->values);
    }

    /** A CDN's secret for the site's server, a machine's name: where each request has one, no page would be ready */
    public function testAnIdInAHeaderThatManyHaveTheSameCountsAsItIs(): void
    {
        $asked = [];
        $isCommon = static function (string $name, string $value) use (&$asked): bool {
            $asked[] = "$name: $value";

            return $value !== '1b7e42a9c3';
        };
        $with = fn(string $id, array $headers = [], array $cookies = []) => $this->traits(
            $headers + ['x-origin-verify' => $id, 'x-plain' => 'yes', 'cf-ray' => "$id-IAD"],
            $cookies,
            isCommon: $isCommon,
        );
        $visit = $with('8f3b21c9d0');
        $this->assertNull($visit->refusal);
        $this->assertSame('8f3b21c9d0', $visit->answers['header x-origin-verify']);
        $this->assertNotContains('8f3b21c9d0', $visit->secrets, 'Everyone they share a page with has the same');
        $this->assertSame($visit->values, $with('8f3b21c9d0')->values);
        $this->assertNotSame($visit->values, $with('9a4c32d0e1')->values);
        $this->assertNotSame($visit->values, $this->traits(['x-plain' => 'yes', 'cf-ray' => '8f3b21c9d0-IAD'])->values);

        $this->assertSame('header x-origin-verify', $with('1b7e42a9c3')->refusal);
        $this->assertSame('cookie customer', $with('8f3b21c9d0', cookies: ['customer' => '8f3b21c9d0'])->refusal);
        $asked = [];
        $visit = $with('8f3b21c9d0', ['x-customer' => '1b7e42a9c3', 'x-more' => '9a4c32d0e1']);
        $this->assertSame('header x-customer', $visit->refusal);
        $this->assertSame(['x-customer: 1b7e42a9c3'], $asked, 'Once they get a page of their own, the rest doesn’t matter');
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
            $this->assertNull(KnownNames::networkHeader($name), $name);
            $this->assertFalse(KnownNames::isBrowserHeader($name), $name);
        }
        $this->assertSame('header x-amzn-oidc-data', $this->traits(['x-amzn-oidc-data' => 'eyJ0eXAi0123.abc'])->refusal);
        $visit = $this->traits(['x-forwarded-user' => 'jane']);
        $this->assertNotSame($visit->values, $this->traits(['x-forwarded-user' => 'john'])->values);
        $this->assertNotSame($visit->values, $this->traits()->values);
    }

    public function testWhatHostsAddToEveryRequestDoesNotSetVisitorsApart(): void
    {
        $headers = fn(string $id, string $ip) => [
            'cf-ray' => "$id-IAD", 'x-forwarded-for' => "$ip, 10.0.0.1", 'x-request-id' => $id, 'cf-connecting-ip' => $ip,
            'x-forwarded-proto' => 'https', 'x-varnish' => (string) hexdec(substr($id, 0, 4)), 'cdn-loop' => 'cloudflare',
            // (Each end of a Cloudflare Tunnel names itself, anew every time it starts)
            'cf-warp-tag-id' => "$id-4b1c-9d5e-0a7f3c2b6e18",
            // (HAProxy's own example for `unique-id-header`)
            'x-unique-id' => "$id-7c3e-a1b2-c3d4e5f60718",
            // (What Cloudflare adds with 0-RTT on, and what a site behind Vercel's or Netlify's rewrites gets)
            'cf-0rtt-unique' => "$id$id", 'x-vercel-id' => "iad1::fra1::$id", 'x-nf-client-connection-ip' => $ip,
        ];
        $visit = $this->traits($headers('8f3b21c9d0e1', '203.0.113.7'), ip: '203.0.113.7');
        $other = $this->traits($headers('9a4c32d0e1f2', '198.51.100.23'), ip: '198.51.100.23');

        $this->assertNull($visit->refusal);
        $this->assertSame($visit->values, $other->values);
        $this->assertContains('203.0.113.7', $visit->secrets);
        $this->assertContains('8f3b21c9d0e1', $visit->secrets);
        $this->assertContains(self::CHROME, $visit->secrets);

        $early = $this->traits(['early-data' => '1'] + $headers('8f3b21c9d0e1', '203.0.113.7'), ip: '203.0.113.7');
        $this->assertSame($visit->values, $early->values, 'That a request came ahead of its connection says nothing');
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
        // What's mostly a setting of the site's own, as `.env` puts it there: it only counts for a page that asks
        [$one, $same, $other] = array_map(
            fn(string $id) => $from($usual + ['CRAFT_APP_ID' => $id, 'HOSTNAME' => "web-$id"]),
            ['CraftCMS--7f3a9c1e', 'CraftCMS--7f3a9c1e', 'CraftCMS--5b2d4f60'],
        );
        $this->assertSame($from($usual)->values, $one->values);
        $this->assertSame('CraftCMS--7f3a9c1e', $one->answers['server CRAFT_APP_ID']);
        $this->assertSame($one->answers, $same->answers);
        $this->assertNotSame($one->answers['server *'], $other->answers['server *']);
        $this->assertArrayNotHasKey('server HOSTNAME', $one->answers);
    }

    /** Craft drops `X-Forwarded-Country` from a server it doesn't trust. Code that asks PHP still sees it. */
    public function testAHeaderCraftDoesNotPassOnCountsToo(): void
    {
        $dropped = $this->traits(server: ['HTTP_X_FORWARDED_COUNTRY' => 'CH', 'HTTP_USER_AGENT' => self::CHROME]);

        $this->assertNotSame($this->traits()->values, $dropped->values);
        $this->assertSame('CH', $dropped->answers['header x-forwarded-country']);
        $passedOn = $this->traits(['x-forwarded-country' => 'CH'], server: ['HTTP_X_FORWARDED_COUNTRY' => 'CH']);
        $this->assertSame($passedOn->values, $dropped->values);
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
            ->traits($headers, server: $server, languages: ['en-US', 'de'])->values['place'];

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

        $this->assertSame($place([]), $place([], ['GEOIP_ADDR' => '203.0.113.7']));
        $this->assertSame($place(['accept-language' => 'en-us']), $place(['accept-language' => 'en-US,fr;q=0.4']));
        $this->assertSame(
            $place(['cf-ipcity' => 'Bern', 'cf-iplatitude' => '46.94']),
            $place(['cf-ipcity' => 'Bern', 'cf-iplatitude' => '46.95']),
        );
    }

    public function testOfAnAdOnlyItsCampaignCounts(): void
    {
        $from = fn(string $query) => $this->traits([], [], $query);
        $visit = $from('utm_source=news&utm_campaign=spring&gclid=Cj0KCQiA1234567890');

        $this->assertNull($visit->refusal);
        $this->assertContains('Cj0KCQiA1234567890', $visit->secrets);
        $this->assertSame($visit->values, $from('utm_source=news&utm_campaign=spring&gclid=EAIaIQob0987654321')->values);
        $others = [
            'utm_source=news&utm_campaign=winter&gclid=Cj0KCQiA1234567890',
            'utm_source=news&utm_campaign=spring',
            // A page can show its own address
            'utm_campaign=spring&utm_source=news&gclid=Cj0KCQiA1234567890',
            'utm_source=ne%77s&utm_campaign=spring&gclid=Cj0KCQiA1234567890',
        ];
        foreach ($others as $other) {
            $this->assertNotSame($visit->values, $from($other)->values, $other);
        }
    }

    /**
     * As each service writes its links: what's another for everyone (*) doesn't count, the rest does
     *
     * @return array<string, array{string, string, string}>
     */
    public static function linksOfServices(): array
    {
        return [
            'ActiveCampaign' => [
                'utm_campaign=spring&vgo_ee=*',
                'GKJdS8f2kq9VbN%2BXhF3tR7wLm0%3D%3D%3AE7mPq1ZsD4cY8uJ', 'b7RtY3wQz8XcKe%2FLm5nVp2HsAg%3D%3D%3AQz8Xc2TfB6yN1iO',
            ],
            'Drip' => ['__s=*', 'x7k2m9q4w8e5r1t6y3u0', 'p3o8i2u7y1t6r4e9w5q0'],
            'Kit' => ['ck_subscriber_id=*', '2841957306', '2841957399'],
            'beehiiv' => ['utm_source=news.example.com&_bhlid=*', str_repeat('3f9a', 10), str_repeat('c07d', 10)],
            'Klaviyo' => ['_kx=*', 'dGhpcyBpcyAx.UkQ2Vb', 'YW5vdGhlciAy.UkQ2Vb'],
            'Klaviyo, before' => ['_ke=*', 'eyJrbF9lbWFpbCI6ICJhQGIuY2gifQ%3D%3D', 'eyJrbF9lbWFpbCI6ICJjQGQuY2gifQ%3D%3D'],
            'Emarsys' => ['sc_src=email_2469034&sc_lid=153628&sc_uid=*&sc_llid=88', 'jJDHNMAcz2', 'qK4TtWbe9x'],
            'Emarsys, the address' => ['sc_src=email_2469034&sc_eh=*', '7d2c61aa09f3b8e41', '19b0e5c7734fd2a81'],
            'Salesforce' => ['sfmc_id=*&sfmc_activityid=0d5f6a7c-6a7b-4f0e-9c3d-1b2a3c4d5e6f', '184467440', '184467551'],
            'Salesforce, before' => ['et_rid=*&et_cid=2718281', '314159265', '358979323'],
            'Eloqua' => [
                'elqTrackId=0A2F8C61D7E94B35A1C60F7E2D3B4958&elq=*&elqaid=1201&elqat=1&elqCampaignId=77&elqak=8A*',
                str_repeat('8d1e', 8), str_repeat('40bf', 8),
            ],
            'SharpSpring' => [
                'ss_source=sscampaigns&ss_campaign_id=6193c4e3a5a2&ss_campaign_name=Spring&ss_email_id=*',
                '6193d0a1b2c3', '6193d0f4e5a6',
            ],
            'Blueshift' => [
                'bsft_eid=7c9e6679-7425-40de-944b-e07fc1f90ae7&bsft_uid=*&bsft_clkid=0*&bsft_mid=1*&bsft_ek=2026-12-31T08',
                '4f3c2b1a-9d8e-4c7b-a6f5-0e1d2c3b4a59', 'a1b2c3d4-0f9e-4d8c-b7a6-95847362514f',
            ],
            'Piano' => ['at_medium=email&at_campaign=spring&at_recipient_id=459386-*', '1c5f0d2e8b7a', '9e3b4d6f0a1c'],
            'Nextdoor' => ['utm_medium=ads&ndclid=*', '8b1f0c2d7e6a4935', 'c4e27a90b3d1586f'],
            'Quora' => ['qclid=*', 'AeQ1Yv2Hf7Kp', 'AeZ9Rw4Lc6Mn'],
            'Yandex' => ['ysclid=*', 'l8f2k5m1x9834571206', 'm0c7t3q6z4419280357'],
            'CJ' => ['cjevent=*&cjdata=MXxOfDB8WXww', '5b1f0c2d7e6a11ee', 'c4e27a90b3d111ee'],
            'Rakuten' => ['ranMID=2417&ranEAID=TnL5&ranSiteID=TnL5.*', 'HPStwNw4xRt', 'KqLz81mVbe2'],
        ];
    }

    /** @dataProvider linksOfServices */
    public function testAPersonsIdInALinkDoesNotSetThemApart(string $link, string $one, string $other): void
    {
        $from = fn(string $query, string $id) => $this->traits([], [], str_replace('*', $id, $query));
        $visit = $from($link, $one);

        $this->assertNull($visit->refusal);
        $this->assertNotSame([], $visit->secrets);
        $this->assertSame($visit->values, $from($link, $other)->values);
        // (Whoever has the same ID is the same person)
        $this->assertSame([], array_intersect($visit->ids, $from($link, $other)->ids));
        foreach (preg_grep('/\*/', explode('&', $link), PREG_GREP_INVERT) as $pair) {
            $changed = str_replace($pair, "{$pair}7", $link);
            $this->assertNotSame($visit->values, $from($changed, $one)->values, $pair);
        }
    }

    /** A landing page can be made for one campaign: its number isn't an ID like the click's */
    public function testACampaignsNumberCounts(): void
    {
        foreach ([
            'gad_campaignid', 'mc_cid', 'hsa_cam', 'utm_id', 'utm_campaign', '_hsmi', 'mtm_campaign', 'campaignid',
            'adgroupid', 'at_campaign', 's_cid', 'cmpid', 'itm_campaign',
        ] as $name) {
            $visits = array_map(fn(string $id) => $this->traits([], [], "$name=$id"), ['21234567890', '29876543210']);
            $this->assertNull($visits[0]->refusal, $name);
            $this->assertNotSame($visits[0]->values, $visits[1]->values, $name);
            $this->assertNotSame($visits[0]->answers["parameter $name"], $visits[1]->answers["parameter $name"], $name);
        }
    }

    public function testTheReferrerCountsWithoutAnAdsId(): void
    {
        $referrer = fn(string $address) => $this->traits(['referer' => $address]);

        $this->assertSame('https://example.com/a?b=c', $referrer('https://example.com/a?b=c')->values['referrer']);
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

        // There's no end to banners, but nearly all of them say what they are
        $said = fn(string $name, string $id, string $no = 'false') => $answers(
            $name,
            '{"id":"' . $id . '","necessary":true,"statistics":true,"preferences":' . $no . ',"marketing":' . $no . '}',
        );
        foreach ([
            'cf_consent', 'mtm_cookie_consent', 'CookieInformationConsent', 'eupubconsent-v2', 'cookie_consent_level',
            'ccm_consent', 'CookieControl', '__hs_cookie_cat_pref', 'ppms_privacy_1234',
        ] as $name) {
            $yes = $said($name, '8f3b21c9d0');
            $this->assertNull($yes->refusal, $name);
            $this->assertSame($yes->values, $said($name, '9a4c32d0e1')->values, $name);
            $this->assertNotSame($yes->values, $said($name, '8f3b21c9d0', 'true')->values, $name);
        }
        $this->assertNotSame($answers('age_consent', '1')->values, $answers('age_consent', '0')->values);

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
