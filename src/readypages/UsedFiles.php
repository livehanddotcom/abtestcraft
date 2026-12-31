<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use Twig\Environment;

/**
 * The site's own files a page was made from: once one of them changes, the page is made again. A plugin's don't need
 * looking at, they change with Composer's list of packages. Also what the site's own code does that can only be found
 * by reading it.
 */
final class UsedFiles
{
    private const MAX_ASSETS = 30;

    /** With more folders of templates, looking at all of them for each page takes too long: the upper ones, then */
    private const MAX_FOLDERS = 300;

    /** Composer's list of packages: another once one is updated */
    private const PACKAGES = '/composer/installed.php';

    /**
     * Words in a template or module that make a page by chance in a way Chance can't see (`random_int()`, an order the
     * database shuffles). Not `Math.random()`, which is the browser's.
     */
    private const CHANCE = '/(?<!Math\.)\b(?:random|shuffle|random_int|random_bytes|inRandomOrder|Randomizer)\b/';

    /** ... or that start PHP's row of chance numbers: from today's date, say, for a tip that's the same for everyone */
    private const STARTS_CHANCE = '/\b(?:mt_)?srand\s*\(/i';

    /** ... or for the visitor's IP address, without asking Craft for it (`$_SERVER['REMOTE_ADDR']`) */
    private const IP_ADDRESS = '/(?:user|client|visitor|remote|real|connecting)[-_]?ip\b'
        . '|(?:remote|user)_?(?:addr|host)\b|forwarded[-_]for\b|gethostbyaddr/i';

    /**
     * ... but not what only names it: where Craft is told which header a proxy puts it in, and which proxies to believe
     * (`->ipHeaders(['CF-Connecting-IP'])`), and the names of settings (`'recordRemoteIp' => true`)
     */
    private const IP_SETTINGS = [
        '/\b(?:ipHeaders|trustedHosts|secureHeaders)\b["\']?\s*\]?\s*(?:=>?|\()\s*'
            . '(?:(\[(?:[^\[\]]++|(?1))*+\])|array\s*(\((?:[^()]++|(?2))*+\)))/i',
        '/(["\'])[\w.-]+\1\s*=>/',
    ];

    /** ... or that ask another server past the tools Craft and plugins use, or tell it of the visit */
    private const CALL = '/\b(?:curl_exec|curl_multi_exec|fsockopen|stream_socket_client|SoapClient)\b'
        . '|\bfile_get_contents\(\s*["\']https?:/i';

    /**
     * What a template says about how long its page is right: `{% expires in 5 minutes %}`, `{% header "Cache-Control:
     * private" %}`. (Browsers don't go by a `<meta>` that says so.)
     */
    private const LIFETIME = '/\{%[-~]?\s*expires\b.*?%\}|(?<![\w-])(?<!http-equiv=["\'])Cache-Control\b[^\n%}]*'
        . '|\bset(?:No)?CacheHeaders\b[^\n%}]*/is';
    private const LIFETIME_UNKNOWN = '/\b(?:expires|private|no-store|set(?:No)?CacheHeaders|max-?age\s*=(?!\s*"?\d))/i';

    /** A table it reads: `->from('{{%opening_hours}}')`, or the one of a record */
    private const READS = '/(?:from|join|\btableName)\b[^;]{0,300}?\{\{%(\w+)\}\}/i';

    /**
     * @param string[] $all Files and folders
     * @param array<string, string>|null $code What's in the ones that are code, once it's asked for
     */
    private function __construct(public readonly array $all, private ?array $code = null)
    {
    }

    /** Null when Twig keeps its templates another way than it's known to */
    public static function of(string $html): ?self
    {
        $templates = self::templates();
        if ($templates === null) {
            return null;
        }
        $packages = Craft::$app->getPath()->getVendorPath() . self::PACKAGES;
        $settings = (string) Craft::getAlias('@dotenv', false);

        $files = new self(array_values(array_unique([
            ...$templates,
            ...array_map('dirname', $templates),
            ...self::templateFolders(),
            ...self::ownCode(),
            ...self::assetsIn($html),
            ...self::translationFolders(),
            Craft::$app->getConfig()->configDir,
            ...array_filter([$packages, $settings], 'is_file'),
        ])));
        $named = self::withoutPackages(NamedFiles::in($files->code()));

        return new self(array_values(array_unique([...$files->all, ...$named])), $files->code);
    }

