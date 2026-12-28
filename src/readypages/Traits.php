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
 * - any other ID, and any parameter that isn't an ad's, sends the visitor the ordinary way.
 */
final class Traits
{
    /** Shorter values are in any page by chance: they can't be looked for in it */
    private const SEARCHABLE = 8;

    /** Headers and server variables that say where the visitor is */
    private const PLACE = '/country|continent|region|\b(?:ip)?(?:city|geo|geoip2?|mm|metro|zip)\b'
        . '|time-?zone|postal|latitude|longitude|latlong/i';

    /** Server variables that say who signed in, where the web server itself asks for it */
    private const SIGNED_IN = '/^(?:REMOTE_USER|SSL_CLIENT_\w*DN|SHIB[-_]SESSION[-_]ID)$/i';

    /** The campaign, which every page can look at without that being noticed */
    private const CAMPAIGN = ['utm_source', 'utm_medium', 'utm_campaign'];

    /** @var array<string, string> Every trait this visit has, by name. (Names come from lists, or there'd be no end) */
    public array $values = [];

    /**
     * What they'd answer, by question: `header referer`, `cookie popup`, `parameter utm_term`, `server OFFICE`, each
     * also with `*` for all of them; `mobile`; `campaign`; `ip`. Null for what only they can answer.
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

    /** @var array<string, array<array-key, string>> By trait: what's in it, by name */
    private array $parts = ['place' => [], 'headers' => [], 'server' => [], 'cookies' => [], 'campaign' => []];

    /** @var array<string, string> Other server variables: the site's own settings, mostly, the same for everyone */
    private array $settings = [];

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
    ) {
        $agent = $headers['user-agent'] ?? '';
        $accepted = $headers['accept-language'] ?? '';
        $this->values['device'] = Browser::device($agent) . ' ' . ($headers['sec-ch-ua-mobile'] ?? '');
        $this->values['accept'] = (string) preg_replace('/;[^,]*|\s+/', '', strtolower($headers['accept'] ?? ''));
        $this->hide($agent, $ip, $accepted);
        $this->values['referrer'] = $this->referrer($headers['referer'] ?? '');

        foreach ($headers as $name => $value) {
            $this->readHeader($name, $value);
        }
        $this->readServer($server, $headers);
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

        $of = fn(string $trait): array => array_filter(
            $this->values,
            static fn(string $name) => str_starts_with($name, $trait),
            ARRAY_FILTER_USE_KEY,
        );
        $ofHeaders = ['agent' => $agent, 'languages' => $accepted, 'referrer' => $this->values['referrer']]
            + $of('accept') + $of('place') + $of('header');
        $this->answers = [
            Questions::TOO_MANY => null,
            'ip' => null,
            'campaign' => self::together($this->parts['campaign'] + $clicks),
            'mobile' => $isMobile,
            'header referer' => $this->values['referrer'],
            'header *' => self::together($ofHeaders),
            'server *' => self::together($ofHeaders + $of('server') + $this->settings),
            'cookie *' => self::together($of('cookie')),
            'parameter *' => self::together($of('parameter') + $of('campaign')),
        ] + $this->answers;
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

    private function readHeader(string $name, string $value): void
    {
        $this->answers["header $name"] = $value;
        if (KnownNames::isBrowserHeader($name)) {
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
            $this->parts["header $known"][$name] = $isPlain ? $value : '+';
            if (!$isPlain) {
                $this->answers["header $name"] = null;
                // (Often a list: a page can show one part of it)
                $parts = preg_split('/[\s,;=]+/', $value) ?: [];
                $this->hide($value, ...preg_grep('/[\d<>"\']/', $parts) ?: []);
            }
        } elseif ($isPlain || strlen($value) < self::SEARCHABLE) {
            $this->parts['headers'][$name] = $value;
        } else {
            $this->refusal ??= "header $name";
        }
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
            if ($isPlace || $isSignedIn || self::isPlain($value)) {
                $this->parts[$isPlace ? 'place' : 'server'][$name] = $value;
                $this->hide($isSignedIn ? $value : null);
            } else {
                $this->settings[$name] = $value;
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
            $id = KnownNames::clickId($name) ?? KnownNames::listed($name, $this->harmless);
            $campaign = $id === null ? KnownNames::campaign($name) : null;
            if ($id !== null) {
                $value = $clicks[$name] = $this->parts["parameter $id"][$name] = $this->withoutId($name, $value);
            } elseif ($campaign !== null) {
                $isMain = in_array($name, self::CAMPAIGN, true);
                $this->parts[$isMain ? 'campaign' : "parameter $campaign"][$name] = $written;
            } else {
                $this->refusal ??= "parameter $name";
            }
            $this->values['parameters'] = ($this->values['parameters'] ?? '') . "$name&";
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
            $isPlain = self::isPlain($value) || strlen($value) < self::SEARCHABLE;
            // (What Craft signed can only come from the site itself)
            $answer = in_array($name, $this->signed, true) ? "signed $value" : $value;
            $known = KnownNames::cookie($name) ?? KnownNames::listed($name, $this->harmless);
            if (KnownNames::consentCookie($name) !== null) {
                $this->parts['cookies'][$name] = $isPlain ? $answer : ConsentAnswers::in($value);
                $answer = $isPlain ? $answer : ConsentAnswers::all($value);
                $this->hide($isPlain ? null : $value);
            } elseif ($known !== null) {
                $this->parts["cookie $known"][] = $this->withoutId($name, $value);
                $answer = $isPlain ? $answer : null;
            } elseif ($isPlain) {
                $this->parts['cookies'][$name] = $answer;
            } else {
                $this->refusal ??= "cookie $name";
            }
            $this->answers["cookie $name"] = $answer;
        }
    }

    /**
     * What counts of a value no page is made from: that it's there, or itself if it's as short as a yes or no. As a
     * long one it's an ID, unless many visitors have the same.
     */
    private function withoutId(string $name, string $value): string
    {
        if (self::isPlain($value) || strlen($value) < self::SEARCHABLE) {
            return $value;
        }
        $this->hide($value);
        if (!KnownNames::isCommonCookie($name)) {
            $this->ids[] = "$name=$value";
        }

        return '+';
    }

    private function hide(?string ...$values): void
    {
        foreach ($values as $value) {
            if ($value !== null && strlen($value) >= self::SEARCHABLE) {
                $this->secrets[] = $value;
            }
        }
    }

    /** @param array<array-key, string> $values */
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
        [$page, $query] = array_pad(explode('?', explode('#', $address)[0], 2), 2, '');
        $kept = [];
        foreach (array_diff(explode('&', $query), ['']) as $pair) {
            [$name, $value] = array_map(urldecode(...), array_pad(explode('=', $pair, 2), 2, ''));
            $isId = KnownNames::clickId($name) !== null && !self::isPlain($value);
            $kept[] = $isId ? $name : $pair;
            if ($isId) {
                $this->hide($address);
                $this->withoutId($name, $value);
            }
        }

        return $page . ($kept === [] ? '' : '?' . implode('&', $kept));
    }
}
