<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Tested pages kept ready (ReadyPagesService): what a site's own code does to a page at the very end, once its template
 * was rendered (Response::EVENT_AFTER_PREPARE). A ready page has that too, also what was only collected while the page
 * was made.
 */
final class ReadyPagesAtTheEndIntegrationTest extends Unit
{
    use ReadyVisits;

    /** In a template: something for the site's code to add at the end ($parts) */
    private const COLLECT = "{%% do craft.app.get('parts').append(\"%s\") %%}";

    private const STYLES = <<<'PHP'
        $styles = "<style>" . implode($parts) . "</style>";
        $response->content = str_replace("</head>", "$styles</head>", $response->content);
        $response->headers->set("X-Components", (string) count($parts));
        PHP;

    /** The site's code for keepReady(), which Craft can load more than once */
    private static function atTheEnd(string $do, string $before = ''): string
    {
        return 'if (!Craft::$app->has("parts")) { Craft::$app->set("parts", new \ArrayObject());' . $before
            . '\yii\base\Event::on(\craft\web\Response::class, "afterPrepare", static function ($event) {'
            . ' $response = $event->sender; $parts = Craft::$app->get("parts")->getArrayCopy(); ' . $do . ' }); }';
    }

    /**
     * @dataProvider additions
     * @param string[] $parts On every page
     */
    public function testAReadyPageHasWhatTheSiteAddsAtTheEnd(string $onPage, string $do, array $parts): void
    {
        $this->keepReady([], self::atTheEnd($do));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage($onPage);
        $made = $this->makeReady();
        foreach ($parts as $part) {
            $this->assertStringContainsString($part, $made['body'] . json_encode($made['headers'], JSON_UNESCAPED_SLASHES));
        }
        foreach ([1, 2] as $who) {
            $ready = $this->visit($who);
            $this->assertTrue(self::isReady($ready));
            $this->assertSame($made['body'], $ready['body']);
            $ofPage = static fn(array $response): array => array_diff_key(
                $response['headers'],
                ['date' => '', 'x-abtestcraft-page' => ''],
            );
            $this->assertEquals($ofPage($made), $ofPage($ready));
        }
    }

    /** @return array<string, array{string, string, string[]}> */
    public static function additions(): array
    {
        return [
            'the styles of its components' => [
                sprintf(self::COLLECT, '.card{display:block}'),
                self::STYLES,
                ['<style>.card{display:block}</style></head>', '"x-components":"1"'],
            ],
            'the hashes of its scripts' => [
                '<script>window.shop = 1</script>' . sprintf(self::COLLECT, "'sha256-c2hvcA=='"),
                '$policy = "script-src \'self\' " . implode(" ", $parts);'
                    . ' $response->headers->set("Content-Security-Policy", $policy);',
                ["script-src 'self' 'sha256-c2hvcA=='"],
            ],
            'something on pages from a template' => [
                '',
                'if ($response->format === \craft\web\TemplateResponseFormatter::FORMAT'
                    . ' && Craft::$app->controller instanceof \craft\controllers\TemplatesController) {'
                    . ' $response->content = str_replace("</body>", "<hr></body>", $response->content); }',
                ['<hr></body>'],
            ],
            'less space, and a header' => [
                '<p> <b> 1 </b> </p>',
                '$response->content = preg_replace("/>\s+</", "><", $response->content) . "<!-- " .'
                    . ' strlen($response->content) . " -->"; $response->headers->set("X-Frame-Options", "DENY");',
                ['<p><b> 1 </b></p>', '"x-frame-options":"DENY"'],
            ],
        ];
    }

    /**
     * Code that isn't for Craft's pages: their response has no HTML before it's made ready, and isn't in Yii's format
     *
     * @dataProvider doneToOthers
     */
    public function testAReadyPageDoesntHaveWhatOthersDont(string $event, string $do): void
    {
        $before = sprintf('\yii\base\Event::on(\craft\web\Response::class, "%s", static function ($event) {'
            . ' $response = $event->sender; %s });', $event, $do);
        $this->keepReady([], self::atTheEnd('', $before));
        $this->createTest(['trafficSplit' => 100]);
        $made = $this->makeReady();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($made['body'], $ready['body']);
        $this->assertStringEndsWith('</html>', trim($ready['body']));
        $this->assertSame($made['headers']['content-type'], $ready['headers']['content-type']);
        foreach ([$made, $ready] as $response) {
            $this->assertArrayNotHasKey('x-html', $response['headers']);
        }
    }

