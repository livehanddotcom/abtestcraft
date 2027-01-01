<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\config\GeneralConfig;
use craft\helpers\App;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\cloudflare\Seal;
use livehand\abtestcraft\tests\Support\CloudflareVisits;

/**
 * Copies of ready pages at Cloudflare for people who come back: who's told of one, what becomes one, and what's counted
 */
final class CloudflareCopiesIntegrationTest extends Unit
{
    use CloudflareVisits {
        _after as private disconnect;
    }

    /** The site's own code does something while this file is there */
    private const FLAG = '/storage/abtestcraft-greets';

    protected function _after(): void
    {
        @unlink(CRAFT_ROOT_PATH . self::FLAG);
        $this->disconnect();
    }

    /** The site is connected, and its test's page is ready in both versions (or one). The page has passed the check. */
    private function haveCopies(string $twig = '', string $code = '', array $settings = [], bool $isInBoth = true): void
    {
        $this->keepReady($settings, $code);
        $this->test = $this->createTest();
        if ($twig !== '') {
            $this->addToPage($twig);
        }
        Connection::begin(Address::host($this->baseUrl));
        $this->check();
        foreach ($isInBoth ? ['control', 'variant'] : ['variant'] as $version) {
            $this->haveReady($version);
        }
    }

    private function haveReady(string $version): void
    {
        foreach ([101, 102, 103, 104] as $i => $who) {
            $this->later($i === 2 ? 61 : 0);
            $this->open($who, $this->in($this->test, $version));
        }
    }

    /**
     * A visitor opens the page, as Cloudflare passes it on
     *
     * @param array<string, string> $cookies
     * @param string $name What the first rule puts in the address
     * @param string[] $headers
     * @return array<string, mixed>
     */
    private function open(int $who, array $cookies, string $name = '', array $headers = []): array
    {
        $path = self::PAGE . ($name === '' ? '' : "?__abtc=$name");

        return $this->visit($who, $cookies, $path, headers: [self::RAY, ...$headers]);
    }

    /**
     * What the page's script sends once it was shown
     *
     * @param array<string, mixed> $page
     * @param array<string, string> $cookies
     * @return array<string, mixed>
     */
    private function report(array $page, array $cookies, bool $isView = true): array
    {
        return $this->reportMark($this->mark($page), $cookies, $isView);
    }

    /** @param array<string, mixed> $page */
    private function withoutMark(array $page): string
    {
        return (string) preg_replace('/ data-abtc-mark="[^"]+"/', '', $page['body']);
    }

    /**
     * A visitor of a version, who has opened the page once and whose browser has the name of their copy
     *
     * @return array{0: array<string, string>, 1: string} Their cookies without it, and the name
     */
    private function returningVisitor(int $who, string $version = 'variant'): array
    {
        $first = $this->open($who, $this->in($this->test, $version));
        $this->assertTrue(self::isReady($first));
        $answer = $this->report($first, $first['cookies']);
        $this->assertSame(1, preg_match('/^2~(c[a-f0-9]{19})~$/D', $answer['newCookies'][self::COOKIE] ?? '', $match));
        $cookies = $answer['cookies'];
        unset($cookies[self::COOKIE]);

        return [$cookies, $match[1]];
    }

    /** @param array<string, mixed> $page Their own, and their browser forgets the name it asked for */
    private function assertIsTheirOwn(array $page, string $version = 'variant'): void
    {
        $this->assertSame('no-store', $page['headers'][self::SAYS] ?? null);
        $this->assertStringContainsString('private', $page['headers']['cache-control']);
        $this->assertStringContainsString("<p id=\"page-version\">$version", $page['body']);
        $this->assertSame('', $page['newCookies'][self::COOKIE] ?? null);
    }