    /** Whether the site's own code that ran so far can start PHP's row of chance numbers itself */
    public static function startChance(): bool
    {
        foreach (self::ownCode() as $file) {
            if (preg_match(self::STARTS_CHANCE, (string) @file_get_contents($file)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether one of them mentions chance */
    public function mentionChance(): bool
    {
        return preg_grep(self::CHANCE, $this->code()) !== [];
    }

    /**
     * Whether one of them mentions the visitor's IP address. Not what runs before Craft: there it's put right for a
     * proxy, if anything.
     */
    public function mentionIp(): bool
    {
        $start = [realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')), Craft::getAlias('@root') . '/bootstrap.php'];
        $files = preg_grep(self::IP_ADDRESS, array_diff_key($this->code(), array_flip(array_filter($start)))) ?: [];
        foreach ($files as $file => $code) {
            // (Only now without comments: that takes longer)
            $code = str_ends_with($file, '.php')
                ? php_strip_whitespace($file) ?: $code
                : preg_replace('/\{#.*?#\}/s', '', $code) ?? $code;
            if (preg_match(self::IP_ADDRESS, preg_replace(self::IP_SETTINGS, '', $code) ?? $code) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether one of them asks another server for something */
    public function mentionCall(): bool
    {
        return preg_grep(self::CALL, $this->code()) !== [];
    }

    /**
     * How long the page is right by what its templates say, in seconds: 0 if it's for one visitor only, or if that
     * can't be told by reading them. Null when they don't say.
     */
    public function statedLifetime(): ?int
    {
        $templates = preg_grep('/\.php$/', array_keys($this->code()), PREG_GREP_INVERT) ?: [];
        $twig = implode("\n", array_intersect_key($this->code(), array_flip($templates)));
        preg_match_all(self::LIFETIME, (string) preg_replace('/\{#.*?#\}/s', '', $twig), $found);
        $lifetimes = array_map(static fn(string $said): ?int => match (true) {
            preg_match('/\bexpires\s+in\s+(\d+\s+\w+)/i', $said, $in) === 1 => (int) strtotime("+$in[1]", 0),
            preg_match('/\bsetCacheHeaders\(\s*(\d+)/i', $said, $in) === 1 => (int) $in[1],
            preg_match(self::LIFETIME_UNKNOWN, $said) === 1 => 0,
            default => ResponseHeaders::ageIn($said),
        }, $found[0]);
        $lifetimes = array_filter($lifetimes, 'is_int');

        return $lifetimes === [] ? null : min($lifetimes);
    }

    /**
     * What the visitor is asked in them that nothing told of (Questions), and in the packages' files
     *
     * @param string[] $filesBefore Files that ran before anyone listened
     * @return string[]
     */
    public function questions(array $filesBefore): array
    {
        $asked = AskingCode::inPackages();
        foreach ($this->code() as $file => $code) {
            $parameters = array_map(static fn(string $name) => "parameter $name", KnownNames::parametersIn($code));
            array_push(
                $asked,
                ...AskingCode::inFile($file, $code),
                ...AskingCode::aboutAds($file, $code),
                ...$parameters,
            );
        }
        $before = array_intersect_key($this->code(), array_flip($filesBefore));
        foreach (AskingCode::packageFiles($filesBefore) as $file) {
            $before[$file] = (string) @file_get_contents($file);
        }
        foreach ($before as $code) {
            array_push($asked, ...AskingCode::askingCraft($code));
        }

        return array_values(array_unique($asked));
    }

    /**
     * What the site's own code asks the database before anyone listens (a module, as Craft starts it), as far as that
     * can be told by reading it
     *
     * @param string[] $filesBefore Files that ran before
     * @return ReadStatement[] One for each table
     */
    public function statements(array $filesBefore): array
    {
        $code = implode("\n", array_intersect_key($this->code(), array_flip($filesBefore)));
        preg_match_all(self::READS, $code, $found);
        $schema = Craft::$app->getDb()->getSchema();

        return array_map(
            static fn(string $table) => new ReadStatement(
                'SELECT * FROM ' . $schema->getRawTableName("{{%$table}}"),
            ),
            array_values(array_unique($found[1])),
        );
    }

    /** @return array<string, string> */
    private function code(): array
    {
        if ($this->code === null) {
            $this->code = [];
            foreach (preg_grep('/\.(?:twig|html|php)$/', $this->all) ?: [] as $file) {
                if (!str_ends_with($file, self::PACKAGES) && is_file($file)) {
                    $this->code[$file] = (string) @file_get_contents($file);
                }
            }
        }

        return $this->code;
    }

    /** @return string[]|null */
    private static function templates(): ?array
    {
        if (!property_exists(Environment::class, 'loadedTemplates')) {
            return null;
        }
        $files = [];
        $loaded = new \ReflectionProperty(Environment::class, 'loadedTemplates');
        foreach ($loaded->getValue(Craft::$app->getView()->getTwig()) ?? [] as $template) {
            $files[] = $template->getSourceContext()->getPath();
        }

        return self::withoutPackages(array_unique(array_filter($files, static fn(string $file) => $file !== '')));
    }

    /**
     * All folders the site can have templates in. A new one can take another's place (Craft takes `<site>/page.twig`
     * before `page.twig`), or be the first of its name (`{% include 'banner' ignore missing %}`).
     *
     * @return string[]
     */
    private static function templateFolders(): array
    {
        $roots = Craft::$app->getView()->getSiteTemplateRoots();
        $folders = self::withoutPackages(array_filter(
            [Craft::$app->getPath()->getSiteTemplatesPath(), ...array_merge([], ...array_values($roots))],
            'is_dir',
        ));
        for ($i = 0; $i < count($folders) && $i < self::MAX_FOLDERS; $i++) {
            array_push($folders, ...self::foldersIn($folders[$i]));
        }

        return array_slice($folders, 0, self::MAX_FOLDERS);
    }

    /** @return string[] The PHP files that ran: modules, config, translations */
    private static function ownCode(): array
    {
        return self::withoutPackages(get_included_files());
    }

    /** @return string[] Where the site's translations are: a language can get its first ones */
    private static function translationFolders(): array
    {
        $folder = (string) Craft::getAlias('@translations', false);

        return $folder === '' ? [] : [$folder, ...self::foldersIn($folder)];
    }

    /** @return string[] */
    private static function foldersIn(string $folder): array
    {
        // (A path can have brackets in it, which would be a pattern)
        return glob(addcslashes($folder, '*?[]{}\\') . '/*', GLOB_ONLYDIR) ?: [];
    }

    /**
     * @param string[] $files
     * @return string[] Those of the site itself: not Composer's, nor what Craft writes in its storage folder, nor this
     *         plugin's (which can be in a folder of the site's too)
     */
    private static function withoutPackages(array $files): array
    {
        $paths = Craft::$app->getPath();
        foreach ([$paths->getVendorPath(), $paths->getStoragePath(), dirname(__DIR__, 2)] as $folder) {
            foreach (array_unique([$folder, (string) realpath($folder)]) as $prefix) {
                $files = $prefix === '' ? $files : array_filter(
                    $files,
                    static fn(string $file) => !str_starts_with($file, $prefix . DIRECTORY_SEPARATOR),
                );
            }
        }

        return array_values($files);
    }

    /**
     * The page's own scripts and styles on this server: a new version of the site can replace them, or delete the ones
     * whose names have a code in them
     *
     * @return string[]
     */
    private static function assetsIn(string $html): array
    {
        preg_match_all('/<(?:link|script)\b[^>]*?\s(?:href|src)\s*=\s*["\']([^"\'\s>]+)/i', $html, $found);
        $roots = array_filter(array_unique([
            rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/'),
            rtrim((string) Craft::getAlias('@webroot', false), '/'),
        ]));
        $files = [];
        foreach (array_unique($found[1]) as $address) {
            $host = parse_url($address, PHP_URL_HOST);
            $path = parse_url($address, PHP_URL_PATH);
            $isOwn = !$host || $host === Craft::$app->getRequest()->getHostName();
            if (!$isOwn || !$path || preg_match('/\.(?:css|m?js)$/i', $path) !== 1) {
                continue;
            }
            foreach ($roots as $root) {
                $file = $root . '/' . ltrim(rawurldecode($path), '/');
                if (is_file($file)) {
                    $files[] = $file;
                    break;
                }
            }
        }

        return array_slice($files, 0, self::MAX_ASSETS);
    }
}
