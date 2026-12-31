<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Address;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\NestedElementManager;
use craft\elements\Tag;
use craft\elements\User;
use craft\events\InvalidateElementCachesEvent;
use craft\events\ModelEvent;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\queue\jobs\FindAndReplace;
use craft\services\Elements;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\ChangedElement;
use livehand\abtestcraft\readypages\CollectedTags;
use livehand\abtestcraft\readypages\OtherTables;
use livehand\abtestcraft\readypages\PageLife;
use livehand\abtestcraft\readypages\ReadStatement;
use livehand\abtestcraft\readypages\Sender;
use livehand\abtestcraft\readypages\StartUp;
use livehand\abtestcraft\readypages\WatchedCommand;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\Clock;
use livehand\abtestcraft\tests\Support\ContentMigration;
use livehand\abtestcraft\tests\Support\ReadyVisits;
use yii\base\Action;
use yii\base\ActionEvent;
use yii\base\Controller;
use yii\base\Event;
use yii\base\Module;
use yii\caching\TagDependency;
use yii\db\Connection;
use yii\db\Exception as DbException;
use yii\queue\Queue;

/**
 * Tested pages kept ready (ReadyPagesService): whatever changes on a page, the next visitor sees it
 */
final class ReadyPagesChangesIntegrationTest extends Unit
{
    use ReadyVisits;

    /** The site's code for keepReady(): while the cache says so, another request has the lock */
    private const BUSY_LOCK = <<<'PHP'
        if (Craft::$app->getCache()->get('abtestcraft.test.busy')) {
            Craft::$app->set('mutex', new class extends \yii\mutex\Mutex {
                protected function acquireLock($name, $timeout = 0) { return false; }
                protected function releaseLock($name) { return false; }
            });
        }
        PHP;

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