    public function testAVisitorGetsTheNameOfTheirCopyOnceTheirPageWasShown(): void
    {
        $this->haveCopies();
        $cookies = $this->in($this->test, 'variant');
        $this->assertSame('', $this->mark($this->visit(1, $cookies)), 'Not through Cloudflare');
        $page = $this->open(1, $cookies);
        $this->assertTrue(self::isReady($page));
        $this->assertNotSame('', $this->mark($page));

        $this->check('not-kept');
        $this->assertArrayNotHasKey(self::COOKIE, $this->report($page, $page['cookies'])['newCookies']);
        $this->check();
        $answer = $this->report($page, $page['cookies'])['newCookies'][self::COOKIE];
        $this->assertMatchesRegularExpression('/^2~c[a-f0-9]{19}~$/D', $answer);
        $this->assertArrayNotHasKey(self::COOKIE, $this->visit(2, $page['cookies'], '/pages/contact')['newCookies']);

        // It's theirs: whoever is handed their page gets nothing for it
        $other = $this->open(2, $this->in($this->test, 'control'));
        $this->assertArrayNotHasKey(self::COOKIE, $this->report($page, $other['cookies'])['newCookies']);
        $this->assertNotSame($answer, $this->report($other, $other['cookies'])['newCookies'][self::COOKIE]);
    }

    public function testTheCookieIsForThePageAndTheServerAlone(): void
    {
        $this->haveCopies();
        $page = $this->open(1, $this->in($this->test, 'variant'));

        $lines = preg_grep('/^' . self::COOKIE . '=/', $this->report($page, $page['cookies'])['cookieLines']);

        $this->assertCount(1, $lines);
        $line = strtolower((string) reset($lines));
        $this->assertStringContainsString('; path=' . self::PAGE . ';', $line);
        $this->assertStringContainsString('; httponly', $line);
        $this->assertStringContainsString('; samesite=lax', $line);
        $this->assertStringNotContainsString('; secure', $line, 'This site is on http');
        $this->assertSame(1, preg_match('/; expires=([^;]+)/', $line, $match));
        $this->assertEqualsWithDelta($this->now() + 7 * 86400, strtotime($match[1]), 30);
    }

    /** Or someone who's new again, and in the other version now, would still ask for the copy they had before */
    public function testTheCookieDoesntOutlastTheVisitorsOwn(): void
    {
        $this->haveCopies(settings: ['cookieDuration' => 2]);
        $page = $this->open(1, $this->in($this->test, 'variant'));
        $lines = preg_grep('/^' . self::COOKIE . '=/', $this->report($page, $page['cookies'])['cookieLines']);
        $this->assertSame(1, preg_match('/; expires=([^;]+)/', (string) reset($lines), $match));
        $this->assertEqualsWithDelta($this->now() + 2 * 86400, strtotime($match[1]), 30);

        // Whoever has lost the others only (they withdrew consent on another page)
        $theirs = [self::COOKIE => '2~c0123456789abcdef012~'];
        $this->assertSame('', $this->open(2, $theirs)['newCookies'][self::COOKIE] ?? null);
        $this->assertSame('', $this->visit(2, $theirs, '/pages/contact')['newCookies'][self::COOKIE] ?? null);
        $this->assertArrayNotHasKey(self::COOKIE, $this->open(1, $page['cookies'] + $theirs)['newCookies']);
    }

    public function testACopyIsThePageWithNothingOfItsVisitor(): void
    {
        $this->haveCopies();
        [$ann, $name] = $this->returningVisitor(1);
        [$bob, $same] = $this->returningVisitor(2);
        [, $other] = $this->returningVisitor(3, 'control');
        $this->assertSame($name, $same, 'Everyone in a version has the same one');
        $this->assertNotSame($name, $other);

        $copy = $this->open(1, $ann, $name);

        $this->assertIsCopy($copy);
        $this->assertSame('private, no-cache', $copy['headers']['cache-control'], 'Browsers ask each time');
        $this->assertSame('copy', $copy['headers']['x-abtestcraft-page']);
        $kept = [
            'cache-control', self::SAYS, 'connection', 'content-length', 'content-type', 'date', 'host',
            'transfer-encoding', 'vary', 'x-abtestcraft-page', 'x-powered-by', 'x-robots-tag',
        ];
        $this->assertSame([], array_values(array_diff(array_keys($copy['headers']), $kept)));
        $this->assertStringNotContainsString($ann['_abtestcraft_vid'] ?? 'no ID', $copy['body']);
        $this->assertSame($copy['body'], $this->open(2, $bob, $name)['body'], 'The same, whoever asks for it');
        $this->assertSame($this->withoutMark($this->open(1, $ann)), $this->withoutMark($copy));
    }