    /** @return array<string, string[]> */
    public static function doneToOthers(): array
    {
        $isHtml = 'if ($response->format === \craft\web\Response::FORMAT_HTML)';

        return [
            'HTML that is there early' => [
                'beforeSend',
                'if (is_string($response->data)) { $response->data .= "<!-- minified -->"; }',
            ],
            'a response that says early it is HTML' => [
                'beforeSend',
                "$isHtml { \$response->headers->set('X-Html', 'yes'); }",
            ],
            'a response that says so in the end' => [
                'afterPrepare',
                "$isHtml { \$response->content .= '<!-- HTML -->'; }",
            ],
        ];
    }

    public function testAPolicysOneTimeCodeIsNewEachTime(): void
    {
        $code = 'Craft::$app->params["nonce"] = bin2hex(openssl_random_pseudo_bytes(12));';
        $policy = '$response->headers->set("Content-Security-Policy", "script-src \'nonce-{$code}\'");';
        $this->keepReady([], self::atTheEnd('$code = Craft::$app->params["nonce"]; ' . $policy, $code));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<script nonce="{{ craft.app.params.nonce }}">window.shop = 1</script>');
        $this->makeReady();
        $codes = [];
        foreach ([1, 2] as $who) {
            $ready = $this->visit($who);
            $this->assertTrue(self::isReady($ready));
            $this->assertSame(1, preg_match('/<script nonce="([^"]+)">window/', $ready['body'], $found));
            $this->assertStringContainsString("'nonce-$found[1]'", $ready['headers']['content-security-policy']);
            $codes[] = $found[1];
        }
        $this->assertNotSame($codes[0], $codes[1]);
    }

    /** @dataProvider additionsBefore */
    public function testACompressedPageIsThePageInIt(string $do): void
    {
        $compress = 'if (str_contains((string) Craft::$app->getRequest()->getHeaders()->get("Accept-Encoding"), "gzip")) {'
            . ' $response->content = gzencode($response->content, 9); $response->headers->set("Content-Encoding", "gzip");'
            . ' \livehand\abtestcraft\services\PageCacheService::addVary($response, ["Accept-Encoding"]); }';
        $this->keepReady([], self::atTheEnd($do . $compress));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(sprintf(self::COLLECT, '.card{display:block}'));
        $plain = $this->makeReady();
        $this->makeReady(headers: ['Accept-Encoding: gzip, deflate, br']);
        foreach ([1, 2] as $who) {
            $ready = $this->visit($who);
            $this->assertTrue(self::isReady($ready));
            $this->assertArrayNotHasKey('content-encoding', $ready['headers']);
            $this->assertSame($plain['body'], $ready['body']);

            $ready = $this->visit($who, headers: ['Accept-Encoding: gzip, deflate, br']);
            $this->assertTrue(self::isReady($ready));
            $this->assertSame('gzip', $ready['headers']['content-encoding']);
            $this->assertSame($plain['body'], gzdecode($ready['body']));
        }
    }

    /** @return array<string, string[]> */
    public static function additionsBefore(): array
    {
        return ['none' => [''], 'its styles' => [self::STYLES]];
    }

    /**
     * @dataProvider choices
     * @param string $do Shows $words, unless they're empty
     */
    public function testWhatsForSomeVisitorsOnlyIsForThem(string $ifPhone, string $ifNot): void
    {
        $do = sprintf(
            '$words = Craft::$app->getRequest()->isMobileBrowser() ? %s : %s; if ($words) {'
                . ' $response->content = str_replace("Call us", $words, $response->content); }',
            var_export($ifPhone, true),
            var_export($ifNot, true),
        );
        $this->keepReady([], self::atTheEnd($do));
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->makeReady(browser: self::PHONE);
        foreach ([1, 2] as $who) {
            foreach ([self::PHONE => $ifPhone, self::BROWSER => $ifNot] as $browser => $words) {
                $response = $this->visit($who, browser: $browser);
                $this->assertTrue(self::isReady($response));
                $this->assertStringContainsString('>' . ($words ?: 'Call us') . '<', $response['body']);
            }
        }
    }

