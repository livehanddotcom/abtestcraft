<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use livehand\abtestcraft\ABTestCraft;

/**
 * What code asks PHP itself about the visitor, past Craft (`$_SERVER['HTTP_DNT']`, `$_COOKIE[$name]`), and which
 * parameters of the address it looks at. Nothing tells when that's done, so it's looked for in the code that ran: the
 * site's own, and once for each version of its packages in theirs. Questions are written as Questions has them.
 */
final class AskingCode
{
    /**
     * Packages that ask nothing for a page's sake: Craft and Yii (whoever uses their request is noticed), Composer's
     * own files, libraries, tools that report errors, and Blitz (it only looks for its own copy by the parameters).
     * And forms plugins, that never go by more than one cookie or parameter at a time: for that, each trait on its
     * own is enough (SeenPages).
     */
    private const LEFT_OUT = '~^(?:craftcms/cms|yiisoft/[\w-]+|composer|vlucas/phpdotenv|ralouphie/getallheaders'
        . '|twig/twig|psy/psysh|illuminate/[\w-]+|symfony/(?!http-foundation/)[\w-]+|guzzlehttp/guzzle'
        . '|monolog/monolog|ezyang/htmlpurifier|voku/[\w-]+|amphp/[\w-]+|sentry/[\w-]+|bugsnag/[\w-]+'
        . '|rollbar/[\w-]+|honeybadger-io/[\w-]+|putyourlightson/craft-blitz|solspace/craft-(?:freeform|express-forms)'
        . '|verbb/(?:formie|base))/~';

    /** A package's folders with what other requests are for: page views load some of it to know what there is */
    private const FOR_OTHERS = '~/(?:controllers?|console|jobs?|queue|migrations)/~i';

    /**
     * Packages that look at parameters, but choose nothing by what ads add (Questions::AD): they take one whose name
     * is in a setting, pass all of them on to a link, or have a class with such a name. Of the 100 most used plugins,
     * these are all that look at any (December 2026). One that's missing costs its site's ads some speed.
     */
    private const NOT_ABOUT_ADS = '~^(?:craftcms/commerce|dolphiq/redirect|enupal/translate|nystudio107/craft-retour'
        . '|nystudio107/craft-seomatic|rynpsc/craft-phone-number|vaersaagod/geomate|verbb/(?:hyper|knock-knock))/~';

    /**
     * Packages that ask Craft for the visitor's IP address, but for no page: they note it in a cart, a list or a log,
     * send it along with a form, or let people in by it (Knock Knock, which tells every cache to keep away then). Of
     * the 217 we looked at, these have it in a file that a page can use (January 2027).
     */
    private const NOT_ABOUT_IP = '~^(?:craftcms/commerce(?:-[\w-]+)?|diginov/craft-sentry-logger'
        . '|hybridinteractive/craft-contact-form-extensions|matt-west/craft-recaptcha'
        . '|verbb/(?:abandoned-cart|gift-voucher|knock-knock|wishlist))/~';

    /** ... and others that let people in by it, but only while this setting of theirs says so */
    private const GATES = [
        'putyourlightson/craft-sherlock' => 'restrictFrontEndIpAddresses',
        'verbb/patrol' => 'maintenanceModeEnabled',
    ];

    private const NAME = '(?|"([^"$]+)"|\'([^\']+)\')';

    /** What's asked (1), and by which name (2). Without a name in quotes, all of it counts as asked. */
    private const ASKING = '/(?|\$_(SERVER|COOKIE|GET|REQUEST|ENV)\b(?:\s*\[\s*' . self::NAME . '\s*\])?'
        . '|["\']_(SERVER|COOKIE|GET|REQUEST|ENV)["\']'
        . '|\b(?i:filter_input(?:_array)?)\s*\(\s*INPUT_(\w+)(?:\s*,\s*' . self::NAME . ')?'
        . '|\b(?:apache_)?((?i:getenv)|env)\s*\(\s*' . self::NAME
        . '|\b(?i:(?:get)?(queryParam)s?)\b(?:\s*\(\s*' . self::NAME . ')?'
        . '|(?:\bgetP|\.p)(aram)\s*\((?:\s*' . self::NAME . ')?'
        . '|\b(?i:(getallheaders|apache_request_headers|get_browser))\s*\()/';

