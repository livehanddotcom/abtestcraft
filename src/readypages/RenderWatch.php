<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\elements\db\ElementQuery;
use craft\events\TemplateEvent;
use craft\helpers\StringHelper;
use craft\mutex\Mutex;
use craft\web\Response;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\helpers\VersionBlocks;
use livehand\abtestcraft\readypages\own\CsrfToken;
use yii\base\Event;
use yii\db\Connection;
use yii\mutex\DbMutex;

/**
 * Watches a page being made the ordinary way, from before Craft looks up its entry until the request ends:
 * - what it's made from: Craft's cache tags, how long it may be kept, the headers it sends;
 * - what it asks about its visitor (Questions);
 * - whether it does more than show something: write to the database, set a cookie, ask another server. A stored page
 *   does none of that, so such a page is made for each visitor as it always was.
 *
 * Whatever is done here is done in the middle of the visitor's page, so none of it may break that: safely().
 */
final class RenderWatch
{
    /** What a page view does to these changes nothing for anyone: caches, indexes, the plugin's own counts */
    private const HARMLESS_TABLES = '/^(?:abtestcraft_\w+|cache|phpsessions|sessions|imagetransformindex|resourcepaths'
        . '|deprecationerrors|searchindex\w*|blitz_\w+|logs?)$/';

    /** Classes there's no other reason to load than to ask another server, or to tell it of the visit */
    private const CALLS = [
        'GuzzleHttp\Handler\EasyHandle', 'Symfony\Component\HttpClient\Response\CurlResponse', 'MatomoTracker',
        'PiwikTracker', 'FacebookAds\Http\Client', 'Segment\Client', 'Mixpanel',
    ];

    /** ... or to look up where an IP address is */
    private const PLACES = [
        'MaxMind\Db\Reader', 'GeoIp2\Database\Reader', 'GeoIp2\WebService\Client', 'IP2Location\Database',
        'geoiprecord',
    ];

    /** In our own collection of cache tags, to tell it from someone else's */
    private const MARK = 'abtestcraft.watch';

    /** The plugin's header the other way round: a page that sets the same one is noticed */
    private const CACHE_CONTROL = 'no-cache, private';
    private const PLUGIN_CACHE_CONTROL = 'private, no-cache';

    /** What the clocks of a site's servers may differ by, and a copy of the database be behind by, in seconds */
    public static float $clocksDiffer = 2;
    public static float $copiesBehind = 15;

    /** When the page was begun, less that */
    public readonly float $since;

    /** When its visitor asked for it, less the first of them: some of the site's code runs before the page is begun */
    public readonly float $askedSince;

    /** The page as it was made; null if none was */
    public ?string $html = null;

    /** @var string[] Craft's cache tags of what's on the page */
    public array $tags = [];

    /** How long the page can be kept, as Craft works it out (an entry on it expires, say), in seconds */
    public ?int $duration = null;

    /** The response once the page was made */
    public ?ResponseHeaders $after = null;

    /** How many numbers chance gave the page; null for too many to tell */
    public ?int $drawn = 0;

    /** Whether Craft was asked for the visitor's IP address for it */
    public bool $askedForIp = false;

    /** @var array<string, true> What was read from the database for it, by statement */
    private array $statements = [];

    /** Whether orders were looked for other than by a number, as Commerce looks for the visitor's cart */
    private ?bool $hasOrders = null;

    private ?string $problem = null;
    private int $pages = 0;
    private readonly Chance $chance;

    /** @var list<array{string, string, \Closure}> What's listened to until stop(): class, event, handler */
    private array $listeners = [];

    /**
     * @param ResponseHeaders $before What the response said before anything was done for the page
     * @param Questions $questions What's asked of the visitor: listened to until the page is made
     * @param bool $mayCall Whether the site says that asking other servers needn't be done for each visitor
     */
    public function __construct(
        private readonly ResponseHeaders $before,
        public readonly Questions $questions,
        private readonly bool $mayCall = false,
    ) {
        $db = Craft::$app->getDb();
        // (Opened now: Craft picks one of several by chance)
        $hasCopies = $db->getSlave(false) !== null;
        $this->since = microtime(true) - ($hasCopies ? self::$copiesBehind : self::$clocksDiffer);
        $this->askedSince = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) - self::$clocksDiffer;