    /** (Speculation rules, the address bar.) The visitor may never open it. */
    public function testABrowserThatAsksAheadOfAClickGetsACopyOrNothing(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        $copy = $this->open(1, $cookies, $name);
        $before = $this->counted();

        $ahead = $this->open(1, $cookies, $name, ['Sec-Purpose: prefetch;prerender', 'Purpose: prefetch']);
        $this->assertIsCopy($ahead);
        $this->assertSame($copy['body'], $ahead['body']);
        foreach (['' => null, 'c0123456789abcdef012' => 'no-store'] as $other => $says) {
            $refused = $this->open(1, $cookies, $other, ['Sec-Purpose: prefetch']);
            $this->assertSame([410, $says], [$refused['status'], $refused['headers'][self::SAYS] ?? null]);
        }
        $this->assertSame($before, $this->counted());
    }

    /** Cloudflare may have it for a minute, and for ten more while one visitor's request gets the current one */
    public function testHowLongACopyIsKeptGoesByHowLongThePageIsRight(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        $stale = function () use ($cookies, $name): int {
            preg_match('/stale-while-revalidate=(\d+)/', $this->open(1, $cookies, $name)['headers'][self::SAYS], $match);

            return (int) $match[1];
        };
        // (The page has just been made for the first time, and is made again after five minutes)
        $this->assertEqualsWithDelta(240, $stale(), 30);
        $this->later(100);
        $this->assertEqualsWithDelta(140, $stale(), 30);

        $this->later(200);
        foreach (['control', 'variant'] as $version) {
            $this->open(4, $this->in($this->test, $version));
        }
        $this->assertSame(600, $stale(), 'The same page as before is right for longer');
    }

    public function testACopysViewIsCountedWhenItsReported(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        $before = $this->counted();

        $copy = $this->open(1, $cookies, $name);
        $this->assertIsCopy($copy);
        $this->assertSame($before, $this->counted(), 'Cloudflare may have asked for it by itself');

        $answer = $this->report($copy, $cookies);
        $this->assertTrue($answer['json']['success']);
        $this->assertSame([$before[0], $before[1] + 1], $this->counted());
        $this->assertArrayNotHasKey(self::COOKIE, $answer['newCookies'], 'They get it again');
        $this->assertArrayHasKey("_abtestcraft_{$this->test->siteId}_{$this->test->handle}", $answer['newCookies']);

        $this->report($copy, $cookies, isView: false);
        $this->assertSame([$before[0], $before[1] + 1], $this->counted(), 'Back to it, in the browser’s own memory');
    }

    /** Something at Cloudflare hands out copies whatever the address says: that has to end by itself */
    public function testACopyOfAnotherVersionIsntCountedAndEndsThePagesCopies(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        [$others, $other] = $this->returningVisitor(2, 'control');
        $wrong = $this->open(2, $others, $other);
        $right = $this->open(1, $cookies, $name);
        // (The check that comes next would ask this server through Cloudflare)
        Craft::$app->getCache()->set($this->checksKey('pause'), 1, 600);
        $before = $this->counted();

        $answer = $this->report($wrong, $cookies);

        $this->assertSame('', $answer['newCookies'][self::COOKIE] ?? null);
        $this->assertSame($before, $this->counted());
        $this->assertFalse(ABTestCraft::getInstance()->cloudflareCheck->hasPassed($this->baseUrl . self::PAGE));
        $answer = $this->report($right, $cookies);
        $this->assertSame('', $answer['newCookies'][self::COOKIE] ?? null, 'Those whose copy was right too');
        $this->assertSame($before[1] + 1, $this->counted()[1]);
        $this->assertIsTheirOwn($this->open(1, $cookies, $name));
    }

