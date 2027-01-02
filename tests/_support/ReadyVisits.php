<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\cache\DbCache;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\UpdateTime;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\CacheTags;
use livehand\abtestcraft\readypages\CommittedChanges;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\readypages\SitesTurn;
use livehand\abtestcraft\services\TestRulesService;
use livehand\abtestcraft\services\VariantRepairsService;
use yii\caching\ArrayCache;
use yii\caching\CacheInterface;
use yii\db\Connection;

/**
 * Visits to a site that keeps tested pages ready (ReadyPagesService)
 */
trait ReadyVisits
{
    use SiteVisits {
        _after as private leaveSite;
    }

    private const PAGE = '/pages/original-page';

    /** For addToPage(): a second passes, in which visit()'s $meanwhile happens */
    private const SLOWLY = "{% do craft.app.cache.set('abtestcraft.test.slow', true) %}"
        . "{% do craft.app.db.createCommand(craft.app.db.isPgsql ? 'SELECT pg_sleep(1)' : 'SELECT SLEEP(1)').queryScalar() %}";

    private const TABLE = '{{%opening_hours}}';

    /** The site's code for keepReady(): the plugin fails as it stops looking at what the page is made from */
    private const BROKEN_WATCH = <<<'PHP'
        Craft::$app->set('elements', new class extends \craft\services\Elements {
            public function stopCollectingCacheInfo(): array {
                $info = parent::stopCollectingCacheInfo();
                // (Craft's own blocks end like this too)
                $isOurs = in_array('abtestcraft.watch', $info[0]->tags ?? [], true);
                return $isOurs ? throw new \Error('Class not found') : $info;
            }
        });
        PHP;

    /**
     * The site's code for keepReady(): its templates are in another folder, where addToPage() puts PLAIN_PAGE. (The
     * seeded one shows the pages below, and for a list like that Craft's cache tags say that any entry can be in it.)
     */
    private const PLAIN = 'Craft::setAlias("@templates", CRAFT_BASE_PATH . "/templates/plain");'
        . ' Craft::$app->getView()->setTemplatesPath(CRAFT_BASE_PATH . "/templates/plain");';
    private const PLAIN_PAGE = 'plain/_page';

    /**
     * Who comes next after a change that this site's cache wasn't told of. The first of them notices that something
     * is missing, as their request begins: so what they get isn't kept. It takes the others' three networks.
     */
    private const NEXT_VISITORS = [2, 3, 6];

    /** @var string[] Tables made for a test */
    private array $tables = [];

    /** @var string[] Templates written for a test */
    private array $templates = [];

    /** @var array<int, string> The titles entries had, by ID */
    private array $titles = [];

    protected function _after(): void
    {
        $db = Craft::$app->getDb();
        // (One that failed in the middle of a transaction)
        $db->getTransaction()?->rollBack();
        if ($db->pdo?->inTransaction()) {
            $db->pdo->rollBack();
        }
        array_map('unlink', array_filter(array_unique($this->templates), 'is_file'));
        @rmdir(CRAFT_ROOT_PATH . '/templates/' . dirname(self::PLAIN_PAGE));
        @unlink($this->clock());
        $this->checkEveryone(false);
        foreach ($this->titles as $id => $title) {
            $this->changeTitle($id, $title);
        }
        foreach ($this->tables as $table) {
            $db->createCommand()->dropTableIfExists($table)->execute();
        }
        ABTestCraft::getInstance()->getSettings()->versionCache = false;
        // What would still be known about this test's site and visitors in the next one
        array_map(Craft::$app->getCache()->delete(...), [
            'abtestcraft.readyPages.obstacle', 'abtestcraft.missedChange', 'abtestcraft.commonHeaders',
        ]);
        $this->leaveSite();
    }

    /**
     * A table of the site's own, and what the page shows from it
     *
     * @param int $keptFor How long the site keeps what it read, in seconds: 0 for not at all
     */
    private function showTable(string $hours, int $keptFor = 0): void
    {
        $db = Craft::$app->getDb();
        $this->createTable(self::TABLE, ['id' => 'pk', 'hours' => 'string', 'begins' => 'datetime']);
        $db->createCommand('INSERT INTO ' . self::TABLE . ' ([[hours]]) VALUES (:hours)', [':hours' => $hours])->execute();
        $table = $db->getSchema()->getRawTableName(self::TABLE);
        $isKept = $keptFor > 0 ? ".cache($keptFor)" : '';
        $this->addToPage("<p id=\"extra\">{{ craft.query().select('hours').from('$table').orderBy('id desc')$isKept.scalar() }}</p>");
    }

    /**
     * A table for this test
     *
     * @param array<string, string> $columns
     */
    private function createTable(string $name, array $columns): void
    {
        $db = Craft::$app->getDb();
        $db->createCommand()->dropTableIfExists($name)->execute();
        $this->tables[] = $name;
        // (The character set and collation Craft 5.0 to 5.9 choose by themselves can clash)
        $options = $db->getIsMysql()
            ? 'ENGINE = InnoDB DEFAULT CHARACTER SET = utf8mb4 DEFAULT COLLATE = utf8mb4_unicode_ci'
            : null;
        $db->createCommand()->createTable($name, $columns, $options)->execute();
    }

