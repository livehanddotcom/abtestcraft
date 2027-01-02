<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\base\Element;
use craft\models\Site;
use craft\web\Request;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\ShareLinksService;
use livehand\abtestcraft\services\VisitorFilterService;
use yii\web\Cookie;

/**
 * A plain view of a tested page: which page it is, and what about the visitor could change it. Worked out before Craft
 * looks up the page.
 */
final class PageRequest
{
    /** Raised when what's stored has another form or meaning: pages stored before are then never found */
    private const FORMAT = 5;

    /**
     * @param int $testId The page's test; negative when it's a page below the tested one
     * @param string $address The page's address, as the visitor has it
     * @param string $key What's stored about this address is found by it
     * @param string[] $secrets The visitor's own values: a page with one of these in it is theirs alone
     * @param string|null $refusal Why they get the page the ordinary way: `cookie x`, `session`
     * @param ResponseHeaders $before What the response said before anything was done for the page
     * @param string[] $harmless What current() was given
     * @param string[] $filesBeforeIp PHP files that had run, if someone had already asked Craft for the visitor's IP
     *        address: that can have been Craft itself, as it looks up who's signed in, or a plugin (AskingCode)
     */
    private function __construct(
        public readonly int $testId,
        public readonly string $address,
        public readonly string $key,
        public readonly string $salt,
        public readonly Visitor $visitor,
        public readonly array $secrets,
        public readonly ?string $refusal,
        public readonly ResponseHeaders $before,
        public readonly int $now,
        private readonly array $harmless,
        public readonly array $filesBeforeIp,
    ) {
    }

    /**
     * Null for anything but a visitor opening the first page of a tested page at its own address
     *
     * @param string[] $harmless Names of cookies, parameters and headers the site says no page is made from; `ip` for
     *        the visitor's IP address, and `call` for what's asked of other servers
     */
    public static function current(array $harmless = []): ?self
    {
        $request = Craft::$app->getRequest();
        $isPageView = $request instanceof Request
            && $request->getIsSiteRequest()
            && $request->getMethod() === 'GET'
            && !$request->getIsActionRequest()
            && $request->getPageNum() === 1
            && empty(Craft::$app->catchAll)
            && Craft::$app->getErrorHandler()->exception === null;
        if (!$isPageView) {
            return null;
        }
        $filesBeforeIp = VisitorIp::wasAsked() ? get_included_files() : [];
        $site = Craft::$app->getSites()->getCurrentSite();
        $uri = $request->getPathInfo();
        $page = TestedPages::testAt((int) $site->id, $uri);
        if ($page === null || self::isPreview($request)) {
            return null;
        }
        $address = self::address($request, $site);
        $query = self::query($request);
        if ($address === null || $query === null || $request->getRawBody() !== '') {
            return null;
        }

        $before = ResponseHeaders::now();
        $salt = self::salt();
        $headers = $request->getHeaders()->toArray();
        $headers = array_map(static fn($lines) => implode(', ', (array) $lines), $headers);
        $session = Craft::$app->getSession();
        $ip = $request->getUserIP();
        $hash = static fn(string $text): string => substr(hash_hmac('sha256', $text, $salt), 0, 16);
        $who = $hash(implode("\n", [
            $ip,
            explode(',', $headers['x-forwarded-for'] ?? '')[0],
            $headers['user-agent'] ?? '',
            $headers['accept-language'] ?? '',
        ]));
        $common = new CommonHeaders(Craft::$app->getCache(), $salt, $who);
        $signed = array_map(static fn(Cookie $cookie) => $cookie->value, $request->getCookies()->toArray());
        $traits = new Traits(
            $headers,
            array_map(static fn(mixed $value) => is_scalar($value) ? (string) $value : $value, $signed) + $_COOKIE,
            $query,
            $_SERVER,
            $ip,
            array_map(static fn(Site $site) => $site->language, Craft::$app->getSites()->getAllSites()),
            handled: array_filter([
                $session->getName(),
                $request->csrfParam,
                ShoppingCart::cookieName(),
                AssignmentService::VISITOR_ID_COOKIE,
            ]),
            harmless: $harmless,
            // (That's where the page is found: in the key)
            address: [
                $request->getHostInfo(), $request->getHostName(), $request->getAbsoluteUrl(), $request->getUrl(),
            ],
            signed: array_map('strval', array_keys($signed)),
            isMobile: Questions::isMobile($request),
            isCommon: static fn(string $name, string $value): bool => $common->has($name, $value),
        );
        $refusal = $traits->refusal;
        if ($refusal === null && $session->getHasSessionId()) {
            $session->open();
            $refusal = self::sessionHasContent() ? 'session' : null;
        }
        // (Craft asks for the IP address itself when it looks up who's signed in: now, not while the page is made)
        if ($refusal === null && Craft::$app->getUser()->getIdentity() !== null) {
            return null;
        }
        VisitorIp::forget();

        return new self(
            $page[0],
            $address,
            self::keyOf((int) $site->id, $address, ...$page),
            $salt,
            new Visitor(
                $traits->values,
                [$who, ...array_map($hash, $traits->ids)],
                $hash(self::network((string) $ip)),
                $traits->answers,
                $traits->kind(),
                $traits->new,
            ),
            $traits->secrets,
            $refusal,
            $before,
            time(),
            $harmless,
            $filesBeforeIp,
        );
    }

