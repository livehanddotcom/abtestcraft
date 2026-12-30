<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * `{% cache %}` blocks on tested pages: kept by version, where they were made again for every visitor (and before
 * that, shown to visitors of another version). Each block here says when it was made. (And has a key: Craft makes one up
 * for any other as it compiles the template, which Twig does again while the file is as new as these.)
 */
class VersionBlocksIntegrationTest extends Unit
{
    use ReadyVisits;

    private const BOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
    private const MADE = '{{ "now"|date("U.u") }}';
    private const BLOCK = '<p id="extra">{% cache using key "block" %}' . self::MADE . '{% endcache %}</p>';
    private const MOBILE_ONLY = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];

    /** A key that no block has yet, whoever asks */
    private const NEW_KEY = '("new" ~ "now"|date("U.u"))';

    /** The site's code for keepReady(): its cache has blocks for a minute longer than they're right */
    private const LASTING_BLOCKS = <<<'PHP'
        Craft::$app->set('cache', new class($cache) extends \yii\caching\FileCache {
            protected function setValue($key, $value, $duration) {
                $isBlock = str_contains($value, 'expiryDate');
                return parent::setValue($key, $value, $duration + ($isBlock && $duration > 0 ? 60 : 0));
            }
        });
        PHP;

    public function testEachVersionHasItsOwn(): void
    {
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ entry.title }}: ' . self::MADE . '{% endcache %}</p>');
        $contact = $this->extra($this->get('/pages/contact'));
        [$variant, $original] = $this->visitorOfEach($this->createTest());

        $ofVariant = $this->extra($variant());
        $ofOriginal = $this->extra($original());
        $ofBot = $this->extra($this->get(self::PAGE, [], self::BOT));
        $this->assertStringStartsWith('Variant page: ', $ofVariant);
        $this->assertStringStartsWith('Original page: ', $ofOriginal);
        $this->assertStringStartsWith('Original page: ', $ofBot);
        $this->assertNotSame($ofOriginal, $ofBot, 'A template can ask whether the visitor is in the test');

        // Made once
        foreach ([1, 2] as $_) {
            $this->assertSame($ofVariant, $this->extra($variant()));
            $this->assertSame($ofOriginal, $this->extra($original()));
            $this->assertSame($ofBot, $this->extra($this->get(self::PAGE, [], self::BOT)));
        }
        $this->assertSame($contact, $this->extra($this->get('/pages/contact')), 'A page in no test');
    }

    public function testBlocksForTheWholeSite(): void
    {
        $this->addToPage('<p id="extra">{% cache globally using key "menu" for 1 hour %}' . self::MADE . '{% endcache %}</p>');
        $elsewhere = $this->extra($this->get('/pages/contact'));
        [$variant, $original] = $this->visitorOfEach($this->createTest());

        $menus = [$elsewhere, $this->extra($variant()), $this->extra($original())];
        $this->assertCount(3, array_unique($menus));
        $this->assertSame($menus, [
            $this->extra($this->get('/pages/contact')),
            $this->extra($variant()),
            $this->extra($original()),
        ]);
    }

    /**
     * A block with nothing in it of the page's own: it may say by other ways which page it's on
     */
    public function testAChangedPageHasNewBlocks(): void
    {
        $this->addToPage(self::BLOCK);
        [$variant, $original] = $this->visitorOfEach($this->createTest());
        $before = [$this->extra($variant()), $this->extra($original())];

        $this->changeTitle((int) $this->pages['variant-page']->id, 'Another variant');
        $after = [$this->extra($variant()), $this->extra($original())];
        $this->assertNotSame($before[0], $after[0]);
        $this->assertSame($before[1], $after[1], 'The variant isn\'t on the original');

        $this->changeTitle((int) $this->pages['original-page']->id, 'Another original');
        $this->assertNotSame($after[0], $this->extra($variant()), 'The variant has the original\'s place and address');
        $this->assertNotSame($after[1], $this->extra($original()));
    }

    public function testAChangedVariantDraftHasNewBlocks(): void
    {
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ entry.title }}{% endcache %}</p>');
        $draft = $this->variantDraft('First words');
        [$variant] = $this->visitorOfEach($this->createTest(['variantDraftId' => $draft->draftId]));
        $this->assertSame('First words', $this->extra($variant()));

        $draft->title = 'Second words';
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $this->assertSame('Second words', $this->extra($variant()));
    }

    public function testAChangedTestHasNewBlocks(): void
    {
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ craft.abtestcraft.getActiveVariantLabel() }}, ' . self::MADE . '{% endcache %}</p>');
        $test = $this->createTest();
        [$variant] = $this->visitorOfEach($test);
        $before = $this->extra($variant());
        $this->assertSame($before, $this->extra($variant()));

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $test->name = 'Another name';
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->assertNotSame($before, $this->extra($variant()));
    }

    public function testPagesBelowATestedOne(): void
    {
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ entry.parent.title ?? "" }}: ' . self::MADE . '{% endcache %}</p>');
        $page = $this->guidePage('Original guide');
        $child = $this->guidePage('First child', $page);
        $this->pages['original-page'] = $page;
        $this->pages['variant-page'] = $this->guidePage('Variant guide');
        $test = $this->createTest();
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        [$variant, $original] = $this->visitorOfEach($test, '/' . $child->uri);

        $ofVariant = $this->extra($variant());
        $ofOriginal = $this->extra($original());
        $this->assertStringStartsWith('Variant guide: ', $ofVariant);
        $this->assertStringStartsWith('Original guide: ', $ofOriginal);
        $this->assertSame([$ofVariant, $ofOriginal], [$this->extra($variant()), $this->extra($original())]);

        // What stands above the page changed
        $this->changeTitle((int) $this->pages['variant-page']->id, 'New guide');
        $this->assertStringStartsWith('New guide: ', $this->extra($variant()));
        $this->assertSame($ofOriginal, $this->extra($original()));
    }

    /**
     * Once a test ended with its winner shown to the test's group only
     */
    public function testAWinnerForAGroup(): void
    {
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ entry.title }}: ' . self::MADE . '{% endcache %}</p>');
        $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'serveWinnerToGroup' => true,
            'targeting' => self::MOBILE_ONLY,
            'endedAt' => '-1 day',
        ]);
        $onPhone = $this->extra($this->get(self::PAGE, [], self::PHONE));
        $onComputer = $this->extra($this->get(self::PAGE));
        $this->assertStringStartsWith('Variant page: ', $onPhone);
        $this->assertStringStartsWith('Original page: ', $onComputer);
        $this->assertSame($onPhone, $this->extra($this->get(self::PAGE, [], self::PHONE)));
        $this->assertSame($onComputer, $this->extra($this->get(self::PAGE)));
    }

    /**
     * What only one person gets, or what's shown as something else than it is
     */
    public function testNoBlocksAreKeptOf(): void
    {
        $this->addToPage(self::BLOCK . '<p id="setting">{{ craft.app.config.general.enableTemplateCaching ? "on" : "off" }}</p>');
        $test = $this->createTest();
        [$variant] = $this->visitorOfEach($test);
        $shared = $variant();
        $this->assertStringContainsString('<p id="setting">off</p>', $shared['body'], 'Other plugins\' blocks have no versions');

        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $preview = fn() => $this->extra($this->get(self::PAGE . '?abtestcraft-preview=' . $link->token));
        $this->assertNotSame($preview(), $preview(), 'A preview link');

        $session = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['Accept: application/json']);
        $answer = fn() => $this->extra($this->post(
            self::PAGE,
            ['CRAFT_CSRF_TOKEN' => $session['json']['csrfTokenValue'] ?? '', 'name' => 'Ada'],
            $shared['cookies'] + $session['cookies'],
        ));
        $this->assertNotSame($answer(), $answer(), 'The answer to a form');

        $this->assertSame($this->extra($shared), $this->extra($variant()), 'Theirs is still there');
    }

    /**
     * Craft looks once whether blocks are on, the first time any is asked for. If a site's own code did that before the
     * page, switching them off changed nothing: everyone got the version that was shown first.
     */
    public function testABlockUsedBeforeThePage(): void
    {
        $this->useSiteConfig([], self::beforeThePage(
            'Craft::$app->getView()->renderString("{% cache globally using key \"early\" %}Banner{% endcache %}", [], "site");',
        ));
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ entry.title }}: ' . self::MADE . '{% endcache %}</p>');
        $test = $this->createTest();
        [$variant, $original] = $this->visitorOfEach($test);
        $this->assertStringStartsWith('Variant page: ', $this->extra($variant()));
        $this->assertStringStartsWith('Original page: ', $this->extra($original()));

        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $preview = fn() => $this->extra($this->get(self::PAGE . '?abtestcraft-preview=' . $link->token));
        $this->assertNotSame($preview(), $preview());
    }

    /**
     * The plugin chose a version, and then something else is shown in its place: that's kept in nobody's blocks. (While
     * an update's files replace the old ones, PHP runs some of both for seconds, and the plugin fails.)
     *
     * @dataProvider others
     */
    public function testWhatIsShownInAVersionsPlaceIsntKeptAsIt(string $php, string $shown): void
    {
        $isNow = CRAFT_TESTS_PATH . '/_output/in-its-place';
        $this->useSiteConfig([], self::beforeThePage(sprintf('if (is_file(%s)) { %s }', var_export($isNow, true), $php)));
        $this->addToPage('<p id="extra">{% cache using key "block" %}{{ entry.title }}{% endcache %}</p>');
        [$variant] = $this->visitorOfEach($this->createTest());
        $this->assertSame('Variant page', $this->extra($variant()));
        touch($isNow);
        try {
            $this->assertSame($shown, $this->extra($variant()), 'Nor is the version\'s block shown there');
            // (There's no block any more)
            $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited variant');
            $this->assertSame($shown, $this->extra($variant()));
        } finally {
            unlink($isNow);
        }
        $this->assertSame('Edited variant', $this->extra($variant()));
    }

    /** @return array<string, array{string, string}> */
    public static function others(): array
    {
        return [
            'the original, as the plugin fails' => [
                'livehand\abtestcraft\ABTestCraft::getInstance()->set("readyPages", new class extends '
                    . 'livehand\abtestcraft\services\ReadyPagesService { public function decided(...$_): void '
                    . '{ throw new Exception("Half an update"); } });',
                'Original page',
            ],
            "a page of the site's own choice" => [
                'yii\base\Event::on(craft\web\View::class, "beforeRenderPageTemplate", static function ($event) '
                    . '{ $event->variables["entry"] = craft\elements\Entry::find()->uri("pages/contact")->one(); });',
                'Contact',
            ],
        ];
    }

    /**
     * A site can have a service of its own for blocks: then they're off on tested pages, as they always were
     */
    public function testASitesOwnService(): void
    {
        $this->useSiteConfig([], self::beforeThePage(
            'Craft::$app->set("templateCaches", new class extends craft\services\TemplateCaches {});',
        ));
        $this->addToPage(self::BLOCK);
        [$variant] = $this->visitorOfEach($this->createTest());
        $this->assertNotSame($this->extra($variant()), $this->extra($variant()));
        $this->assertSame($this->extra($this->get('/pages/contact')), $this->extra($this->get('/pages/contact')));
    }

    /**
     * What a block says about how long it's right is so for the ready page it's on
     *
     * @dataProvider lives
     * @param bool $isForTwoMinutes If not, it's right until something in it changes
     * @param string $code The site's
     */
    public function testAReadyPageLivesAsLongAsItsBlocks(
        string $block,
        bool $isForTwoMinutes,
        string $code = '',
        string $template = '_extras',
    ): void {
        $this->keepReady(code: $code);
        $this->addToPage("<p id=\"extra\">$block</p>", $template);
        $this->createTest(['trafficSplit' => 100]);
        $made = $this->extra($this->makeReady());
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->assertSame($made, $this->extra($this->visit(2)));

        $this->later(90);
        $this->assertTrue(self::isReady($this->visit(3)));
        // (Five minutes, for a new page that says nothing of this)
        $this->later(40);
        $this->assertSame(!$isForTwoMinutes, self::isReady($this->visit(4)));
    }

    /** @return array<string, array{string, bool, 2?: string, 3?: string}> */
    public static function lives(): array
    {
        $withoutLimit = 'Craft::$app->getConfig()->getGeneral()->cacheDuration = 0;';
        $short = '{% cache using key "block" for 2 minutes %}' . self::MADE . '{% endcache %}';
        $long = '{% cache using key "block" %}' . self::MADE . '{% endcache %}';

        return [
            'one that says so' => [$short, true],
            '... where Craft keeps blocks for good' => [$short, true, $withoutLimit],
            '... in another one, both made for this page, which has no others' => [
                '{% cache using key ' . self::NEW_KEY . ' %}{% cache using key ' . self::NEW_KEY . ' for 2 minutes %}'
                    . 'Hello{% endcache %}{% endcache %}',
                true,
                self::PLAIN,
                self::PLAIN_PAGE,
            ],
            "one that doesn't" => [$long, false],
            '... where Craft keeps blocks for good either' => [$long, false, $withoutLimit],
        ];
    }

    /**
     * A block can be in the cache for a moment longer than it's right: Redis counts from when it got it. Who comes just
     * then gets it, as on any other page of the site. But the ready page doesn't keep it.
     *
     * @dataProvider blocksWithAnEnd
     */
    public function testABlockWhoseTimeIsUpEndsTheReadyPage(string $block): void
    {
        $this->keepReady(code: self::LASTING_BLOCKS);
        $this->createTest(['trafficSplit' => 100]);
        $page = $this->pages['contact'];
        $this->addToPage('<p id="extra">' . sprintf($block, $page->id) . '</p>');
        $page->expiryDate = new \DateTime('+3 seconds');
        $this->assertTrue(Craft::$app->getElements()->saveElement($page));
        try {
            $made = $this->extra($this->visit(100));
            $this->visit(101);
            $this->later(61);
            // (Blocks go by the real time)
            for ($i = 0; $i < 4; $i++) {
                Clock::nextSecond();
            }
            $this->assertSame($made, $this->extra($this->visit(102)), "It's still there");
            $this->assertSame($made, $this->extra($this->visit(103)));
            $this->later(5);
            $this->assertFalse(self::isReady($this->visit(1)));
        } finally {
            $page->expiryDate = null;
            Craft::$app->getElements()->saveElement($page);
        }
    }

    /** @return array<string, array{string}> With %d for the ID of an entry that expires */
    public static function blocksWithAnEnd(): array
    {
        $inner = '{%% cache using key "block" for 2 seconds %%}' . self::MADE . '{%% endcache %%}';

        return [
            'for so long' => [$inner],
            'with an entry that expires' => [
                // (Craft leaves it out of its lists from the beginning of that minute on)
                '{%% cache using key "block" %%}{{ craft.entries.id(%d).status(null).one().title }}, ' . self::MADE
                    . '{%% endcache %%}',
            ],
            'in one made for this page' => ['{%% cache using key ' . self::NEW_KEY . " %%}$inner{%% endcache %%}"],
        ];
    }

    public function testAReadyPageKnowsWhatItsBlocksAreMadeFrom(): void
    {
        $this->keepReady();
        $id = (int) $this->pages['contact']->id;
        $this->addToPage("<p id=\"extra\">{% cache using key 'block' %}{{ craft.entries.id($id).one().title }}{% endcache %}</p>");
        $this->createTest(['trafficSplit' => 100]);
        // (The block is there before the page is)
        $this->visit(50);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->changeTitle($id, 'Another contact page');
        $this->assertSame('Another contact page', $this->extra($this->visit(2)));
    }

    /**
     * A visitor of each version of a page, for as many visits as wanted
     *
     * @return array{\Closure(): array, \Closure(): array}
     */
    private function visitorOfEach(Test $test, string $path = self::PAGE): array
    {
        $visitors = [];
        foreach ([100, 0] as $share) {
            Db::update('{{%abtestcraft_variants}}', ['trafficShare' => $share], ['testId' => $test->id]);
            $cookies = $this->abtestcraftCookies($this->get($path));
            $version = $share === 100 ? Test::VARIANT_VARIANT : Test::VARIANT_CONTROL;
            $this->assertSame($this->cookieFor($test, $version), $cookies["_abtestcraft_{$test->siteId}_{$test->handle}"] ?? null);
            $visitors[] = fn(): array => $this->get($path, $cookies);
        }

        return $visitors;
    }

    /** PHP for the site's config file: a module's code, run in every request before Craft looks up the page */
    private static function beforeThePage(string $php): string
    {
        return "\\yii\\base\\Event::on(\\yii\\base\\Application::class, 'beforeRequest', static function () { $php });";
    }
}
