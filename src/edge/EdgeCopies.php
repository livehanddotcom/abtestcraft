<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\services\Security;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionDiagnostics;
use livehand\abtestcraft\versioncache\VersionKey;
use livehand\abtestcraft\versioncache\VersionSupport;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\drivers\purgers\CloudflarePurger;
use putyourlightson\blitz\models\SiteUriModel;
use yii\base\Component;

/**
 * Lets Cloudflare hand returning visitors the stored copy of the version they're in.
 *
 * The server says which copy, the visitor's browser carries its name in a cookie for that page, and Cloudflare only
 * looks it up (EdgeRules). A copy is only HTML: its page-visit script reports the view, and the answer renews the
 * visitor's cookies. When Cloudflare doesn't have the copy, it passes on the visitor's own request: they get their
 * own page as always, and it's shared if it's the stored copy they asked for.
 */
final class EdgeCopies extends Component
{
    public const HEADER = 'Cloudflare-CDN-Cache-Control';
    /**
     * For a minute a copy is handed out as it is. For ten more, one visitor gets it at once while Cloudflare asks the
     * server for the current one. Then it's over, also when the server answers with an error (maintenance): left to
     * itself, Cloudflare goes on with the old one.
     */
    private const LIFETIME = 'public, max-age=60, stale-while-revalidate=600, stale-if-error=0';
    /** The visitor's browser forgets a copy's name after a day without a visit */
    private const REMEMBERED = 86400;

    /** Response headers about the page, which a copy keeps. Another could be about the visitor who asked for it. */
    private const PAGE_HEADERS = [
        'content-type', 'content-encoding', 'content-language', 'content-security-policy',
        'content-security-policy-report-only',
        'cross-origin-embedder-policy', 'cross-origin-opener-policy', 'cross-origin-resource-policy',
        'feature-policy', 'link', 'nel', 'origin-agent-cluster', 'permissions-policy', 'referrer-policy', 'report-to',
        'reporting-endpoints', 'speculation-rules', 'strict-transport-security', 'vary', 'x-content-type-options',
        'x-dns-prefetch-control', 'x-frame-options', 'x-permitted-cross-domain-policies', 'x-powered-by',
        'x-robots-tag', 'x-ua-compatible', 'x-xss-protection',
    ];

    /** The copy this request asks for, or '' for a name that can't be one. Null for an ordinary request. */
    private ?string $asked = null;

    public function isOn(): bool
    {
        $settings = ABTestCraft::getInstance()->getSettings();

        return $settings->cloudflareCopies && VersionSupport::enabled($settings);
    }

