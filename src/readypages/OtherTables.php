<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\controllers\TemplatesController;
use craft\db\Table;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\TestedPages;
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
     * What Craft keeps about elements, by table: the column with the ID of the element that's told to have changed when
     * a row does, and others that say whose it is. Craft's cache tags tell of a change, but only a page that asked with
     * an element query has those. A list of years with how many articles each has is often made with a statement of its
     * own. (When a page's blocks are moved, it's the page that is told to have changed.)
     */
    public const OF_ELEMENTS = [
        'elements' => ['id'],
        'elements_sites' => ['elementId'],
        'elements_owners' => ['elementId', 'ownerId', SureConditions::TOLD_BY => 'ownerId'],
        'entries' => ['id', 'primaryOwnerId'],
        'entries_authors' => ['entryId'],
        'users' => ['id'],
        'usergroups_users' => ['userId'],
        'userpermissions_users' => ['userId'],
        'assets' => ['id'],
        'assets_sites' => ['assetId'],
        'categories' => ['id'],
        'tags' => ['id'],
        'globalsets' => ['id'],
        'addresses' => ['id', 'primaryOwnerId'],
        'contentblocks' => ['id', 'primaryOwnerId'],
        'relations' => ['sourceId'],
    ];

    /**
     * ... and what isn't about one of them only: where they are in a structure (when one is moved, the rows of those
     * after it change, too), which folders there are, what's a draft or a revision. An element query has Craft's cache
     * tags for that, a statement of its own has nothing.
     */
    private const OF_SEVERAL = ['structureelements', 'volumefolders', 'drafts', 'revisions'];

    /** The columns that say when an entry goes live and expires, by their table */
    public const DATES_OF_ENTRIES = [Table::ENTRIES => ['postDate', 'expiryDate']];

    /** In a statement of Commerce's, how many there are of a product. Elements only say whether it's deleted. */
    private const STOCK = '/\binventoryItemId\b/';

    /**
     * What Craft changes there without telling its cache, by the statement: an asset folder's name, which is in its
     * files' addresses; who's in a user group, or has a permission of their own (one that nobody had before is new in a
     * list of them all); and from 5.7 on, who's suspended or isn't active any more. Pages with these elements look out
     * for that too. (Not for all that's written there: someone signed in, a new customer. A name and a picture are here
     * for a site that takes them from somewhere else, past Craft.)
     */
    private const NOT_TOLD = [
        'volumefolders' => '/\bset\b.*\bpath\b/is',
        'usergroups_users' => '/^/',
        'userpermissions_users' => '/^/',
        'userpermissions' => '/^/',
        'users' => '/\bset\b.*[`"\s](?:active|pending|suspended|username|email|(?:full|first|last)name|photoid)[`"]?'
            . '\s*=/is',
    ];

    /**
     * What a page looks out for, after the table's name: any change, those Craft's cache tags don't tell of, and rows
     * that are gone (the database can delete some of the page's own table with them: `ON DELETE CASCADE`)
     */
    private const ANY = '';
    private const UNTOLD = '.untold';
    private const DELETED = '.deleted';

    /** ... and for a list that goes by what's in stock: Commerce only tells of the product that was sold */
    private const IN_STOCK = '.stock';

    /**
     * ... and in place of a name: something else than Craft wrote to any of its tables about elements, as a site's own
     * import can do, for which there are no cache tags. With a plugin's class after it: only about elements like that.
     */
    private const PAST_CRAFT = 'elements.pastCraft';

    /** ... or, for a list that goes by other elements than those in it, any of the site's changed: CommittedChanges */
    public const ANOTHER = 'elements.another';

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

    /** How many there are of each product, among other things */
    private const STOCKS = 'commerce_purchasables_stores';

    /** Commerce's prices, one by one. (The rules they're made by have the same dates.) */
    private const PRICES = 'commerce_catalogpricing';

    /** What a shop works on all day in the control panel: no setting that could change every page */
    private const ORDERS = '/^commerce_(?:orders|order(?:adjustments|histories|notices)|lineitems|transactions'
        . '|customers|subscriptions|paymentsources|\w+_discountuses)$/';

    /** @var array<string, bool>|null */
    private static ?array $craftsOwn = null;

    private static bool $isTelling = false;

    /**
     * @param ReadStatement[] $statements What a page asked the database
     * @return string[] The cache tags to look out for: those of tables, and Craft's of elements asked for by their IDs
     */
    public static function in(array $statements): array
    {
        [$looksOutFor, $elements] = [[], []];
        foreach ($statements as $statement) {
            $ids = self::elementsIn($statement);
            foreach ($statement->tables() as $table) {
                array_push($looksOutFor, ...self::changesOf($table, $ids !== null, $statement->isOfQuery));
                // (Commerce's queries read this one for every product, but the stock only to go by it)
                $mayAskForStock = !$statement->isOfQuery || preg_match('/\bstock\b/i', $statement->sql) === 1;
                if ($mayAskForStock && self::nameOf($table) === self::STOCKS) {
                    $looksOutFor[] = $table . self::IN_STOCK;
                }
            }
            foreach ($statement->joined?->added() ?? [] as $table) {
                array_push($looksOutFor, ...self::changesOf($table, false, false));
            }
            foreach ($statement->joined?->ofOthers() ?? [] as $table) {
                array_push($looksOutFor, ...self::changesOf($table, false, true));
            }
            array_push($elements, ...$ids ?? []);
        }
        $ofElements = array_map(static fn(int $id) => "element::$id", array_unique($elements));

        return [...self::tags(array_unique($looksOutFor)), ...$ofElements];
    }

    /**
     * @param string[] $tags Craft's cache tags of a page
     * @return string[] Those for what plugins' elements that are on it write about themselves
     */
    public static function ofPluginsElements(array $tags): array
    {
        $kinds = preg_grep('/^element::(?!craft\\\\elements\\\\)[a-z_][\w\\\\]*$/i', $tags) ?: [];

        return self::tags(array_map(
            static fn(string $tag) => self::PAST_CRAFT . '.' . substr($tag, strlen('element::')),
            array_values($kinds),
        ));
    }

    /**
     * @param string[] $tables
     * @return string[]
     */
    public static function tags(array $tables): array
    {
        return array_map(static fn(string $table) => self::TAG . strtolower($table), $tables);
    }

    /** @return int[]|null The elements it asked for by their IDs; null if what it read can be about any */
    private static function elementsIn(ReadStatement $statement): ?array
    {
        $columns = [];
        foreach ($statement->isOfQuery ? [] : $statement->tables() as $table) {
            $name = self::nameOf($table);
            $isPlugins = !self::isCraftsOwn($name) && self::isOfElements(self::schemaOf($table));
            $columns[$table] = $isPlugins ? ['id', 'primaryOwnerId'] : self::OF_ELEMENTS[$name] ?? [];
        }
        $columns = array_filter($columns);
        $isStock = count($columns) === 1 && self::nameOf((string) key($columns)) === 'elements'
            && preg_match(self::STOCK, $statement->sql) === 1;

        return $isStock ? [] : $statement->elementIds($columns);
    }

    /**
     * The tables a page was read from that say when something begins or ends: an entry, an offer, a product, an event
     *
     * @param ReadStatement[] $statements What a page asked the database
     * @return array<string, string[]> Their columns with a date and time
     */
    public static function withDates(array $statements): array
    {
        $dates = [];
        $tables = array_map(static fn(ReadStatement $statement) => $statement->tables(), $statements);
        foreach (array_unique(array_merge([], ...$tables)) as $table) {
            $name = self::nameOf($table);
            if ($name === 'entries') {
                $dates += self::DATES_OF_ENTRIES;
            }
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
            CommittedChanges::failed('Dropping pages made from a changed table', $e);
        } finally {
            self::$isTelling = false;
        }
    }

    private static function tell(string $table, string $sql, string $sender): void
    {
        if ($table === '') {
            // (Not in a page view: a site that calls its database's own procedures there does so every time)
            if (Sql::changesAny($sql) && !self::isPageView()) {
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
        $isTold = $isCrafts
            ? !isset(self::OF_ELEMENTS[$name]) && !isset(self::NOT_TOLD[$name])
                && !in_array($name, [...self::OF_SEVERAL, self::SEARCH], true)
            : ($sender === Sender::CRAFT || Sender::isCommerce($sender)) && self::isStock($name, $sql);
        if ($isTold) {
            if ($name === self::STOCKS) {
                CommittedChanges::of(self::tags([$table . self::IN_STOCK])[0], false);
            }

            return;
        }
        if ($isCrafts && $sender === Sender::PLUGIN) {
            CommittedChanges::of(self::VARIANTS, true);
        }
        // (Craft writes to some of them in other places too: what matters of that is in the list)
        $isPastCraft = isset(self::OF_ELEMENTS[$name]) && !isset(self::NOT_TOLD[$name])
            && !in_array($sender, [Sender::CRAFT, Sender::PLUGIN], true);
        if ($isPastCraft) {
            $kind = in_array($sender, [Sender::OTHER, Sender::COMMERCE], true) ? '' : ".$sender";
            CommittedChanges::of(self::tags([self::PAST_CRAFT . $kind])[0], !self::isPageView());
        }
        $isOrders = preg_match(self::ORDERS, $name) === 1;
        $isUntold = isset(self::NOT_TOLD[$name])
            ? preg_match(self::NOT_TOLD[$name], $sql) === 1
            : !$isCrafts && !$isOrders && $sender !== Sender::CRAFT;
        $changes = array_keys(array_filter([
            $table . self::ANY => true,
            $table . self::UNTOLD => $isUntold,
            $table . self::DELETED => !$isCrafts && Sql::canDelete($sql),
        ]));
        foreach (self::tags($changes) as $tag) {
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
     * @param bool $isOfElements Whether it was read for elements that the page has the cache tags of
     * @param bool $isOfQuery Whether an element query did, by itself
     * @return string[] The table's name with ANY or UNTOLD, others' with DELETED, PAST_CRAFT, ANOTHER
     */
    private static function changesOf(string $table, bool $isOfElements, bool $isOfQuery): array
    {
        $name = self::nameOf($table);
        if (self::isCraftsOwn($name)) {
            $isAbout = isset(self::OF_ELEMENTS[$name]);

            return array_keys(array_filter([
                $table . self::ANY => match (true) {
                    $name === self::SEARCH => true,
                    in_array($name, self::OF_SEVERAL, true) => !$isOfQuery,
                    default => $isAbout && !$isOfElements && !$isOfQuery,
                },
                self::ANOTHER => $isOfQuery && !$isOfElements,
                $table . self::UNTOLD => isset(self::NOT_TOLD[$name]),
                self::PAST_CRAFT => $isAbout,
            ]));
        }
        $schema = $name === self::CUSTOMERS ? null : self::schemaOf($table);
        if ($schema === null) {
            return [];
        }
        $deleted = array_map(static fn(string $parent) => $parent . self::DELETED, self::parentsOf($schema));
        if ($isOfElements && self::isOfElements($schema)) {
            // (Orders change all day, and no stored page shows a visitor's own)
            return preg_match(self::ORDERS, $name) === 1 ? [] : [$table . self::UNTOLD, ...$deleted];
        }

        return [$table . self::ANY, ...$deleted];
    }

    /**
     * The tables whose rows can take some of this one's with them when they're deleted, and those that can take them.
     * (Craft tells of its own.)
     *
     * @param string[] $known
     * @return string[]
     */
    private static function parentsOf(?TableSchema $schema, array $known = []): array
    {
        foreach ($schema->foreignKeys ?? [] as $key) {
            $parent = (string) $key[0];
            $name = self::nameOf($parent);
            $isLeftOut = self::isCraftsOwn($name) || preg_match(self::ORDERS, $name) === 1;
            if (!$isLeftOut && !in_array($parent, $known, true)) {
                $known = self::parentsOf(self::schemaOf($parent), [...$known, $parent]);
            }
        }

        return $known;
    }

    /** Whether it's a plugin's table for elements of its own, which take their IDs from Craft's */
    private static function isOfElements(?TableSchema $schema): bool
    {
        foreach ($schema->foreignKeys ?? [] as $key) {
            if (isset($key['id']) && self::nameOf((string) $key[0]) === 'elements') {
                return true;
            }
        }

        return false;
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

    /**
     * What Craft or a plugin calls a table: its name without the prefix the site gives all of them. One that hasn't got
     * that, or that's in another schema, is none of theirs, even if it's called the same: it has a `.` in front.
     */
    public static function nameOf(string $table): string
    {
        $prefix = (string) Craft::$app->getDb()->tablePrefix;
        $isTheirs = !str_contains($table, '.') && stripos($table, $prefix) === 0;

        return strtolower($isTheirs ? substr($table, strlen($prefix)) : ".$table");
    }

    /**
     * What every order writes for each product in it. Commerce tells which products' stock changed, as Craft does when
     * an entry changed. (Before 5.4 it didn't. And nothing tells of what a site's own import writes there.)
     */
    private static function isStock(string $name, string $sql): bool
    {
        $isIt = $name === 'commerce_inventorytransactions' || ($name === self::STOCKS
            && preg_match('/\sset\s+[`"]?stock[`"]?\s*=/i', $sql) === 1);
        $commerce = $isIt ? Craft::$app->getPlugins()->getPlugin('commerce') : null;

        return $commerce !== null && version_compare($commerce->getVersion(), '5.4.0', '>=');
    }

    /**
     * Whether a page is being shown, and nothing more. (An import can be started by opening an address of the site's
     * own, as a scheduled job does: then a controller of its own is at work, not Craft's for pages or a template.)
     */
    private static function isPageView(): bool
    {
        $request = Craft::$app->getRequest();
        $controller = Craft::$app->controller;

        return $request instanceof Request
            && $request->getIsSiteRequest()
            && ($request->getIsGet() || $request->getIsHead())
            && !$request->getIsActionRequest()
            && ($controller === null
                || $controller instanceof TemplatesController
                || Craft::$app->getView()->getIsRenderingPageTemplate());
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
        SitesTurn::atTheEnd(TestedPages::class, static fn() => TestedPages::forget());
    }
}
