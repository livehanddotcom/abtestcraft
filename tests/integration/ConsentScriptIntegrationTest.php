<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use livehand\abtestcraft\ABTestCraft;

/**
 * The consent script in the page (Google Consent Mode and ABTestCraft.setConsent()), run in Node the way a browser
 * runs it, with a cookie jar and Google's dataLayer
 */
class ConsentScriptIntegrationTest extends Unit
{
    private const C = '_abtestcraft_consent';

    private array $settingsBefore = [];

    protected function _before(): void
    {
        exec('command -v node', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('Node.js is needed to run the page script');
        }
        $settings = ABTestCraft::getInstance()->getSettings();
        $this->settingsBefore = ['requireConsent' => $settings->requireConsent, 'consentModeSignal' => $settings->consentModeSignal];
        $settings->requireConsent = true;
        $settings->consentModeSignal = 'analytics_storage';
    }

    protected function _after(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        foreach ($this->settingsBefore as $name => $value) {
            $settings->$name = $value;
        }
    }

    /**
     * R14-C1: a site with `default: denied` for the EU and `default: granted` everywhere else. The script can't tell
     * where the visitor is, so neither default is recorded: only the visitor's choice is.
     *
     * @dataProvider consentModeProvider
     */
    public function testConsentModeChoicesAreRecorded(array $cookies, array $before, array $after, ?string $expected): void
    {
        $jar = $this->run_(['cookies' => $cookies, 'before' => $before, 'after' => $after]);
        $this->assertSame($expected, $jar[self::C] ?? null);
    }

    public static function consentModeProvider(): array
    {
        $granted = ['consent', 'default', ['analytics_storage' => 'granted']];
        $deniedEu = ['consent', 'default', ['analytics_storage' => 'denied', 'region' => ['AT', 'BE', 'DE', 'FR']]];
        $denied = ['consent', 'default', ['analytics_storage' => 'denied']];
        $update = fn(string $v) => ['consent', 'update', ['analytics_storage' => $v]];

        return [
            'a default of granted, no regions' => [[], [$granted], [], '1'],
            'a default of denied isn\'t a choice' => [[], [$denied], [], null],
            'regional defaults, already in the dataLayer' => [[], [$deniedEu, $granted], [], null],
            'regional defaults, the global one first' => [[], [$granted, $deniedEu], [], null],
            'regional defaults, pushed after the script' => [[], [], [$granted, $deniedEu], null],
            'regional defaults, then the visitor accepts' => [[], [$deniedEu, $granted], [$update('granted')], '1'],
            'regional defaults, then the visitor refuses' => [[], [], [$granted, $deniedEu, $update('denied')], '0'],
            'a stored yes stays through the defaults' => [[self::C => '1'], [], [$granted, $deniedEu], '1'],
            'a stored no isn\'t overridden by a default' => [[self::C => '0'], [$granted], [], '0'],
        ];
    }

    /**
     * R14-C2: withdrawing consent keeps the marker cookie, so the next page's beacon reaches the server, which
     * removes the visitor's cookies (the visitor ID is HttpOnly: the script can't)
     */
    public function testWithdrawingKeepsTheMarkerForTheServer(): void
    {
        $jar = $this->run_([
            'cookies' => [self::C => '1', '_abtestcraft_on' => '1', '_abtestcraft_first' => '1700000000'],
            'setConsent' => [false],
        ]);
        $this->assertSame('0', $jar[self::C] ?? null);
        $this->assertSame('1', $jar['_abtestcraft_on'] ?? null);
        $this->assertArrayNotHasKey('_abtestcraft_first', $jar);
    }

    /**
     * R18-A2: the visitor's cookies went only on their next page view, not "at once" as the README says: the script
     * now asks the server to remove them, unless the visitor isn't in a test or the banner puts the "no" right
     *
     * @dataProvider withdrawalProvider
     */
    public function testWithdrawingAsksTheServerToRemoveTheCookies(array $input, int $requests): void
    {
        $result = $this->run_($input + ['requests' => true]);
        $this->assertCount($requests, $result['requests'], json_encode($result));
        foreach ($result['requests'] as [$url, $method, $fields]) {
            $this->assertSame(ABTestCraft::getInstance()->pageVisits->actionPath('abtestcraft/track/page'), $url);
            $this->assertSame(['POST', ['url' => 'https://example.com/page']], [$method, $fields]);
        }
    }

