<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Tested pages kept ready (ReadyPagesService): whatever changes on a page, the next visitor sees it
 */
final class ReadyPagesChangesIntegrationTest extends Unit
{
    use ReadyVisits;

    /** @dataProvider edits */
    public function testAnEditIsSeenAtOnce(\Closure $prepare, \Closure $edit, string $before, string $after): void
    {
        $this->keepReady();
        $path = $prepare->call($this) ?? self::PAGE;
        $this->assertStringContainsString($before, $this->makeReady($path)['body']);
        $this->assertTrue(self::isReady($this->visit(1, path: $path)));

        $edit->call($this);
        foreach ([2, 3] as $who) {
            $response = $this->visit($who, path: $path);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString($after, $response['body']);
            $this->assertStringNotContainsString($before, $response['body']);
        }
        // Soon it's ready again
        $this->later(61);
        $this->visit(4, path: $path);
        $ready = $this->visit(5, path: $path);
        $this->assertTrue(self::isReady($ready));
        $this->assertStringContainsString($after, $ready['body']);
    }

    /** @return array<string, array{\Closure, \Closure, string, string}> */
    public static function edits(): array
    {
        $title = static fn(string $title) => "<h1 id=\"page-title\">$title</h1>";

        return [
            'the variant, another entry' => [
                function (): void {
                    $this->createTest(['trafficSplit' => 100]);
                },
                function (): void {
                    $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited');
                },
                $title('Variant page'),
                $title('Edited'),
            ],
            'the variant, a draft of the page' => [
                function (): void {
                    $this->pages['draft'] = $this->variantDraft('Our variant');
                    $this->createTest(['trafficSplit' => 100, 'variantDraftId' => (int) $this->pages['draft']->draftId]);
                },
                function (): void {
                    $this->pages['draft']->title = 'Edited';
                    $this->assertTrue(Craft::$app->getElements()->saveElement($this->pages['draft']));
                },
                $title('Our variant'),
                $title('Edited'),
            ],
            'a page listed on it' => [
                function (): string {
                    $original = $this->guidePage('Original guide');
                    $this->pages['original-page'] = $original;
                    $this->pages['variant-page'] = $this->guidePage('Variant guide');
                    $this->pages['child'] = $this->guidePage('First child', $original);
                    $this->createTest(['trafficSplit' => 100]);

                    return "/$original->uri";
                },
                function (): void {
                    $this->pages['child']->title = 'Edited child';
                    $this->assertTrue(Craft::$app->getElements()->saveElement($this->pages['child']));
                },
                '<p id="page-children">First child</p>',
                '<p id="page-children">Edited child</p>',
            ],
            'one more page in a list on it' => [
                function (): string {
                    $original = $this->guidePage('Original guide');
                    $this->pages['original-page'] = $original;
                    $this->pages['variant-page'] = $this->guidePage('Variant guide');
                    $this->guidePage('First child', $original);
                    $this->createTest(['trafficSplit' => 100]);

                    return "/$original->uri";
                },
                function (): void {
                    $this->guidePage('Second child', $this->pages['original-page']);
                },
                '<p id="page-children">First child</p>',
                '<p id="page-children">First child, Second child</p>',
            ],
        ];
    }

    public function testAPublishedDraftIsSeenAtOnce(): void
    {
        $this->keepReady();
        $test = $this->createTest();
        $cookies = $this->abtestcraftCookies($this->visit(90));
        unset($cookies['_abtestcraft_vid']);
        $toOriginal = [array_key_first($cookies) => $this->cookieFor($test, Test::VARIANT_CONTROL)];
        $visit = fn(int $who): array => $this->visit($who, $toOriginal);
        $this->titles[(int) $this->pages['original-page']->id] = 'Original page';
        array_map($visit, [100, 101]);
        $this->later(61);
        $visit(102);
        $ready = $visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame('Original page', $this->title($ready));

        $draft = $this->variantDraft('Published');
        $this->assertTrue(self::isReady($visit(1)), 'A draft nobody sees changes nothing');
        Craft::$app->getDrafts()->applyDraft($draft);
        $response = $visit(1);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('Published', $this->title($response));
    }

    /**
     * What a page was made from can change before it's stored: someone saves while it's being made
     */
    public function testAnEditWhileThePageIsBeingMadeIsntMissed(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::SLOWLY);
        array_map($this->visit(...), [100, 101]);
        $this->later(61);
        $variant = (int) $this->pages['variant-page']->id;
        $response = $this->visit(102, meanwhile: fn() => $this->changeTitle($variant, 'Edited'));
        $this->assertSame('Variant page', $this->title($response), 'Its title was already made');