    /** The plugin looks up what's above a page below a tested one: no reason to make it again with every edit */
    public function testAPageBelowStaysReadyWhileSomethingElseIsWritten(): void
    {
        $this->keepReady(code: self::PLAIN);
        $this->pages['original-page'] = $this->guidePage('Original guide');
        $this->pages['variant-page'] = $this->guidePage('Variant guide');
        $elsewhere = $this->guidePage('Elsewhere');
        $child = $this->guidePage('Child guide', $this->pages['original-page']);
        $path = '/' . $this->guidePage('Grandchild guide', $child)->uri;
        $test = $this->createTest(['trafficSplit' => 100]);
        $this->assertTrue(ABTestCraft::getInstance()->cascade->doRebuildDescendants($test));
        $above = '{{ entry.parent.title }}, {{ entry.parent.parent.title }}';
        $this->addToPage("<p id=\"extra\">$above</p>", self::PLAIN_PAGE);
        $article = $this->article();
        $draft = Craft::$app->getDrafts()->createDraft($article, 1, provisional: true);
        $this->assertSame('Child guide, Variant guide', $this->extra($this->makeReady($path)));

        foreach ([$draft, $article] as $written) {
            $written->title .= ' changed';
            $this->assertTrue(Craft::$app->getElements()->saveElement($written));
            $this->assertTrue(self::isReady($this->visit(1, path: $path)));
        }
        $this->changeTitle((int) $child->id, 'Another title');
        $this->assertSame('Another title, Variant guide', $this->extra($this->visit(2, path: $path)));
        $this->assertTrue(Craft::$app->getStructures()->append($child->structureId, $child, $elsewhere));
        $this->assertSame('Another title, Elsewhere', $this->extra($this->visit(3, path: $path)));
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
     * Someone is saving something somewhere all day on many sites: a page that has nothing to do with it stays ready
     *
     * @dataProvider variants
     */
    public function testAnotherPagesChangeLeavesItReady(bool $isDraft): void
    {
        $this->keepReady([], self::PLAIN);
        $this->addToPage('<h1 id="page-title">{{ entry.title }}</h1>', self::PLAIN_PAGE);
        $draft = $isDraft ? (int) $this->variantDraft('Our variant')->draftId : null;
        $this->createTest(['trafficSplit' => 100] + ($isDraft ? ['variantDraftId' => $draft] : []));
        $article = (int) $this->guidePage('An article')->id;
        $this->makeReady();
        $ready = $this->visit(1);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($isDraft ? 'Our variant' : 'Variant page', $this->title($ready));

        // (The entries in a text are saved in an event, once the entry they're in is: CKEditor)
        $config = ['attribute' => 'inText', 'valueSetter' => false];
        $inText = new NestedElementManager(Entry::class, static fn() => Entry::find()->id(false), $config);
        $save = static fn(ModelEvent $event) => $inText->maintainNestedElements($event->sender, $event->isNew);
        Event::on(Entry::class, Element::EVENT_AFTER_PROPAGATE, $save);
        try {
            $this->changeTitle($article, 'Edited');
            $edited = Entry::find()->id($article)->one();
            Craft::$app->getRevisions()->createRevision($edited, force: true);
            $this->assertTrue(self::isReady($this->visit(2)), 'An article was edited');
            Craft::$app->getDrafts()->createDraft($edited, null, 'Someone is writing');
            $this->assertTrue(self::isReady($this->visit(3)), 'A draft was saved');
        } finally {
            Event::off(Entry::class, Element::EVENT_AFTER_PROPAGATE, $save);
        }

        // (As the form in the control panel does it. An old revision goes later on.)
        $form = Craft::$app->getDrafts()->createDraft($edited, provisional: true);
        $form->title = 'Edited in the form';
        $this->assertTrue(Craft::$app->getElements()->saveElement($form));
        Craft::$app->getDrafts()->applyDraft($form);
        $revision = Entry::find()->revisionOf($article)->status(null)->one();
        Craft::$app->getElements()->deleteElement($revision, true);
        $this->assertTrue(self::isReady($this->visit(4)), 'An article was saved in its form');
    }

    /**
     * The plugin puts right what Craft leaves out of a variant's draft, some of it with statements of its own
     *
     * @dataProvider variants
     */
    public function testWhatThePluginChangesInADraftIsSeenAtOnce(bool $isDraft): void
    {
        $this->keepReady([], self::PLAIN);
        $this->addToPage('<h1 id="page-title">{{ entry.title }}</h1>', self::PLAIN_PAGE);
        $draft = $isDraft ? (int) $this->variantDraft('Our variant')->draftId : null;
        $this->createTest(['trafficSplit' => 100] + ($isDraft ? ['variantDraftId' => $draft] : []));
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
        // (This test's code counts as the plugin's)
        Db::update(Table::ELEMENTS_OWNERS, ['sortOrder' => 1], ['ownerId' => 0], updateTimestamp: false);
        $this->assertSame(!$isDraft, self::isReady($this->visit(2)));
    }

    /** @return array<string, array{bool}> */
    public static function variants(): array
    {
        return ['the variant, another entry' => [false], 'the variant, a draft of the page' => [true]];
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
            // (The images it has made: their addresses are on the pages)
            "a plugin's command that clears a cache" => [
                function (): void {
                    $clear = static fn(string $name) => new Action($name, new Controller('clear-caches', new Module('images')));
                    Event::trigger(Controller::class, Controller::EVENT_AFTER_ACTION, new ActionEvent($clear('all')));
                },
            ],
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
     * In a folder that no template on the page comes from
     *
     * @dataProvider newTemplates
     */
    public function testANewTemplateIsUsedAtOnce(string $template, ?string $asked = null): void
    {
        $template = strtr($template, ['<site>' => Craft::$app->getSites()->getPrimarySite()->handle]);
        $folder = CRAFT_ROOT_PATH . '/templates/' . strtok($template, '/');
        $this->assertDirectoryDoesNotExist($folder);
        try {
            FileHelper::writeToFile(CRAFT_ROOT_PATH . '/templates/' . dirname($template) . '/another.twig', 'Not used');
            $this->keepReady();
            $this->createTest(['trafficSplit' => 100]);
            $this->addToPage('{% include "' . ($asked ?? $template) . '" ignore missing %}');
            $this->makeReady();
            $this->assertTrue(self::isReady($this->visit(1)));

            $this->addToPage('<p id="extra">Closed today</p>', $template);
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('Closed today', $this->extra($response));
        } finally {
            FileHelper::removeDirectory($folder);
        }
    }

    /** @return array<string, string[]> */
    public static function newTemplates(): array
    {
        return [
            'the first of its name' => ['notices/today'],
            'the same, below a folder with brackets in its name' => ['notices [2027]/spring/today'],
            "one of the site's own" => ['<site>/_extras', 'notices/today'],
        ];
    }

    /**
     * One that isn't code, and that the page doesn't link to
     *
     * @dataProvider files
     * @param string $name In the web root
     * @param string $before What it begins with
     * @param string $after What's in it later (shorter: a file's time is in whole seconds)
     * @param string $code The site's, which reads it
     */
    public function testWhatAPageTakesFromAFileIsSeenAtOnce(
        string $name,
        string $before,
        string $after,
        string $code,
        string $twig = '{{ craft.app.params.read }}',
    ): void {
        $file = CRAFT_ROOT_PATH . "/web/$name";
        $this->assertDirectoryDoesNotExist(dirname($file));
        try {
            FileHelper::writeToFile($file, "$before for now");
            $this->keepReady(code: $code);
            $this->createTest(['trafficSplit' => 100]);
            $this->addToPage("<p id=\"extra\">$twig</p>");
            $this->makeReady();
            $response = $this->visit(1);
            $this->assertTrue(self::isReady($response));
            $this->assertStringContainsString($before, $this->extra($response));

            FileHelper::writeToFile($file, $after);
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertStringContainsString($after, $this->extra($response));
        } finally {
            FileHelper::removeDirectory(dirname($file));
        }
    }

    /** @return array<string, string[]> */
    public static function files(): array
    {
        return [
            'a picture that is put into the page' => [
                'icons/clock.svg',
                '<svg><title>Open</title></svg>',
                '<svg><title>Closed</title></svg>',
                '',
                "{{ svg('@webroot/icons/clock.svg') }}",
            ],
            '... as part of its address' => [
                'icons/clock.webp',
                'open',
                'closed',
                '',
                "{{ dataUrl('@webroot/icons/clock.webp', 'image/webp')|split(',')|last|base64_decode }}",
            ],
            "a font from the site's own folder" => [
                'type/brand.woff2',
                'light',
                'bold',
                "Craft::\$app->params['read'] = file_get_contents(__DIR__ . '/../web/type/brand.woff2');",
            ],
            'one that a module reads' => [
                'prices/today.txt',
                'Yoga 20',
                'Yoga 25',
                "Craft::\$app->params['read'] = file_get_contents(dirname(__DIR__) . '/web/prices/today.txt');",
            ],
            // (Their names on the page are new ones, then. A plugin knows where the list is.)
            "the list of the site's built files" => [
                'built/.vite/manifest.json',
                'app.1a2b.css',
                'app.3c4d.css',
                "Craft::\$app->params['read'] = file_get_contents("
                    . "implode('/', [dirname(__DIR__), 'web', 'built', '.vite', 'manifest' . '.json']));",
                '<link rel="stylesheet" href="https://static.example.com/built/{{ craft.app.params.read }}">',
            ],
        ];
    }

    /** There they're in a folder of their own for each version of the site, and often nothing else is new */
    public function testNewBuiltFilesOnCraftCloudAreUsedAtOnce(): void
    {
        $file = CRAFT_TESTS_PATH . '/_output/version';
        file_put_contents($file, '1');
        $address = "'https://cdn.example.com/builds/' . file_get_contents('$file')";
        $this->keepReady(code: "Craft::setAlias('@artifactBaseUrl', $address);");
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ alias("@artifactBaseUrl/app.css") }}</p>');
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        file_put_contents($file, '2');
        $response = $this->visit(2);
        unlink($file);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('https://cdn.example.com/builds/2/app.css', $this->extra($response));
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
     * ... however the statement that reads it names it
     *
     * @dataProvider namings
     */
    public function testATableIsFoundInAStatementOfTheSitesOwn(string $sql): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $sql = sprintf($sql, self::TABLE, $this->ownSchema());
        $this->addToPage("<p id=\"extra\">{{ craft.app.db.createCommand('$sql').queryScalar() }}</p>");
        $this->assertSame('first', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        Craft::$app->getDb()->createCommand('UPDATE ' . self::TABLE . " SET [[hours]] = 'second'")->execute();
        $this->assertSame('second', $this->extra($this->visit(2)));
    }

    /** @return array<string, array{string}> */
    public static function namings(): array
    {
        return [
            'joined to one without a short name' => ['SELECT [[hours]] FROM {{%%sites}} JOIN %s ON 1 = 1'],
            'joined in parentheses' => ['SELECT [[hours]] FROM ({{%%sites}} CROSS JOIN %s)'],
            'in a list' => ['SELECT [[hours]] FROM {{%%sites}}, %s'],
            'after a remark' => ['SELECT [[hours]] FROM /* our own */ %s'],
            "with the schema or database it's in" => ['SELECT [[hours]] FROM %2$s.%1$s'],
        ];
    }

    /** Where Craft's tables are: a schema on Postgres, a database on MySQL */
    private function ownSchema(): string
    {
        $db = Craft::$app->getDb();

        return $db->getIsPgsql() ? $db->getSchema()->defaultSchema : $db->createCommand('SELECT DATABASE()')->queryScalar();
    }

    /**
     * A site can show what another application keeps next to Craft, in tables that can be called like Craft's: in a
     * schema of its own, or a database on MySQL
     *
     * @dataProvider otherApplicationsTables
     */
    public function testAnotherApplicationsTableIsntTakenForOneOfCrafts(string $table): void
    {
        $db = Craft::$app->getDb();
        $place = ($db->getIsPgsql() ? 'SCHEMA' : 'DATABASE') . ' abtestcraft_shop';
        try {
            $db->createCommand("CREATE $place")->execute();
        } catch (DbException) {
            $this->markTestSkipped("Mayn't create another one");
        }
        try {
            $this->showAnothersTable("abtestcraft_shop.$table");
        } finally {
            $db->createCommand("DROP $place")->execute();
        }
    }

    /** @return array<string, array{string}> */
    public static function otherApplicationsTables(): array
    {
        return [
            'with a name of its own' => ['notices'],
            'with a name of Craft\'s' => ['users'],
        ];
    }

    /**
     * ... or among Craft's own, without the site's prefix
     *
     * @group needs-table-prefix
     */
    public function testATableWithoutTheSitesPrefixIsntTakenForOneOfCrafts(): void
    {
        if ((string) Craft::$app->getDb()->tablePrefix === '') {
            $this->markTestSkipped('Craft\'s tables have the same names here');
        }
        $this->showAnothersTable('announcements');
    }

    /** A page shows what's in this table, and that changes */
    private function showAnothersTable(string $table): void
    {
        $send = static fn(string $sql) => Craft::$app->getDb()->createCommand($sql)->execute();
        // (Fails if there is one)
        $send("CREATE TABLE $table (id integer NOT NULL PRIMARY KEY, hours varchar(20))");
        try {
            $send("INSERT INTO $table VALUES (1, 'first')");
            $this->keepReady();
            $this->createTest(['trafficSplit' => 100]);
            $this->addToPage("<p id=\"extra\">{{ craft.query().select('hours').from('$table').scalar() }}</p>");
            $this->assertSame('first', $this->extra($this->makeReady()));
            $this->assertTrue(self::isReady($this->visit(1)));

            $send("UPDATE $table SET hours = 'second'");
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertSame('second', $this->extra($response));
        } finally {
            $send("DROP TABLE $table");
        }
    }

    public function testATablesNameSaysWhoseItIs(): void
    {
        $db = Craft::$app->getDb();
        $before = $db->tablePrefix;
        $names = [
            '' => ['users' => 'users', 'Craft_Users' => 'craft_users', 'public.users' => '.public.users'],
            'craft_' => ['users' => '.users', 'craft_Users' => 'users', 'CRAFT_USERS' => 'users', 'public.craft_users' => '.public.craft_users'],
        ];
        try {
            foreach ($names as $prefix => $expected) {
                $db->tablePrefix = $prefix;
                $this->assertSame(array_values($expected), array_map(OtherTables::nameOf(...), array_keys($expected)));
            }
        } finally {
            $db->tablePrefix = $before;
        }
    }

    /** Craft's cache tags of a list say nothing about what the site's own template joins to it */
    public function testWhatsJoinedToAnElementQueryIsSeenAtOnce(): void
    {
        $response = $this->visitOnceVenueChanged("craft.entries().section('pages').slug('contact')"
            . ".leftJoin({venue: '%s'}, '[[venue.elementId]] = %d').andWhere({'venue.title': 'first'})", '1');
        $this->assertFalse(self::isReady($response));
        $this->assertSame('0', $this->extra($response));
    }

    /** ... and one that nothing is joined to isn't made again for any change */
    public function testAListIsReadyWhateverIsntInIt(): void
    {
        $response = $this->visitOnceVenueChanged("craft.entries().section('pages').slug('contact')", '1');
        $this->assertTrue(self::isReady($response));
    }

    /** @param string $entries With %s for Craft's table of titles, and %d for the ID of an entry that gets another one */
    private function visitOnceVenueChanged(string $entries, string $count): array
    {
        $this->keepReady([], self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        $venue = (int) $this->guidePage('first')->id;
        $sites = Craft::$app->getDb()->getSchema()->getRawTableName(Table::ELEMENTS_SITES);
        $entries = sprintf($entries, $sites, $venue);
        $this->addToPage("<p id=\"extra\">{{ $entries.all()|length }}</p>", self::PLAIN_PAGE);
        $this->assertSame($count, $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->changeTitle($venue, 'second');

        return $this->visit(2);
    }

    /**
     * What a list goes by can be something about an entry that isn't in it. When that changes, Craft doesn't tell of
     * anything the list could find.
     *
     * @dataProvider listsByOthers
     * @param string $entries With %d for the other entry's ID
     */
    public function testAListThatGoesByAnotherEntryIsSeenAtOnce(string $entries): void
    {
        $fieldId = (int) (new Query())->from(Table::FIELDS)->min('[[id]]');
        $this->keepReady([], self::PLAIN . sprintf('Craft::$app->onInit(static function () {'
            . ' $field = new \craft\fields\Entries(["id" => %d, "handle" => "topics"]); $params = [];'
            . ' Craft::$app->params["hasTopic"] = $field::queryCondition([$field], ":notempty:", $params); });', $fieldId));
        $this->createTest(['trafficSplit' => 100]);
        // (Not one with a place in a structure: when that's saved, Craft tells every page with an entry on it)
        $topic = $this->article();
        $link = ['fieldId' => $fieldId, 'sourceId' => $this->pages['contact']->id, 'targetId' => $topic->id];
        Craft::$app->getDb()->createCommand()->insert(Table::RELATIONS, $link + ['sortOrder' => 1])->execute();
        $this->addToPage('<p id="extra">{{ ' . sprintf($entries, $topic->id) . '.count() }}</p>', self::PLAIN_PAGE);
        $this->assertSame('1', $this->extra($this->makeReady()));
        Craft::$app->getDrafts()->createDraft($topic, null, 'Someone is writing');
        $this->assertTrue(self::isReady($this->visit(1)));

        foreach (['0' => false, '1' => true] as $count => $isEnabled) {
            // (As "Set status" does it in a list in the control panel)
            $topic->enabled = $isEnabled;
            $this->assertTrue(Craft::$app->getElements()->saveElement($topic));
            $this->assertSame((string) $count, $this->extra($this->visit(2)));
            $this->later(61);
            array_map($this->visit(...), [3, 4]);
            $this->assertTrue(self::isReady($this->visit(1)));
        }
    }

    /** @return array<string, array{string}> */
    public static function listsByOthers(): array
    {
        $contact = "craft.entries().section('pages').slug('contact')";

        return [
            'one of its topics is there' => ["$contact.andWhere(craft.app.params.hasTopic)"],
            'another list finds something' => ["$contact.andWhere(['exists', craft.entries().id(%d)])"],
        ];
    }

    /** ... or something in one that is: when a block changes, Craft tells of what it's in by its ID only */
    public function testAListThatGoesByItsBlocksIsSeenAtOnce(): void
    {
        $this->keepReady([], self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        $article = $this->article();
        $count = "craft.entries().section('articles').blocks(':notempty:').slug('$article->slug').count()";
        $this->addToPage("<p id=\"extra\">{{ $count }}</p>", self::PLAIN_PAGE);
        $this->assertSame('0', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));
        $block = $this->addBlockTo($article);
        $this->assertSame('1', $this->extra($this->visit(2)));
        $this->later(61);
        array_map($this->visit(...), [3, 4]);
        $this->assertTrue(self::isReady($this->visit(1)));
        Craft::$app->getElements()->deleteElement($block);
        $this->assertSame('0', $this->extra($this->visit(2)));
    }

    /**
     * A site can read Craft's tables by the names they have, as Craft does, but for something else: who has written
     * anything. An article that's written changes that, not the user.
     *
     * @dataProvider listsOfAuthors
     * @param string $code Of a module that takes part in Craft's own queries
     */
    public function testAListOfThoseWhoHaveWrittenIsSeenAtOnce(string $condition, string $code = ''): void
    {
        $this->keepReady([], self::PLAIN . $code);
        $this->createTest(['trafficSplit' => 100]);
        $name = 'author' . strtolower(StringHelper::randomString(6));
        // (Some versions of Craft ask whether they may write articles)
        $author = new User(['username' => $name, 'email' => "$name@example.com", 'active' => true, 'admin' => true]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($author, false));
        try {
            // (An article's revisions have authors, too)
            $list = "craft.users().username('$name')$condition";
            $this->addToPage("<p id=\"extra\">{{ $list.exists() ? $list.ids()|unique|length : 0 }}</p>", self::PLAIN_PAGE);
            $this->assertSame('0', $this->extra($this->makeReady()));
            $this->assertTrue(self::isReady($this->visit(1)));
            $this->article($author);
            $this->assertSame('1', $this->extra($this->visit(2)));
        } finally {
            Craft::$app->getElements()->deleteElement($author, true);
        }
    }

    /** @return array<string, array{0: string, 1?: string}> */
    public static function listsOfAuthors(): array
    {
        $module = static fn(string $do): string => 'yii\base\Event::on(craft\elements\db\UserQuery::class,'
            . " 'beforePrepare', static function(\$event) { \$query = \$event->sender; if (\$query->username) { $do } });";
        // (With Craft's name for it, not the table's own: that would be enough by itself)
        $join = "\$query->subQuery->innerJoin(['entries_authors' => craft\\db\\Table::ENTRIES_AUTHORS],"
            . " '[[entries_authors.authorId]] = [[elements.id]]');";

        return [
            'with a condition' => [
                ".andWhere(['exists', craft.query().from({entries_authors: '{{%entries_authors}}'})"
                    . ".where('[[entries_authors.authorId]] = [[elements.id]]')])",
            ],
            'by their IDs' => [
                ".andWhere({'elements.id': craft.query().select('entries_authors.authorId')"
                    . ".from({entries_authors: '{{%entries_authors}}'})})",
            ],
            'joined by a module' => ['', $module($join)],
        ];
    }

    /**
     * What Craft reads by itself for the options its lists have isn't taken for something like that: a page would be
     * made again after whatever someone types anywhere.
     */
    public function testWhatCraftsOwnListsReadIsAboutWhatsInThem(): void
    {
        $page = $this->guidePage('Above');
        $below = $this->guidePage('Below', $page);
        $article = $this->article();
        $block = $this->addBlockTo($article);
        // (A new site has no folder for its files yet)
        Db::insert(Table::VOLUMEFOLDERS, ['name' => 'Pictures', 'path' => '']);
        $folderId = (int) Craft::$app->getDb()->getLastInsertID(Table::VOLUMEFOLDERS);
        $entries = static fn(): EntryQuery => Entry::find()->section(['articles', 'guides']);
        $lists = [
            'a section' => $entries(),
            'a type, newest first' => Entry::find()->typeId($article->typeId)->orderBy('postDate desc')->limit(3),
            'an author' => $entries()->authorId([1, 2]),
            'not an author' => $entries()->authorId(['not', 1]),
            'a group' => $entries()->authorGroupId(1),
            'who wrote it' => User::find()->status(null)->authorOf($article),
            'by its place' => $entries()->section('guides')->level(2)->hasDescendants(false),
            'below another' => $entries()->section('guides')->descendantOf($page),
            'above another' => $entries()->section('guides')->ancestorOf($below),
            'next to another' => $entries()->section('guides')->siblingOf($below),
            'by its address' => Entry::find()->uri($below->uri),
            'an ID' => Entry::find()->id([$article->id, $page->id])->fixedOrder(),
            'on any site' => $entries()->site('*')->unique(),
            'on any site, by an author' => $entries()->site('*')->unique()->authorId(1),
            'drafts' => $entries()->drafts(),
            'drafts and others' => $entries()->drafts(null)->provisionalDrafts(false),
            'revisions' => $entries()->revisions(),
            'deleted' => $entries()->trashed(),
            'blocks' => Entry::find()->ownerId($article->id),
            'blocks in a field' => Entry::find()->field('blocks'),
            'blocks of the original' => Entry::find()->primaryOwnerId($article->id)->status(null),
            'one block' => Entry::find()->id($block->id),
            'linked to' => $entries()->relatedTo($page),
            'linked from' => $entries()->relatedTo(['sourceElement' => $page]),
            'someone' => User::find()->id(1),
            'in a group' => User::find()->groupId([1, 2]),
            'who may' => User::find()->can(1),
            'files' => Asset::find()->kind('image'),
            'files in a folder' => Asset::find()->folderId($folderId)->includeSubfolders(),
            'files with a text' => Asset::find()->hasAlt(),
            'categories' => Category::find()->level(1),
            'tags' => Tag::find(),
            'globals' => GlobalSet::find()->handle('site'),
            'addresses' => Address::find()->ownerId(1),
        ];
        $elements = [Table::ELEMENTS, Table::ELEMENTS_SITES, Table::ELEMENTS_OWNERS, Table::ENTRIES, Table::USERS,
            Table::ENTRIES_AUTHORS, Table::ASSETS, Table::ASSETS_SITES, Table::CATEGORIES, Table::TAGS, Table::ADDRESSES,
            Table::GLOBALSETS, Table::RELATIONS, Table::STRUCTUREELEMENTS, Table::DRAFTS, Table::REVISIONS];
        $schema = Craft::$app->getDb()->getSchema();
        $any = OtherTables::tags([OtherTables::ANOTHER, ...array_map($schema->getRawTableName(...), $elements)]);
        foreach ($lists as $what => $list) {
            foreach (['all', 'ids', 'count', 'exists'] as $how) {
                $statements = array_filter(
                    self::statementsOf(static fn() => (clone $list)->$how()),
                    static fn(ReadStatement $statement) => $statement->isOfQuery,
                );
                $this->assertNotSame([], $statements, "$what: $how");
                $this->assertSame([], array_values(array_intersect(OtherTables::in($statements), $any)), "$what: $how");
            }
        }
        Db::delete(Table::VOLUMEFOLDERS, ['id' => $folderId]);
    }

    /** @return ReadStatement[] What a page asks the database, as the plugin sees it */
    private static function statementsOf(\Closure $do): array
    {
        StartUp::listen();
        try {
            $do();
        } finally {
            $statements = StartUp::handOver()?->statements() ?? [];
            WatchedCommand::$listener = null;
            CollectedTags::stop();
        }

        return $statements;
    }

    /** What Craft doesn't say when an element changes */
    public function testWhatElseChangesWithAnElement(): void
    {
        $told = [];
        $listen = static function (InvalidateElementCachesEvent $event) use (&$told): void {
            array_push($told, ...(new ChangedElement($event))->alsoChanged());
        };
        $toldFor = static function (\Closure $do) use (&$told): array {
            $told = [];
            $do();

            return $told;
        };
        $request = Craft::$app->getRequest();
        [$isOnPanel, $elements] = [$request->getIsCpRequest(), Craft::$app->getElements()];
        $lists = OtherTables::tags([OtherTables::ANOTHER]);
        $isKnown = property_exists(InvalidateElementCachesEvent::class, 'element');
        Event::on(Elements::class, Elements::EVENT_INVALIDATE_CACHES, $listen);
        try {
            $this->assertSame($lists, $toldFor($this->article(...)));
            $article = Entry::find()->section('articles')->orderBy('elements.id desc')->one();
            $this->assertSame([], $toldFor(static fn() => Craft::$app->getDrafts()->createDraft($article)));
            // The article itself was changed too
            $any = 'element::' . Entry::class;
            $owner = ["element::$article->id", "$any::*", "$any::section:$article->sectionId", "$any::entryType:$article->typeId"];
            $added = $toldFor(fn() => $this->addBlockTo($article));
            $this->assertSame([], array_diff([...$lists, ...$isKnown ? $owner : []], $added));
            // Nothing goes by someone who registered just now
            foreach ([[false, $isKnown ? [] : $lists], [true, $lists]] as [$isEditor, $expected]) {
                $request->setIsCpRequest($isEditor);
                $name = 'new' . strtolower(StringHelper::randomString(6));
                $user = new User(['username' => $name, 'email' => "$name@example.com"]);
                $this->assertSame($expected, $toldFor(static fn() => $elements->saveElement($user, false)));
                $this->assertSame($lists, $toldFor(static fn() => $elements->deleteElement($user, true)));
            }
        } finally {
            $request->setIsCpRequest($isOnPanel);
            Event::off(Elements::class, Elements::EVENT_INVALIDATE_CACHES, $listen);
        }
    }

    private function article(?User $author = null): Entry
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('articles');
        $article = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => (int) $this->pages['original-page']->siteId,
            'title' => 'An article',
        ]);
        if ($author !== null) {
            $article->setAuthorIds([$author->id]);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($article), json_encode($article->getErrors()));
        $this->guidePageIds[] = (int) $article->id;

        return $article;
    }