    /**
     * What's asked of Craft: the question's own word (1), or whose (2) headers or cookies (3) are only written to (4)
     * or read by a name (5)
     */
    private const ASKING_CRAFT = '/->\s*(is(?=MobileBrowser\b)|(?:get)?(?:userAgent|referrer|\w+Languages?)\b)'
        . '|(\w*)(?:\(\))?\s*\??->\s*(?:get)?(?:raw)?(headers|cookies)\b(?:\(\))?'
        . '(?:\s*\??->\s*(?:(set|add|setDefault|removeAll)\b|\w+\s*\(\s*' . self::NAME . '))?/i';

    /** What a template does on the server. The rest is for the browser: a script there can read its address itself. */
    private const TWIG = '/\{\{.*?\}\}|\{%.*?%\}/s';

    /** Other ways to a parameter: all of them as they're written, or one by its name (`request.get('utm_source')`) */
    private const ASKING_ADDRESS = '/\bQUERY_STRING\b|(?:->|\.)\s*(?:getQ|q)ueryString\w*'
        . '|\brequest(?:\(\))?\s*(?:\??->|\.)\s*get\s*\(\s*(?:' . self::NAME . ')?/i';

    /** Any variable of the server by a name that isn't written there: `getenv($name)` */
    private const ANY_VARIABLE = '/\bgetenv\s*\(\s*[^"\'\s]/i';

    /** ... and any header */
    private const ANY_HEADER = ['server *', 'header *'];

    /** Not questions, but what a package's file has to do with the visitor's IP address: it knows a name of it */
    private const NAMES_IP = 'names ip';

    /** ... or it asks Craft for it. That's noticed (VisitorIp), but not always who it was (aboutIp()). */
    private const ASKS_FOR_IP = 'asks for ip';

    /** ... or it's one of GATES, and asks for it */
    private const GATE = 'gate ';

    private const CACHE_KEY = 'abtestcraft.askingCode.';
    private const REMEMBERED_FOR = 30 * 86400;
    private const HASH_BYTES = 6;

