<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Table;
use craft\helpers\StringHelper;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\TestedPages;
use yii\base\Application;
use yii\caching\DbCache;
use yii\db\ColumnSchema;
use yii\db\TableSchema;

/**
 * The database tables a page is read from whose changes nobody tells: a plugin's forms or settings, a shop's prices,
 * the site's opening hours. Craft's cache tags say when an entry changed, but nothing says so for these. So each table
 * has a tag here, and what writes to it (in any of the site's requests, queue jobs and commands) drops the pages made
 * from it.
 */
final class OtherTables
{
    private const TAG = 'abtestcraft.table::';

    /**
     * What Craft keeps about elements. Its cache tags tell of a change, but only a page that asked with an element
     * query has those. A list of years with how many articles each has is often made with a statement of its own.
     */
    private const OF_ELEMENTS = [
        'elements', 'elements_sites', 'elements_owners', 'entries', 'entries_authors', 'users', 'usergroups_users',
        'assets', 'volumefolders', 'categories', 'tags', 'globalsets', 'addresses', 'relations', 'structureelements',
    ];

    /**
     * What Craft changes there without telling its cache, by the statement: an asset folder's name, which is in its
     * files' addresses; who's in a user group; and from 5.7 on, who's suspended or isn't active any more. Pages with
     * these elements look out for that too. (Not for all that's written there: someone signed in, a new customer.)
     */
    private const NOT_TOLD = [
        'volumefolders' => '/\bset\b.*\bpath\b/is',
        'usergroups_users' => '/^/',
        'users' => '/\bset\b.*[`"\s](?:active|pending|suspended|username|email)[`"]?\s*=/is',
    ];

    /** What a page looks out for, after the table's name: any change, or those Craft's cache tags don't tell of */
    private const ANY = '';
    private const UNTOLD = '.untold';

    /**
     * On the pages of tests whose variants are drafts: the plugin itself changes something about these past Craft (a
     * block that's added to the original comes to the variant too, in its place)
     */
    public const VARIANTS = 'abtestcraft.variantDrafts';

    /** Craft notes each migration here. A site's own can change content in the database, and nobody is told. */
    private const MIGRATIONS = 'migrations';

    /** Craft adds an entry to it a moment after its cache tags told of the change */
    private const SEARCH = 'searchindex';

    /** Commerce reads this one along with any user, an article's author say, and each new customer is added to it */
    private const CUSTOMERS = 'commerce_customers';

    /** Commerce's prices, one by one. (The rules they're made by have the same dates.) */
    private const PRICES = 'commerce_catalogpricing';

    /** What a shop works on all day in the control panel: no setting that could change every page */
    private const ORDERS = '/^commerce_(?:orders|order(?:adjustments|histories|notices)|lineitems|transactions'
        . '|customers|subscriptions|paymentsources|\w+_discountuses)$/';

    /** What can change tables without saying which, or in a way that isn't looked into */
    private const UNKNOWN_CHANGE = '/(?:^|;)[\s(]*(?:alter|call|copy|drop|exec|execute|load|refresh|rename)\b'
        . '(?!\s+temporary)/i';

    /** @var array<string, bool>|null */
    private static ?array $craftsOwn = null;

    private static bool $isTelling = false;
    private static bool $isToldAtTheEnd = false;

    /**
     * @param string[] $statements What a page asked the database
     * @return string[] The tables to look out for
     */
    public static function in(array $statements): array
    {
        $isLookedOutFor = [];
        foreach ($statements as $sql) {
            $tables = Sql::readTables($sql);
            // (Every element query reads both of these)
            $names = array_map(static fn(string $table) => self::nameOf($table), $tables);
            $isOfElements = array_diff(['elements', 'elements_sites'], $names) === [] || Sql::isByElement($sql);
            foreach ($tables as $table) {
                foreach (self::changesToLookOutFor($table, $isOfElements) as $kind) {
                    $isLookedOutFor[$table . $kind] = true;
                }
            }
        }

        return array_map('strval', array_keys($isLookedOutFor));
    }

