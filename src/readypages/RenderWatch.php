<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Command;
use craft\events\TemplateEvent;
use craft\helpers\StringHelper;
use craft\web\Response;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\readypages\own\CsrfToken;
use yii\base\Event;

/**
 * Watches a page being made the ordinary way, from before Craft looks up its entry until the request ends:
 * - what it's made from: Craft's cache tags, how long it may be kept, the headers it sends;
 * - whether it does more than show something: write to the database, set a cookie, ask another server. A stored page
 *   does none of that, so such a page is made for each visitor as it always was.
 */
final class RenderWatch
{
    /** What a page view does to these changes nothing for anyone: caches, indexes, the plugin's own counts */
    private const HARMLESS_TABLES = '/^(?:abtestcraft_\w+|cache|phpsessions|sessions|imagetransformindex|resourcepaths'
        . '|deprecationerrors|searchindex\w*|blitz_\w+|logs?)$/';

    private const HARMLESS_STATEMENTS = '/^[\s(]*+(?:select|show|set|savepoint|release|rollback|begin|start|commit'
        . '|explain|describe|values)\b/i';

    private const WRITE = '/\b(?:insert\s+(?:ignore\s+)?into|replace\s+into|merge\s+into|update|delete\s+from'
        . '|truncate(?:\s+table)?)\s+(?:only\s+)?((?:[`"\w]+\.)?[`"\w]+)/i';

    /** Classes there's no other reason to load than to ask another server */
    private const CALLS = ['GuzzleHttp\Handler\EasyHandle', 'Symfony\Component\HttpClient\Response\CurlResponse'];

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

    private ?string $problem = null;
    private int $pages = 0;
    private readonly Chance $chance;
    private ?\Closure $pageMade = null;

    /** @param ResponseHeaders $before What the response said before anything was done for the page */
    public function __construct(private readonly ResponseHeaders $before)
    {
        $db = Craft::$app->getDb();
        // (Opened now: Craft picks one of several by chance)
        $hasCopies = $db->getSlave(false) !== null;
        $this->since = microtime(true) - ($hasCopies ? self::$copiesBehind : self::$clocksDiffer);

        $driver = (string) $db->getDriverName();
        if (in_array($db->commandMap[$driver] ?? null, [Command::class, WatchedCommand::class], true)) {
            $db->commandMap[$driver] = WatchedCommand::class;
            WatchedCommand::$listener = $this->sawStatement(...);
        } else {
            $this->problem = 'database';
        }
        // (Used before the page is even begun: what the page itself does with it can't be told)
        $this->checkClasses();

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
        $this->checkCacheControl('');
        // On Yii's class, whose handlers run after the ones on Craft's: the page as it's sent
        $this->pageMade = $this->pageMade(...);
        Event::on(\yii\base\View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, $this->pageMade);
        // Before any other that's told the response is ready: those are told of a stored page too
        Craft::$app->getResponse()->on(Response::EVENT_AFTER_PREPARE, $this->responseReady(...), null, false);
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
        // (Without one, Yii would take everyone's off)
        if ($this->pageMade !== null) {
            Event::off(\yii\base\View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, $this->pageMade);
        }
        if ($this->html === null) {
            $this->stopCollecting();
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

    private function pageMade(TemplateEvent $event): void
    {
        if ($this->html !== null) {
            return;
        }
        $this->html = $event->output;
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
        if (preg_match(self::HARMLESS_STATEMENTS, $sql) === 1) {
            $this->problem = preg_match('/\brand(?:om)?\s*\(/i', $sql) === 1 ? 'chance' : null;

            return;
        }
        $isWrite = preg_match(self::WRITE, $sql, $found) === 1;
        $name = explode('.', strtr($found[1] ?? '', ['`' => '', '"' => '']));
        $table = StringHelper::removeLeft((string) end($name), (string) Craft::$app->getDb()->tablePrefix);
        if (!$isWrite && preg_match('/^[\s(]*+with\b/i', $sql) === 1) {
            return;
        }
        if (preg_match(self::HARMLESS_TABLES, $table) !== 1) {
            $this->problem = 'write ' . ($table === '' ? strtolower(strtok(trim($sql), " \n\t(") ?: '') : $table);
        }
    }

    private function checkClasses(): void
    {
        foreach (self::CALLS as $class) {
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
        $this->tags = array_values(array_diff($tags, [self::MARK]));
    }

    /** Ours, Craft's for its form token, an empty session, a number for a cart that doesn't exist yet */
    private static function isExpectedCookie(string $name): bool
    {
        return str_starts_with($name, '_abtestcraft_')
            || $name === Craft::$app->getRequest()->csrfParam
            || $name === Craft::$app->getSession()->getName()
            || ($name === ShoppingCart::cookieName() && !isset($_COOKIE[$name]));
    }
}