    /** @return array<string, string[]> */
    public static function choices(): array
    {
        return [
            'phones' => ['Tap to call', ''],
            'computers' => ['', 'Call us at 555-0100'],
            'each' => ['Tap to call', 'Call us at 555-0100'],
        ];
    }

    public function testAPageThatsAnotherEachTimeIsMadeForEach(): void
    {
        $do = '$response->content = str_replace("Call us", "Call " . uniqid(), $response->content);';
        $this->keepReady([], self::atTheEnd($do));
        $this->createTest(['trafficSplit' => 100]);
        $texts = [$this->makeReady()['body']];
        foreach ([1, 2, 3] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $texts[] = $response['body'];
        }
        foreach ($texts as $i => $text) {
            $this->assertSame(1, preg_match('/>(Call [0-9a-f]{13})</', $text, $found));
            $texts[$i] = $found[1];
        }
        $this->assertCount(4, array_unique($texts));
    }

    public function testAnEntryThatsOnlyAskedForAtTheEndIsOnThePage(): void
    {
        $other = $this->guidePage('Opening hours');
        $do = '$notice = \craft\elements\Entry::find()->id(' . $other->id . ')->one()->title;'
            . ' $response->content = str_replace("Call us", $notice, $response->content);';
        $this->keepReady([], self::atTheEnd($do));
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->changeTitle($other->id, 'New opening hours');
        $after = $this->visit(1);
        $this->assertFalse(self::isReady($after));
        $this->assertStringContainsString('>New opening hours<', $after['body']);
    }

    /**
     * Craft has the browser of whoever's request queued a job run its queue
     *
     * @dataProvider additionsBefore
     */
    public function testAJobThatsQueuedMeanwhileIsRun(string $do): void
    {
        $file = CRAFT_TESTS_PATH . '/_output/queued-a-job';
        // (What Craft does with it, without the job)
        $queue = sprintf(
            'if (is_file(%s)) { Craft::$app->getResponse()->on("afterPrepare", [Craft::$app->getQueue(), "handleResponse"]); }',
            var_export($file, true),
        );
        $this->keepReady([], self::atTheEnd($do, $queue));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(sprintf(self::COLLECT, '.card{display:block}'));
        $made = $this->makeReady();
        $script = '~<script type="text/javascript">\s*/\*<!\[CDATA\[\*/(?:(?!</script>).)*queue\\\\?/run.*?</script>~s';
        $this->assertDoesNotMatchRegularExpression($script, $made['body']);
        touch($file);
        try {
            $ready = $this->visit(1);
        } finally {
            unlink($file);
        }
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($made['body'], preg_replace($script, '', $ready['body'], count: $count));
        $this->assertSame(1, $count);
        $this->assertSame($made['body'], $this->visit(2)['body']);
    }

    /** @dataProvider additionsBefore */
    public function testABrowserThatHasThePageIsToldSo(string $do): void
    {
        $answer = '$tag = "\"" . md5($response->content) . "\""; $response->headers->set("ETag", $tag);'
            . ' if (Craft::$app->getRequest()->getHeaders()->get("If-None-Match") === $tag) {'
            . ' $response->setStatusCode(304); $response->content = ""; }';
        $this->keepReady([], self::atTheEnd($do . $answer));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(sprintf(self::COLLECT, '.card{display:block}'));
        $made = $this->visit(50);
        $hasIt = fn(int $who, array $response): array => $this
            ->visit($who, headers: ['If-None-Match: ' . $response['headers']['etag']]);
        // They teach nothing, and don't keep the page from being ready
        foreach (range(51, 60) as $who) {
            $this->assertSame(304, $hasIt($who, $made)['status']);
        }
        $this->makeReady();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($made['body'], $ready['body']);
        foreach ([$made, $ready] as $kept) {
            $again = $hasIt(1, $kept);
            $this->assertContains([$again['status'], $again['body']], [[304, ''], [200, $made['body']]]);
        }
        $this->assertSame(304, $hasIt(1, $made)['status']);
        $this->assertTrue(self::isReady($this->visit(2)));
    }
}
