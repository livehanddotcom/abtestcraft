<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\queue\jobs\FindAndReplace;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\PageLife;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\ContentMigration;
use livehand\abtestcraft\tests\Support\ReadyVisits;
use yii\queue\Queue;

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
            'one more page in a number on it' => [
                function (): void {
                    $this->createTest(['trafficSplit' => 100]);
                    // (Not an element query: Craft doesn't know that this page is about entries)
                    $entries = Craft::$app->getDb()->getSchema()->getRawTableName(Table::ENTRIES);
                    $this->addToPage("<p>{{ craft.query().from('$entries').where('[[postDate]] < \'1999-01-01\'')"
                        . '.count() }} articles from last century</p>');
                },
                function (): void {
                    $page = $this->guidePage('An old article');
                    $page->postDate = new \DateTime('1998-05-04');
                    $this->assertTrue(Craft::$app->getElements()->saveElement($page));
                },
                '<p>0 articles',
                '<p>1 articles',
            ],
        ];
    }

    /** Craft adds an entry to its search index in a queue job, a while after it said that the entry changed */
    public function testAnEntryIsFoundOnceItsInTheSearchIndex(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $page = $this->guidePage('An article');
        $this->addToPage('<p id="extra">{{ craft.entries.section("guides").search("Giraffe").count() }} found</p>');
        $this->makeReady();
        $page->title = 'Giraffe';
        $this->assertTrue(Craft::$app->getElements()->saveElement($page, updateSearchIndex: false));
        array_map($this->visit(...), [1, 2]);
        $this->later(61);
        array_map($this->visit(...), [3, 4]);
        $response = $this->visit(5);
        $this->assertTrue(self::isReady($response));
        $this->assertSame('0 found', $this->extra($response));

        Craft::$app->getSearch()->indexElementAttributes($page);
        $response = $this->visit(6);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('1 found', $this->extra($response));
    }

    public function testAPublishedDraftIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 0]);
        $visit = fn(int $who): array => $this->visit($who);
        $this->titles[(int) $this->pages['original-page']->id] = 'Original page';
        $this->makeReady();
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
        $translations = CRAFT_ROOT_PATH . '/translations';

        return [
            'a template' => [fn() => $this->addToPage('New')],
            'a new template beside it' => [fn() => $this->addToPage('Not used yet', '_another')],
            "a language's first translation" => [
                function () use ($translations): void {
                    FileHelper::writeToFile("$translations/ready/site.php", "<?php return ['Home' => 'Start'];");
                },
                fn() => FileHelper::removeDirectory("$translations/ready"),
            ],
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
            // (An import that fills a new table, say. Which others that's about can't be told.)
            "a table that takes another's place" => [
                function (): void {
                    $db = Craft::$app->getDb();
                    $this->createTable('{{%opening_hours_new}}', ['id' => 'pk']);
                    $this->assertTrue(self::isReady($this->visit(1)));
                    $this->tables[] = self::TABLE;
                    // (Not in a page view, which this would be taken for)
                    $_SERVER['REQUEST_METHOD'] = 'POST';
                    $db->createCommand()->renameTable('{{%opening_hours_new}}', self::TABLE)->execute();
                },
                function (): void {
                    unset($_SERVER['REQUEST_METHOD']);
                },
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

    /**
     * A table of a plugin's or the site's own, that an import writes to, or a queue job
     *
     * @dataProvider writes
     */
    public function testAChangeInAnotherTableIsSeenAtOnce(string $sql): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->assertSame('first', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        $db = Craft::$app->getDb();
        $db->createCommand('SELECT COUNT(*) FROM ' . self::TABLE)->queryScalar();
        $db->createCommand('UPDATE {{%entries}} SET [[expiryDate]] = NULL WHERE [[id]] = 0')->execute();
        $this->assertTrue(self::isReady($this->visit(1)), 'Nothing about that table');

        $db->createCommand(sprintf($sql, self::TABLE))->execute();
        foreach ([2, 3] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('second', $this->extra($response));
        }
        $this->later(61);
        $this->visit(4);
        $this->assertTrue(self::isReady($this->visit(5)));
    }

    /** @return array<string, array{string}> */
    public static function writes(): array
    {
        return [
            'a row changed' => ["UPDATE %s SET [[hours]] = 'second'"],
            'a row added' => ["INSERT INTO %s ([[hours]]) VALUES ('second')"],
        ];
    }

    /**
     * What Craft changes about users and asset folders without telling its cache
     *
     * @dataProvider untold
     */
    public function testWhatCraftDoesntTellOfIsSeenAtOnce(string $shown, string $change, ?string $nothing = null): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("<p>$shown</p>");
        $this->makeReady();
        $db = Craft::$app->getDb();
        if ($nothing !== null) {
            $db->createCommand($nothing)->execute();
        }
        $this->assertTrue(self::isReady($this->visit(1)));
        $db->createCommand($change)->execute();
        $this->assertFalse(self::isReady($this->visit(2)));
    }

    /** @return array<string, array{0: string, 1: string, 2?: string}> */
    public static function untold(): array
    {
        return [
            "a folder's name, in its files' addresses" => [
                '{{ craft.assets.count() }}',
                "UPDATE {{%volumefolders}} SET [[name]] = 'New', [[path]] = 'New/' WHERE [[id]] = 0",
                'DELETE FROM {{%volumefolders}} WHERE [[id]] = 0',
            ],
            'which folders there are' => [
                '{{ craft.app.assets.findFolders({name: "Downloads"})|length }}',
                'DELETE FROM {{%volumefolders}} WHERE [[id]] = 0',
            ],
            "who's in a group" => [
                '{{ craft.users.groupId(1).count() }}',
                'DELETE FROM {{%usergroups_users}} WHERE [[id]] = 0',
            ],
            "who's suspended" => [
                '{{ craft.users.count() }}',
                'UPDATE {{%users}} SET [[suspended]] = [[suspended]] WHERE [[id]] = 0',
                'UPDATE {{%users}} SET [[lastLoginDate]] = NULL, [[unverifiedEmail]] = NULL WHERE [[id]] = 0',
            ],
        ];
    }

    public function testASuspendedUserIsGoneAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $name = 'suspended' . strtolower(StringHelper::randomString(6));
        $user = new User(['username' => $name, 'email' => "$name@example.com", 'active' => true]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        try {
            $this->addToPage("<p id=\"extra\">{{ craft.users.username('$name').status('active').count() }}</p>");
            $this->assertSame('1', $this->extra($this->makeReady()));
            $this->assertTrue(self::isReady($this->visit(1)));
            Craft::$app->getUsers()->suspendUser($user);
            $this->assertSame('0', $this->extra($this->visit(2)));
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    /** Craft's utility "Find and Replace" changes entries in the database, in a queue job, and doesn't say so */
    public function testWhatsFoundAndReplacedIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $text = 'Findable ' . StringHelper::randomString(8);
        $this->changeTitle((int) $this->pages['variant-page']->id, $text);
        $this->makeReady();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($text, $this->title($ready));

        // (A queue that runs what it's given at once, and tells of it as any does)
        $queue = new class extends Queue {
            protected function pushMessage($message, $ttr, $delay, $priority): string
            {
                $this->handleMessage('1', $message, $ttr, 1);

                return '1';
            }

            public function status($id): int
            {
                return self::STATUS_DONE;
            }
        };
        $queue->push(new FindAndReplace(['find' => $text, 'replace' => 'Replaced']));
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        if (Entry::find()->title($text)->status(null)->exists()) {
            $this->markTestSkipped('Craft 5.0.0 stops at an entry without fields');
        }
        $this->assertSame('Replaced', $this->title($response));
    }

    public function testWhatAMigrationChangesIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $id = (int) $this->pages['variant-page']->id;
        // (It's put back after the test)
        $this->changeTitle($id, 'Not migrated yet');
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $migrator = Craft::$app->getContentMigrator();
        try {
            $migrator->migrateUp(new ContentMigration($id, 'Migrated'));
            $this->assertSame('Migrated', $this->title($this->visit(2)));
        } finally {
            $migrator->removeMigrationHistory('ContentMigration');
        }
    }

    /**
     * An import, a draft that's published: other visitors see it once the transaction is committed, and until then
     * their pages are made from what was there before
     */
    public function testWhatChangesInATransactionIsSeenOnceItsCommitted(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->makeReady();
        $db = Craft::$app->getDb();
        foreach ([
            'Edited' => fn() => $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited'),
            'second' => fn() => $db->createCommand('UPDATE ' . self::TABLE . " SET [[hours]] = 'second'")->execute(),
        ] as $new => $change) {
            $transaction = $db->beginTransaction();
            $change();
            $this->visit(1);
            $this->later(61);
            array_map($this->visit(...), [2, 3]);
            $response = $this->visit(4);
            $this->assertTrue(self::isReady($response));
            $this->assertStringNotContainsString(">$new<", $response['body']);

            $transaction->commit();
            $response = $this->visit(5);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString(">$new<", $response['body']);
        }
    }

    /**
     * What a plugin's own page in the control panel saves can be on any page, in ways that can't be seen
     */
    public function testAPluginsSettingsSavedInTheControlPanelAreSeenAtOnce(): void
    {
        $note = 'abtestcraft.test.note';
        Craft::$app->getCache()->set($note, 'first');
        $this->keepReady([], sprintf('require_once %s;', var_export(CRAFT_TESTS_PATH . '/_support/site/hours.php', true)));
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->addToPage("<p id=\"extra\">{{ craft.app.cache.get('$note') }}</p>");
        $this->assertSame('first', $this->extra($this->makeReady()));
        [$cookies, $editor] = $this->editorSession();
        try {
            $token = $this->request('GET', '/actions/users/session-info', [], $cookies, self::BROWSER, ['Accept: application/json']);
            $trigger = Craft::$app->getConfig()->getGeneral()->cpTrigger;
            $save = fn(string $to): array => $this->post("/$trigger/actions/hours/hours/$to", [
                'CRAFT_CSRF_TOKEN' => $token['json']['csrfTokenValue'],
            ], $token['cookies'] + $cookies, ['Accept: application/json']);

            $this->assertSame('looked', $save('look')['json']['did'] ?? null);
            $this->assertTrue(self::isReady($this->visit(1)));
            $this->assertSame('saved', $save('save')['json']['did'] ?? null);
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('second', $this->extra($response));

            $this->visit(3);
            $this->later(61);
            $this->visit(4);
            $this->assertTrue(self::isReady($this->visit(5)));
            $this->assertSame(['did' => 'added', 'id' => 2], $save('add')['json']);
            $this->assertFalse(self::isReady($this->visit(6)));
        } finally {
            Craft::$app->getElements()->deleteElement($editor, true);
        }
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
        // (`{% expires in 2 minutes %}`, which Craft's first versions didn't have)
        $this->addToPage('{% do craft.app.response.setCacheHeaders(120) %}');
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
        $child->postDate = new \DateTime('@' . ($this->now() + 200));
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
        $this->createTest(['trafficSplit' => 100]);
        $path = "/$original->uri";
        $this->makeReady($path);
        $this->later(70);
        $this->assertTrue(self::isReady($this->visit(1, path: $path)));
        $this->later(75);
        $this->assertFalse(self::isReady($this->visit(2, path: $path)));

        // (Deleting an entry that isn't live yet fails in Blitz)
        $child->postDate = new \DateTime('-1 day');
        $this->assertTrue(Craft::$app->getElements()->saveElement($child));
    }

    /** An offer or an event from a table of the site's own: the page is made again at each date and time in it */
    public function testWhatBeginsInAnotherTableIsSeenOnTime(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('open');
        $begins = new \DateTime('@' . ($this->now() + 200));
        Craft::$app->getDb()->createCommand()
            ->update(self::TABLE, ['begins' => Db::prepareDateForDb($begins)], updateTimestamp: false)
            ->execute();
        $this->makeReady();
        $this->later(70);
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->later(75);
        $this->assertFalse(self::isReady($this->visit(2)));
    }

    /** Its visitor sees what was there as it was begun, and it isn't kept for others */
    public function testAPageMadeWhileAnOfferEndsIsntKept(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('open');
        $this->addToPage(self::SLOWLY . file_get_contents(end($this->templates)));
        $offerEnds = function (): void {
            $db = Craft::$app->getDb();
            $now = gmdate('Y-m-d H:i:s', $this->now());
            // (Past Craft's own command, which would tell that the table changed)
            $db->getMasterPdo()->exec($db->quoteSql('UPDATE ' . self::TABLE . " SET [[begins]] = '$now'"));
        };
        array_map($this->visit(...), [100, 101]);
        $this->later(61);
        $this->visit(102, meanwhile: $offerEnds);
        // (It can still be on a page that's begun in that very second, which is kept no longer than that)
        Clock::nextSecond();
        $this->assertFalse(self::isReady($this->visit(103)));
        $this->assertTrue(self::isReady($this->visit(104)));

        // The same for one that was due to be made again
        $this->later(301);
        $this->assertFalse(self::isReady($this->visit(105, meanwhile: $offerEnds)));
        Clock::nextSecond();
        $this->assertFalse(self::isReady($this->visit(106)), 'The next visitor has it made');
        $this->assertTrue(self::isReady($this->visit(107)));
    }

    public function testAPageMadeAsAnHourTurnsIsntKept(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::SLOWLY . self::SLOWLY);
        array_map($this->visit(...), [100, 101]);
        // (The next page takes two seconds, from a moment after this one begins)
        Clock::nextSecond();
        $this->later(1798 - $this->now() % 1800);
        $this->visit(102);
        $this->assertFalse(self::isReady($this->visit(103)));
        $this->assertTrue(self::isReady($this->visit(104)));
    }

    public function testHowLongAPageLives(): void
    {
        $this->showTable('open');
        $db = Craft::$app->getDb();
        $db->createCommand('UPDATE ' . self::TABLE . " SET [[begins]] = '2051-05-06 10:10:20'")->execute();
        $table = $db->getSchema()->getRawTableName(self::TABLE);
        $end = static fn(string $begun, ?int $duration = null): string => gmdate(
            'H:i:s',
            PageLife::end($duration, (int) strtotime("2051-05-06 $begun UTC"), ["SELECT * FROM $table"]),
        );
        $this->assertSame('10:00:00', $end('09:40:00'));
        $this->assertSame('09:41:00', $end('09:40:00', 60));
        $this->assertSame('10:10:00', $end('10:05:00'), 'Craft shows an entry from the beginning of its minute on');
        $this->assertSame('10:10:20', $end('10:10:10'));
        $this->assertSame('10:10:21', $end('10:10:20'), 'A price can be right until that second is over');
        $this->assertSame('10:11:00', $end('10:10:21'), 'And a discount until the minute is');
        $this->assertSame('10:30:00', $end('10:11:00'));

        // (Any page can list it, whatever it was read from)
        $entry = $this->guidePage('Not live yet');
        $entry->postDate = new \DateTime('2051-05-06 10:12:20 UTC');
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry));
        $this->assertSame('10:12:00', $end('10:11:30'));
        $this->assertSame('10:12:20', $end('10:12:10'));
        $this->assertSame('10:30:00', $end('10:12:20'));
        // (Deleting an entry that isn't live yet fails in Blitz)
        $entry->postDate = new \DateTime('-1 day');
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry));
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
