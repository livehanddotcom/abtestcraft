<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\services\ReadyPagesService;
use livehand\abtestcraft\services\StateService;
use livehand\abtestcraft\tests\Support\CloudflareVisits;

/**
 * What "Get help" and the settings page say about tested pages kept ready (Report): which are, and why one isn't
 */
final class ReadyPagesReportIntegrationTest extends Unit
{
    use CloudflareVisits {
        _after as private leaveCloudflare;
    }

    /** Another letter for each visitor */
    private const GREETING = "{% set n = (craft.app.cache.get('abtestcraft.test.n') ?: 0) + 1 %}"
        . "{% do craft.app.cache.set('abtestcraft.test.n', n, 60) %}<p>Hello {{ 'ABCDEFGHIJ'|slice(n % 10, 1) }}nna</p>";

    private ?User $admin = null;

    /** @var array<string, string> */
    private array $session = [];

    protected function _after(): void
    {
        if ($this->admin !== null) {
            Craft::$app->getElements()->deleteElement($this->admin, true);
        }
        $this->leaveCloudflare();
    }

    /** @param string[] $headers */
    private function inControlPanel(string $path, string $accept, array $headers = []): array
    {
        if ($this->admin === null) {
            [$this->session, $this->admin] = $this->editorSession();
        }
        $headers = ["Accept: $accept", ...$headers];
        $response = $this->request('GET', "/admin/$path", [], $this->session, self::BROWSER, $headers);
        $this->assertSame(200, $response['status'], substr($response['body'], 0, 500));

        return $response;
    }

    /**
     * What "Get help" says about ready pages
     *
     * @param string[] $headers
     */
    private function report(string $which = 'full', array $headers = []): string
    {
        $page = $this->inControlPanel('actions/abtestcraft/tests/diagnostics', 'application/json', $headers);
        $text = $page['json'][$which];
        $this->assertSame(1, preg_match('/^## Ready pages\n(.*?)\n\n/ms', $text, $found), $text);

        return $found[1];
    }

    /** What the settings page says under the switch: its tip and its warning */
    private function settingsPage(): string
    {
        $page = $this->inControlPanel('settings/plugins/abtestcraft', 'text/html')['body'];
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>' . $page);
        $field = $document->getElementById('settings-versionCache-field');
        $this->assertNotNull($field);

        return (string) preg_replace('/\s+/', ' ', $field->textContent);
    }

    public function testItSaysWhichPagesAreReady(): void
    {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        $site = Craft::$app->getSites()->getSiteById((int) $test->siteId);
        $page = "- /pages/original-page on {$site->handle} (test #{$test->id})";
        // (Whoever comes to another address than this one has the page made for them. Get help never has IP addresses)
        $base = str_replace('127.0.0.1', '[ip]', $this->baseUrl);
        $none = 'in the last hour, or since the last change to it';
        $this->assertStringContainsString("\n$page: no visitors at $base $none", $this->report());
        $said = $this->report('hidden');
        $this->assertStringContainsString(": no visitors at the site's own address $none", $said);
        $this->assertStringNotContainsString($base, $said);
        $this->assertStringContainsString('Ready now: 0 of 1 tested pages. A page is ready once', $this->settingsPage());

        $this->visit(100);
        $this->visit(101);
        $said = $this->report();
        $this->assertStringContainsString("\n$page:\n  - Variant: not ready yet: ", $said);
        $this->assertMatchesRegularExpression('/: \d visitors? so far got the same$/', $said);
        $this->later(61);
        $this->visit(102);
        $this->visit(103);
        $said = $this->report();
        $this->assertMatchesRegularExpression('/\n  - Variant: ready until \d\d:\d\d UTC$/', $said);
        $this->assertStringContainsString('Ready now: 1 of 1 tested pages.', $this->settingsPage());

        $said = $this->report('hidden');
        $this->assertMatchesRegularExpression("/\n- Test #{$test->id}:\n  - Variant: ready until/", $said);
        $this->assertStringNotContainsString('original-page', $said);

        // Its time is up: the next visitor waits for a new one
        $this->later(301);
        $this->assertStringContainsString('  - Variant: was ready until ', $this->report());
        $this->assertStringContainsString('Ready now: 0 of 1 tested pages.', $this->settingsPage());
        $this->visit(104);
        $this->assertStringContainsString('Ready now: 1 of 1 tested pages.', $this->settingsPage());

        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $this->assertStringEndsWith('  - Variant: not ready: something on it changed', $this->report());
        $this->assertStringContainsString('Ready now: 0 of 1 tested pages.', $this->settingsPage());
    }

