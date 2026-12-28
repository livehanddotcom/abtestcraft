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
use livehand\abtestcraft\services\ShareLinksService;
use livehand\abtestcraft\services\VisitorFilterService;

/**
 * A plain view of a tested page: which page it is, and what about the visitor could change it. Worked out before Craft
 * looks up the page.
 */
final class PageRequest
{
    /** Raised when what's stored has another form or meaning: pages stored before are then never found */
    private const FORMAT = 1;

    /**
     * @param int $testId The page's test; negative when it's a page below the tested one
     * @param string $key What's stored about this address is found by it
     * @param string[] $secrets The visitor's own values: a page with one of these in it is theirs alone
     * @param string|null $refusal Why they get the page the ordinary way: `cookie x`, `session`
     * @param ResponseHeaders $before What the response said before anything was done for the page
     * @param string[] $harmless What current() was given
     */
    private function __construct(
        public readonly int $testId,
        public readonly string $key,
        public readonly string $salt,
        public readonly Visitor $visitor,
        public readonly array $secrets,
        public readonly ?string $refusal,
        public readonly ResponseHeaders $before,
        public readonly int $now,
        private readonly array $harmless,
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
        $site = Craft::$app->getSites()->getCurrentSite();
        $uri = $request->getPathInfo();
        $page = TestedPages::testAt((int) $site->id, $uri);
        if ($page === null || self::isPreview($request)) {
            return null;
        }
        $address = self::address($request, $site);
        if ($address === null) {
            return null;
        }

        $before = ResponseHeaders::now();
        $salt = hash_hmac('sha256', 'ABTestCraft ready pages', Craft::$app->getConfig()->getGeneral()->securityKey);
        $headers = $request->getHeaders()->toArray();
        $headers = array_map(static fn($lines) => implode(', ', (array) $lines), $headers);
        $session = Craft::$app->getSession();
        $ip = $request->getUserIP();
        $traits = new Traits(
            $headers,
            self::cookies($request),
            $request->getQueryParamsWithoutPath(),
            $_SERVER,
            $ip,
            array_map(static fn(Site $site) => $site->language, Craft::$app->getSites()->getAllSites()),
            array_filter([$session->getName(), $request->csrfParam, ShoppingCart::cookieName()]),
            $harmless,
            // (That's where the page is found: in the key)
            [$request->getHostInfo(), $request->getHostName(), $request->getAbsoluteUrl(), $request->getUrl()],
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
        $who = [
            $ip,
            explode(',', $headers['x-forwarded-for'] ?? '')[0],
            $headers['user-agent'] ?? '',
            $headers['accept-language'] ?? '',
        ];
        $hash = static fn(string $text): string => substr(hash_hmac('sha256', $text, $salt), 0, 16);

        return new self(
            $page[0],
            self::keyOf((int) $site->id, $address, ...$page),
            $salt,
            new Visitor($traits->values, $hash(implode("\n", $who)), $hash(self::network((string) $ip))),
            $traits->secrets,
            $refusal,
            $before,
            time(),
            $harmless,
        );
    }

    /** Whether the site says that this isn't different for each visitor: `ip`, `call` */
    public function isHarmless(string $what): bool
    {
        return KnownNames::isListed($what, $this->harmless);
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
        unset($values['securityKey']);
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
            // (A new version of the site is often put in a folder of its own)
            realpath((string) Craft::getAlias('@config')),
            $values,
        ], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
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

    /** @return array<array-key, mixed> The visitor's cookies; those Craft signed without the signature */
    private static function cookies(Request $request): array
    {
        $cookies = $_COOKIE;
        foreach ($request->getCookies()->toArray() as $name => $cookie) {
            $cookies[$name] = is_scalar($cookie->value) ? (string) $cookie->value : $cookie->value;
        }

        return $cookies;
    }
}