    /**
     * Take the copy's name out of the address before Craft, Blitz or a template reads it: from here on it's the
     * visitor's ordinary request. Also with the setting off, as their browser can still have the cookie.
     */
    public function begin(): void
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return;
        }
        $isCheck = false;
        try {
            $isCheck = ABTestCraft::getInstance()->edgeCheck->isAsking($request);
        } catch (\Throwable $e) {
            FailOpen::log('Answering the Cloudflare check', $e);
        }
        if (!isset($_GET[EdgeRules::PARAM])) {
            return;
        }
        $name = $_GET[EdgeRules::PARAM];
        $isName = $request->getIsGet() && is_string($name) && preg_match('/^c[a-f0-9]{19}$/D', $name) === 1;
        $this->asked = $isName ? $name : '';

        $address = $request->getUrl();
        $params = $request->getQueryParams();
        unset($params[EdgeRules::PARAM], $_GET[EdgeRules::PARAM], $_REQUEST[EdgeRules::PARAM]);
        foreach (['REQUEST_URI', 'QUERY_STRING', 'REDIRECT_QUERY_STRING'] as $key) {
            if (is_string($_SERVER[$key] ?? null)) {
                $_SERVER[$key] = self::withoutName($_SERVER[$key], $key !== 'REQUEST_URI');
            }
        }
        $request->setQueryParams($params);
        $request->setUrl(self::withoutName($address, false));

        // Unless this ends in a copy (share()): whatever answers, Cloudflare doesn't keep it, and the visitor's
        // browser forgets the name. Their page gives them the current one.
        self::keepOutOfCloudflare();
        if (!$isCheck) {
            $this->take(self::pathOf($address));
        }
    }

    /** Whether this request came with a copy's name: Cloudflare would keep the answer if it said so */
    public function isAsked(): bool
    {
        return $this->asked !== null;
    }

    /** Whether this request asks for this stored version, and Cloudflare may be given it */
    public function mayShare(VersionKey $key): bool
    {
        // hasUncountedVisitors(): someone this request has just added to the test. They're counted with their page.
        if (
            $this->asked !== self::nameOf($key->siteId, $key->uri) || !$this->isOn()
            || ABTestCraft::getInstance()->assignment->hasUncountedVisitors()
        ) {
            return false;
        }
        $address = self::visitedAddress($key->siteId, VersionKey::pageOf($key->uri));

        return $address !== null && ABTestCraft::getInstance()->edgeCheck->passed($address);
    }

    /** Make the visitor's response the copy for everyone in their version. False leaves it as it is. */
    public function share(Response $response, VersionKey $key): bool
    {
        if (!self::isForEveryone($response) || !$this->mark($response, $key, true)) {
            return false;
        }
        self::letCloudflareKeep($response);
        // Blitz can clear a whole site there by its tag, which Cloudflare takes off
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        $purger = $blitz instanceof Blitz ? $blitz->cachePurger : null;
        if ($purger instanceof CloudflarePurger && ($purger->purgeBySiteTag ?? false)) {
            $response->getHeaders()->set('Cache-Tag', (string) $purger->getSiteCacheTag($key->siteId));
        }

        return true;
    }

    /** With nothing but the page in the response. Browsers ask again each time: only Cloudflare keeps it. */
    public static function letCloudflareKeep(Response $response, string $howLong = self::LIFETIME): void
    {
        $response->getCookies()->removeAll();
        $response->getRawCookies()->removeAll();
        $headers = $response->getHeaders();
        foreach ([...array_keys($headers->toArray()), ...array_keys(self::sentByPhp())] as $name) {
            if (!in_array(strtolower((string) $name), self::PAGE_HEADERS, true)) {
                $headers->remove((string) $name);
                if (!headers_sent()) {
                    header_remove((string) $name);
                }
            }
        }
        $headers->set('Cache-Control', 'private, no-cache')->set(self::HEADER, $howLong);
    }

    /** Sent with PHP's own function, so it's there whoever sends the response */
    public static function keepOutOfCloudflare(): void
    {
        if (!headers_sent()) {
            header(self::HEADER . ': no-store');
        }
    }

    /**
     * Say on the page's own page-visit script which page and version it is, for the script to report. Signed, so what
     * comes back is what a page said.
     *
     * @param bool $isCopy Cloudflare can hand this page out without the server knowing: the script reports the view
     */
    public function mark(Response $response, VersionKey $key, bool $isCopy = false): bool
    {
        $page = VersionKey::pageOf($key->uri);
        $script = ABTestCraft::getInstance()->pageVisits->getBeaconScript();
        $body = (string) $response->content;
        if (
            !$this->isOn() || self::visitedAddress($key->siteId, $page) === null
            || substr_count($body, $script) !== 1
        ) {
            return false;
        }
        $copy = htmlspecialchars(self::sign("{$key->testId}.{$key->label}.$page"));
        $tag = "<script data-abtc-copy=\"$copy\"" . ($isCopy ? ' data-abtc-view>' : '>');
        $response->content = str_replace($script, $tag . substr($script, strlen('<script>')), $body);
        $response->getHeaders()->remove('Content-Length');

        return true;
    }

    /**
     * A visitor's browser has shown a tested page and says which version it was. The answer has the cookie for that
     * page: the copy to get next time, or none. So only browsers that report their views get copies.
     *
     * @param bool $isCopy It came from Cloudflare: this is the first the server hears of the view
     */
    public function reported(string $copy, string $url, bool $isCopy): void
    {
        $plugin = ABTestCraft::getInstance();
        [$testId, $version, $page] = array_pad(explode('.', (string) self::signed($copy), 3), 3, '');
        $test = $plugin->tests->getTestById((int) $testId);
        $address = $test === null ? null : self::visitedAddress((int) $test->siteId, $page, $url);
        $theirs = null;
        if ($address !== null && $test->isRunning() && $test->isVersionActive($version)) {
            // A page renews the visitor's cookies, so a copy's report does. Neither puts them in a test.
            $theirs = $isCopy
                ? $plugin->assignment->getOrAssignVariant($test, false, false)
                : $plugin->assignment->getVisitorVariant($test);
        }
        if ($theirs !== $version) {
            if ($isCopy && $theirs !== null) {
                $plugin->edgeCheck->doubt($address);
            }
            $this->take($url);

            return;
        }
        if ($isCopy) {
            $plugin->tracking->recordImpression($test, $version);
            VersionDiagnostics::copyShown((int) $test->siteId);
        }
        $name = $this->isOn() && !self::isPersonal() ? self::currentName($test, $version, $page) : null;
        if ($name !== null) {
            $plugin->edgeCheck->refresh($address);
        }
        if ($name === null || !$plugin->edgeCheck->passed($address)) {
            $this->take($url);

            return;
        }
        $path = self::pathOf($address);
        $this->sendCookie($path, EdgeRules::shape($path) . "~$name~", time() + self::REMEMBERED);
    }

    /** The visitor's browser forgets the copy for this page: it comes from the server again */
    public function take(string $url): void
    {
        $path = self::pathOf($url);
        if (EdgeRules::shape($path) !== null) {
            $this->sendCookie($path, '', 1);
        }
    }

    /**
     * A page's own address, as the site's links have it. Null if it can't have copies: too deep, or on a host that's
     * only known from the request (anyone can send any).
     */
    public static function address(int $siteId, string $page): ?string
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        // As it's set, with the variables and aliases in it: does it come down to @web, which the request can decide?
        $base = strtr((string) preg_replace_callback(
            '/\$\{?(\w+)\}?/',
            static fn(array $match) => (string) App::env($match[1]),
            (string) $site?->getBaseUrl(false),
        ), array_filter(Craft::$app->getConfig()->getGeneral()->aliases, is_string(...)));
        $isFixed = !Craft::$app->getRequest()->isWebAliasSetDynamically || !str_contains($base, '@web');
        $isKnown = $isFixed && preg_match('~^https?://[^/]~i', (string) $site?->getBaseUrl()) === 1;
        $own = $isKnown ? UrlHelper::siteUrl($page, null, null, $siteId) : '';
        if (preg_match('~^(https?://[^/?#]+)(/[^?#]*)?$~iD', $own, $match) !== 1) {
            return null;
        }
        // As browsers send it: anything but plain characters encoded
        $path = preg_replace_callback(
            '/[^\x21-\x7E]+/',
            static fn(array $other) => rawurlencode($other[0]),
            $match[2] ?? '/',
        );

        return EdgeRules::shape((string) $path) === null ? null : strtolower($match[1]) . $path;
    }

    /**
     * The same as the visitor has it, who can be there with or without a slash at the end. Null if they're elsewhere:
     * another host than the site's own, or another spelling, which would be one more address to check for each.
     */
    private static function visitedAddress(int $siteId, ?string $page, ?string $url = null): ?string
    {
        $request = Craft::$app->getRequest();
        $own = $page === null || !$request instanceof Request ? null : self::address($siteId, $page);
        if ($own === null || self::hostOf($own) !== self::hostOf((string) $request->getHostInfo())) {
            return null;
        }
        $path = self::pathOf($url ?? $request->getUrl());
        $isOwn = rtrim($path, '/') === rtrim(self::pathOf($own), '/') && EdgeRules::shape($path) !== null;

        return $isOwn ? substr($own, 0, -strlen(self::pathOf($own))) . $path : null;
    }

    /** An address's host, with its port if it names one */
    public static function hostOf(string $url): string
    {
        return preg_match('~^https?://([^/?#]+)~i', $url, $match) === 1 ? strtolower($match[1]) : '';
    }

    /** An address's path as the browser has it, still encoded */
    public static function pathOf(string $url): string
    {
        return (string) preg_replace(['~^https?://[^/?#]*~i', '~[?#].*$~s'], '', $url) ?: '/';
    }

    /**
     * A copy's name: this page, in this version, as last saved. It isn't a secret (every copy is a page the public
     * can see). One that's out of date or made up gets the ordinary page.
     *
     * @param string $uri Where the version is stored (VersionKey)
     */
    private static function nameOf(int $siteId, string $uri): string
    {
        return 'c' . substr(hash('sha256', "$siteId\n$uri"), 0, 19);
    }

    /** The copy to get next time, whichever one the visitor has just seen: the test can have changed since */
    private static function currentName(Test $test, string $version, string $page): ?string
    {
        $generation = Generations::read((int) $test->id);
        $key = $generation === null ? null : VersionKey::forVersion($test, $version, $page, $generation);

        return $key === null ? null : self::nameOf($key->siteId, $key->uri);
    }

    /**
     * What a purger of Cloudflare has to clear for stored versions: the addresses Cloudflare keeps each one at,
     * instead of the one Blitz does, which nobody can open
     *
     * @param array<object|array{siteId: int, uri: string}> $siteUris
     * @return array<object|array{siteId: int, uri: string}>
     */
    public static function purged(array $siteUris): array
    {
        $purged = [];
        foreach ($siteUris as $siteUri) {
            [$siteId, $uri] = is_array($siteUri)
                ? [(int) $siteUri['siteId'], (string) $siteUri['uri']]
                : [(int) $siteUri->siteId, (string) $siteUri->uri];
            $page = VersionKey::pageOf($uri);
            $address = $page === null ? null : self::address($siteId, $page);
            if ($address === null) {
                $purged[] = $siteUri;
                continue;
            }
            // Visitors can be at either. As whole addresses: Craft would give a path the site's own form.
            $bare = rtrim($address, '/');
            foreach (self::pathOf($address) === '/' ? ["$bare/"] : [$bare, "$bare/"] as $visited) {
                $purged[] = new SiteUriModel([
                    'siteId' => $siteId,
                    'uri' => "$visited?" . EdgeRules::PARAM . '=' . self::nameOf($siteId, $uri),
                ]);
            }
        }

        return $purged;
    }

    /** Signed with the site's own key, so that signed() knows it again */
    public static function sign(string $data): string
    {
        return self::security()->hashData($data);
    }

    /** What sign() was given, or null if it wasn't this */
    public static function signed(string $data): ?string
    {
        $data = self::security()->validateData($data);

        return is_string($data) ? $data : null;
    }

    private static function security(): Security
    {
        /** @var Security $security Craft's, which has the site's key */
        $security = Craft::$app->getSecurity();

        return $security;
    }

    /** Whether nothing in the response is only for this visitor. Their ABTestCraft cookies are left out of a copy. */
    private static function isForEveryone(Response $response): bool
    {
        $headers = $response->getHeaders();
        $sent = self::sentByPhp();
        foreach ($sent['set-cookie'] ?? [] as $cookie) {
            if (!str_starts_with($cookie, '_abtestcraft_')) {
                return false;
            }
        }

        // What a listener has printed goes out in front of the page
        return !headers_sent() && trim((string) ob_get_contents()) === ''
            && !$response->getCookies()->getCount() && !$response->getRawCookies()->getCount()
            && !$headers->has('Set-Cookie') && !$headers->has('Content-Encoding') && !isset($sent['content-encoding'])
            && str_starts_with(strtolower((string) $headers->get('Content-Type')), 'text/html');
    }

    /** @return array<string, string[]> Headers sent with PHP's own functions, by name in lower case */
    private static function sentByPhp(): array
    {
        $sent = [];
        foreach (headers_list() as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $sent[strtolower($name)][] = trim($value);
        }

        return $sent;
    }

    /** The visitor has a cookie the first rule leaves with the server */
    private static function isPersonal(): bool
    {
        foreach (array_keys($_COOKIE) as $cookie) {
            foreach (EdgeRules::personalCookies() as $name) {
                if (str_ends_with((string) $cookie, $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sendCookie(string $path, string $value, int $expires): void
    {
        if (!headers_sent()) {
            setcookie(EdgeRules::COOKIE, $value, [
                'expires' => $expires,
                'path' => $path,
                'secure' => Craft::$app->getRequest()->getIsSecureConnection(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private static function withoutName(string $address, bool $isQuery): string
    {
        [$path, $query] = $isQuery ? ['', $address] : array_pad(explode('?', $address, 2), 2, '');
        $kept = implode('&', array_filter(
            explode('&', $query),
            static fn(string $pair) => explode('=', $pair, 2)[0] !== EdgeRules::PARAM,
        ));

        return $path . ($isQuery || $kept === '' ? '' : '?') . $kept;
    }
}