    /** By itself, not with the article's form */
    private function addBlockTo(Entry $article): Entry
    {
        $field = Craft::$app->getFields()->getFieldByHandle('blocks');
        $block = new Entry([
            'fieldId' => $field->id,
            'typeId' => $field->getEntryTypes()[0]->id,
            'siteId' => $article->siteId,
            'title' => 'A block',
        ]);
        $block->setPrimaryOwner($article);
        $block->setOwner($article);
        $this->assertTrue(Craft::$app->getElements()->saveElement($block), json_encode($block->getErrors()));

        return $block;
    }

    /** The database deletes a club's members with it. Nothing says so but how the tables are built. */
    public function testRowsThatGoWithAnothersAreGoneAtOnce(): void
    {
        $db = Craft::$app->getDb();
        [$leagues, $clubs, $members] = ['{{%test_leagues}}', '{{%test_clubs}}', '{{%test_members}}'];
        $this->createTable($leagues, ['id' => 'pk']);
        $this->createTable($clubs, ['id' => 'pk', 'leagueId' => 'integer']);
        $this->createTable($members, ['id' => 'pk', 'clubId' => 'integer']);
        // (Dropped the other way round)
        $this->tables = array_reverse($this->tables);
        foreach ([[$clubs, 'leagueId', $leagues], [$members, 'clubId', $clubs]] as [$table, $column, $parent]) {
            $db->createCommand()->addForeignKey("test_$column", $table, $column, $parent, 'id', 'CASCADE')->execute();
        }
        foreach ([1, 2, 3] as $id) {
            $db->createCommand()->insert($leagues, ['id' => $id])->execute();
            $db->createCommand()->insert($clubs, ['id' => $id, 'leagueId' => $id])->execute();
            $db->createCommand()->insert($members, ['id' => $id, 'clubId' => $id])->execute();
        }
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $table = $db->getSchema()->getRawTableName($members);
        $this->addToPage("<p id=\"extra\">{{ craft.query().from('$table').count() }}</p>");
        $this->assertSame('3', $this->extra($this->makeReady()));
        $db->createCommand()->update($clubs, ['leagueId' => 1], ['id' => 1])->execute();
        $this->assertTrue(self::isReady($this->visit(1)));

        foreach (['2' => $clubs, '1' => $leagues] as $left => $parent) {
            $db->createCommand()->delete($parent, ['id' => $left])->execute();
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertSame((string) $left, $this->extra($response));
            $this->visit(3);
            $this->later(61);
            array_map($this->visit(...), [4, 5]);
            $this->assertTrue(self::isReady($this->visit(1)));
        }
    }