    public static function withdrawalProvider(): array
    {
        $in = [self::C => '1', '_abtestcraft_on' => '1'];
        $update = fn(string $v) => ['consent', 'update', ['analytics_storage' => $v]];

        return [
            'setConsent(false)' => [['cookies' => $in, 'setConsent' => [false]], 1],
            'Consent Mode' => [['cookies' => $in, 'after' => [$update('denied')]], 1],
            'not in a test' => [['cookies' => [self::C => '1'], 'setConsent' => [false]], 0],
            'put right at once' => [
                ['cookies' => $in, 'after' => [$update('denied')], 'later' => [$update('granted')]],
                0,
            ],
            'consent given' => [['cookies' => ['_abtestcraft_on' => '1'], 'setConsent' => [true]], 0],
        ];
    }

    /**
     * R14-C4: a banner's callback can call ABTestCraft.setConsent() before the end-of-body script (or on a site that
     * doesn't require consent) without an error, and the choice is recorded once the script loads
     */
    public function testAChoiceMadeBeforeTheScriptLoadsIsRecorded(): void
    {
        $jar = $this->run_([
            'queue' => ABTestCraft::getInstance()->pageVisits->getQueueScript(),
            'earlyConsent' => [true],
        ]);
        $this->assertSame('1', $jar[self::C] ?? null);
    }

    public function testTheLastConsentUpdateBeforeTheBodyScriptWins(): void
    {
        $queue = ABTestCraft::getInstance()->pageVisits->getQueueScript();
        $grant = ['consent', 'update', ['analytics_storage' => 'granted']];
        $deny = ['consent', 'update', ['analytics_storage' => 'denied']];
        foreach ([false, true] as $again) {
            $input = ['queue' => $queue, 'again' => $again, 'before' => [$grant, null], 'earlyConsent' => [false]];
            $this->assertSame('0', $this->run_($input)[self::C] ?? null);
            $this->assertSame('1', $this->run_($input + ['beforeBody' => [$grant]])[self::C] ?? null);

            $input = ['queue' => $queue, 'again' => $again, 'before' => [$deny], 'earlyConsent' => [true]];
            $this->assertSame('1', $this->run_($input)[self::C] ?? null);
            $this->assertSame('0', $this->run_($input + ['beforeBody' => [$deny]])[self::C] ?? null);
        }
    }

    public function testAcceptingAfterPageLoadRemembersTheFirstVisitWithoutReloading(): void
    {
        $page = ['beacon' => ABTestCraft::getInstance()->pageVisits->getBeaconScript()];
        $first = '_abtestcraft_first';
        $this->assertArrayNotHasKey($first, $this->run_($page));
        $grant = ['setConsent' => [true]];
        $update = ['after' => [['consent', 'update', ['analytics_storage' => 'granted']]]];
        foreach ([$grant, $update] as $accept) {
            $this->assertGreaterThan(0, (int) ($this->run_($page + $accept)[$first] ?? 0));
            $jar = $this->run_($page + $accept + ['cookies' => [$first => '123']]);
            $this->assertSame('123', $jar[$first]);
        }
        $this->assertArrayNotHasKey($first, $this->run_($page + ['setConsent' => [true, false]]));
        $this->assertArrayNotHasKey($first, $this->run_($page + $grant + ['prerendering' => true]));
        $this->assertArrayNotHasKey($first, $this->run_($page + ['after' => [
            ['consent', 'default', ['analytics_storage' => 'granted']],
            ['consent', 'default', ['analytics_storage' => 'denied', 'region' => ['BE']]],
        ]]));
    }