    /** An editor gives a page another title (it has its own again after the test) */
    private function changeTitle(int $id, string $title): void
    {
        $entry = Entry::find()->id($id)->status(null)->one();
        $this->titles[$id] ??= $entry->title;
        $entry->title = $title;
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
    }

    /** @param array<string, mixed> $settings */
    private function keepReady(array $settings = [], string $code = ''): void
    {
        // (Every full and half hour ready pages are made again: five minutes after one, whenever the test runs)
        file_put_contents($this->clock(), 1800 - time() % 1800 + 300);
        $cache = Craft::$app->getCache();
        self::withoutFreeformsJobs($cache);
        self::checksHaveRun();
        $before = sprintf(
            '$cache = %s; require_once %s; %s',
            var_export(['cachePath' => $cache->cachePath, 'keyPrefix' => $cache->keyPrefix], true),
            var_export(CRAFT_TESTS_PATH . '/_support/site/ready-pages.php', true),
            $code,
        );
        $this->useSiteConfig($settings + ['versionCache' => true], $before);
        // (What a test changes here, another of the site's processes would: a queue job, a command)
        CommittedChanges::$toldFor = 0;
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->versionCache = true;
        $plugin->readyPages->listenToChanges();
    }

    /**
     * The plugin's checks ran just now, and the first one of this version a while ago. In that one it looks through all
     * variants, and what it looks up counts as on the page of whoever comes just then: it's made again after the next
     * edit of any entry. (Other tests leave the site as if it has just been updated.)
     */
    private static function checksHaveRun(): void
    {
        $state = ABTestCraft::getInstance()->state;
        $state->set(TestRulesService::TICK_STATE_KEY, time() . TestRulesService::TICK_MARK);
        if (UpdateTime::of1111() === null) {
            $state->set(VariantRepairsService::REPAIRED_KEY, (string) Db::prepareDateForDb(new \DateTime()));
        }
    }

    /** (Freeform queues a job of its own in someone's page view now and then, and that page isn't kept) */
    private static function withoutFreeformsJobs(CacheInterface $cache): void
    {
        $cache->set('freeform-activity-cleanup', true, 3600);
        $cache->set('freeform-feed-job-pending', true, 3600);
    }

    /** Ready pages go by a clock that's this much further on from now on */
    private function later(int $seconds): void
    {
        file_put_contents($this->clock(), (int) @file_get_contents($this->clock()) + $seconds);
    }

    /** What that clock says */
    private function now(): int
    {
        return time() + (int) @file_get_contents($this->clock());
    }

    /** Whether every visitor gets a ready page made again, to see that it's still the same (one in a hundred, else) */
    private function checkEveryone(bool $isOn = true): void
    {
        $file = CRAFT_TESTS_PATH . '/_output/check-everyone';
        $isOn ? touch($file) : @unlink($file);
    }

    private function clock(): string
    {
        return CRAFT_TESTS_PATH . '/_output/later';
    }

    /** What the seeded pages' template includes from now on, near the end of the page */
    private function addToPage(string $twig, string $template = '_extras'): void
    {
        $file = CRAFT_ROOT_PATH . "/templates/$template.twig";
        FileHelper::writeToFile($file, $twig);
        // (Twig only sees a change in a later second than the one it last read the template in. A folder has the time
        // of the last change to its list of files.)
        $later = time() + 1 + count($this->templates);
        touch($file, $later);
        touch(dirname($file), $later);
        $this->templates[] = $file;
    }

    /**
     * A visitor opens a page
     *
     * @param int $who Each has a network of their own
     * @param array<string, string> $cookies
     * @param string[] $headers
     * @param (\Closure(): void)|null $meanwhile Happens while the page is being made (SLOWLY)
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function visit(
        int $who,
        array $cookies = [],
        string $path = self::PAGE,
        string $browser = self::BROWSER,
        array $headers = [],
        ?\Closure $meanwhile = null,
    ): array {
        // (Whatever changed something here is done with it)
        SitesTurn::end();
        $ip = 20 + $who % 100 . '.' . intdiv($who, 100) . '.3.9';
        // (What a browser says when someone opens a page, unless the test says something else)
        $for = preg_grep('/^Sec-Fetch-Dest:/i', $headers) === [] ? ['Sec-Fetch-Dest: document'] : [];
        $headers = ["X-Forwarded-For: $ip", ...$for, ...$headers];
        $cache = Craft::$app->getCache();
        $cache->delete('abtestcraft.test.slow');
        $whileItsMade = $meanwhile === null ? null : function () use ($meanwhile, $cache): void {
            for ($i = 0; $i < 100 && !$cache->get('abtestcraft.test.slow'); $i++) {
                usleep(50_000);
            }
            $meanwhile();
        };

        return $this->request('GET', $path, [], $cookies, $browser, $headers, meanwhile: $whileItsMade);
    }

    /**
     * A visitor of a kind opens the page
     *
     * @param array{cookies?: array<string, string>, query?: string, browser?: string, headers?: string[]} $kind With %s
     *        for an ID and %d for a number of the visitor's own
     * @return array<string, mixed>
     */
    private function visitAs(array $kind, int $who): array
    {
        $own = ['%s' => md5((string) $who), '%d' => (string) (100_000 + $who)];
        $withOwn = static fn(string $text): string => strtr($text, $own);

        return $this->visit(
            $who,
            array_map($withOwn, $kind['cookies'] ?? []),
            self::PAGE . $withOwn($kind['query'] ?? ''),
            $kind['browser'] ?? self::BROWSER,
            array_map($withOwn, $kind['headers'] ?? []),
        );
    }