    /** What's known about visitors is kept as fingerprints: this makes them the site's own, for PageStore */
    public static function salt(): string
    {
        return hash_hmac('sha256', 'ABTestCraft ready pages', Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /** Whether the site says that no page depends on this: `ip`, `call`, or a header's, cookie's or parameter's name */
    public function isHarmless(string $name): bool
    {
        return KnownNames::listed($name, $this->harmless) !== null;
    }

    /** The part of the internet an IP address is in: wider than any office */
    private static function network(string $ip): string
    {
        $bytes = (string) @inet_pton($ip);

        return substr($bytes, 0, strlen($bytes) === 4 ? 2 : 4);
    }

    /**
     * Where what's known about an address is kept. Another one after anything that changes every page: Craft's
     * settings, the plugin's, a new version of the site, a change to the test or the pages below it.
     */
    public static function keyOf(int $siteId, string $address, int $testId, string $generation): string
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $values = array_filter(get_object_vars($config), static fn($value) => !is_object($value));
        // (Craft goes by the request's scheme for the second one, and Report's can be another than the visitors')
        unset($values['securityKey'], $values['useSecureCookies']);
        $plugin = ABTestCraft::getInstance();

        return 'abtestcraft.ready.' . md5((string) json_encode([
            self::FORMAT,
            $siteId,
            $address,
            $testId,
            $generation,
            Craft::$app->getInfo()->configVersion,
            $config->buildId,
            Craft::$app->getVersion(),
            $plugin->getVersion(),
            $plugin->getSettings()?->toArray(),
            // (A new version of the site is often put in a folder of its own. On Craft Cloud, its built files are.)
            realpath((string) Craft::getAlias('@config')),
            Craft::getAlias('@artifactBaseUrl', false),
            $values,
        ], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** The same for an address someone was at before. Null when no page in a running test is there (any more). */
    public static function keyAt(Site $site, string $address): ?string
    {
        $path = trim(rawurldecode((string) preg_replace('~^https?://[^/]*|[?#].*$~i', '', $address)), '/');
        $base = self::pathOf($site, '');
        $isOnSite = $base === '' || str_starts_with("$path/", "$base/");
        $uri = $base === '' ? $path : substr($path, strlen($base) + 1);
        $page = $isOnSite ? TestedPages::testAt((int) $site->id, $uri) : null;

        return $page === null ? null : self::keyOf((int) $site->id, $address, ...$page);
    }

    /**
     * Where what's known about a page can be kept, for Report. Which one it is depends on how visitors get there: a
     * site behind a proxy can take their address for one with http, and links can end in a slash.
     *
     * @param string $path As TestedPages has it
     * @return string[]
     */
    public static function keysOf(Site $site, string $path): array
    {
        $page = TestedPages::testAt((int) $site->id, $path);
        if ($page === null) {
            return [];
        }
        $request = Craft::$app->getRequest();
        $origin = $request instanceof Request ? (string) $request->getHostInfo() : '';
        $host = self::hostOf($site) ?? preg_replace('~^https?://~i', '', $origin);
        $path = self::withNormalEscapes('/' . self::pathOf($site, $path === Element::HOMEPAGE_URI ? '' : $path));
        $keys = [];
        foreach (["https://$host$path", "http://$host$path"] as $address) {
            foreach (array_unique([$address, rtrim($address, '/') . '/']) as $either) {
                $keys[] = self::keyOf((int) $site->id, $either, ...$page);
            }
        }

        return $keys;
    }

    /** Whether there's anything in the visitor's session. One that a template only looked into is empty. */
    public static function sessionHasContent(): bool
    {
        $content = $_SESSION ?? [];
        $flash = Craft::$app->getSession()->flashParam;
        if (($content[$flash] ?? null) === []) {
            unset($content[$flash]);
        }

        return $content !== [];
    }

    private static function isPreview(Request $request): bool
    {
        return $request->getIsPreview()
            || $request->getToken() !== null
            || $request->getSiteToken() !== null
            || $request->getQueryParam(ShareLinksService::PREVIEW_PARAM) !== null
            || $request->getQueryParam(VisitorFilterService::PREVIEW_PARAM) !== null;
    }

    /**
     * The page's address as the visitor sees it. Null for another than the site itself uses: on another domain, with
     * `index.php` or a page number in it, or written differently (`//about`, `/%61bout`). There's no end to those.
     */
    private static function address(Request $request, Site $site): ?string
    {
        $origin = (string) $request->getHostInfo();
        $host = self::hostOf($site);
        if ($host !== null && strcasecmp((string) preg_replace('~^https?://~i', '', $origin), $host) !== 0) {
            return null;
        }

        $path = explode('?', $request->getUrl(), 2)[0];
        $expected = self::pathOf($site, $request->getPathInfo());
        $isItsOwn = in_array(rawurldecode($path), ["/$expected", "/$expected/"], true)
            && $request->getFullUri() === $expected
            && self::withNormalEscapes($path) === $path;

        return $isItsOwn ? $origin . $path : null;
    }

    /**
     * The address's parameters as they're written in it. Null when they aren't what Craft gives out: one there twice
     * (only the last counts, but the page's address has both), one that says which page it is, one written so that PHP
     * calls it something else.
     */
    private static function query(Request $request): ?string
    {
        $url = $request->getUrl();
        [, $query] = explode('?', $url, 2) + [1 => null];
        $values = [];
        foreach ($query === null ? [] : explode('&', $query) as $pair) {
            if (preg_match('/^([\w-]+)=(.*)$/s', $pair, $parts) !== 1 || isset($values[$parts[1]])) {
                return null;
            }
            $values[$parts[1]] = urldecode($parts[2]);
        }
        $given = $request->getQueryParamsWithoutPath();
        ksort($values);
        ksort($given);

        return $values === $given && $url === ($_SERVER['REQUEST_URI'] ?? null) ? (string) $query : null;
    }

    /** The site's host, with its port if it has one of its own; null when its address doesn't say */
    private static function hostOf(Site $site): ?string
    {
        $url = parse_url((string) $site->getBaseUrl());
        $host = $url['host'] ?? '';
        if ($host === '') {
            return null;
        }
        $host = function_exists('idn_to_ascii') ? (idn_to_ascii($host) ?: $host) : $host;

        return $host . (isset($url['port']) ? ":{$url['port']}" : '');
    }

    /** Where a page is on that host, without a slash at either end */
    private static function pathOf(Site $site, string $path): string
    {
        return trim(trim((string) parse_url((string) $site->getBaseUrl(), PHP_URL_PATH), '/') . "/$path", '/');
    }

    /** A path with only those characters written as `%XX` that have to be, as browsers do */
    private static function withNormalEscapes(string $path): string
    {
        $path = (string) preg_replace_callback('/[^\x21-\x7e]/', static fn(array $m) => rawurlencode($m[0]), $path);

        return (string) preg_replace_callback('/%([\da-f]{2})/i', static function (array $m): string {
            $character = chr((int) hexdec($m[1]));

            return preg_match('/[\w.~-]/', $character) === 1 ? $character : strtoupper($m[0]);
        }, $path);
    }
}
