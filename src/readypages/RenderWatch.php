<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Table;
use craft\elements\db\ElementQuery;
use craft\events\TemplateEvent;
use craft\mutex\Mutex;
use craft\web\Response;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\helpers\VersionBlocks;
use livehand\abtestcraft\log\LoggedErrors;
use livehand\abtestcraft\readypages\own\CsrfToken;
use yii\base\Configurable;
use yii\base\Event;
use yii\db\Connection;
use yii\mutex\DbMutex;

/**
 * Watches a page being made the ordinary way, from before Craft looks up its entry until the request ends:
 * - what it's made from: Craft's cache tags, how long it may be kept, the headers it sends;
 * - what it asks about its visitor (Questions);
 * - whether it does more than show something: write to the database, set a cookie, ask another server. A stored page
 *   does none of that, so such a page is made for each visitor as it always was;
 * - whether something failed: the next visitor may get the page whole.
 *
 * Whatever is done here is done in the middle of the visitor's page, so none of it may break that: safely().
 */
final class RenderWatch
{
    /** What a page view does to these changes nothing for anyone: caches, indexes, the plugin's own counts */
    private const HARMLESS_TABLES = '/^(?:abtestcraft_\w+|cache|phpsessions|sessions|imagetransformindex|resourcepaths'
        . '|deprecationerrors|searchindex\w*|blitz_\w+)$/';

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

    /** The plugin's header the other way round: a page that sets the same one is noticed */
    private const CACHE_CONTROL = 'no-cache, private';
    private const PLUGIN_CACHE_CONTROL = 'private, no-cache';

    /** Craft's for a page with a form token */
    private const TOKENS_CACHE_CONTROL = 'no-cache, no-store, must-revalidate';

    /** How long a page is kept on which something failed, in seconds: it may be whole by then */
    private const LIFE_WITH_ERRORS = 300;

    /** What the clocks of a site's servers may differ by, and a copy of the database be behind by, in seconds */
    public static float $clocksDiffer = 2;
    public static float $copiesBehind = 15;

    /** When what the page is made from began to be read, less that */
    public readonly float $since;

    /** When its visitor asked for it, less the first of them: some of the site's code runs before the page is begun */
    public readonly float $askedSince;

    /** The page as it was made, and in the end as it's sent; null if none was */
    public ?string $html = null;

    /** Whether the site's code did something to it once it was made (responseDone()) */
    public bool $isChangedAtTheEnd = false;

    /** Whether the browser was told that it has the page already (status 304): nothing to learn from */
    public bool $isNotModified = false;

    /** @var string[] What it asked about its visitor (Questions) */
    public array $asked = [];

    /** @var string[] Craft's cache tags of what's on the page */
    public array $tags = [];

    /** How long the page can be kept, as Craft works it out (an entry on it expires, say), in seconds */
    public ?int $duration = null;

    /** Whether Craft's form token took the place of whatever the page said about caches above its form */
    public bool $isOverruled = false;

    /** The response once the page was made, and in the end as it's sent */
    public ?ResponseHeaders $after = null;

    /** How many numbers chance gave the page; null for too many to tell */
    public ?int $drawn = 0;

    /** Whether Craft was asked for the visitor's IP address for it */
    public bool $askedForIp = false;

    /** ... or Commerce asked, which notes it in the cart whenever a page shows that: whether others did can't be told */
    public bool $cartAskedForIp = false;

    /** Whether something failed on it, by the errors in Craft's log: a picture that can't be made just then is missing */
    public bool $hasErrors = false;

    /** @var array<string, ReadStatement> What was read from the database for it, by the statements' text */
    private array $statements = [];

    /** Whether orders were looked for other than by a number, as Commerce looks for the visitor's cart */
    private ?bool $hasOrders = null;

    private ?string $problem = null;
    private int $pages = 0;
    private Chance $chance;

    /** How many of the statements the page itself took */
    private int $statementsOfPage = 0;

    /** (What failed as the site started has nothing to do with the page) */
    private readonly LoggedErrors $errors;

    private bool $isResponseDone = false;

    /** @var list<array{string, string, \Closure}> What's listened to until stop(): class, event, handler */
    private array $listeners = [];