    private const COUNTED = 'Tested pages that can have copies: %d of 1 for new visitors, %d of 1 for those who come '
        . 'back.';

    public function testItSaysWhichPagesCloudflareHasCopiesOf(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->assertStringNotContainsString('Cloudflare', $this->report());
        $this->assertStringNotContainsString('Tested pages that can have copies', $this->cloudflaresPart());
        $host = Address::host($this->baseUrl);
        Connection::begin($host);
        $since = '/\n- Cloudflare is connected for ' . preg_quote(str_replace('127.0.0.1', '[ip]', $host), '/')
            . ' since \d{4}-\d\d-\d\d \d\d:\d\d UTC\. Not checked yet\.\n/';
        $this->assertMatchesRegularExpression($since, $this->report());
        $hidden = $this->report('hidden');
        $this->assertMatchesRegularExpression('/\n- Cloudflare is connected since [\d :-]+ UTC\. Not checked/', $hidden);
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 0), $this->cloudflaresPart());

        $this->visit(101);
        $none = "\n  - Cloudflare has no copies, because of Variant: ";
        $this->assertStringContainsString("{$none}no page is ready that visitors in three", $this->report());
        $this->later(61);
        $this->visit(102);
        $this->visit(103);
        $said = "\n  - Cloudflare can have copies, once the page's address has been checked";
        $this->assertStringContainsString($said, $this->report());
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 0), $this->cloudflaresPart());
        $this->check();
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 1), $this->cloudflaresPart());

        $this->check('mixed', detail: 'an answer of Cloudflare’s');
        $said = "\n  - Cloudflare has no copies, as the check failed: Cloudflare would give visitors of one version";
        $this->assertStringContainsString($said, $this->report());
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 0), $this->cloudflaresPart());
        $this->assertStringContainsString($said, $this->report('hidden'));
        $this->assertStringNotContainsString('an answer of Cloudflare', $this->report('hidden'));

        // Something about the visitor that can be another the next time
        $this->addToPage("{{ craft.app.request.getHeaders().get('Referer') ? 'Hello' }}");
        $this->threeComputersAndAPhone();
        $said = "/\n  - Cloudflare has no copies, because of Variant: it looks at something about its visitor that can "
            . 'change from one visit to the next \([^)]*referer[^)]*\)/i';
        $this->assertMatchesRegularExpression($said, $this->report());
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 0), $this->cloudflaresPart());

        Connection::end($host);
        $this->assertStringNotContainsString('Cloudflare', $this->report());
    }

    private const TOKEN = 'there’s a security token of each visitor’s own in it, like a form’s (from Craft 5.1 on, the '
        . 'setting asyncCsrfInputs has a script load that)';

    /**
     * What's each visitor's own is put in here, and the page stays ready
     *
     * @dataProvider ownValues
     */
    public function testItSaysWhatOnAPageIsEachVisitorsOwn(string $twig, string $why): void
    {
        $said = $this->reportWith($twig);

        $this->assertStringEndsWith("\n  - Cloudflare has no copies, because of Variant: $why", $said);
    }

    /** @return array<string, array{string, string}> */
    public static function ownValues(): array
    {
        $nonce = "{% set code = craft.app.security.generateRandomString(20) %}"
            . "{% header \"Content-Security-Policy: script-src 'unsafe-inline' 'nonce-#{code}'\" %}"
            . '<script nonce="{{ code }}">var a;</script>';
        $asks = 'it looks at something about its visitor that can change from one visit to the next (cookie banner)';

        return [
            'a form’s token' => ['<form method="post">{{ csrfInput() }}</form>', self::TOKEN],
            'that, and a cookie it looks at' => [
                "{{ csrfInput() }}{{ craft.app.request.rawCookies.has('banner') ? 'Hello' }}", "$asks, and " . self::TOKEN,
            ],
            'a nonce' => [
                $nonce,
                'its scripts have a nonce for the Content-Security-Policy, and only this server can make one for each visitor',
            ],
        ];
    }

    /**
     * (Freeform also looks at a header of its monitoring service's, which no visitor sends)
     *
     * @dataProvider ownForms
     * @group needs-forms
     */
    public function testItSaysThatAPluginsFormIsEachVisitorsOwn(string $twig, string $plugin, string $field): void
    {
        $said = $this->reportWith($twig);

        // (Formie 3 only has Craft's token in its form)
        $why = str_contains($this->visit(109)['body'], "name=\"$field\"")
            ? "there’s a $plugin form on it, and only this server can make one for each visitor"
            : self::TOKEN;
        $this->assertStringEndsWith("\n  - Cloudflare has no copies, because of Variant: $why", $said);
    }

    /** @return string[][] The form, its plugin, and a field with something of each visitor's own */
    public static function ownForms(): array
    {
        return [
            'Freeform' => ['{{ freeform.form("question").render() }}{{ csrfInput() }}', 'Freeform', 'freeform_payload'],
            'Formie' => ['{{ craft.formie.renderForm("contact") }}', 'Formie', 'requestToken'],
        ];
    }

    /** What "Get help" says about a page with this on it, once it's ready */
    private function reportWith(string $twig): string
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        Connection::begin(Address::host($this->baseUrl));
        $this->addToPage($twig);
        // (Freeform tidies up once an hour, during someone's visit: nobody else gets that page)
        $this->visit(104);
        $this->threeComputersAndAPhone();
        $said = $this->report();
        $this->assertMatchesRegularExpression('/\n  - Variant: ready until /', $said);

        return $said;
    }

    public function testItSaysWhetherNewVisitorsGetTheirFirstPageFromCloudflare(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        Connection::begin(Address::host($this->baseUrl));
        $this->check();
        foreach ([101, 102, 103] as $i => $who) {
            $this->later($i === 2 ? 61 : 0);
            $this->visit($who);
        }
        // They can be on a phone, and someone's browser has to have reported the page
        $new = "\n  - Visitors who come back can get it from Cloudflare. New ones get it from this server";
        $said = "$new, because of Variant: no page is ready that all of them get: one that people without cookies got";
        $this->assertStringContainsString($said, $this->report());
        $this->visit(104, browser: self::PHONE);
        $new .= ': ';
        $this->assertStringContainsString("{$new}the page’s address hasn’t been checked", $this->report());
        $this->check(Probe::PASSED, Probe::NOT_LISTED);
        $this->assertStringContainsString("{$new}Cloudflare’s third rule doesn’t name this page", $this->report());
        $this->check(Probe::PASSED, Probe::PASSED);
        $this->assertStringContainsString("{$new}no visitor’s browser has reported this page", $this->report('hidden'));
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 1), $this->cloudflaresPart());
        ABTestCraft::getInstance()->cloudflareCheck->refresh($this->baseUrl . self::PAGE);
        $this->assertStringContainsString(sprintf(self::COUNTED, 1, 1), $this->cloudflaresPart());

        // Ads add something to its address
        $all = "\n  - Visitors can get it from Cloudflare, new ones too";
        $ads = "$all. Those from ads and newsletters get it from this server: ";
        $this->assertStringContainsString("{$ads}something on it changes with what ads add", $this->report());
        $this->checkForAds();
        $this->assertStringEndsWith($all, $this->report());
        $this->addToPage("{% if craft.app.request.getParam('utm_source') == 'mail' %}Hello again{% endif %}");
        $this->threeComputersAndAPhone();
        $this->checkForAds();
        $said = "{$ads}code on it looks at what ads add to its address (utm_source)";
        $this->assertStringEndsWith($said, $this->report());
    }

    /** Someone who's new has no cookies yet. A page that asks for one (is the banner closed?) can be copied for them. */
    public function testItSaysThatOnlyNewVisitorsGetAPageThatLooksAtACookie(): void
    {
        $banner = "{{ craft.app.request.rawCookies.has('banner') ? 'Hello' }}";
        $others = '. Those who come back get it from this server, because of Variant: it looks at something about its '
            . 'visitor that can change from one visit to the next (cookie banner)';
        $new = "\n  - Cloudflare has no copies for new visitors";
        $this->assertStringEndsWith("$new: the page’s address hasn’t been checked yet$others", $this->reportWith($banner));
        $this->assertStringContainsString(sprintf(self::COUNTED, 0, 0), $this->cloudflaresPart());
        $this->check('mixed');
        $this->assertStringContainsString("\n  - Cloudflare has no copies, as the check failed: ", $this->report());
        $this->check(Probe::PASSED, Probe::PASSED);
        $this->assertStringContainsString("$new: no visitor’s browser has reported this page", $this->report());

        ABTestCraft::getInstance()->cloudflareCheck->refresh($this->baseUrl . self::PAGE);
        $this->checkForAds();
        $this->assertStringEndsWith("\n  - New visitors can get it from Cloudflare$others", $this->report());
        $this->assertStringContainsString(sprintf(self::COUNTED, 1, 0), $this->cloudflaresPart());

        // What only they are shown can be each one's own
        $this->addToPage("{% if not craft.app.request.rawCookies.has('banner') %}{{ csrfInput() }}{% endif %}");
        $this->threeComputersAndAPhone();
        foreach ([111, 112, 113] as $i => $who) {
            $this->later($i === 1 ? 61 : 0);
            $this->visit($who, ['banner' => 'closed']);
        }
        $said = "$new, because of Variant: " . self::TOKEN . $others;
        $this->assertStringEndsWith($said, $this->report());
    }

    /** What it takes for everyone new to get the same page */
    private function threeComputersAndAPhone(): void
    {
        foreach ([105, 106, 107, 108] as $i => $who) {
            $this->later($i === 1 ? 61 : 0);
            $this->visit($who, browser: $i === 3 ? self::PHONE : self::BROWSER);
        }
    }

    /** What the settings page says under "Cloudflare" */
    private function cloudflaresPart(): string
    {
        $page = $this->inControlPanel('settings/plugins/abtestcraft', 'text/html')['body'];
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8" ?>' . $page);
        $part = (new \DOMXPath($document))->query('//*[@data-abtc-cloudflare]')->item(0);
        $this->assertNotNull($part);

        return (string) preg_replace('/\s+/', ' ', $part->textContent);
    }

    /** R54-M1-2: it was at its old address for up to five minutes, where another test's page can be by then */
    public function testAPageWithANewAddressIsOnTheListAtThatOne(): void
    {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->assertStringContainsString("\n- /pages/original-page on ", $this->report());
        $move = function (string $slug) use ($test): void {
            $page = Entry::find()->id($test->controlEntryId)->one();
            $page->slug = $slug;
            $this->assertTrue(Craft::$app->getElements()->saveElement($page), json_encode($page->getErrors()));
        };
        $move('moved-page');
        try {
            $said = $this->report();
            $this->assertStringNotContainsString('original-page', $said);
            $this->assertMatchesRegularExpression("~\n- /pages/moved-page on \w+ \(test #{$test->id}\): ~", $said);
        } finally {
            $move('original-page');
        }
    }

    public function testItSaysThatThereIsTooMuchOnAPage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("{% do craft.app.elements.collectCacheTags(range(1, 3100)|map(id => 'element::' ~ id)) %}");
        $this->makeReady();
        $this->assertFalse(self::isReady($this->visit(1)));
        $this->assertStringContainsString("there's more on it than can be looked after", $this->report());
    }

    /** (No more than these are remembered) */
    public function testItSaysThatThereAreSixVisitorsOrMore(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        array_map($this->visit(...), range(100, 108));
        $this->assertStringEndsWith(': 6 visitors or more so far got the same', $this->report());
    }

    /** The control panel can be opened on https, and the site on http, or the other way round */
    public function testItFindsThePagesOfVisitorsWhoComeByAnotherScheme(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->assertStringContainsString('  - Variant: ready until ', $this->report('full', ['X-Forwarded-Proto: https']));
    }

    /** Until every version is, none is sent: one that's there sooner than the others would seem the better one */
    public function testItSaysThatVersionsWaitForEachOther(): void
    {
        $this->keepReady();
        $test = $this->createTest();
        $visitAll = function (string $version) use ($test): void {
            foreach ([1, 2, 3, 4] as $who) {
                $this->later($who === 3 ? 61 : 0);
                $this->visit($who, $this->in($test, $version));
            }
        };
        $why = '  - None of the versions is sent before all are ready, so that none loads faster than another';

        $visitAll(Test::VARIANT_CONTROL);
        $said = $this->report();
        $this->assertStringContainsString("  - Original: ready until ", $said);
        $this->assertStringEndsWith($why, $said);
        $this->assertStringContainsString('Ready now: 0 of 1 tested pages.', $this->settingsPage());

        $visitAll(Test::VARIANT_VARIANT);
        $said = $this->report();
        $this->assertStringContainsString("  - Original: ready until ", $said);
        $this->assertStringContainsString("  - Variant: ready until ", $said);
        $this->assertStringNotContainsString($why, $said);
        $this->assertStringContainsString('Ready now: 1 of 1 tested pages.', $this->settingsPage());
    }

    public function testAPageBelowTheTestedOneIsOnTheListOnceItHadVisitors(): void
    {
        $this->keepReady();
        $original = $this->guidePage('Original guide');
        $children = [$this->guidePage('First child', $original), $this->guidePage('Second child', $original)];
        $this->pages['original-page'] = $original;
        $this->pages['variant-page'] = $this->guidePage('Variant guide');
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        $this->visit(100, path: "/{$children[0]->uri}/");
        $this->visit(101, path: "/{$children[0]->uri}/");

        $said = $this->report();
        $this->assertStringContainsString("- /{$original->uri} on ", $said);
        $this->assertStringContainsString("- /{$children[0]->uri} on ", $said, 'Its address ends in a slash here');
        $this->assertStringContainsString("(below the page of test #{$test->id})", $said);
        $this->assertStringNotContainsString((string) $children[1]->uri, $said);
    }

    /**
     * @dataProvider reasons
     * @param string $twig On the page
     * @param array<string, string> $cookies With %d for a number of the visitor's own
     * @param string $code The site's
     */
    public function testItSaysWhyAPageIsntReady(
        string $twig,
        string $expected,
        array $cookies = [],
        string $code = '',
    ): void {
        $this->keepReady([], $code);
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage($twig);
        foreach ([1, 2, 3, 4, 5, 6] as $who) {
            $this->later($who === 3 ? 61 : 0);
            $own = array_map(static fn(string $value) => str_replace('%d', (string) (10_000_000 + $who), $value), $cookies);
            $this->assertFalse(self::isReady($this->visit($who, $own)));
        }
        $this->assertStringContainsString($expected, $this->report());
    }

    /** @return array<string, array{0: string, 1: string, 2?: array<string, string>, 3?: string}> */
    public static function reasons(): array
    {
        return [
            'a cookie of its own' => [
                "{% do craft.app.response.rawCookies.add(create({
                    class: 'yii\\\\web\\\\Cookie', name: 'seen', value: '1' })) %}",
                "a visitor's page couldn't be kept, as it sets the cookie seen",
            ],
            'it counts its views' => [
                "{% do craft.app.db.createCommand('UPDATE {{%systemmessages}} SET [[subject]] = [[subject]] WHERE 1 = 0')
                    .execute() %}",
                'as it writes to the database (systemmessages)',
            ],
            // (Craft puts a job in its queue for each of them, too)
            'images still to be made' => [
                "{% do craft.app.db.createCommand('UPDATE {{%queue}} SET [[priority]] = 1 WHERE 1 = 0').execute() %}"
                    . "<img src=\"{{ actionUrl('assets/generate-transform', {transformId: 1}) }}\">",
                "a visitor's page couldn't be kept, as images on it are still to be made",
            ],
            "the visitor's IP address" => [
                "{{ craft.app.request.userIP == '1.2.3.4' ? 'office' : 'other' }}",
                "as it's made from the visitor's IP address (if it's the same page for everyone, put `ip` in versionCacheIgnore)",
            ],
            "an ID the site gives its visitors" => [
                '',
                'Made for each visitor who has: cookie customer (versionCacheIgnore can list what no page depends on)',
                ['customer' => 'c-%d'],
            ],
            'something on it fails' => [
                "{% do craft.app.log.logger.log('Not writeable', 1, 'pictures') %}",
                "so far got the same; something failed while it was made (Craft's log says what), so it takes ten minutes",
            ],
            "something fails as it's sent" => [
                '',
                "so far got the same; something failed while it was made (Craft's log says what), so it takes ten minutes",
                [],
                '\yii\base\Event::on(\craft\web\Response::class, "afterPrepare", static fn() => Craft::error("No policy"));',
            ],
            'the plugin itself fails' => [
                '',
                "as the plugin failed to see how it's made (Craft's log says why)",
                [],
                self::BROKEN_WATCH,
            ],
        ];
    }

    /** (A CDN's secret for the site's server, say) */
    public function testItNoLongerSaysThatAHeaderIsAVisitorsOwnOnceSeveralHadTheSame(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $through = ['X-Origin-Verify: ' . md5('of the CDN')];
        $this->visit(1, headers: $through);
        $this->visit(2, headers: $through);
        $said = 'Made for each visitor who has: header x-origin-verify (versionCacheIgnore can list';
        $this->assertStringContainsString($said, $this->report());

        $this->visit(3, headers: $through);
        $this->assertStringNotContainsString('x-origin-verify', $this->report());
    }

    /** ... also once it's ready: whoever puts it right has it ready for longer */
    public function testItSaysThatSomethingFailsOnAReadyPage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("{% do craft.app.log.logger.log('Not writeable', 1, 'pictures') %}");
        $this->makeReady();
        $this->later(600);
        $this->visit(1);
        $this->assertMatchesRegularExpression(
            '/ - Variant: ready until \d\d:\d\d UTC; something failed while it was made \(.*, and it\'s made again every five$/',
            $this->report(),
        );

        $this->addToPage('');
        $this->makeReady();
        $this->assertMatchesRegularExpression('/ - Variant: ready until \d\d:\d\d UTC$/', $this->report());
    }

    /** What differs can be a visitor's own: only what's just before it is shown, and nothing of the page without names */
    public function testItSaysWhereVisitorsPagesDiffer(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::GREETING);
        // (One more than it takes: a new cache, as after an update, doesn't count the first)
        foreach (range(1, 10) as $who) {
            $this->visit($who);
        }
        $said = $this->report();
        $this->assertStringContainsString('<p>Hello"', $said);
        $this->assertStringNotContainsString('nna', $said);
        $this->assertMatchesRegularExpression('/made for each visitor until \d\d:\d\d UTC, as it was another one each time/', $said);
        $said = $this->report('hidden');
        $this->assertStringContainsString('as it was another one each time', $said);
        $this->assertStringNotContainsString('Hello', $said);
    }

    /**
     * A module's code that's only there on the site: the control panel can't see it by itself
     */
    public function testItSaysWhatRulesItOutOnTheSite(): void
    {
        $this->keepReady([], 'if (Craft::$app->getRequest()->getIsSiteRequest()) {
            \yii\base\Event::on(\craft\controllers\TemplatesController::class, "beforeAction", fn() => null); }');
        $this->createTest(['trafficSplit' => 100]);
        $this->assertStringContainsString(' in the last hour, or since the last change to it', $this->report());

        $this->visit(1);
        $this->assertStringStartsWith(
            "- On, but every page is made for each visitor: the site's own code runs before each page",
            $this->report(),
        );
        $page = $this->settingsPage();
        $this->assertStringContainsString('This site runs its own code before each page', $page);
        $this->assertStringNotContainsString('Ready now', $page);

        // Someone takes that code out
        $this->keepReady();
        array_map($this->visit(...), [2, 3, 4]);
        $this->assertStringContainsString('not ready yet: ', $this->report());
        $this->assertStringContainsString('Ready now: 0 of 1 tested pages.', $this->settingsPage());
    }

    public function testItHasWordsForWhateverRulesItOut(): void
    {
        $this->keepReady();
        $obstacles = [
            ReadyPagesService::DEV_MODE, ReadyPagesService::NO_CACHE, ReadyPagesService::OWN_RULES,
            ReadyPagesService::OWN_CODE, ReadyPagesService::PRELOADED,
        ];
        foreach ($obstacles as $obstacle) {
            Craft::$app->getCache()->set('abtestcraft.readyPages.obstacle', $obstacle);
            $said = $this->report();
            $this->assertStringStartsWith('- On, but every page is made for each visitor: ', $said);
            $this->assertStringNotContainsString($obstacle, $said);
            $this->assertStringContainsString('pages are made for every visitor.', $this->settingsPage(), $obstacle);
        }
    }

    public function testItSaysWhenItsOff(): void
    {
        $this->keepReady(['versionCache' => false]);
        $this->createTest(['trafficSplit' => 100]);
        $this->visit(1);
        $this->assertSame('- Off', $this->report());
        $this->assertStringNotContainsString('Ready now', $this->settingsPage());
    }

    public function testItSaysThatServersHaveCachesOfTheirOwn(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->elsewhere(static fn() => OtherCaches::tell());

        $said = $this->report();
        $this->assertStringContainsString("- Something changed that this server's cache wasn't told of", $said);
        $this->assertStringContainsString('(by ' . gethostname() . ' (cli))', $said);
        $this->assertStringContainsString('not ready: something on it changed', $said);
        $this->assertStringNotContainsString((string) gethostname(), $this->report('hidden'));

        // A backup from before the first change was put back
        $this->assertSame(1, Db::delete(StateService::TABLE, ['key' => OtherCaches::LAST_CHANGE]));
        $this->assertStringContainsString("wasn't told of, last seen", $this->report());
    }
}
