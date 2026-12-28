<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What about a visit could change the page it gets, apart from the test's version. Worked out from the request alone.
 *
 * A stored page is only sent to someone if every one of their traits was seen to give that same page (SeenPages). So
 * a trait may say more than needed (more visitors then get the page the ordinary way first), but never less:
 * - a value a person or a site chose ("popup=closed", "de", "b2b") counts as it is;
 * - an ID or a time from a tool no page is made from (KnownNames) counts as being there, and the page mustn't have it;
 * - any other ID, and any parameter that isn't an ad's, sends the visitor the ordinary way.
 *
 * What a site is likely to decide on together (DECISIVE) counts by twos. A cookie notice for one country, until its
 * cookie is there, wouldn't be noticed from someone in that country with the cookie and someone elsewhere without.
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

    private const DECISIVE = ['platform', 'place', 'cookies', 'campaign'];

    /** @var array<string, string> Every trait this visit has, by name */
    public array $values = [];

    /** @var string[] Their own values that don't count as traits: a page with one of these in it is theirs alone */
    public array $secrets = [];

    /** What sends them the ordinary way, if anything: `cookie x`, `parameter x` or `header x` */
    public ?string $refusal = null;

    /**
     * @param array<string, string> $headers By name in lower case
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $server
     * @param string[] $languages The languages of this install's sites
     * @param string[] $handled Cookies looked at elsewhere (the session, Craft's form token)
     * @param string[] $harmless Names the site says no page is made from (config/abtestcraft.php)
     * @param string[] $address The request's own host and address: a proxy's header that repeats it says nothing new
     */
    public function __construct(
        array $headers,
        array $cookies = [],
        array $query = [],
        array $server = [],
        ?string $ip = null,
        array $languages = [],
        array $handled = [],
        private readonly array $harmless = [],
        private readonly array $address = [],
    ) {
        $agent = $headers['user-agent'] ?? '';
        $this->values['device'] = self::device($agent) . ' ' . ($headers['sec-ch-ua-mobile'] ?? '');
        $this->values['accept'] = (string) preg_replace('/;[^,]*|\s+/', '', strtolower($headers['accept'] ?? ''));
        $this->hide($agent, $ip, $headers['accept-language'] ?? '');

        $place = $this->readHeaders($headers) + $this->readServer($server);
        // A city's coordinates say nothing more than its name
        if (preg_grep('/city$/i', array_keys($place)) !== []) {
            $place = array_filter($place, static fn($name) => !preg_match('/l[ao][tn]/i', $name), ARRAY_FILTER_USE_KEY);
        }
        ksort($place);
        $language = self::language($headers['accept-language'] ?? '', $languages);
        $this->values['referrer'] = $this->referrer($headers['referer'] ?? '');

        $this->addByTwos([
            'platform' => self::platform($agent)[0],
            'place' => $language . ' ' . serialize($place),
            'cookies' => $this->readCookies($cookies, $handled),
            'campaign' => $this->readQuery($query),
        ]);
    }

    /** @param array<value-of<self::DECISIVE>, string> $values */
    private function addByTwos(array $values): void
    {
        foreach (self::DECISIVE as $i => $one) {
            foreach (array_slice(self::DECISIVE, $i + 1) as $other) {
                $this->values["$one and $other"] = "$values[$one]\0$values[$other]";
            }
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string> What they say about where the visitor is
     */
    private function readHeaders(array $headers): array
    {
        $place = [];
        foreach ($headers as $name => $value) {
            if (KnownNames::isBrowserHeader($name)) {
                continue;
            }
            if (preg_match(self::PLACE, $name) === 1) {
                $place[$name] = $value;
                continue;
            }
            if ($name === 'authorization' && stripos($value, 'Basic ') === 0) {
                // A staging site's one password for everyone, or someone's own: it only goes with the same
                $this->values["header $name"] = $value;
                $this->hide($value);
                continue;
            }
            $isNetwork = KnownNames::isNetworkHeader($name) || KnownNames::isListed($name, $this->harmless);
            if ($isNetwork && in_array($value, $this->address, true)) {
                continue;
            }
            if ($isNetwork && !self::isPlain($value)) {
                $this->values["header $name"] = '+';
                // (Often a list: a page can show one part of it)
                $parts = preg_split('/[\s,;=]+/', $value) ?: [];
                $this->hide($value, ...preg_grep('/[\d<>"\']/', $parts) ?: []);
            } elseif (self::isPlain($value) || strlen($value) < self::SEARCHABLE) {
                $this->values["header $name"] = $value;
            } else {
                $this->refusal ??= "header $name";
            }
        }

        return $place;
    }

    /**
     * What the web server's own rules add for a visitor (`SetEnvIf`, `fastcgi_param`), and who signed in there
     *
     * @param array<array-key, mixed> $server
     * @return array<string, string> What it says about where the visitor is
     */
    private function readServer(array $server): array
    {
        $place = $others = [];
        foreach ($server as $key => $value) {
            // (Apache puts `REDIRECT_` before them once it has gone from one address to another itself)
            $name = (string) preg_replace('/^(?:REDIRECT_)+/', '', (string) $key);
            if (!is_scalar($value) || KnownNames::isServerVariable($name)) {
                continue;
            }
            $value = (string) $value;
            if (preg_match(self::PLACE, strtr($name, '_', '-')) === 1) {
                $place[$name] = $value;
            } elseif (preg_match(self::SIGNED_IN, $name) === 1) {
                $others[$name] = $value;
                $this->hide($value);
            } elseif (self::isPlain($value)) {
                $others[$name] = $value;
            }
        }
        ksort($others);
        $this->values['server'] = serialize($others);

        return $place;
    }

    /**
     * @param array<array-key, mixed> $query
     * @return string The campaign it names
     */
    private function readQuery(array $query): string
    {
        $campaign = [];
        foreach ($query as $name => $value) {
            $name = (string) $name;
            $isKnown = KnownNames::isParameter($name) || KnownNames::isListed($name, $this->harmless);
            if (!is_string($value)) {
                $this->refusal ??= "parameter $name";
            } elseif (in_array($name, ['utm_source', 'utm_medium', 'utm_campaign'], true)) {
                $campaign[$name] = $value;
            } elseif (preg_match('/^utm_[a-z_]+$/i', $name) === 1) {
                $this->values["parameter $name"] = $value;
            } elseif ($isKnown) {
                $this->addKnown("parameter $name", $value);
            } else {
                $this->refusal ??= "parameter $name";
            }
        }
        ksort($campaign);

        return serialize($campaign);
    }

    /**
     * @param array<array-key, mixed> $cookies
     * @param string[] $handled
     * @return string What the site itself, and the visitor through its consent banner, chose
     */
    private function readCookies(array $cookies, array $handled): string
    {
        $chosen = [];
        foreach ($cookies as $name => $value) {
            $name = (string) $name;
            if (str_starts_with($name, '_abtestcraft_') || in_array($name, $handled, true)) {
                continue;
            }
            $isPlain = is_string($value) && (self::isPlain($value) || strlen($value) < self::SEARCHABLE);
            if (!is_string($value)) {
                $this->refusal ??= "cookie $name";
            } elseif (KnownNames::isConsentCookie($name)) {
                $chosen[$name] = $isPlain ? $value : self::answers($value);
                $this->hide($isPlain ? null : $value);
            } elseif (KnownNames::isCookie($name) || KnownNames::isListed($name, $this->harmless)) {
                $this->addKnown("cookie $name", $value);
            } elseif ($isPlain) {
                $chosen[$name] = $value;
            } else {
                $this->refusal ??= "cookie $name";
            }
        }
        ksort($chosen);

        return serialize($chosen);
    }

    /** What a consent banner's cookie says yes and no to, without its ID and time */
    private static function answers(string $value): string
    {
        $yesOrNo = 'true|false|yes|no|allow|deny|granted|denied|0|1';
        $pattern = "/([\\w.-]{1,40})[\"']?\\s*[:=]\\s*[\"']?($yesOrNo)(?![\\w.-])/i";
        preg_match_all($pattern, $value, $answers, PREG_SET_ORDER);
        preg_match('/"categories"\s*:\s*\[[^\]]*\]/', $value, $categories);

        return implode(',', array_map(static fn(array $m) => "$m[1]:$m[2]", $answers)) . ($categories[0] ?? '');
    }

    /** Of what no page is made from: that it's there, or its value if that's as short as a yes or no */
    private function addKnown(string $trait, string $value): void
    {
        $isPlain = self::isPlain($value) || strlen($value) < self::SEARCHABLE;
        $this->values[$trait] = $isPlain ? $value : '+';
        $this->hide($isPlain ? null : $value);
    }

    private function hide(?string ...$values): void
    {
        foreach ($values as $value) {
            if ($value !== null && strlen($value) >= self::SEARCHABLE) {
                $this->secrets[] = $value;
            }
        }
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

    /** @return array{string, string} The kind of device, and an iPhone's or iPad's version of iOS */
    private static function platform(string $agent): array
    {
        return match (true) {
            preg_match('/(iPad|iPhone|iPod).*?(?: OS (\d+)|$)/', $agent, $m) === 1 => [$m[1], $m[2] ?? ''],
            str_contains($agent, 'Android') && str_contains($agent, 'Mobile') => ['Android phone', ''],
            str_contains($agent, 'Android') => ['Android tablet', ''],
            preg_match('/Windows Phone|Windows|Macintosh|CrOS|Linux|X11/', $agent, $m) === 1 => [$m[0], ''],
            default => ['other', ''],
        };
    }

    /**
     * The kind of device with its browser or app: every name the user agent gives, without most version numbers. An
     * app's own name stays (a site can leave out its header in its own app), and so does a crawler's.
     */
    private static function device(string $agent): string
    {
        $platform = trim(implode(' ', self::platform($agent)));

        preg_match_all('/\((?:[^()]++|\([^()]*+\))*+\)|\[[^\]]*+\]/', $agent, $notes);
        $names = str_replace($notes[0], ' ', $agent);
        foreach ($notes[0] as $note) {
            if ($note[0] === '[') {
                $names .= ' ' . strtok($note, '/;]');
            } elseif (preg_match('/compatible|\+?http|bot|crawl|spider/i', $note) === 1) {
                $names .= " $note";
            }
        }
        $names = trim((string) preg_replace(['~/[^\s;)]+~', '/[\d._]+/', '/\s+/'], ['', '', ' '], $names));

        // Safari's by the number, others by tens (a page made for old browsers draws the line somewhere)
        $version = '';
        if (preg_match('~Version/(\d+)[\d.]*(?: Mobile/\w+)? Safari~', $agent, $m) === 1) {
            $version = $m[1];
        } elseif (preg_match('~(?:SamsungBrowser|FxiOS|CriOS|Firefox|Chrome|MSIE|rv)[/ :](\d+)~', $agent, $m) === 1) {
            $version = intdiv((int) $m[1], 10) . 'x';
        }

        return "$platform $names $version";
    }

    /**
     * The language the visitor's browser asks for first, and the order it puts this install's languages in
     *
     * @param string[] $languages
     */
    private static function language(string $accepted, array $languages): string
    {
        $weights = [];
        foreach (explode(',', strtolower($accepted)) as $part) {
            [$tag, $weight] = array_pad(explode(';q=', str_replace(' ', '', $part), 2), 2, '1');
            if ($tag !== '') {
                $weights[$tag] ??= (float) $weight;
            }
        }
        arsort($weights);
        $primary = static fn(string $tag): string => explode('-', strtolower($tag))[0];
        $order = array_intersect(array_map($primary, array_keys($weights)), array_map($primary, $languages));

        return array_key_first($weights) . ' ' . implode('>', array_unique($order));
    }

    /** The page the visitor came from; of an ad's ID in its address only that it's there */
    private function referrer(string $address): string
    {
        [$page, $query] = array_pad(explode('?', explode('#', $address)[0], 2), 2, '');
        $kept = [];
        foreach (array_diff(explode('&', $query), ['']) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $isId = KnownNames::isParameter(urldecode($name)) && !self::isPlain(urldecode($value));
            $kept[] = $isId ? $name : $pair;
            if ($isId) {
                $this->hide($address, urldecode($value));
            }
        }

        return $page . ($kept === [] ? '' : '?' . implode('&', $kept));
    }
}