    /**
     * R27 review: consent read from a banner's own cookie (Cookiebot here) isn't announced to the plugin. Someone who
     * accepted there and left without another page had no first visit, and missed a test for returning visitors
     */
    public function testAcceptingOnABannerRemembersTheFirstVisitWhenLeavingThePage(): void
    {
        $page = ['beacon' => ABTestCraft::getInstance()->pageVisits->getBeaconScript()];
        $first = '_abtestcraft_first';
        $accepted = ['bannerLater' => ['CookieConsent' => '{stamp:1,necessary:true,statistics:true}']];
        $this->assertArrayNotHasKey($first, $this->run_($page + $accepted), 'Still on the page');
        $this->assertGreaterThan(0, (int) ($this->run_($page + $accepted + ['hide' => true])[$first] ?? 0));
        $declined = ['bannerLater' => ['CookieConsent' => '{stamp:1,necessary:true,statistics:false}'], 'hide' => true];
        $this->assertArrayNotHasKey($first, $this->run_($page + $declined));
        $this->assertSame('123', $this->run_($page + $accepted + ['hide' => true, 'cookies' => [$first => '123']])[$first]);
    }

    /**
     * R20-L2: with Turbo or htmx the script runs again for each page in the same document: it read the dataLayer from
     * the start, and a "yes" in it brought back consent the visitor had withdrawn since
     */
    public function testTheNextPageInTheSameDocumentDoesntBringConsentBack(): void
    {
        $update = fn(string $v) => ['consent', 'update', ['analytics_storage' => $v]];
        $input = ['before' => [$update('granted')], 'setConsent' => [false], 'again' => true];
        $this->assertSame('0', $this->run_($input)[self::C] ?? null);
        // Still listening there
        $this->assertSame('1', $this->run_($input + ['later' => [$update('granted')]])[self::C] ?? null);
    }

    public function testBannerRefusalOverridesStoredConsentAndGoogleDefaults(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        foreach (['consentCookie', 'consentCookieName', 'consentCookieValue'] as $name) {
            $this->settingsBefore[$name] = $settings->$name;
        }
        $settings->consentCookieName = 'site.choice';
        $settings->consentCookieValue = 'stats:on';
        $denials = [
            'cookieyes' => ['cookieyes-consent' => 'action:yes,analytics:no'],
            'cookiebot' => ['CookieConsent' => '{statistics:false}'],
            'complianz' => ['cmplz_rt_statistics' => 'deny'],
            'onetrust' => ['OptanonConsent' => 'interactionCount=1&groups=C0002:0'],
            'cookieconsent' => ['cc_cookie' => '{"categories":["necessary"]}'],
            'custom' => ['site.choice' => 'stats:off'],
        ];
        $default = ['consent', 'default', ['analytics_storage' => 'granted']];
        $first = '_abtestcraft_first';
        foreach ($denials as $preset => $denied) {
            foreach ($preset === 'custom' ? [$preset] : ['auto', $preset] as $mode) {
                $settings->consentCookie = $mode;
                $page = ['beacon' => ABTestCraft::getInstance()->pageVisits->getBeaconScript()];
                $jar = $this->run_($page + ['cookies' => $denied, 'before' => [$default]]);
                $this->assertArrayNotHasKey(self::C, $jar, "$mode $preset");
                $this->assertArrayNotHasKey($first, $jar);
                $result = $this->run_(['cookies' => [self::C => '1'], 'bannerLater' => $denied, 'checkConsent' => true]);
                $this->assertFalse($result['consent'], "$mode $preset");
                $this->assertArrayNotHasKey($first, $this->run_($page + ['cookies' => $denied, 'setConsent' => [true]]));
            }
        }
        $settings->consentCookie = 'auto';
        foreach ([
            ['cookieyes-consent' => 'action:no,analytics:no'],
            ['OptanonConsent' => 'interactionCount=0&groups=C0002:0'],
            ['cmplz_statistics' => 'deny', 'CookieConsent' => '{statistics:true}'],
        ] as $cookies) {
            $this->assertTrue($this->run_(compact('cookies') + ['before' => [$default], 'checkConsent' => true])['consent']);
        }
    }

    private function run_(array $input): array
    {
        $input['script'] = ABTestCraft::getInstance()->consent->getConsentScript();
        $this->assertNotSame('', $input['script']);
        $process = proc_open(['node', __DIR__ . '/../_support/js/consent-script.js'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode($input));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($process);
        $jar = json_decode((string) $out, true);
        $this->assertIsArray($jar, $err);

        return $jar;
    }
}