    /** Cloudflare isn't told of a change. The first view of the old copy says so. */
    public function testAfterAChangeAnOldCopyIsShownOnceMoreAtMost(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        $copy = $this->open(1, $cookies, $name);
        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $before = $this->counted();

        $answer = $this->report($copy, $cookies);

        $this->assertSame('', $answer['newCookies'][self::COOKIE] ?? null);
        $this->assertSame($before[1] + 1, $this->counted()[1], 'They did see it');
        $page = $this->open(1, $cookies, $name);
        $this->assertIsTheirOwn($page);
        $this->assertSame('Edited', $this->title($page));
    }

    /** Cloudflare asks for the next one with the request of whoever gets the old one */
    public function testAViewOfAnOldCopyIsCountedOnce(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        [$others] = $this->returningVisitor(2);
        $copy = $this->open(1, $cookies, $name);
        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $before = $this->counted();
        $this->assertIsTheirOwn($this->open(1, $cookies, $name));
        $this->assertSame([$before[0], $before[1] + 1], $this->counted());

        $this->report($copy, $cookies);
        $this->assertSame([$before[0], $before[1] + 1], $this->counted());
        // (Other views of theirs count, and so does somebody else's)
        $this->report($copy, $cookies);
        $this->report($copy, $cookies);
        $this->report($copy, $others);
        $this->assertSame([$before[0], $before[1] + 4], $this->counted());

        // A minute later, it's another view too
        $this->later(61);
        $this->open(1, $cookies, $name);
        $this->later(61);
        $this->report($copy, $cookies);
        $this->assertSame([$before[0], $before[1] + 6], $this->counted());
    }

    /** ... also if their browser is quicker than this server */
    public function testAViewOfAnOldCopyIsCountedOnceIfItsReportComesFirst(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        $copy = $this->open(1, $cookies, $name);
        // One that's still right: they ask for it again, and that's another view, whoever answers
        $before = $this->counted();
        $this->report($copy, $cookies);
        $this->check('mixed');
        $this->assertIsTheirOwn($this->open(1, $cookies, $name));
        $this->assertSame([$before[0], $before[1] + 2], $this->counted());

        $this->check();
        $this->later(61);
        $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
        $this->assertSame('', $this->report($copy, $cookies)['newCookies'][self::COOKIE] ?? null);
        $this->assertSame([$before[0], $before[1] + 3], $this->counted());
        $this->assertIsTheirOwn($this->open(1, $cookies, $name));
        $this->assertSame([$before[0], $before[1] + 3], $this->counted());
        // (... and their next view is one)
        $this->open(1, $cookies);
        $this->assertSame([$before[0], $before[1] + 4], $this->counted());
    }

    /**
     * ... and while this server is still making the page. Theirs is as it was, but the other version's time is over and
     * nobody has opened that one since, so nobody gets a copy for now.
     */
    public function testAViewIsCountedOnceIfItsReportOvertakesCloudflaresRequest(): void
    {
        $flag = var_export(CRAFT_ROOT_PATH . self::FLAG, true);
        $this->haveCopies(code: <<<PHP
            \yii\base\Event::on(\craft\web\View::class, 'beforeRenderPageTemplate', static function () {
                if (is_file($flag)) {
                    [\$mark, \$url] = json_decode(file_get_contents($flag), true);
                    unlink($flag);
                    \$plugin = \livehand\abtestcraft\ABTestCraft::getInstance();
                    \$ofThisRequest = \$plugin->cloudflareCopies;
                    \$plugin->set('cloudflareCopies', new \livehand\abtestcraft\cloudflare\Copies());
                    \$plugin->cloudflareCopies->reported(\$mark, true, \$url);
                    \$plugin->set('cloudflareCopies', \$ofThisRequest);
                }
            });
            PHP, isInBoth: false);
        $this->later(100);
        $this->haveReady('control');
        [$cookies, $name] = $this->returningVisitor(1, 'control');
        $copy = $this->open(1, $cookies, $name);
        $this->assertIsCopy($copy, 'control');
        $this->later(220);
        $before = $this->counted();
        file_put_contents(CRAFT_ROOT_PATH . self::FLAG, json_encode([$this->mark($copy), $this->baseUrl . self::PAGE]));

        $this->assertIsTheirOwn($this->open(1, $cookies, $name), 'control');

        $this->assertFileDoesNotExist(CRAFT_ROOT_PATH . self::FLAG, 'Reported in the middle of it');
        $this->assertSame([$before[0], $before[1] + 1], $this->counted());
        $this->assertIsTheirOwn($this->open(1, $cookies, $name), 'control');
        $this->assertSame([$before[0], $before[1] + 2], $this->counted(), 'Their next view is another one');
    }