    /**
     * @param string[] $tables
     * @return string[]
     */
    public static function tags(array $tables): array
    {
        return array_map(static fn(string $table) => self::TAG . strtolower($table), $tables);
    }

    /**
     * The tables a page was read from that say when something begins or ends: an offer, a product, an event
     *
     * @param string[] $statements What a page asked the database
     * @return array<string, string[]> Their columns with a date and time
     */
    public static function withDates(array $statements): array
    {
        $dates = [];
        $tables = array_map(static fn(string $sql) => Sql::readTables($sql), $statements);
        foreach (array_unique(array_merge([], ...$tables)) as $table) {
            $name = self::nameOf($table);
            // (An order's dates say when something happened, and a shop can have many orders to look through)
            $isLeftOut = self::isCraftsOwn($name) || $name === self::PRICES || preg_match(self::ORDERS, $name) === 1;
            $schema = $isLeftOut ? null : self::schemaOf($table);
            $columns = array_filter(
                $schema->columns ?? [],
                static fn(ColumnSchema $column) => in_array($column->type, ['datetime', 'timestamp'], true)
                    && preg_match('/^date(?:Created|Updated|Deleted)$/', $column->name) !== 1,
            );
            if ($schema !== null && $columns !== []) {
                $dates[$schema->fullName] = array_column($columns, 'name');
            }
        }

        return $dates;
    }

    /** A statement was run, by anything on the site */
    public static function changed(string $sql): void
    {
        $tables = self::$isTelling ? [] : Sql::writtenTables($sql);
        if ($tables === []) {
            return;
        }
        $sender = Sender::ofThis();
        if (Craft::$app->getCache() instanceof DbCache) {
            // (What's looked up in it is a statement too)
            SitesTurn::after(static fn() => self::tellOf($tables, $sql, $sender));
        } else {
            self::tellOf($tables, $sql, $sender);
        }
    }

    /**
     * @param string[] $tables
     * @param string $sender Who sent it (Sender)
     */
    private static function tellOf(array $tables, string $sql, string $sender): void
    {
        self::$isTelling = true;
        try {
            foreach ($tables as $table) {
                self::tell($table, $sql, $sender);
            }
        } catch (\Throwable $e) {
            FailOpen::log('Dropping pages made from a changed table', $e);
        } finally {
            self::$isTelling = false;
        }
    }

    private static function tell(string $table, string $sql, string $sender): void
    {
        if ($table === '') {
            // (Not in a page view: a site that calls its database's own procedures there does so every time)
            if (preg_match(self::UNKNOWN_CHANGE, $sql) === 1 && !self::isPageView()) {
                self::forgetAll();
            }

            return;
        }
        $name = self::nameOf($table);
        if ($name === self::MIGRATIONS) {
            self::forgetAll();

            return;
        }
        $isCrafts = self::isCraftsOwn($name);
        $isTold = $isCrafts ? !in_array($name, [...self::OF_ELEMENTS, self::SEARCH], true) : self::isStock($name, $sql);
        if ($isTold) {
            return;
        }
        if ($isCrafts && $sender === Sender::PLUGIN) {
            CommittedChanges::of(self::VARIANTS, true);
        }
        $isOrders = preg_match(self::ORDERS, $name) === 1;
        $isUntold = isset(self::NOT_TOLD[$name])
            ? preg_match(self::NOT_TOLD[$name], $sql) === 1
            : !$isCrafts && !$isOrders && $sender !== Sender::CRAFT;
        foreach (self::tags([$table . self::ANY, ...($isUntold ? [$table . self::UNTOLD] : [])]) as $tag) {
            CommittedChanges::of($tag, match (true) {
                $isUntold && $isCrafts => true,
                // (That an element changed is told to other caches anyway; not what's written for a draft or a cart)
                $isCrafts => CacheTags::timeOf($tag) !== '',
                $isOrders => OtherCaches::mayShow($tag),
                // (With a plugin that counts views, every one of them would drop their pages)
                default => !self::isPageView(),
            });
        }
        if (!$isCrafts && !$isOrders && self::isPluginsControlPanel()) {
            self::forgetAll();
        }
    }

