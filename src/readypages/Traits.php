<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What about a visit could change the page it gets, apart from the test's version. Worked out from the request alone.
 *
 * A stored page is only sent to someone who'd give the same answers to all its page asks about visitors, together
 * (answers; Questions notices what's asked). And as not everything can be noticed, each of their traits must have been
 * seen to give that page too, one by one (values, SeenPages). A trait may say more than needed (more visitors then get
 * the page the ordinary way first), but never less:
 * - a value a person or a site chose ("popup=closed", "de", "b2b") counts as it is, and so does a campaign's;
 * - an ID or a time from a tool no page is made from (KnownNames) counts as being there, and the page mustn't have it;
 * - a header's ID that many visitors have the same (CommonHeaders) counts as it is, too;
 * - any other ID, and any parameter that isn't an ad's, sends the visitor the ordinary way.
 *
 * Anyone can make up a cookie or a header. So what's said here about a value instead of the value itself can't be sent
 * by a visitor, and of what they could have made up nothing is left out that wouldn't be found in the page.
 */
final class Traits
{
    /** Shorter values are in any page by chance: they can't be looked for in it */
    public const SEARCHABLE = 8;

    /** What Craft takes a browser for (Questions::isMobile()): the trait `mobile` */
    public const COMPUTER = '00';
    public const PHONE = '11';

    /** Stands for an ID that's left out. No browser sends one: a visit with a `\0` in it goes the ordinary way. */
    private const AN_ID = "\0";
    private const SIGNED = "signed\0";

    /** Headers and server variables that say where the visitor is */
    private const PLACE = '/country|continent|region|\b(?:ip)?(?:city|geo|geoip2?|mm|metro|zip)\b'
        . '|time-?zone|postal|latitude|longitude|latlong/i';

    /** Server variables that say who signed in, where the web server itself asks for it */
    private const SIGNED_IN = '/^(?:REMOTE_USER|SSL_CLIENT_\w*DN|SHIB[-_]SESSION[-_]ID)$/i';

    /** The campaign: a trait of its own, and any page can look at it without that being noticed */
    private const CAMPAIGN = ['utm_source', 'utm_medium', 'utm_campaign'];

    /** The trait that says which parameters the address has, whatever is in them */
    private const PARAMETERS = 'parameters';

    /** Craft's request looks at these without its headers: `authUser`, `contentType` */
    private const PAST_HEADERS = ['AUTH_TYPE', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST', 'CONTENT_TYPE'];

    /** @var array<string, string> Every trait this visit has, by name. (Names come from lists, or there'd be no end) */
    public array $values = [];

    /**
     * What they'd answer, by question: `header referer`, `cookie popup`, `parameter utm_term`, `server OFFICE`, each
     * also with `*` for all of them; `mobile`; `ip`; what's never noticed. Null for what only they can answer.
     *
     * @var array<string, string|null>
     */
    public array $answers = [];

    /** @var string[] Their own values that don't count as traits: a page with one of these in it is theirs alone */
    public array $secrets = [];

    /** @var string[] IDs in their cookies and the address: whoever else comes with one of them is the same person */
    public array $ids = [];

    /** What sends them the ordinary way, if anything: `cookie x`, `parameter x` or `header x` */
    public ?string $refusal = null;

    /**
     * For someone who's new to the site and opened the page in a browser: which link they followed (link()). All of
     * them have the same page to expect, or it asks for more about them, and that's noticed. '' for anybody else.
     */
    public readonly string $new;

    /** @var array<string, array<array-key, string>> By trait: what's in it, by name */
    private array $parts = ['place' => [], 'headers' => [], 'server' => [], 'cookies' => [], 'campaign' => []];

    /** @var array<array-key, string|null> What a page that looks at all cookies sees, by name; null for an ID */
    private array $cookies = [];

    /** Whether there's a consent banner's cookie that only the banner can read */
    private bool $hasUnreadable = false;

    /** Whether each header is as a browser sends it that opens a page */
    private bool $isOpened = true;

    /**
     * @param array<string, string> $headers By name in lower case
     * @param array<array-key, mixed> $cookies
     * @param string $query As it's in the address: `name=value`, each name once
     * @param array<array-key, mixed> $server
     * @param string[] $languages The languages of this install's sites
     * @param string[] $handled Cookies looked at elsewhere (the session, Craft's form token, the plugin's ID)
     * @param string[] $harmless Names the site says no page is made from (config/abtestcraft.php)
     * @param string[] $address The request's own host and address: a proxy's header that repeats it says nothing new
     * @param string[] $signed Cookies whose value Craft signed. The same value typed by hand is another one.
     * @param string $isMobile What Craft takes the browser for
     * @param (\Closure(string, string): bool)|null $isCommon Whether several visitors came with this header
     */
    public function __construct(
        array $headers,
        array $cookies = [],
        string $query = '',
        array $server = [],
        ?string $ip = null,
        array $languages = [],
        private readonly array $handled = [],
        private readonly array $harmless = [],
        private readonly array $address = [],
        private readonly array $signed = [],
        string $isMobile = '',
        private readonly ?\Closure $isCommon = null,
    ) {
        $agent = $headers['user-agent'] ?? '';
        $accepted = $headers['accept-language'] ?? '';
        $this->values['device'] = Browser::device($agent) . ' ' . ($headers['sec-ch-ua-mobile'] ?? '');
        $this->values['mobile'] = $isMobile;
        $this->values['link'] = self::link($query !== '');
        $this->values['accept'] = (string) preg_replace('/;[^,]*|\s+/', '', strtolower($headers['accept'] ?? ''));
        $this->hide($agent, $ip, $accepted);
        $this->values['referrer'] = $this->referrer($headers['referer'] ?? '');

        foreach ($headers as $name => $value) {
            $this->readHeader($name, $value);
        }
        $this->readServer($server, $headers);
        $isNew = $cookies === [] && $this->isOpened && ($headers['sec-fetch-dest'] ?? '') === 'document';
        $this->new = $isNew ? $this->values['link'] : '';
        $this->readCookies($cookies);
        $clicks = $this->readQuery($query);
        // A city's coordinates say nothing more than its name
        if (preg_grep('/city$/i', array_keys($this->parts['place'])) !== []) {
            $isNoCoordinate = static fn(string $name) => preg_match('/l[ao][tn]/i', $name) !== 1;
            $this->parts['place'] = array_filter($this->parts['place'], $isNoCoordinate, ARRAY_FILTER_USE_KEY);
        }
        foreach ($this->parts as $trait => $parts) {
            $this->values[$trait] = self::together($parts);
        }
        $this->values['place'] .= Browser::language($accepted, $languages);

        $this->answers['header referer'] = $this->values['referrer'];
        // (Of IDs only that they're there. The cookies are a question of their own.)
        $all = fn(string ...$kinds): string => self::together(array_filter(
            $this->answers,
            static fn(string $question) => $question !== 'header cookie'
                && in_array(strstr($question, ' ', true), $kinds, true),
            ARRAY_FILTER_USE_KEY,
        ));
        $ofParameters = static fn(string $trait) => $trait === 'campaign' || str_starts_with($trait, 'parameter');
        $this->answers = [
            Questions::TOO_MANY => null,
            'ip' => null,
            Questions::UNNOTICED => self::together([
                self::together($this->parts['campaign'] + $clicks),
                serialize(array_intersect_key($server, array_flip(self::PAST_HEADERS))),
            ]),
            'mobile' => $isMobile,
            'header *' => $all('header'),
            'server *' => $all('header', 'server'),
            'cookie *' => $this->hasUnreadable ? null : self::together($this->cookies),
            'parameter *' => self::together(array_filter($this->values, $ofParameters, ARRAY_FILTER_USE_KEY)),
        ] + $this->answers;
    }

    /**
     * What someone has whose address has these parameters, in this order
     *
     * @param string[] $names
     * @return array<string, string>
     */
    public static function ofParameters(array $names): array
    {
        return [self::PARAMETERS => implode('&', $names) . '&'];
    }

    /**
     * Whether a trait says which link someone followed. There's no end to those: each search word can be one. (There is
     * to the campaigns.)
     */
    public static function isOfLink(string $trait): bool
    {
        return preg_match('/^(?:referrer|parameter.*)$/D', $trait) === 1;
    }

    /** The trait `link`: whether an ad or a newsletter added something to the address */
    public static function link(bool $hasParameters): string
    {
        return $hasParameters ? 'with parameters' : 'plain';
    }

    /**
     * What a page is likely to choose something by: for telling an ID that's another one for each visitor from one
     * that's chosen for a kind of them (SeenPages)
     */
    public function kind(): string
    {
        $isLikely = static fn(string $name) => !in_array($name, ['device', 'accept', 'referrer'], true)
            && preg_match('/^(?:cookie|header) /', $name) !== 1;

        return $this->answers['mobile']
            . self::together(array_filter($this->values, $isLikely, ARRAY_FILTER_USE_KEY));
    }

    /** Whether a server variable says where the visitor is, or who */
    public static function isAboutVisitor(string $name): bool
    {
        return preg_match(self::PLACE, strtr($name, '_', '-')) === 1 || preg_match(self::SIGNED_IN, $name) === 1;
    }

    private function readHeader(string $name, string $value): void
    {
        $this->answers["header $name"] = $value;
        $this->isOpened = $this->isOpened && $this->isOfBrowser($name, $value);
        if ($this->isForged('header', $name, $value) || KnownNames::isBrowserHeader($name)) {
            return;
        }
        if (preg_match(self::PLACE, $name) === 1) {
            $this->parts['place'][$name] = $value;

            return;
        }
        if ($name === 'authorization' && stripos($value, 'Basic ') === 0) {
            // A staging site's one password for everyone, or someone's own: it only goes with the same
            $this->parts['headers'][$name] = $value;
            $this->hide($value);

            return;
        }
        $isPlain = self::isPlain($value);
        $known = KnownNames::networkHeader($name) ?? KnownNames::listed($name, $this->harmless);
        if ($known !== null) {
            if (in_array($value, $this->address, true)) {
                return;
            }
            $this->parts["header $known"][$name] = $isPlain ? $value : self::AN_ID;
            if (!$isPlain && strlen($value) >= self::SEARCHABLE) {
                $this->answers["header $name"] = null;
                // (Often a list: a page can show one part of it)
                $parts = preg_split('/[\s,;=]+/', $value) ?: [];
                $this->hide($value, ...preg_grep('/[\d<>"\']/', $parts) ?: []);
            }
        } elseif ($isPlain || strlen($value) < self::SEARCHABLE || $this->isOthersToo($name, $value)) {
            $this->parts['headers'][$name] = $value;
        } else {
            $this->refusal ??= "header $name";
        }
    }

    /** (Not asked once something else sends them the ordinary way: a request can have a hundred made-up headers) */
    private function isOthersToo(string $name, string $value): bool
    {
        return $this->refusal === null && $this->isCommon !== null && ($this->isCommon)($name, $value);
    }

    /**
     * Whether it can have this value when a browser opens the page. Anyone can send others by hand, and get another
     * page: a part of it (`HX-Request`), one without its scripts, or one whose links go to their own site.
     */
    private function isOfBrowser(string $name, string $value): bool
    {
        $origin = strtolower($this->address[0] ?? '');
        $isSecure = str_starts_with($origin, 'https:');
        [$host, $port] = explode(':', (string) preg_replace('~^https?://~', '', $origin)) + ['', ''];
        $port = $port ?: ($isSecure ? '443' : '80');

        return match ($name) {
            // (Some web servers always name it)
            'content-type' => $value === '',
            'sec-fetch-mode' => $value === 'navigate',
            // (The first of several is the visitor's)
            'x-forwarded-host', 'x-original-host' =>
                in_array(trim(explode(',', strtolower($value))[0]), [$host, "$host:$port"], true),
            // (A proxy can be asked at another one than the page has)
            'x-forwarded-port' => in_array($value, [$port, '80', '443'], true),
            'front-end-https' => strtolower($value) === ($isSecure ? 'on' : 'off'),
            default => !KnownNames::isScriptHeader($name),
        };
    }

    /**
     * What the web server's own rules add for a visitor (`SetEnvIf`, `fastcgi_param`), and who signed in there. Also
     * headers Craft doesn't pass on, as it doesn't trust who sent them: code that looks here still sees them.
     *
     * @param array<array-key, mixed> $server
     * @param array<string, string> $headers
     */
    private function readServer(array $server, array $headers): void
    {
        foreach ($server as $key => $value) {
            // (Apache puts `REDIRECT_` before them once it has gone from one address to another itself)
            $name = (string) preg_replace('/^(?:REDIRECT_)+/', '', (string) $key);
            $value = is_scalar($value) ? (string) $value : '';
            if (str_starts_with($name, 'HTTP_')) {
                $header = strtolower(strtr(substr($name, 5), '_', '-'));
                if (($headers[$header] ?? '') !== $value) {
                    $this->readHeader($header, $value);
                }
                continue;
            }
            if ($value === '' || KnownNames::isServerVariable($name)) {
                continue;
            }
            $isPlace = preg_match(self::PLACE, strtr($name, '_', '-')) === 1;
            $isSignedIn = preg_match(self::SIGNED_IN, $name) === 1;
            $this->answers["server $name"] = $value;
            // (Any other is a setting of the site's own, mostly: the same for everyone)
            if ($isPlace || $isSignedIn || self::isPlain($value)) {
                $this->parts[$isPlace ? 'place' : 'server'][$name] = $value;
                $this->hide($isSignedIn ? $value : null);
            }
        }
    }

    /**
     * (A page can show its own address: so the order counts too, and how a value is written)
     *
     * @return array<string, string> Which ads and newsletters it came from, by their IDs
     */
    private function readQuery(string $query): array
    {
        $clicks = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $written] = array_pad(explode('=', $pair, 2), 2, '');
            $value = urldecode($written);
            if ($this->isForged('parameter', $name, $value)) {
                continue;
            }
            $id = KnownNames::clickId($name) ?? KnownNames::listed($name, $this->harmless);
            $campaign = $id === null ? KnownNames::campaign($name) : null;
            if ($id !== null) {
                $value = $this->withoutClickId($name, $value);
                $isLeftOut = $value === self::AN_ID;
                $this->hide($isLeftOut ? $written : null);
                $clicks[$name] = $this->parts["parameter $id"][$name] = $isLeftOut ? $value : $written;
            } elseif ($campaign !== null) {
                $isMain = in_array($name, self::CAMPAIGN, true);
                $this->parts[$isMain ? 'campaign' : "parameter $campaign"][$name] = $written;
            } else {
                $this->refusal ??= "parameter $name";
            }
            $this->values[self::PARAMETERS] = ($this->values[self::PARAMETERS] ?? '') . "$name&";
            $this->answers["parameter $name"] = $value;
        }

        return $clicks;
    }

    /** @param array<array-key, mixed> $cookies */
    private function readCookies(array $cookies): void
    {
        foreach ($cookies as $name => $value) {
            $name = (string) $name;
            $isHandled = in_array($name, $this->handled, true);
            if ($isHandled || str_starts_with($name, '_abtestcraft_')) {
                if ($isHandled && is_string($value) && !self::isPlain($value)) {
                    $this->ids[] = "$name=$value";
                }
                // (No page is made from these. One that looks at them all the same is only for this visitor.)
                $this->answers["cookie $name"] = null;
                continue;
            }
            if (!is_string($value)) {
                $this->refusal ??= "cookie $name";
                continue;
            }
            if ($this->isForged('cookie', $name, $value)) {
                continue;
            }
            $isPlain = self::isPlain($value) || strlen($value) < self::SEARCHABLE;
            // (What Craft signed can only come from the site itself)
            $signed = in_array($name, $this->signed, true) ? self::SIGNED : '';
            $isConsent = KnownNames::consentCookie($name) !== null;
            $known = $isConsent ? null : KnownNames::cookie($name) ?? KnownNames::listed($name, $this->harmless);
            $answer = $signed . $value;
            if ($known !== null) {
                $answer = $isPlain ? $answer : null;
                $this->parts["cookie $known"][] = $answer ?? $this->withoutId($name, $value);
            } elseif ($isPlain) {
                $this->parts['cookies'][$name] = $answer;
            } elseif ($isConsent) {
                $consent = new ConsentAnswers($value);
                $this->parts['cookies'][$name] = $signed . $consent->short;
                $answer = $consent->exact === null ? null : $signed . $consent->exact;
                $this->hasUnreadable = $this->hasUnreadable || $answer === null;
                $this->hide($value, ...$consent->leftOut);
            } else {
                $this->refusal ??= "cookie $name";
            }
            $this->answers["cookie $name"] = $this->cookies[$name] = $answer;
        }
    }

    /** Whether someone sent what only stands for something here */
    private function isForged(string $kind, string $name, string $value): bool
    {
        if (!str_contains($value, "\0")) {
            return false;
        }
        $this->refusal ??= "$kind $name";

        return true;
    }

    /**
     * What counts of a value no page is made from: that it's there, or itself if it's as short as a yes or no. As a
     * long one it's an ID, unless many visitors have the same.
     *
     * @param bool $isId Whether it's known to be one, however short
     */
    private function withoutId(string $name, string $value, bool $isId = false): string
    {
        if (!$isId && (self::isPlain($value) || strlen($value) < self::SEARCHABLE)) {
            return $value;
        }
        $this->hide($value);
        if (!KnownNames::isCommonCookie($name)) {
            $this->ids[] = "$name=$value";
        }

        return self::AN_ID;
    }

    /**
     * The same for an ID in an address, which pages do look at. One that doesn't look like any stays: a page could
     * clean it up before showing it, and who's to say then whose it is?
     */
    private function withoutClickId(string $name, string $value): string
    {
        if (KnownNames::clickId($name) === null) {
            return $this->withoutId($name, $value);
        }

        return Secrets::canBeFound($value) ? $this->withoutId($name, $value, isId: true) : $value;
    }

    private function hide(?string ...$values): void
    {
        foreach ($values as $value) {
            if ($value !== null && strlen($value) >= self::SEARCHABLE) {
                $this->secrets[] = $value;
            }
        }
    }

    /** @param array<array-key, string|null> $values */
    private static function together(array $values): string
    {
        if (array_is_list($values)) {
            $values = array_unique($values);
            sort($values);
        } else {
            ksort($values);
        }

        return serialize($values);
    }

    /**
     * Whether a value was chosen, not generated: short, with hardly a digit (no ID, time or version number) and
     * nothing that looks like a random code
     */
    public static function isPlain(string $value): bool
    {
        if (strlen($value) > 64 || preg_match_all('/\d/', $value) > 2) {
            return false;
        }
        preg_match_all('/[a-z0-9]{12,}/i', $value, $words);
        foreach ($words[0] as $word) {
            if (preg_match('/\d/', $word) === 1 || preg_match_all('/[a-z](?=[A-Z])/', $word) > 2) {
                return false;
            }
        }

        return true;
    }

    /** The page the visitor came from; of an ID in its address only that it's there */
    private function referrer(string $address): string
    {
        $kept = (string) preg_replace_callback('/(?<=[?&])([^=&#]++=)([^&#]++)/', function (array $pair): string {
            $name = urldecode(substr($pair[1], 0, -1));
            $isId = KnownNames::clickId($name) !== null
                && $this->withoutClickId($name, urldecode($pair[2])) === self::AN_ID;

            return $isId ? $pair[1] . self::AN_ID : $pair[0];
        }, $address);
        $this->hide($kept === $address ? null : $address);

        return $kept;
    }
}