    /**
     * What a module or plugin reads as the site starts, for all templates
     *
     * @dataProvider startUps
     */
    public function testWhatIsReadAsTheSiteStartsIsSeenAtOnce(string $code, bool $isEntry = false): void
    {
        $page = $this->guidePage('first');
        $this->createTable(self::TABLE, ['id' => 'pk', 'hours' => 'string']);
        $db = Craft::$app->getDb();
        $db->createCommand('INSERT INTO ' . self::TABLE . " ([[hours]]) VALUES ('first')")->execute();
        $this->keepReady([], sprintf($code, (int) $page->id) . self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ hours }}</p>', self::PLAIN_PAGE);
        $this->assertSame('first', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        $isEntry
            ? $this->changeTitle((int) $page->id, 'second')
            : $db->createCommand('UPDATE ' . self::TABLE . " SET [[hours]] = 'second'")->execute();
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('second', $this->extra($response));
    }

    /** @return array<string, array{0: string, 1?: bool}> */
    public static function startUps(): array
    {
        $read = '$hours = (new \craft\db\Query())->select("hours")->from("{{%%opening_hours}}")->scalar();';
        $give = 'Craft::$app->getView()->getTwig()->addGlobal("hours", $hours);';

        return [
            'a table, once Craft has started' => ["Craft::\$app->onInit(function () { $read $give });"],
            'a table, before the plugin is there' => ["$read Craft::\$app->onInit(function () use (\$hours) { $give });"],
            'an entry' => [
                'Craft::$app->onInit(function () { $hours = \craft\elements\Entry::find()->id(%d)->one()->title;'
                    . " $give });",
                true,
            ],
            'an entry, before the plugin is there' => [
                '$hours = \craft\elements\Entry::find()->id(%d)->one()->title;'
                    . " Craft::\$app->onInit(function () use (\$hours) { $give });",
                true,
            ],
            'an entry, in a list' => [
                'Craft::$app->onInit(function () { $hours = \craft\elements\Entry::find()->section("guides")'
                    . "->orderBy('elements.id desc')->one()->title; $give });",
                true,
            ],
        ];
    }