    /** @return array<string, string> The cookie of someone who has this version */
    private function in(Test $test, string $version): array
    {
        return ["_abtestcraft_{$test->siteId}_{$test->handle}" => $this->cookieFor($test, $version)];
    }

    /** Something done by another server, or by a command, with a cache of its own */
    private function elsewhere(\Closure $do, ?CacheInterface $cache = null): void
    {
        SitesTurn::end();
        $ours = Craft::$app->getCache();
        Craft::$app->set('cache', $cache ?? new ArrayCache());
        try {
            $do();
            SitesTurn::end();
        } finally {
            Craft::$app->set('cache', $ours);
        }
    }

    /**
     * How a site begins and ends a transaction without Yii, as an import that sends its own statements does
     *
     * @return array<string, array{\Closure(Connection): mixed, \Closure(Connection): mixed}>
     */
    public static function ownTransactions(): array
    {
        $send = static fn(string $sql) => static fn(Connection $db) => $db->createCommand($sql)->execute();

        return [
            'with a statement' => [$send('BEGIN'), $send('COMMIT')],
            "with PDO's own method" => [
                static fn(Connection $db) => $db->pdo->beginTransaction(),
                static fn(Connection $db) => $db->pdo->commit(),
            ],
        ];
    }

    /** The cache of a server that shows the site to visitors too, so that it has ready pages */
    private static function cacheWithPages(): ArrayCache
    {
        $cache = new ArrayCache();
        $cache->set(CacheTags::keys($cache, [OtherCaches::TAG])[0], microtime());

        return $cache;
    }

    /** Craft's cache in the site's database, as `craft setup/db-cache-table` makes it (and Craft Cloud without Valkey) */
    private function cacheInDatabase(): DbCache
    {
        $isMysql = Craft::$app->getDb()->getIsMysql();
        $this->createTable(Table::CACHE, [
            'id' => 'string(128) NOT NULL PRIMARY KEY',
            'expire' => 'integer',
            'data' => $isMysql ? 'mediumblob' : 'binary',
        ]);
        Craft::$app->getDb()->getSchema()->refreshTableSchema(Table::CACHE);
        $cache = new DbCache(['gcProbability' => 0]);
        self::withoutFreeformsJobs($cache);

        return $cache;
    }

    /** What addToPage() put in `<p id="extra">` */
    private function extra(array $response): string
    {
        $this->assertSame(1, preg_match('#<p id="extra">(.*?)</p>#s', $response['body'], $found), $response['body']);

        return html_entity_decode($found[1]);
    }

    private static function isReady(array $response): bool
    {
        return ($response['headers']['x-abtestcraft-page'] ?? null) === 'ready';
    }

    /**
     * What it takes for a page to be there for everyone: three visitors, the first a minute earlier. And one before
     * them, in case the cache is new: when things on the page last changed can be told from then on.
     *
     * @param string[] $headers
     * @param int $visitors More when chance had a part in the page
     * @return array<string, mixed> What the first of them got, made for them
     */
    private function makeReady(
        string $path = self::PAGE,
        string $browser = self::BROWSER,
        array $headers = [],
        int $visitors = 3,
    ): array {
        $made = $this->visit(100, [], $path, $browser, $headers);
        $this->assertFalse(self::isReady($made), 'Nobody has seen it yet');
        $this->visit(101, [], $path, $browser, $headers);
        $this->later(61);
        for ($who = 2; $who <= $visitors; $who++) {
            $this->visit(100 + $who, [], $path, $browser, $headers);
        }

        return $made;
    }

    /**
     * Sends the form on a page as its visitor's browser would
     *
     * @param array{body: string, cookies: array<string, string>} $page
     * @param array<string, string> $answers
     * @return array<string, mixed>
     */
    private function sendForm(array $page, array $answers): array
    {
        $inputs = $this->inputs($page);
        if (isset($inputs['formStartedAt'])) {
            // (Formie's script fills it in as the page opens)
            $inputs['formStartedAt'] = (string) ((time() - 10) * 1000);
        }
        if (isset($inputs['freeform_check'])) {
            // (Freeform's script empties it, where its JavaScript test is on)
            $inputs['freeform_check'] = '';
        }

        return $this->request(
            'POST',
            self::PAGE,
            $answers + $inputs,
            $page['cookies'],
            self::BROWSER,
            ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'],
        );
    }

    /**
     * @param array{body: string} $page
     * @return array<string, string> What the page's form sends
     */
    private function inputs(array $page): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML($page['body']);
        $values = [];
        foreach ($document->getElementsByTagName('input') as $input) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $values;
    }
}