        foreach ([1, 2, 3] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('Edited', $this->title($response));
            $this->later(31);
        }
        $this->assertTrue(self::isReady($this->visit(4)));
    }

    /** @dataProvider changes */
    public function testAChangeToTheSiteIsSeenAtOnce(\Closure $change, ?\Closure $undo = null): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p>{{ craft.app.projectConfig.get("system.name") }}</p>');
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
        try {
            $change->call($this);
            $this->assertFalse(self::isReady($this->visit(2)));
            $this->visit(3);
            $this->later(61);
            $this->visit(4);
            $this->assertTrue(self::isReady($this->visit(5)));
        } finally {
            $undo?->call($this);
        }
    }

    /** @return array<string, array{0: \Closure, 1?: \Closure}> */
    public static function changes(): array
    {
        $rename = static function (string $name): void {
            Craft::$app->getProjectConfig()->set('system.name', $name);
            Craft::$app->getProjectConfig()->saveModifiedConfigData();
        };

        return [
            'a template' => [fn() => $this->addToPage('New')],
            'a new template beside it' => [fn() => $this->addToPage('Not used yet', '_another')],
            "one of Craft's settings" => [
                function () use ($rename): void {
                    $this->pages['name'] = Craft::$app->getProjectConfig()->get('system.name');
                    $rename('Another name');
                },
                fn() => $rename($this->pages['name']),
            ],
            "one of the plugin's settings" => [fn() => $this->keepAgain(['cookieDuration' => 45])],
            "one of Craft's config settings" => [
                fn() => $this->keepAgain([], 'Craft::$app->getConfig()->getGeneral()->defaultWeekStartDay = 3;'),
            ],
            'everything, with Clear Caches' => [fn() => Craft::$app->getElements()->invalidateAllCaches()],
            'an emptied cache' => [
                function (): void {
                    Craft::$app->getCache()->flush();
                    // (When things last changed can be told from the next page on. And a form plugin queues a job.)
                    $this->visit(6);
                    $this->visit(7);
                },
            ],
        ];
    }

    /** @dataProvider ends */
    public function testATestThatEndsIsOverAtOnce(\Closure $end, string $title): void
    {
        $this->keepReady();
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
        $visitors = $this->visitorCount($test);

        $end($test);
        foreach ([2, 3] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame($title, $this->title($response));
            $this->assertStringNotContainsString('ABTestCraftConfig =', $response['body']);
        }
        $this->assertSame($visitors, $this->visitorCount($test));
    }

    /** @return array<string, array{\Closure, string}> */
    public static function ends(): array
    {
        return [
            'paused' => [fn(Test $test) => ABTestCraft::getInstance()->tests->pauseTest($test), 'Original page'],
            'ended' => [fn(Test $test) => ABTestCraft::getInstance()->tests->completeTest($test), 'Original page'],
            'deleted' => [fn(Test $test) => ABTestCraft::getInstance()->tests->deleteTest($test), 'Original page'],
            'its winner shown' => [
                function (Test $test): void {
                    $record = TestRecord::findOne($test->id);
                    $record->status = Test::STATUS_COMPLETED;
                    $record->winnerVariant = Test::VARIANT_VARIANT;
                    $record->serveWinner = true;
                    $record->endedAt = Db::prepareDateForDb(new \DateTime());
                    $record->save(false);
                },
                'Variant page',
            ],
        ];
    }

    // ========================================
    // What changes by itself
    // ========================================

    public function testThePageIsMadeAgainAfterFiveMinutesThenEveryHalfHour(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->later(290);
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->later(20);
        $this->assertFalse(self::isReady($this->visit(2)), 'One visitor has it made again');
        $this->assertTrue(self::isReady($this->visit(3)));

        // (That was eleven minutes after a half hour)
        $this->later(1000);
        $this->assertTrue(self::isReady($this->visit(4)), 'The same as before: kept longer');
        $this->later(200);
        $this->assertFalse(self::isReady($this->visit(5)));
        $this->assertTrue(self::isReady($this->visit(6)));
    }

    public function testAPageSaysHowLongItsRight(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('{% expires in 2 minutes %}');
        $made = $this->makeReady();
        $this->assertPrivate($made);
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->later(121);
        $this->assertFalse(self::isReady($this->visit(2)));
    }

    /**
     * An entry that goes live or expires can belong in a list on any page
     */
    public function testAnEntryThatGoesLiveIsSeenOnTime(): void
    {
        $this->keepReady();
        $original = $this->guidePage('Original guide');
        $this->pages['original-page'] = $original;
        $this->pages['variant-page'] = $this->guidePage('Variant guide');
        $this->guidePage('First child', $original);
        $child = $this->guidePage('Second child', $original);
        $child->postDate = new \DateTime('@' . (time() + (int) file_get_contents($this->clock()) + 150));
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
        $this->createTest(['trafficSplit' => 100]);
        $path = "/$original->uri";
        $this->makeReady($path);
        $this->later(70);
        $this->assertTrue(self::isReady($this->visit(1, path: $path)));
        $this->later(25);
        $this->assertFalse(self::isReady($this->visit(2, path: $path)));

        // (Deleting an entry that isn't live yet fails in Blitz)
        $child->postDate = new \DateTime('-1 day');
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
    }

    /**
     * Something a page shows that Craft doesn't know of: nobody is told when it changes. One in a hundred visitors has
     * the page made for them, and once it's another the stored one goes.
     */
    public function testAChangeNobodyIsToldOfIsFound(): void
    {
        $note = 'abtestcraft.test.note';
        Craft::$app->getCache()->set($note, 'first');
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("<p id=\"extra\">{{ craft.app.cache.get('$note') }}</p>");
        $this->assertSame('first', $this->extra($this->makeReady()));
        Craft::$app->getCache()->set($note, 'second');
        $this->assertSame('first', $this->extra($this->visit(1)), 'Still the stored one');

        $this->checkEveryone();
        $this->assertSame('second', $this->extra($this->visit(2)));
        $this->checkEveryone(false);
        foreach ([3, 4] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('second', $this->extra($response));
        }
    }

    /**
     * With other settings, at the same time as before
     *
     * @param array<string, mixed> $settings
     */
    private function keepAgain(array $settings, string $code = ''): void
    {
        $later = file_get_contents($this->clock());
        $this->keepReady($settings, $code);
        file_put_contents($this->clock(), $later);
    }
}