    /**
     * A plugin's or the site's own elements: Craft tells when it saves one, but nobody when a statement of the site's
     * own changes something about them (places taken, say)
     */
    public function testAStatementThatChangesElementsIsSeenAtOnce(): void
    {
        $courses = var_export(CRAFT_TESTS_PATH . '/_support/site/courses.php', true);
        $this->keepReady([], "Craft::\$app->onInit(static fn() => require_once $courses);");
        $this->createTest(['trafficSplit' => 100]);
        $db = Craft::$app->getDb();
        $page = $this->guidePage('A course');
        $seats = '{{%opening_hours}}';
        $this->createTable($seats, ['id' => 'integer NOT NULL PRIMARY KEY', 'hours' => 'string']);
        $db->createCommand()->addForeignKey('opening_hours_id', $seats, 'id', Table::ELEMENTS, 'id', 'CASCADE')->execute();
        $db->createCommand()->insert($seats, ['id' => $page->id, 'hours' => 'first'])->execute();
        $this->addToPage('<p id="extra">{{ clone(craft.app.params.courses).select("opening_hours.hours").scalar() }}</p>');
        $this->assertSame('first', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        // Craft saves one, and tells which
        $elements = new class extends Elements {
            public function saveSeats(string $table): void
            {
                Craft::$app->getDb()->createCommand()->update($table, ['hours' => 'saved'])->execute();
            }
        };
        $elements->saveSeats($seats);
        $this->assertTrue(self::isReady($this->visit(1)));

        // The same from what a module does once an element was saved: about another one, for all Craft knows
        $elements->on('saved', static fn() => Craft::$app->getDb()->createCommand()
            ->update($seats, ['hours' => 'second'])->execute());
        $elements->trigger('saved');
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('second', $this->extra($response));
        $this->later(61);
        array_map($this->visit(...), [3, 4]);
        $this->assertTrue(self::isReady($this->visit(5)));

        $db->createCommand()->update($seats, ['hours' => 'third'])->execute();
        $this->assertSame('third', $this->extra($this->visit(6)));
    }

    /**
     * An entry that a template or module looks up by its ID without an element query: Craft doesn't know that the page
     * shows it
     *
     * @dataProvider lookUps
     * @param string $change What's changed about it: `title` or `slug`
     * @param bool $isAny Whether a change to any other entry could show there too
     */
    public function testAnEntryLookedUpByHandIsSeenAtOnce(
        string $twig,
        string $change = 'title',
        bool $isAny = false,
    ): void {
        $this->keepReady([], self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        [$shown, $linking, $another] = array_map($this->guidePage(...), ['first', 'Linking to it', 'Another']);
        $db = Craft::$app->getDb();
        $db->createCommand()->insert(Table::RELATIONS, [
            'fieldId' => (new Query())->from(Table::FIELDS)->min('[[id]]'),
            'sourceId' => $linking->id,
            'targetId' => $shown->id,
            'sortOrder' => 1,
        ])->execute();
        $names = ['%shown' => $shown->id, '%linking' => $linking->id, '%site' => $shown->siteId];
        foreach ([Table::ELEMENTS, Table::ELEMENTS_SITES, Table::RELATIONS, Table::STRUCTUREELEMENTS] as $table) {
            $names["%$table"] = $db->getSchema()->getRawTableName($table);
        }
        $this->addToPage('<p id="extra">' . strtr($twig, $names) . '</p>', self::PLAIN_PAGE);
        $first = $this->extra($this->makeReady());
        $this->assertNotSame('', $first);
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->changeTitle((int) $another->id, 'Not on the page');
        $this->assertSame(!$isAny, self::isReady($this->visit(1)));
        $shown = Entry::find()->id($shown->id)->one();
        $shown->$change = 'second';
        $this->assertTrue(Craft::$app->getElements()->saveElement($shown));
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertNotSame($first, $this->extra($response));
    }

    /** @return array<string, array{0: string, 1?: string, 2?: bool}> */
    public static function lookUps(): array
    {
        $title = "craft.query().select('es.title').from({es: '%{{%elements_sites}}'})";
        $join = "innerJoin({es: '%{{%elements_sites}}'}, '[[es.elementId]]";

        return [
            'its title' => ["{{ $title.where({'es.elementId': %shown}).scalar() }}"],
            'its title, among others' => ["{{ $title.where({'es.elementId': [%shown, 1]}).orderBy('es.elementId desc').scalar() }}"],
            "in a statement of the site's own" => [
                "{{ craft.app.db.createCommand('SELECT [[title]] FROM {{%elements_sites}} WHERE [[elementId]] = :id"
                    . " AND ([[slug]] IS NULL OR [[siteId]] = %site)', {id: %shown}).queryScalar() }}",
            ],
            "its address, as Craft's service tells it" => [
                '{{ craft.app.elements.getElementUriForSite(%shown, %site) }}',
                'slug',
            ],
            'its title, joined' => [
                "{{ craft.query().select('es.title').from({e: '%{{%elements}}'}).$join = [[e.id]]')"
                    . ".where({'e.id': %shown, 'e.dateDeleted': null}).scalar() }}",
            ],
            'its title, joined with its place' => [
                "{{ craft.query().select('es.title').from({es: '%{{%elements_sites}}'}).innerJoin({s: '%{{%structureelements}}'},"
                    . " '[[s.elementId]] = [[es.elementId]]').where({'s.elementId': [%shown]}).scalar() }}",
            ],
            'the title of the one another links to' => [
                "{{ craft.query().select('es.title').from({r: '%{{%relations}}'}).$join = [[r.targetId]]')"
                    . ".where({'r.sourceId': %linking}).scalar() }}",
                'title',
                true,
            ],
            'the titles of all but one' => [
                "{{ $title.where(['not', {'es.elementId': %linking}]).orderBy('es.elementId desc').column()|join }}",
                'title',
                true,
            ],
            'the titles of one and some others' => [
                "{{ $title.where(['or', {'es.elementId': %linking}, {'es.title': ['first', 'second']}])"
                    . ".orderBy('es.title').column()|join }}",
                'title',
                true,
            ],
            'a list, asked for as an element query does' => [
                "{{ craft.query().select('elements_sites.title').from({elements: '%{{%elements}}'})"
                    . ".innerJoin({elements_sites: '%{{%elements_sites}}'}, '[[elements_sites.elementId]] = [[elements.id]]')"
                    . ".orderBy('elements.id').column()|join }}",
                'title',
                true,
            ],
        ];
    }

    /** Craft keeps what `gql()` gave, for any page. Before 5.11 it didn't say which elements are in that. */
    public function testWhatGraphqlGaveIsSeenAtOnce(): void
    {
        $this->keepReady([], self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        $shown = $this->guidePage('first');
        $this->addToPage(
            "<p id=\"extra\">{{ gql('{ entry(id: $shown->id) { title } }').data.entry.title ?? 'gone' }}</p>",
            self::PLAIN_PAGE,
        );
        $other = "/$shown->uri";
        $this->assertSame('first', $this->extra($this->visit(9, path: $other)));
        $this->assertSame('first', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        foreach (['second', 'third'] as $title) {
            $this->changeTitle((int) $shown->id, $title);
            $this->assertSame($title, $this->extra($this->visit(9, path: $other)));
            $response = $this->visit(2);
            $this->assertFalse(self::isReady($response));
            $this->assertSame($title, $this->extra($response));
            $this->later(61);
            array_map($this->visit(...), [3, 4]);
            $response = $this->visit(5);
            $this->assertTrue(self::isReady($response));
            $this->assertSame($title, $this->extra($response));
        }
        $shown = Entry::find()->id($shown->id)->one();
        $shown->enabled = false;
        $this->assertTrue(Craft::$app->getElements()->saveElement($shown));
        $this->assertSame('gone', $this->extra($this->visit(2)));
    }

    /**
     * The site keeps what it reads for two minutes, so for that long after a change it can show what was there before.
     * Only the site knows until when.
     */
    public function testWhatTheSiteKeepsIsntOldForLonger(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        // (By the clock ready pages go by, which is ahead of the one that changes go by)
        $this->showTable('first', $this->now() - time() + 120);
        $this->assertSame('first', $this->extra($this->visit(1)));
        Craft::$app->getDb()->createCommand()->update(self::TABLE, ['hours' => 'second'])->execute();
        $this->assertIsntReadyForTwoMinutes();
    }

    /**
     * ... also when it keeps entries by itself: what Craft tells when one changes doesn't reach those. (An entry in any
     * state, as a query for live ones has the current minute in it: it would be another one a moment later.)
     */
    public function testAnEntryTheSiteKeepsIsntOldForLonger(): void
    {
        $page = $this->guidePage('first');
        $this->keepReady();
        $this->keepAgain([], sprintf(
            'Craft::$app->onInit(function () { $title = Craft::$app->getDb()->cache('
                . 'static fn() => \craft\elements\Entry::find()->id(%d)->status(null)->one()->title, %d);'
                . ' Craft::$app->getView()->getTwig()->addGlobal("kept", $title); });',
            $page->id,
            $this->now() - time() + 120,
        ));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ kept }}</p>');
        $this->assertSame('first', $this->extra($this->visit(1)));
        $this->changeTitle((int) $page->id, 'second');
        $this->assertIsntReadyForTwoMinutes();
    }

    /** While the site can have what was there before a change, everyone gets the page as the site makes it just then */
    private function assertIsntReadyForTwoMinutes(): void
    {
        array_map($this->visit(...), [2, 3]);
        $this->later(61);
        array_map($this->visit(...), [4, 5]);
        $response = $this->visit(6);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('first', $this->extra($response), 'As the site has it');
        $this->later(60);
        array_map($this->visit(...), [7, 8]);
        $this->assertTrue(self::isReady($this->visit(9)));
    }

    /** The entry is only named by its ID, in an element query for something else */
    public function testWhatAnEntryLinksToIsSeenAtOnce(): void
    {
        $this->keepReady([], self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        $linking = $this->guidePage('Linking');
        $db = Craft::$app->getDb();
        $user = (new Query())->from(Table::USERS)->min('[[id]]');
        $link = ['fieldId' => (new Query())->from(Table::FIELDS)->min('[[id]]'), 'sourceId' => $linking->id];
        $db->createCommand()->insert(Table::RELATIONS, $link + ['targetId' => $user, 'sortOrder' => 1])->execute();
        $this->addToPage(
            "<p id=\"extra\">{{ craft.users.relatedTo({sourceElement: $linking->id}).status(null).count() }}</p>",
            self::PLAIN_PAGE,
        );
        $this->assertSame('1', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        // (As Craft saves an entry without the link)
        $db->createCommand()->delete(Table::RELATIONS, $link)->execute();
        $this->changeTitle((int) $linking->id, 'Linking to nobody');
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('0', $this->extra($response));
    }

    /** When a page's blocks are moved, Craft tells that the page changed, not which of them */
    public function testABlocksPlaceIsSeenAtOnce(): void
    {
        $this->keepReady([], self::PLAIN);
        $this->createTest(['trafficSplit' => 100]);
        // (Any two elements will do)
        [$page, $block] = array_map($this->guidePage(...), ['A page', 'Its block']);
        $place = ['elementId' => $block->id, 'ownerId' => $page->id];
        $db = Craft::$app->getDb();
        $db->createCommand()->insert(Table::ELEMENTS_OWNERS, $place + ['sortOrder' => 1])->execute();
        $this->addToPage(
            "<p id=\"extra\">{{ craft.query().select('sortOrder').from('{{%elements_owners}}')"
                . ".where({elementId: $block->id, ownerId: $page->id}).scalar() }}</p>",
            self::PLAIN_PAGE,
        );
        $this->assertSame('1', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        $db->createCommand()->update(Table::ELEMENTS_OWNERS, ['sortOrder' => 2], $place)->execute();
        Craft::$app->getElements()->invalidateCachesForElement($page);
        $this->assertSame('2', $this->extra($this->visit(2)));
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
        // (What this test's own code sends counts as the plugin's)
        $send = static function (string $sql): void {
            $command = Craft::$app->getDb()->createCommand($sql);
            (new \ReflectionMethod($command, 'execute'))->invoke($command);
        };
        if ($nothing !== null) {
            $send($nothing);
        }
        $this->assertTrue(self::isReady($this->visit(1)));
        $send($change);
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
            'one folder' => [
                "{{ craft.query().select('name').from('{{%volumefolders}}').where({id: 1}).scalar() }}",
                'DELETE FROM {{%volumefolders}} WHERE [[id]] = 0',
            ],
            "an entry's drafts" => [
                "{{ craft.query().from('{{%drafts}}').where({canonicalId: 1}).count() }}",
                'DELETE FROM {{%drafts}} WHERE [[id]] = 0',
            ],
            "what a site's own import writes past Craft" => [
                '{{ craft.entries.count() }}',
                'UPDATE {{%elements_sites}} SET [[title]] = [[title]] WHERE [[id]] = 0',
            ],
            "who's in a group" => [
                '{{ craft.users.groupId(1).count() }}',
                'DELETE FROM {{%usergroups_users}} WHERE [[id]] = 0',
            ],
            'who may do something' => [
                '{{ craft.users.can(1).count() }}',
                'DELETE FROM {{%userpermissions_users}} WHERE [[id]] = 0',
            ],
            'who may do what nobody could before' => [
                "{{ craft.users.can('saveNobodysEntries').count() }}",
                'DELETE FROM {{%userpermissions}} WHERE [[id]] = 0',
            ],
            "someone's name, from another system" => [
                '{{ craft.users.count() }}',
                'UPDATE {{%users}} SET [[fullName]] = [[fullName]] WHERE [[id]] = 0',
            ],
            "who's suspended" => [
                '{{ craft.users.count() }}',
                'UPDATE {{%users}} SET [[suspended]] = [[suspended]] WHERE [[id]] = 0',
                'UPDATE {{%users}} SET [[lastLoginDate]] = NULL, [[unverifiedEmail]] = NULL WHERE [[id]] = 0',
            ],
        ];
    }

    /**
     * A plugin's element can write about itself past Craft: Formie gives what a visitor sent a title once it's saved.
     * That's news for pages with elements like it, not for all of them.
     */
    public function testWhatAPluginsElementWritesIsAboutItsKind(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $element = new class extends Element {
            public function name(): string
            {
                $sql = 'UPDATE {{%elements_sites}} SET [[title]] = [[title]] WHERE [[id]] = 0';
                Craft::$app->getDb()->createCommand($sql)->execute();

                return Sender::ofThis();
            }
        };
        $craft = new class extends Elements {
            public function save(callable $saved): string
            {
                return $saved();
            }
        };
        $kind = 'elements.pastCraft.' . $element::class;
        $cache = Craft::$app->getCache();
        $cache->set('a page with it', true, 0, new TagDependency(['tags' => OtherTables::tags([$kind])]));

        $this->assertSame(Sender::CRAFT, $craft->save([$element, 'name']));
        $this->assertTrue($cache->get('a page with it'), 'Craft tells of it');
        $this->assertSame($element::class, $element->name());
        $this->assertFalse($cache->get('a page with it'));
        $this->assertTrue(self::isReady($this->visit(1)));

        $submission = 'verbb\formie\elements\Submission';
        $entry = Entry::class;
        $tags = ['element', "element::$entry", "element::$entry::section:1", 'element::5'];
        $this->assertSame([], OtherTables::ofPluginsElements($tags));
        $this->assertSame(
            OtherTables::tags(["elements.pastCraft.$submission"]),
            OtherTables::ofPluginsElements([...$tags, "element::$submission", "element::$submission::*"]),
        );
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
        // (Craft 5.0.0 stops at an entry without fields, before it comes to this one)
        $isReplaced = !Entry::find()->title($text)->status(null)->exists();
        $this->assertSame($isReplaced ? 'Replaced' : $text, $this->title($response));
    }

    public function testWhatAMigrationChangesIsSeenAtOnce(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $id = (int) $this->pages['variant-page']->id;
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $migrator = Craft::$app->getContentMigrator();
        // (In every language)
        $titles = (new Query())->select(['title', 'id'])->from(Table::ELEMENTS_SITES)->where(['elementId' => $id])->indexBy('id')->column();
        try {
            $migrator->migrateUp(new ContentMigration($id, 'Migrated'));
            $this->assertSame('Migrated', $this->title($this->visit(2)));
        } finally {
            $migrator->removeMigrationHistory('ContentMigration');
            foreach ($titles as $row => $title) {
                Db::update(Table::ELEMENTS_SITES, ['title' => $title], ['id' => $row], [], false);
            }
        }
    }

    /**
     * An import, a draft that's published: other visitors see it once the transaction is committed, and until then
     * their pages are made from what was there before
     *
     * @dataProvider transactions
     * @param \Closure(Connection): mixed $begin
     * @param \Closure(Connection): mixed $commit
     */
    public function testWhatChangesInATransactionIsSeenOnceItsCommitted(
        \Closure $begin,
        \Closure $commit,
        \Closure $change,
        string $new,
    ): void {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->makeReady();
        $db = Craft::$app->getDb();

        $begin($db);
        $change->call($this, $db);
        $this->visit(1);
        $this->later(61);
        array_map($this->visit(...), [2, 3]);
        $response = $this->visit(4);
        $this->assertTrue(self::isReady($response));
        $this->assertStringNotContainsString(">$new<", $response['body']);

        $commit($db);
        $response = $this->visit(5);
        $this->assertFalse(self::isReady($response));
        $this->assertStringContainsString(">$new<", $response['body']);
    }

    /** @return iterable<string, array{\Closure, \Closure, \Closure, string}> */
    public static function transactions(): iterable
    {
        $yiis = [
            static fn(Connection $db) => $db->beginTransaction(),
            static fn(Connection $db) => $db->getTransaction()->commit(),
        ];
        $row = [
            fn(Connection $db) => $db->createCommand('UPDATE ' . self::TABLE . " SET [[hours]] = 'second'")->execute(),
            'second',
        ];
        yield 'an entry' => [
            ...$yiis,
            fn() => $this->changeTitle((int) $this->pages['variant-page']->id, 'Edited'),
            'Edited',
        ];
        yield 'a row' => [...$yiis, ...$row];
        foreach (self::ownTransactions() as $how => $own) {
            yield "a row, in one the site begins $how" => [...$own, ...$row];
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

    /** An import that's started by opening an address of the site's own puts a new table in the old one's place */
    public function testAnotherTableInThePlaceOfAPagesIsSeenAtOnce(): void
    {
        $this->keepReady([], sprintf('require_once %s;', var_export(CRAFT_TESTS_PATH . '/_support/site/hours.php', true)));
        $this->createTest(['trafficSplit' => 100]);
        $this->showTable('first');
        $this->createTable('{{%new_hours}}', ['id' => 'pk', 'hours' => 'string', 'begins' => 'datetime']);
        $this->tables[] = '{{%closing_hours}}';
        Craft::$app->getDb()->createCommand("INSERT INTO {{%new_hours}} ([[hours]]) VALUES ('second')")->execute();
        $this->assertSame('first', $this->extra($this->makeReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->assertSame(['did' => 'swapped'], $this->get('/hours/swap')['json']);
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('second', $this->extra($response));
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

    /** @dataProvider pagesWithALifetime */
    public function testAPageSaysHowLongItsRight(string $twig): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage($twig);
        $made = $this->makeReady();
        $this->assertMatchesRegularExpression('/\b(?:private|no-store)\b/', $made['headers']['cache-control']);
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->later(121);
        $this->assertFalse(self::isReady($this->visit(2)));
    }

    /** @return array<string, string[]> */
    public static function pagesWithALifetime(): array
    {
        // (`{% expires in 2 minutes %}`, which Craft's first versions didn't have)
        $says = '{% do craft.app.response.setCacheHeaders(120) %}';
        $form = '<form method="post">{{ csrfInput() }}</form>';

        return [
            'to every cache' => [$says],
            'below its form' => [$form . $says],
            'above its form, whose token has headers of its own' => [$says . $form],
            'above its form, with a header' => ["{% header 'Cache-Control: public, max-age=120' %}$form"],
        ];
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

    /**
     * Nobody is told when an entry expires. The first visitor who's told that the page isn't there is the last one that
     * anyone could be sent a stored one meanwhile.
     */
    public function testAnExpiredPageIsGoneForEveryone(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("{{ craft.app.request.isMobileBrowser ? 'phone' : 'computer' }}");
        foreach ([self::BROWSER, self::PHONE] as $browser) {
            $this->makeReady(browser: $browser);
            $this->assertTrue(self::isReady($this->visit(1, browser: $browser)));
        }
        $db = Craft::$app->getDb();
        // (Past Craft's own command, which would tell that something changed)
        $expire = fn(string $date) => $db->getMasterPdo()->exec($db->quoteSql(
            "UPDATE {{%entries}} SET [[expiryDate]] = $date WHERE [[id]] = {$this->pages['original-page']->id}",
        ));
        $expire("'2020-01-01 00:00:00'");
        try {
            $this->assertTrue(self::isReady($this->visit(1)), 'Not due yet');
            $this->later(310);
            foreach (self::NEXT_VISITORS as $who) {
                $this->assertSame(404, $this->visit($who)['status']);
                $this->assertSame(404, $this->visit($who, browser: self::PHONE)['status']);
            }
        } finally {
            $expire('NULL');
        }
        $this->assertSame(200, $this->visit(1)['status']);
    }

    /** ... but one that its template hasn't got is only missing for those who ask for that */
    public function testAPageOfAListThatIsntThereLeavesTheOthersReady(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("{% if craft.app.request.getQueryParam('page') > 9 %}{% exit 404 %}{% endif %}");
        $this->makeReady();
        $this->assertSame(404, $this->visit(1, path: self::PAGE . '?page=99')['status']);
        $this->assertTrue(self::isReady($this->visit(2)));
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

    /** Only one request at a time adds to what's known about a page: of two that end together, one adds nothing */
    public function testAPageNothingCameOfIsMadeForTheNextVisitor(): void
    {
        $this->keepReady([], self::BUSY_LOCK);
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->later(301);
        Craft::$app->getCache()->set('abtestcraft.test.busy', true);
        $this->assertFalse(self::isReady($this->visit(2)), 'Due, so they have it made');
        Craft::$app->getCache()->delete('abtestcraft.test.busy');
        $this->assertFalse(self::isReady($this->visit(3)), 'Nobody else got that one, nor the old one');
        $this->assertTrue(self::isReady($this->visit(4)));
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
        $end = static function (string $begun, ?int $duration = null, int $keptFor = 0, ?string $of = null) use (
            $table,
        ): string {
            $statement = new ReadStatement('SELECT * FROM ' . ($of ?? $table));
            $statement->sentWith([], $keptFor);

            return gmdate('H:i:s', PageLife::end($duration, (int) strtotime("2051-05-06 $begun UTC"), [$statement]));
        };
        $this->assertSame('10:00:00', $end('09:40:00'));
        $this->assertSame('09:41:00', $end('09:40:00', 60));
        $this->assertSame('10:10:00', $end('10:05:00'), 'Craft shows an entry from the beginning of its minute on');
        $this->assertSame('10:10:20', $end('10:10:10'));
        $this->assertSame('10:10:21', $end('10:10:20'), 'A price can be right until that second is over');
        $this->assertSame('10:11:00', $end('10:10:21'), 'And a discount until the minute is');
        $this->assertSame('10:30:00', $end('10:11:00'));

        // If the site keeps for a minute what it reads, that can be from before the offer ended until a minute after:
        // no page made in that time is kept
        foreach (['10:10:00', '10:10:20', '10:10:21', '10:11:00', '10:11:20', '10:11:59'] as $begun) {
            $this->assertSame($begun, $end($begun, keptFor: 60));
        }
        $this->assertSame('10:10:00', $end('10:09:59', keptFor: 60));
        $this->assertSame('10:30:00', $end('10:12:00', keptFor: 60));
        $this->assertSame('10:15:59', $end('10:15:59', keptFor: 300));
        $this->assertSame('10:30:00', $end('10:16:00', keptFor: 300));
        $this->assertSame('10:16:00', $end('10:16:00', keptFor: PHP_INT_MAX));

        // Another one in the same minute
        $db->createCommand('INSERT INTO ' . self::TABLE . " ([[begins]]) VALUES ('2051-05-06 10:10:40')")->execute();
        $this->assertSame('10:10:40', $end('10:10:30'));
        $this->assertSame('10:10:41', $end('10:10:40'));
        $this->assertSame('10:11:00', $end('10:10:41'));
        $this->assertSame('10:10:45', $end('10:10:45', keptFor: 10));

        // (Any page can list it, whatever it was read from)
        $entry = $this->guidePage('Not live yet');
        $entry->postDate = new \DateTime('2051-05-06 10:12:20 UTC');
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry));
        $this->assertSame('10:12:00', $end('10:11:30'));
        $this->assertSame('10:12:20', $end('10:12:10'));
        $this->assertSame('10:30:00', $end('10:12:20'));
        // ... but what the site keeps can only be from before that if it's about entries
        $this->assertSame('10:30:00', $end('10:12:30', keptFor: 60));
        $entries = $db->getSchema()->getRawTableName(Table::ENTRIES);
        $this->assertSame('10:12:30', $end('10:12:30', keptFor: 60, of: $entries));
        $this->assertSame('10:30:00', $end('10:13:20', keptFor: 60, of: $entries));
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