    /** ... unless it was they who got the page from here: then the copy they get next is another view */
    public function testAViewOfACopyRightAfterOneOfAPageFromHereIsCounted(): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        $copy = $this->open(1, $cookies, $name);
        $this->check('mixed');
        $this->assertIsTheirOwn($this->open(1, $cookies, $name));
        $this->check();
        $page = $this->open(1, $cookies);
        $this->assertStringContainsString($name, $this->report($page, $cookies)['newCookies'][self::COOKIE]);
        $before = $this->counted();

        $this->report($copy, $cookies);

        $this->assertSame([$before[0], $before[1] + 1], $this->counted());
    }

    /** @dataProvider requestsForNoCopy */
    public function testWhoGetsTheirOwnPageInstead(string $why): void
    {
        $this->haveCopies();
        [$cookies, $name] = $this->returningVisitor(1);
        [$others, $other] = $this->returningVisitor(2, 'control');
        $headers = $why === 'signed in with a password' ? ['Authorization: Basic YTpi'] : [];
        match ($why) {
            'the check failed' => $this->check('mixed'),
            'the site was disconnected' => Connection::end(Address::host($this->baseUrl)),
            'the test was paused' => ABTestCraft::getInstance()->tests->pauseTest($this->test),
            'someone who is new' => $cookies = [],
            default => null,
        };
        $name = match ($why) {
            'the other version’s' => $other,
            'one of nothing' => 'c' . str_repeat('0', 19),
            'no name' => '..%2F',
            'the check’s own' => 'e' . str_repeat('0', 19),
            default => $name,
        };

        $page = $this->open(1, $cookies, $name, $headers);

        $version = match ($why) {
            'the test was paused' => 'none',
            'someone who is new' => '(control|variant)',
            default => 'variant',
        };
        $this->assertSame('no-store', $page['headers'][self::SAYS] ?? null);
        $this->assertMatchesRegularExpression("/<p id=\"page-version\">$version/", $page['body']);
        if ($why !== 'the test was paused') {
            $this->assertStringContainsString('private', $page['headers']['cache-control']);
        }
        $this->assertSame('', $page['newCookies'][self::COOKIE] ?? null);
        $this->assertNotSame('copy', $page['headers']['x-abtestcraft-page'] ?? null);
    }

    /** @return array<string, string[]> */
    public static function requestsForNoCopy(): array
    {
        $all = [
            'the other version’s', 'one of nothing', 'no name', 'the check’s own', 'the check failed',
            'the site was disconnected', 'the test was paused', 'someone who is new', 'signed in with a password',
        ];

        return array_combine($all, array_map(static fn(string $why) => [$why], $all));
    }

    /**
     * What a visitor's browser says can be different the next time: Cloudflare couldn't know
     *
     * @dataProvider questions
     */
    public function testAPageThatAsksAboutItsVisitorHasNoCopies(string $twig, bool $hasCopies = false): void
    {
        $this->haveCopies($twig);
        $page = $this->open(1, $this->in($this->test, 'variant'));
        $this->assertTrue(self::isReady($page), 'It’s ready all the same');

        $this->assertSame($hasCopies, $this->mark($page) !== '');
    }

    /** @return array<string, array{0: string, 1?: bool}> */
    public static function questions(): array
    {
        $ask = static fn(string $what) => "<p>{{ craft.app.request.$what ? 'yes' : 'no' }}</p>";

        return [
            'a cookie' => [$ask("rawCookies.has('banner')")],
            'whether it’s a phone' => [$ask('isMobileBrowser()')],
            'the browser' => [$ask("headers.has('User-Agent')")],
            'the language' => [$ask("headers.has('Accept-Language')")],
            'where they came from' => [$ask("headers.has('Referer')")],
            'dark mode' => [$ask("headers.has('Sec-CH-Prefers-Color-Scheme')")],
            'it says so to caches' => ["{% header 'Vary: Accept-Language' %}"],
            'a form’s own token' => ['<form method="post">{{ csrfInput() }}</form>'],
            'a parameter' => [$ask("getParam('color')"), true],
            'whether a script asks for it' => [$ask('isAjax'), true],
            'the address' => [$ask('absoluteUrl'), true],
            'what it can be written in' => ["{% header 'Vary: Accept-Encoding' %}", true],
            // (From Craft 5.1. Before, it's in the page.)
            'a token that a script gets' => [
                '<form method="post">{{ csrfInput({async: true}) }}</form>',
                property_exists(GeneralConfig::class, 'asyncCsrfInputs'),
            ],
        ];
    }

    /** The version whose page comes from close by would seem the better one */
    public function testNoVersionHasCopiesUntilAllHave(): void
    {
        // (The original has a form)
        $this->haveCopies("{% if entry.title == 'Original page' %}{{ csrfInput() }}{% endif %}");
        foreach (['control', 'variant'] as $version) {
            $page = $this->open(1, $this->in($this->test, $version));
            $this->assertSame([true, ''], [self::isReady($page), $this->mark($page)], $version);
        }
    }

    /** @dataProvider additions */
    public function testWhatTheSiteDoesForAVisitorIsNeverKept(string $code, bool $isKept = false): void
    {
        // On a parent class, which Yii asks after the response's own
        $this->haveCopies('', 'yii\base\Event::on(yii\web\Response::class, "afterPrepare", static function ($event) {'
            . ' $response = $event->sender; if (is_file(CRAFT_BASE_PATH . "' . self::FLAG . "\")) { $code } });");
        [$cookies, $name] = $this->returningVisitor(1);
        $this->assertIsCopy($this->open(1, $cookies, $name));
        touch(CRAFT_ROOT_PATH . self::FLAG);

        $page = $this->open(1, $cookies, $name);

        $isPublic = str_contains($page['headers'][self::SAYS] ?? '', 'public');
        $this->assertSame($isKept, $isPublic, $page['headers'][self::SAYS] ?? 'nothing');
        if ($isKept) {
            $this->assertIsCopy($page);
        }
    }

    /** @return array<string, array{0: string, 1?: bool}> */
    public static function additions(): array
    {
        return [
            'text' => ['$response->content = str_replace("</body>", "<p>Hello Ann</p></body>", $response->content);'],
            'a cookie' => ['$response->getCookies()->add(new yii\web\Cookie(["name" => "cart", "value" => "7"]));'],
            'a cookie of PHP’s' => ['setcookie("cart", "7");'],
            'a header' => ['$response->getHeaders()->set("X-Visitor", "Ann");'],
            'a header of PHP’s' => ['header("X-Visitor: Ann");'],
            'something printed' => ['echo "<p>Hello Ann</p>";'],
            'another status' => ['$response->setStatusCode(203);'],
            'another type' => ['$response->getHeaders()->set("Content-Type", "text/plain");'],
            'nothing' => ['', true],
        ];
    }

    public function testNothingOnThePageKnowsOfTheName(): void
    {
        $this->haveCopies("<p id=\"extra\">{{ craft.app.request.url }} {{ craft.app.request.queryParams|keys|join(',') }}"
            . " {{ craft.app.request.queryString }}</p>");
        [$cookies, $name] = $this->returningVisitor(1);
        $this->assertSame(self::PAGE . '  ', $this->extra($this->open(1, $cookies, $name)));
        // Someone made a link to one, and it goes on with the rest
        $page = $this->visit(1, $cookies, self::PAGE . "?a=1&__abtc=$name&b=2");
        $this->assertSame(self::PAGE . '?a=1&b=2 a,b a=1&b=2', $this->extra($page));
        $this->assertIsTheirOwn($page);
    }

    public function testAVisitorWhoWithdrawsConsentGetsNoMoreCopies(): void
    {
        $this->haveCopies(settings: ['requireConsent' => true]);
        $given = ['_abtestcraft_consent' => '1'];
        $page = $this->open(1, $given + $this->in($this->test, 'variant'));
        $mark = $this->mark($page);
        $this->assertSame('', $mark, 'Nobody gave it so far, so the page isn’t ready');
        foreach (['control', 'variant'] as $version) {
            foreach ([101, 102, 103, 104] as $i => $who) {
                $this->later($i === 2 ? 61 : 0);
                $this->open($who, $given + $this->in($this->test, $version));
            }
        }
        $page = $this->open(1, $given + $this->in($this->test, 'variant'));
        $answer = $this->report($page, $page['cookies']);
        $this->assertNotSame('', $answer['newCookies'][self::COOKIE] ?? '');

        $withdrawn = ['_abtestcraft_consent' => '0'] + $answer['cookies'];
        $page = $this->open(1, $withdrawn);
        $this->assertSame(['', ''], [$page['newCookies'][self::COOKIE], $page['newCookies']['_abtestcraft_on']]);
        // ... or on a page that was open already
        $said = $this->report(['body' => $page['body']], array_diff_key($withdrawn, [self::COOKIE => 1]));
        $this->assertFalse($said['json']['success']);
        $this->assertSame('', $said['newCookies']['_abtestcraft_on'] ?? null);
    }

    /** The plugin's own check asks for the page as nobody, and hears which copy was asked for */
    public function testTheCheckIsAnsweredWithThePage(): void
    {
        $this->haveCopies();
        $general = Craft::$app->getConfig()->getGeneral();
        $was = $general->securityKey;
        $general->securityKey = (string) App::env('SECURITY_KEY');
        try {
            $page = parse_url($this->baseUrl, PHP_URL_HOST) . ':' . parse_url($this->baseUrl, PHP_URL_PORT) . self::PAGE;
            [$right, $wrong] = [Seal::on($page), Seal::on("$page/other")];
        } finally {
            $general->securityKey = $was;
        }
        $before = $this->counted();
        [$mayBeKept, $mayNot] = ['e' . str_repeat('1', 19), 'f' . str_repeat('1', 19)];
        $answers = [];
        foreach ([$mayBeKept, $mayNot, ''] as $name) {
            $path = self::PAGE . ($name === '' ? '' : "?__abtc=$name");
            $answer = fn(string $seal): array => $this
                ->visit(1, [], $path, 'ABTestCraft check (bot)', ["X-ABTestCraft-Check: $seal"]);
            $said = $answer($right);
            $answers[] = $said['headers'][self::SAYS] ?? null;
            $this->assertMatchesRegularExpression("/^$name\.[a-f0-9]{16}\.private$/", $said['headers']['x-abtestcraft-check']);
            $this->assertSame('Original page', $this->title($said));
            $this->assertSame([], $said['newCookies']);
            foreach ([$wrong, 'x', ''] as $seal) {
                $this->assertArrayNotHasKey('x-abtestcraft-check', $answer($seal)['headers'], 'Only the site itself');
            }
        }
        $this->assertSame(['public, max-age=30, stale-if-error=0', 'no-store', null], $answers);
        $this->assertSame($before, $this->counted());
    }
}