    /**
     * The changes in a page's table that nothing else tells of
     *
     * @param bool $isOfElements Whether it was read for elements that have cache tags. A plugin's table of elements
     *        takes its IDs from Craft's.
     * @return string[] ANY, UNTOLD or both
     */
    private static function changesToLookOutFor(string $table, bool $isOfElements): array
    {
        $name = self::nameOf($table);
        if (self::isCraftsOwn($name)) {
            $isAny = $name === self::SEARCH || (!$isOfElements && in_array($name, self::OF_ELEMENTS, true));

            return [...($isAny ? [self::ANY] : []), ...(isset(self::NOT_TOLD[$name]) ? [self::UNTOLD] : [])];
        }
        $schema = $name === self::CUSTOMERS ? null : self::schemaOf($table);
        if ($schema === null) {
            return [];
        }
        foreach ($schema->foreignKeys as $key) {
            if (isset($key['id']) && self::nameOf((string) $key[0]) === 'elements' && $isOfElements) {
                // (Orders change all day, and no stored page shows a visitor's own)
                return preg_match(self::ORDERS, $name) === 1 ? [] : [self::UNTOLD];
            }
        }

        return [self::ANY];
    }

    /** Null for a word in the statement that isn't a table */
    private static function schemaOf(string $table): ?TableSchema
    {
        // (Postgres reads a name without quotes as if it were in lower case)
        $db = Craft::$app->getDb();

        return $db->getTableSchema($table) ?? $db->getTableSchema(strtolower($table));
    }

    /** Craft's own tables, and the plugin's: when they change is told */
    private static function isCraftsOwn(string $name): bool
    {
        self::$craftsOwn ??= array_fill_keys(array_map(
            static fn(mixed $constant) => trim((string) $constant, '{%}'),
            (new \ReflectionClass(Table::class))->getConstants(),
        ), true);

        return isset(self::$craftsOwn[$name]) || str_starts_with($name, 'abtestcraft_');
    }

    /** A table's name without the prefix the site gives all of them */
    private static function nameOf(string $table): string
    {
        return strtolower(StringHelper::removeLeft($table, (string) Craft::$app->getDb()->tablePrefix));
    }

    /**
     * What every order writes for each product in it. Commerce tells which products' stock changed, as Craft does when
     * an entry changed. (Before 5.4 it didn't.)
     */
    private static function isStock(string $name, string $sql): bool
    {
        $isIt = $name === 'commerce_inventorytransactions' || ($name === 'commerce_purchasables_stores'
            && preg_match('/\sset\s+[`"]?stock[`"]?\s*=/i', $sql) === 1);
        $commerce = $isIt ? Craft::$app->getPlugins()->getPlugin('commerce') : null;

        return $commerce !== null && version_compare($commerce->getVersion(), '5.4.0', '>=');
    }

    private static function isPageView(): bool
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request
            && $request->getIsSiteRequest()
            && $request->getIsGet()
            && !$request->getIsActionRequest();
    }

    /** Whether someone is changing something on a plugin's (or the site's own) page in the control panel */
    private static function isPluginsControlPanel(): bool
    {
        $request = Craft::$app->getRequest();
        $module = Craft::$app->controller?->module;

        return $request instanceof Request
            && $request->getIsCpRequest()
            && !$request->getIsGet()
            && $module !== null
            && $module !== Craft::$app
            && !$module instanceof ABTestCraft;
    }

    /**
     * What changed can be on any page in ways that can't be seen (many plugins keep what they read in Craft's cache),
     * and whoever changed it looks at the site next. So every page is made again.
     */
    private static function forgetAll(): void
    {
        if (CommittedChanges::isNews(self::class)) {
            TestedPages::forget();
        }
        // ... and once the rest of it is saved
        if (!self::$isToldAtTheEnd) {
            self::$isToldAtTheEnd = true;
            Craft::$app->on(Application::EVENT_AFTER_REQUEST, static fn() => TestedPages::forget());
        }
    }
}