    /** @return string[] What a piece of PHP or Twig asks */
    public static function in(string $code): array
    {
        preg_match_all(self::ASKING, $code, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $asked = array_map(static function (array $m): ?string {
            [$of, $name] = [strtolower($m[1]), $m[2] ?? null];

            return match (true) {
                in_array($of, ['server', 'getenv', 'env'], true) => self::ofServer($name),
                $of === 'cookie' => 'cookie ' . ($name ?? '*'),
                in_array($of, ['get', 'request', 'queryparam', 'aram'], true) => self::ofAddress($name),
                $of === 'get_browser' => 'header user-agent',
                in_array($of, ['getallheaders', 'apache_request_headers'], true) => 'header *',
                default => null,
            };
        }, $found);

        return array_values(array_unique(array_filter($asked)));
    }

    /** @return string[] What a piece of PHP asks Craft's request */
    public static function askingCraft(string $code): array
    {
        preg_match_all(self::ASKING_CRAFT, $code, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $asked = array_map(static function (array $m): ?string {
            [$word, $whose, $of] = [strtolower((string) $m[1]), (string) $m[2], strtolower((string) $m[3])];
            // (A response has headers and cookies too)
            $isResponses = $m[4] !== null || preg_match('/response$|^sender$/i', $whose) === 1;
            $name = $m[5] ?? '*';

            return match (true) {
                $word === 'is' => 'mobile',
                $word !== '' => 'header ' . match (true) {
                    str_ends_with($word, 'agent') => 'user-agent',
                    str_ends_with($word, 'referrer') => 'referer',
                    default => 'accept-language',
                },
                $isResponses => null,
                default => $of === 'headers' ? 'header ' . strtolower($name) : "cookie $name",
            };
        }, $found);

        return array_values(array_unique(array_filter($asked)));
    }

    /** Whether a piece of PHP looks at headers by a name that isn't written there: in a list, or all of them */
    public static function isByAnyName(string $code): bool
    {
        return array_intersect(self::ANY_HEADER, [...self::in($code), ...self::askingCraft($code)]) !== []
            || preg_match(self::ANY_VARIABLE, $code) === 1;
    }

    /**
     * Whoever goes through all headers, or a list of them, can mean the visitor's IP address, and the answer to such a
     * question leaves that out (Traits). So it's a question of its own where some package knows what it's called, or a
     * setting does (aboutIp()). (The site's own files: UsedFiles::mentionIp().)
     *
     * @param string[] $questions All that were asked for a page
     * @return string[]
     */
    public static function withIp(array $questions): array
    {
        $isForIp = in_array(self::NAMES_IP, $questions, true)
            && array_intersect(self::ANY_HEADER, $questions) !== [];

        return [
            ...array_diff($questions, [self::NAMES_IP, self::ASKS_FOR_IP]),
            ...($isForIp ? ['ip'] : []),
        ];
    }

    /**
     * What else has to do with the visitor's IP address (withIp()): a header's name in a setting, and a package that
     * can be the one that asked Craft for it
     *
     * @param string[] $usedFiles PHP files and templates that were used when someone had asked Craft, if it can't be
     *        told who that was
     * @return string[]
     */
    public static function aboutIp(array $usedFiles): array
    {
        $isAsked = $usedFiles !== [] && in_array(self::ASKS_FOR_IP, self::inPackages($usedFiles), true);

        return [
            ...(VisitorIp::isNamedInSettings() ? [self::NAMES_IP] : []),
            ...($isAsked ? ['ip'] : []),
        ];
    }

    /** @return string[] What a file asks */
    public static function inFile(string $file, string $code): array
    {
        if (preg_match(self::ASKING, $code) !== 1) {
            return [];
        }

        // (Without comments. That takes longer.)
        return self::in(str_ends_with($file, '.php') ? php_strip_whitespace($file) : $code);
    }

    /** @return string[] What a file of the site's own asks about ads (Questions::AD) */
    public static function aboutAds(string $file, string $code): array
    {
        if (!str_ends_with($file, '.php')) {
            preg_match_all(self::TWIG, (string) preg_replace('/\{#.*?#\}/s', '', $code), $parts);
            $code = implode("\n", $parts[0]);
        } elseif (preg_match(self::ASKING_ADDRESS, $code) === 1) {
            $code = php_strip_whitespace($file);
        }
        $asked = self::inFile($file, $code);
        preg_match_all(self::ASKING_ADDRESS, $code, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($found as $match) {
            $asked[] = (string) self::ofAddress($match[1] ?? null);
        }

        return self::ofAds($asked);
    }

    /**
     * What's asked about parameters, as questions about ads
     *
     * @param string[] $asked
     * @return string[]
     */
    private static function ofAds(array $asked): array
    {
        return array_values(array_unique(preg_filter('/^parameter /', Questions::AD . ' ', $asked)));
    }

    /**
     * What the packages' files ask, and what one of them has to do with the visitor's IP address (withIp())
     *
     * @param string[] $usedFiles PHP files and templates that this request used
     * @return string[]
     */
    public static function inPackages(array $usedFiles): array
    {
        $files = [];
        foreach (self::packageFiles($usedFiles) as $path => $file) {
            // (Composer's list says the same as before if only a package's code is another: with a patch, or when its
            // folder is copied again)
            $is = md5($path . ' ' . Sources::stateOf($file), true);
            $files[substr($is, 0, self::HASH_BYTES)] = [$path, $file];
        }
        $cache = Craft::$app->getCache();
        // (What's known of the packages before an update isn't needed any more)
        $installed = Craft::$app->getPath()->getVendorPath() . '/composer/installed.php';
        $key = self::CACHE_KEY . md5(ABTestCraft::getInstance()->getVersion() . Sources::stateOf($installed));
        $known = $cache->get($key);
        ['files' => $searched, 'asked' => $asked] = is_array($known) ? $known : ['files' => '', 'asked' => []];
        $new = array_diff_key($files, array_flip(str_split($searched, self::HASH_BYTES)));
        foreach ($new as $hash => [$path, $file]) {
            $code = (string) @file_get_contents($file);
            $questions = self::inFile($file, $code);
            $ofAds = preg_match(self::NOT_ABOUT_ADS, $path) === 1 ? [] : self::ofAds($questions);
            if (VisitorIp::isNamedIn($file, $code)) {
                $isByAnyName = preg_match(self::ANY_VARIABLE, php_strip_whitespace($file)) === 1;
                $questions[] = $isByAnyName ? 'ip' : self::NAMES_IP;
            }
            $questions = [...$questions, ...self::askingCraftForIp($path, $file, $code)];
            if ($questions !== []) {
                $asked[$hash] = [...$questions, ...$ofAds];
            }
        }
        if ($new !== []) {
            $searched .= implode('', array_map('strval', array_keys($new)));
            $cache->set($key, ['files' => $searched, 'asked' => $asked], self::REMEMBERED_FOR);
        }

        $found = array_unique(array_merge(...array_values(array_intersect_key($asked, $files))));
        $gates = preg_grep('/^' . self::GATE . '/', $found) ?: [];

        return [...array_diff($found, $gates), ...(array_filter($gates, self::isClosed(...)) === [] ? [] : ['ip'])];
    }

    /** @return string[] What a package's file has to do with the visitor's IP address, if it asks Craft for it */
    private static function askingCraftForIp(string $path, string $file, string $code): array
    {
        $isUnnoticed = VisitorIp::isAskedUnnoticedIn($file, $code);
        $package = implode('/', array_slice(explode('/', $path), 0, 2));

        return match (true) {
            preg_match(self::NOT_ABOUT_IP, $path) === 1 => [],
            !$isUnnoticed && !VisitorIp::isAskedIn($file, $code) => [],
            isset(self::GATES[$package]) => [self::GATE . $package],
            default => [$isUnnoticed ? 'ip' : self::ASKS_FOR_IP],
        };
    }

    /** Whether a plugin that can let in only some people does so now */
    private static function isClosed(string $gate): bool
    {
        $package = substr($gate, strlen(self::GATE));
        foreach (Craft::$app->getPlugins()->getAllPlugins() as $plugin) {
            if ($plugin->packageName === $package) {
                return !empty($plugin->getSettings()->{self::GATES[$package]} ?? null);
            }
        }

        return false;
    }

    /**
     * @param string[] $files
     * @return array<string, string> Those of packages that could ask something for a page, by their path in `vendor`.
     *         Not this plugin's: what it asks about a visitor is for the test (Questions leaves that out too).
     */
    public static function packageFiles(array $files): array
    {
        $vendor = (string) realpath(Craft::$app->getPath()->getVendorPath()) . DIRECTORY_SEPARATOR;
        $own = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        $found = [];
        foreach ($files as $file) {
            $path = strtr(substr($file, strlen($vendor)), '\\', '/');
            $isPackages = str_starts_with($file, $vendor) && !str_starts_with($file, $own);
            if ($isPackages && self::canAskForAPage($path)) {
                $found[$path] = $file;
            }
        }

        return $found;
    }

    /** @param string $path In `vendor` */
    public static function canAskForAPage(string $path): bool
    {
        return preg_match(self::LEFT_OUT, $path) !== 1 && preg_match(self::FOR_OTHERS, $path) !== 1;
    }

    /** Null for what's the same for everyone who opens the page */
    private static function ofServer(?string $name): ?string
    {
        // (As Traits has it)
        $name = $name === null ? null : (string) preg_replace('/^(?:REDIRECT_)+/', '', $name);

        return match (true) {
            $name === null => 'server *',
            str_starts_with($name, 'HTTP_') => 'header ' . strtolower(strtr(substr($name, 5), '_', '-')),
            in_array($name, ['REMOTE_ADDR', 'REMOTE_HOST', 'GEOIP_ADDR'], true) => 'ip',
            KnownNames::isServerVariable($name) => null,
            default => "server $name",
        };
    }

    /** Null for a parameter that sends its visitors the ordinary way anyhow (Traits) */
    private static function ofAddress(?string $name): ?string
    {
        $isKnown = $name === null || KnownNames::clickId($name) !== null || KnownNames::campaign($name) !== null;

        return $isKnown ? 'parameter ' . ($name ?? '*') : null;
    }
}