    /**
     * @param ResponseHeaders $before What the response said before anything was done for the page
     * @param Questions $questions What's asked of the visitor: listened to until the page is sent
     * @param bool $mayCall Whether the site says that asking other servers needn't be done for each visitor
     */
    public function __construct(
        private readonly ResponseHeaders $before,
        public readonly Questions $questions,
        private readonly bool $mayCall = false,
    ) {
        $begun = microtime(true);
        $this->errors = new LoggedErrors($begun);
        $startUp = StartUp::handOver();
        $db = Craft::$app->getDb();
        // (Opened now: Craft picks one of several by chance)
        $hasCopies = $db->getSlave(false) !== null;
        $this->since = ($startUp->since ?? $begun) - ($hasCopies ? self::$copiesBehind : self::$clocksDiffer);
        $this->askedSince = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) - self::$clocksDiffer;

        if (WatchedCommand::install()) {
            WatchedCommand::$listener = function (string $sql, array $values, int $age): void {
                $this->safely(fn() => $this->sawStatement($sql, $values, $age));
            };
        } else {
            $this->problem = 'command';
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

        if ($startUp === null) {
            CollectedTags::start();
        }
        foreach ($startUp?->statements() ?? [] as $statement) {
            $this->safely(fn() => $this->readWith($statement));
        }
        $this->problem ??= $startUp?->hasFailed ? 'watch' : null;
        $this->chance = new Chance(UsedFiles::startChance());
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
        // Before any other that's told the response is ready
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
        $this->errors->stop();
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
        // (Craft puts a job in its queue for each of them, which would be the reason otherwise)
        if ($this->hasImagesToMake()) {
            return SeenPages::PAUSED_FOR_IMAGES;
        }
        $this->problem ??= $this->isResponseDone ? null : 'content';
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

    /** Images on the page are still to be made: once they are, their addresses are others */
    private function hasImagesToMake(): bool
    {
        return preg_match('~assets\\\\*/generate-transform~', (string) $this->html) === 1;
    }

    /** Something says how long the page is right, in seconds, or doesn't */
    public function endsAfter(?int $lifetime): void
    {
        $this->duration = $lifetime === null ? $this->duration : min($this->duration ?? $lifetime, $lifetime);
    }

    /** @return ReadStatement[] What was read from the database for it */
    public function statements(): array
    {
        return array_values($this->statements);
    }

    private function pageMade(TemplateEvent $event): void
    {
        if ($this->html !== null) {
            return;
        }
        $this->html = $event->output;
        $this->asked = $this->questions->asked();
        $this->statementsOfPage = count($this->statements);
        $this->drawn = $this->chance->drawn();
        $this->chance = $this->chance->next();
        $this->stopCollecting();
        $this->checkIp();
        $this->checkLog();
    }

    /** What's done to the page from here on (Craft adds a script that runs its queue) is done to a stored one too */
    private function responseReady(): void
    {
        $this->checkCacheControl((string) $this->html);
        $this->checkResponse();
        if (Craft::$app->getResponse()->content !== $this->html) {
            $this->problem ??= 'content';
        }
        // On an interface of Yii's, whose handlers run after those on any class: when all of it is done
        $this->listen(Configurable::class, Response::EVENT_AFTER_PREPARE, function (Event $event): void {
            if ($event->sender === Craft::$app->getResponse()) {
                $this->responseDone();
            }
        });
    }

    /**
     * If any of it changed the page, that's compared and stored as it's sent now, and goes by what this took too. The
     * same can't be done to a stored one: what it takes is often collected while the page is made (the styles of its
     * components, the hashes of its scripts for a Content Security Policy). ReadyPage puts it back as it was.
     */
    private function responseDone(): void
    {
        $this->isResponseDone = true;
        Questions::$listener = null;
        $this->checkLog();
        $drawn = $this->chance->drawn();
        $response = Craft::$app->getResponse();
        if ($response->getStatusCode() === 304) {
            $this->isNotModified = true;

            return;
        }
        $headers = ResponseHeaders::now();
        $html = $headers->uncompressed((string) $response->content);
        if ($html === $this->html && $this->after !== null && $headers->saySameAs($this->after, $this->before)) {
            return;
        }

        $this->isChangedAtTheEnd = true;
        $this->html = (string) $html;
        if ($this->html === '') {
            $this->problem ??= 'content';
        }
        if ($headers->get('cache-control') !== self::PLUGIN_CACHE_CONTROL) {
            $this->checkCacheControl($this->html);
        }
        $this->checkResponse();
        $this->asked = $this->questions->asked();
        $this->checkIp();
        $this->drawn = $this->drawn === null || $drawn === null ? null : $this->drawn + $drawn;
        if ($this->hasReadElements(array_slice($this->statements(), $this->statementsOfPage))) {
            $this->tags = [...$this->tags, ...StartUp::allElements()];
        }
    }

    /** @param ReadStatement[] $statements */
    private function hasReadElements(array $statements): bool
    {
        $elements = Craft::$app->getDb()->getSchema()->getRawTableName(Table::ELEMENTS);
        $tables = array_map(static fn(ReadStatement $statement) => $statement->tables(), $statements);

        return in_array($elements, array_merge([], ...$tables), true);
    }

    private function checkIp(): void
    {
        $wasAsked = VisitorIp::wasAsked();
        $this->cartAskedForIp = $wasAsked && ShoppingCart::wasFetched();
        $this->askedForIp = $wasAsked && !$this->cartAskedForIp;
    }

    private function checkLog(): void
    {
        if ($this->errors->isAny()) {
            $this->hasErrors = true;
            $this->endsAfter(self::LIFE_WITH_ERRORS);
        }
    }

    private function checkResponse(): void
    {
        $response = Craft::$app->getResponse();
        if ($response->getStatusCode() !== 200 || $response->stream !== null) {
            $this->problem ??= 'status';
        }
        $this->after = ResponseHeaders::now();
        // `{% expires in 5 minutes %}`: that's how long it's right
        $this->endsAfter(ResponseHeaders::ageIn($this->after->get('cache-control')));
        if (preg_match('/\b(?:cookie|authorization)\b|\*/i', $this->after->get('vary')) === 1) {
            $this->problem ??= 'vary';
        }
        if (preg_match('~^text/html\s*;\s*charset="?utf-8"?\s*$~i', $this->after->get('content-type')) !== 1) {
            $this->problem ??= 'type';
        }
    }

    /** A page that says it's for one visitor only. (Craft's form token makes a page say so by itself.) */
    private function checkCacheControl(string $html): void
    {
        $says = ResponseHeaders::now()->get('cache-control');
        if ($says === self::CACHE_CONTROL) {
            Craft::$app->getResponse()->getHeaders()->set('Cache-Control', self::PLUGIN_CACHE_CONTROL);

            return;
        }
        $this->isOverruled = $says === self::TOKENS_CACHE_CONTROL && CsrfToken::isIn($html);
        $isBlitz = $says === ABTestCraft::getInstance()->pageCache->getBlitzCacheControl();
        if (preg_match('/\b(?:private|no-store)\b/i', $says) === 1 && !$isBlitz && !$this->isOverruled) {
            $this->problem ??= 'private';
        }
    }

    /** @param array<int|string, mixed> $values */
    private function sawStatement(string $sql, array $values, int $age): void
    {
        if ($this->problem !== null) {
            return;
        }
        $tables = isset($this->statements[$sql]) ? [] : Sql::writtenTables($sql);
        if ($tables === []) {
            $statement = $this->statements[$sql] ?? new ReadStatement($sql);
            $statement->sentWith($values, $age);
            $this->readWith($statement);
        }
        // (`public.sessions` comes as `sessions` too)
        foreach (preg_grep('/\./', $tables, PREG_GREP_INVERT) ?: [] as $table) {
            $name = OtherTables::nameOf($table);
            if (preg_match(self::HARMLESS_TABLES, $name) !== 1) {
                $this->problem ??= 'write ' . ($table === '' ? Sql::verb($sql) : ltrim($name, '.'));
            }
        }
    }

    private function readWith(ReadStatement $statement): void
    {
        $this->problem ??= Sql::isByChance($statement->sql) ? 'chance' : null;
        $this->statements[$statement->sql] = $statement;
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
        $collected = CollectedTags::stop();
        if ($collected === null) {
            $this->problem ??= 'tags';

            return;
        }
        ['tags' => $tags, 'duration' => $this->duration] = $collected;
        // (Stored pages are for visitors without a cart: what others put in theirs is on none of them)
        $isTheirCart = $this->hasOrders === false && !in_array(VersionBlocks::ORDERS, $tags, true);
        $left = [VersionBlocks::ORDERS, ...($isTheirCart ? [ShoppingCart::TAG] : [])];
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