        if (WatchedCommand::install()) {
            WatchedCommand::$listener = function (string $sql): void {
                $this->safely(fn() => $this->sawStatement($sql));
            };
        } else {
            $this->problem = 'database';
        }
        // (Used before the page is even begun: what the page itself does with it can't be told)
        $this->checkClasses();
        $this->listen(
            Connection::class,
            Connection::EVENT_AFTER_OPEN,
            fn(Event $event) => $this->checkConnection($event->sender),
        );
        $this->listen(ShoppingCart::QUERY, ElementQuery::EVENT_AFTER_PREPARE, function (Event $event): void {
            $this->hasOrders = ($this->hasOrders ?? false) || empty($event->sender->number);
        });

        $elements = Craft::$app->getElements();
        $elements->startCollectingCacheInfo();
        $elements->collectCacheTags([self::MARK]);
        $this->chance = new Chance();
    }

    /** A page template is about to render, and the plugin hasn't done anything for it yet */
    public function pageBegins(): void
    {
        if ($this->pages++ > 0) {
            $this->problem ??= 'pages';

            return;
        }
        $this->safely(fn() => $this->checkCacheControl(''));
        // On Yii's class, whose handlers run after the ones on Craft's: the page as it's sent
        $this->listen(\yii\base\View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, $this->pageMade(...));
        // Before any other that's told the response is ready: those are told of a stored page too
        $isReady = fn() => $this->safely($this->responseReady(...));
        Craft::$app->getResponse()->on(Response::EVENT_AFTER_PREPARE, $isReady, null, false);
    }

    /** The plugin has chosen the version, and said that no cache may share the page */
    public function versionChosen(): void
    {
        $headers = Craft::$app->getResponse()->getHeaders();
        if ($this->pages === 1 && $headers->get('Cache-Control') === self::PLUGIN_CACHE_CONTROL) {
            $headers->set('Cache-Control', self::CACHE_CONTROL);
        }
    }

    public function stop(): void
    {
        WatchedCommand::$listener = null;
        Questions::$listener = null;
        foreach ($this->listeners as [$class, $event, $handler]) {
            Event::off($class, $event, $handler);
        }
        $this->listeners = [];
        if ($this->html === null) {
            $this->safely(fn() => $this->stopCollecting());
        }
    }

    /** What the page did that a stored one wouldn't, or null. Once the request is over. */
    public function problem(): ?string
    {
        if ($this->html === null) {
            return $this->problem ?? 'noPage';
        }
        $this->problem ??= $this->after === null ? 'content' : null;
        $this->checkClasses();
        foreach (Craft::$app->getComponents(false) as $component) {
            $this->checkConnection($component);
        }
        $this->problem ??= PageRequest::sessionHasContent() ? 'session' : null;
        foreach (array_diff(ResponseHeaders::now()->cookies, $this->before->cookies) as $cookie) {
            $this->problem ??= self::isExpectedCookie($cookie) ? null : "cookie $cookie";
        }

        return $this->problem;
    }

    /** Whether images on the page are still to be made: once they are, their addresses are others */
    public function isUnfinished(): bool
    {
        return preg_match('~assets\\\\*/generate-transform~', (string) $this->html) === 1;
    }

    /** @return string[] What was read from the database for it */
    public function statements(): array
    {
        return array_map('strval', array_keys($this->statements));
    }

    private function pageMade(TemplateEvent $event): void
    {
        if ($this->html !== null) {
            return;
        }
        $this->html = $event->output;
        Questions::$listener = null;
        $this->drawn = $this->chance->drawn();
        $this->stopCollecting();
        // (Commerce notes it in the cart whenever a page shows that)
        $this->askedForIp = VisitorIp::wasAsked() && !ShoppingCart::wasFetched();
    }

    private function responseReady(): void
    {
        $response = Craft::$app->getResponse();
        if ($response->getStatusCode() !== 200 || $response->stream !== null) {
            $this->problem ??= 'status';
        }
        // (What's done to it from here on, as Craft adds a script that runs its queue, is done to a stored page too)
        if ($response->content !== $this->html) {
            $this->problem ??= 'content';
        }
        $this->checkCacheControl((string) $this->html);
        $this->after = ResponseHeaders::now();
        // `{% expires in 5 minutes %}`: that's how long it's right
        preg_match_all('/\b(?:s-)?max-?age\s*=\s*"?(\d+)/i', $this->after->get('cache-control'), $ages);
        foreach (array_filter(array_map('intval', $ages[1])) as $age) {
            $this->duration = min($this->duration ?? $age, $age);
        }
        if (preg_match('/\b(?:cookie|authorization)\b|\*/i', $this->after->get('vary')) === 1) {
            $this->problem ??= 'vary';
        }
        if (preg_match('~^text/html\s*;\s*charset="?utf-8"?\s*$~i', $this->after->get('content-type')) !== 1) {
            $this->problem ??= 'type';
        }
    }

    /** A page that says it's for one visitor only. (Craft's form token makes a page say `no-store` by itself.) */
    private function checkCacheControl(string $html): void
    {
        $says = ResponseHeaders::now()->get('cache-control');
        if ($says === self::CACHE_CONTROL) {
            Craft::$app->getResponse()->getHeaders()->set('Cache-Control', self::PLUGIN_CACHE_CONTROL);

            return;
        }
        $isBlitz = $says === ABTestCraft::getInstance()->pageCache->getBlitzCacheControl();
        if (preg_match('/\b(?:private|no-store)\b/i', $says) === 1 && !$isBlitz && !CsrfToken::isIn($html)) {
            $this->problem ??= 'private';
        }
    }

    private function sawStatement(string $sql): void
    {
        if ($this->problem !== null) {
            return;
        }
        $tables = Sql::writtenTables($sql);
        if ($tables === []) {
            $this->problem = Sql::isByChance($sql) ? 'chance' : null;
            $this->statements[$sql] = true;
        }
        foreach ($tables as $table) {
            $table = StringHelper::removeLeft($table, (string) Craft::$app->getDb()->tablePrefix);
            if (preg_match(self::HARMLESS_TABLES, $table) !== 1) {
                $this->problem ??= 'write ' . ($table === '' ? Sql::verb($sql) : $table);
            }
        }
    }

    /** Another database than Craft's was asked for something: when that changes, nothing tells */
    private function checkConnection(mixed $connection): void
    {
        if ($this->problem !== null || !$connection instanceof Connection || !$connection->getIsActive()) {
            return;
        }
        $db = Craft::$app->getDb();
        $copies = [...$db->slaves, ...$db->masters, $db->slaveConfig, $db->masterConfig];
        $isCrafts = $connection === $db
            || (Craft::$app->has('db2', true) && $connection === Craft::$app->get('db2'))
            || in_array($connection->dsn, array_column($copies, 'dsn'), true)
            || self::isForLocks($connection);
        $this->problem = $isCrafts ? null : 'database';
    }

    /** Craft's locks can have a connection of their own, as they always had in its first versions */
    private static function isForLocks(Connection $connection): bool
    {
        $mutex = Craft::$app->getMutex();
        $mutex = $mutex instanceof Mutex ? $mutex->mutex : $mutex;

        return $mutex instanceof DbMutex && $mutex->db === $connection;
    }

    private function listen(string $class, string $name, \Closure $do): void
    {
        $handler = fn(Event $event) => $this->safely(static fn() => $do($event));
        Event::on($class, $name, $handler);
        $this->listeners[] = [$class, $name, $handler];
    }

    /**
     * If it fails (half of the plugin's files can be another version's while it's updated), the visitor gets their page
     * all the same. It just isn't kept.
     */
    private function safely(\Closure $do): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            $this->problem = 'watch';
            FailOpen::log('Watching a page being made', $e);
        }
    }

    private function checkClasses(): void
    {
        foreach ($this->mayCall ? [] : self::CALLS as $class) {
            $this->problem ??= class_exists($class, false) ? 'call' : null;
        }
        foreach (self::PLACES as $class) {
            $this->problem ??= class_exists($class, false) ? 'location' : null;
        }
    }

    private function stopCollecting(): void
    {
        $elements = Craft::$app->getElements();
        if (!$elements->getIsCollectingCacheInfo()) {
            $this->problem ??= 'tags';

            return;
        }
        [$dependency, $this->duration] = $elements->stopCollectingCacheInfo();
        $tags = $dependency->tags ?? [];
        if (!in_array(self::MARK, $tags, true)) {
            // Someone else's, begun after ours and not ended: theirs again
            $elements->startCollectingCacheInfo();
            $elements->collectCacheTags($tags);
            $this->problem ??= 'tags';
        }
        // (Stored pages are for visitors without a cart: what others put in theirs is on none of them)
        $isTheirCart = $this->hasOrders === false && !in_array(VersionBlocks::ORDERS, $tags, true);
        $left = [self::MARK, VersionBlocks::ORDERS, ...($isTheirCart ? [ShoppingCart::TAG] : [])];
        $this->tags = array_values(array_diff($tags, $left));
    }

    /**
     * Ours, Craft's for its form token, an empty session, and the cart's number: Commerce sends that every time a page
     * shows the cart, also when there's nothing in it. (Whoever has something in theirs gets no stored page.)
     */
    private static function isExpectedCookie(string $name): bool
    {
        return str_starts_with($name, '_abtestcraft_')
            || $name === Craft::$app->getRequest()->csrfParam
            || $name === Craft::$app->getSession()->getName()
            || $name === ShoppingCart::cookieName();
    }
}
