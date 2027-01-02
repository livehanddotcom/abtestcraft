<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\helpers\FileHelper;
use craft\services\Path;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use livehand\abtestcraft\readypages\AskingCode;
use livehand\abtestcraft\readypages\UsedFiles;
use livehand\abtestcraft\readypages\VisitorIp;
use livehand\abtestcraft\tests\Support\GeoPlugin;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Pages made for where their visitor is, by the IP address: nobody else may get one (ReadyPagesService). Craft can
 * tell when it's asked for the address, but a site's own code and other plugins find it without Craft, too.
 */
final class ReadyPagesPlacesIntegrationTest extends Unit
{
    use GeoPlugin;
    use ReadyVisits {
        _after as private leaveReadyVisits;
    }

    private const NAMES = "'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'";

    /** A folder of the site's config, for one of its environments */
    private const CONFIG = CRAFT_ROOT_PATH . '/config/_ready-pages';

    protected function _after(): void
    {
        $this->removeGeoPlugin();
        if (is_dir(self::CONFIG)) {
            FileHelper::removeDirectory(self::CONFIG);
        }
        $this->leaveReadyVisits();
    }

    /** @dataProvider ways */
    public function testNobodyGetsThePageOfAnotherCountry(string $findsAddress): void
    {
        $this->keepReady([], $findsAddress . ' ' . self::COUNTRY);
        $this->seeTwoCountries();
    }

    /** @return array<string, string[]> How a site's own code finds the address, by what it calls things */
    public static function ways(): array
    {
        $names = self::NAMES;
        $loop = static fn(string $list, string $each = '$header'): string => <<<PHP
            foreach ($list as $each) {
                if (!empty(\$_SERVER[\$header])) {
                    \$address = trim(explode(',', \$_SERVER[\$header])[0]);
                    break;
                }
            }
            PHP;
        $craft = <<<'PHP'
            foreach ($ipHeaders as $header) {
                $address ??= Craft::$app->getRequest()->getHeaders()->get($header);
            }
            PHP;

        return [
            'a list of its own' => ["\$sources = [$names]; " . $loop('$sources')],
            // (As Craft's setting is called)
            'a list called ipHeaders' => ["\$ipHeaders = [$names]; " . $loop('$ipHeaders')],
            'a setting called ipHeaders' => ["\$geo = ['ipHeaders' => [$names]]; " . $loop("\$geo['ipHeaders']")],
            'a class with such a property' => [<<<PHP
                \$address = (new class {
                    private array \$ipHeaders = [$names];

                    public function find(): string
                    {
                        {$loop('$this->ipHeaders')}

                        return \$address ?? '';
                    }
                })->find();
                PHP],
            'its names as keys' => [
                '$sources = ["HTTP_X_FORWARDED_FOR" => "proxy", "REMOTE_ADDR" => "direct"]; '
                    . $loop('$sources', '$header => $source'),
            ],
            'all variables taken apart' => [
                '["HTTP_X_FORWARDED_FOR" => $address] = $_SERVER + ["HTTP_X_FORWARDED_FOR" => ""];',
            ],
            'Craft\'s headers, by such a list' => ['$address = null; $ipHeaders = ["CF-Connecting-IP", "X-Forwarded-For"]; ' . $craft],
            'Craft\'s own list' => ['$address = null; $ipHeaders = Craft::$app->getRequest()->ipHeaders; ' . $craft],
            'its name' => ['$address = $_SERVER["HTTP_X_FORWARDED_FOR"] ?? $_SERVER["REMOTE_ADDR"];'],
        ];
    }

    /** One of its files knows the names, another one goes through the headers */
    public function testNobodyGetsItWhereAnotherPluginFindsTheAddress(): void
    {
        $find = '$address = \abtestcraft\tests\Headers::first(\abtestcraft\tests\Names::ALL); ';
        $this->keepReady([], $this->package() . $find . self::COUNTRY);
        $this->seeTwoCountries();
    }

    /**
     * Craft remembers that someone asked it for the address, but not who did as the site started. It can't tell at
     * all when someone asks who is at the other end. And where a header's name is in a setting, no code says it.
     *
     * @dataProvider questions
     */
    public function testNobodyGetsItFromAPluginThatAsks(string $address, string $code): void
    {
        $this->keepReady([], $this->behindAProxy() . $this->geoPlugin($address) . $code);
        $this->seeTwoCountries();
    }

    /** @return array<string, string[]> */
    public static function questions(): array
    {
        $request = '\Craft::$app->getRequest()->';
        $asked = 'Craft::$app->params["country"] = (new \abtestcraft\tests\Geo())->getCountry(); ';
        $later = 'Craft::$app->on(\craft\web\Application::EVENT_INIT, function () { ' . $asked . '}); ';
        $onThePage = 'Craft::$app->params["geo"] = new \abtestcraft\tests\Geo(); ';
        // (As the site's .env file does, where the name is in one piece)
        $setting = '$_SERVER["GEO_HEADER"] = $_ENV["GEO_HEADER"] = "%s_FORW" . "ARDED_FOR"; ';

        return [
            'before this plugin is there' => ["{$request}getUserIP()", $asked],
            'as Craft starts' => ["{$request}userIP", $later],
            'on the page' => ["{$request}getUserIP()", $onThePage],
            'who is at the other end, before' => ["{$request}getRemoteIP()", $asked],
            'who is at the other end, as Craft starts' => ["{$request}remoteIP", $later],
            'who is at the other end, on the page' => ["{$request}remoteIP", $onThePage],
            // (As with Apache or FPM, where that has the request's headers too)
            'a variable of the server, by a name from a list' => [
                'current(array_filter(array_map(fn($name) => getenv($name), '
                    . '["HTTP_CF_CONNECTING_IP", "HTTP_X_FORWARDED_FOR"])))',
                $onThePage,
            ],
            'a header named in a setting, before' => [
                "{$request}getHeaders()->get(strtr(\\craft\\helpers\\App::env('GEO_HEADER'), '_', '-'))",
                sprintf($setting, 'X') . $asked,
            ],
            'a header named in a setting, on the page' => [
                '$_SERVER[\craft\helpers\App::env("GEO_HEADER")]', sprintf($setting, 'HTTP_X') . $onThePage,
            ],
        ];
    }

    public function testNobodyGetsItFromAPluginsTemplate(): void
    {
        $templates = self::PACKAGE . '/geo/src/templates';
        FileHelper::writeToFile(
            "$templates/country.twig",
            '{% set ip = craft.app.request.remoteIP %}{{ ip|split(".")|first < 60 ? "France" : "Germany" }}',
        );
        $this->keepReady([], $this->behindAProxy() . sprintf(
            '\yii\base\Event::on(%s, %s, fn($event) => $event->roots["geo"] = %s);',
            '\craft\web\View::class',
            '\craft\web\View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS',
            var_export($templates, true),
        ));
        $this->seeTwoCountries('{% include "geo/country" %}');
    }

    /** Craft asks for the address itself as it looks up who's signed in, and plugins ask it for that as it starts */
    public function testToAskWhosSignedInIsNotToAskForTheAddress(): void
    {
        $unused = $this->geoPlugin('\Craft::$app->getRequest()->getRemoteAddress()');
        $this->keepReady([], "$unused Craft::\$app->getUser()->getIdentity();");
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
    }

    /**
     * Some of the public plugins have a file that asks, but not for a page: some only while a setting is on
     *
     * @dataProvider publicPlugins
     */
    public function testAPublicPluginThatAsksForSomethingElse(
        string $package,
        string $asks,
        ?string $setting = null,
    ): void {
        $app = Craft::$app;
        [$vendor, $paths, $plugins] = [$app->getVendorPath(), $app->getPath(), $app->getPlugins()];
        $folder = self::PACKAGE . '/' . md5($package);
        $file = "$folder/$package/src/services/Service.php";
        FileHelper::writeToFile($file, "<?php \$ip = Craft::\$app->getRequest()->$asks;");
        $isAsked = static fn(): bool => in_array(
            'ip',
            [...AskingCode::inPackages([realpath($file)]), ...AskingCode::aboutIp([realpath($file)])],
            true,
        );
        try {
            self::havePackagesIn($folder);
            $this->assertFalse($isAsked());
            if ($setting !== null) {
                $app->set('plugins', self::pluginsWith($package, [$setting => false]));
                $this->assertFalse($isAsked());
                $app->set('plugins', self::pluginsWith($package, [$setting => ['203.0.113.7']]));
                $this->assertTrue($isAsked());
            }
            // (Any other package does ask for the page)
            self::havePackagesIn(dirname($folder));
            $this->assertTrue($isAsked());
        } finally {
            $app->set('plugins', $plugins);
            $app->setVendorPath($vendor);
            $app->set('path', $paths);
        }
    }

    /** @return array<string, string[]> */
    public static function publicPlugins(): array
    {
        return [
            'Commerce, in the cart' => ['craftcms/commerce', 'getUserIP()'],
            'its gateways' => ['craftcms/commerce-stripe', 'getUserIP()'],
            'the contact form\'s captcha' => ['hybridinteractive/craft-contact-form-extensions', 'getUserIP()'],
            'another captcha' => ['matt-west/craft-recaptcha', 'userIP'],
            'a wishlist' => ['verbb/wishlist', 'userIP'],
            'the errors that a log sends' => ['diginov/craft-sentry-logger', 'getUserIP()'],
            'Knock Knock' => ['verbb/knock-knock', 'getRemoteIP()'],
            'Patrol, in maintenance mode' => ['verbb/patrol', 'getRemoteIP()', 'maintenanceModeEnabled'],
            'Sherlock, for some only' => ['putyourlightson/craft-sherlock', 'getUserIP()', 'restrictFrontEndIpAddresses'],
        ];
    }

    /**
     * What a package's file asks is looked up once, until the file is another. Composer's list of packages can still say
     * the same then: with a patch, or when a plugin of the site's own is copied into place again (R58-C3-1).
     *
     * @dataProvider updates
     */
    public function testAPackageThatAsksSinceItsUpdate(string $version, ?int $time): void
    {
        [$vendor, $paths] = [Craft::$app->getVendorPath(), Craft::$app->getPath()];
        $folder = self::PACKAGE . '/updated';
        $file = "$folder/someone/geo/src/Geo.php";
        $asks = static function (string $version, string $code) use ($folder, $file, $time): array {
            $list = "$folder/composer/installed.php";
            $says = "<?php return ['someone/geo' => '$version'];";
            foreach ([$file => "<?php $code", $list => $says] as $path => $text) {
                // (Composer leaves its list alone if it says the same)
                if (!is_file($path) || file_get_contents($path) !== $text) {
                    FileHelper::writeToFile($path, $text);
                    touch($path, $time);
                }
            }

            return AskingCode::inPackages([realpath($file)]);
        };
        try {
            self::havePackagesIn($folder);
            $this->assertSame([], $asks('1.0.0', '$country = "France";'));
            $this->assertSame(['header cf-ipcountry'], $asks($version, '$country = $_SERVER["HTTP_CF_IPCOUNTRY"];'));
        } finally {
            Craft::$app->setVendorPath($vendor);
            Craft::$app->set('path', $paths);
        }
    }

    /** @return array<string, array{string, int|null}> What Composer's list says then, and the time that all files have */
    public static function updates(): array
    {
        return [
            'another version' => ['1.1.0', null],
            'the same version' => ['1.0.0', null],
            // (Some tools that build servers give every file the same)
            'another version, and the same time' => ['1.1.0', 315532801],
            'the same version, and the same time' => ['1.0.0', 315532801],
        ];
    }

    private static function havePackagesIn(string $folder): void
    {
        Craft::$app->setVendorPath($folder);
        // (It remembers the last one)
        Craft::$app->set('path', new Path());
    }

    /** @param array<string, mixed> $settings */
    private static function pluginsWith(string $package, array $settings): Plugins
    {
        $plugin = new class('abtestcraft-tests') extends Plugin {
            /** @var array<string, mixed> */
            public array $itsSettings = [];

            protected function createSettingsModel(): ?Model
            {
                return new class($this->itsSettings) extends Model {
                    /** @param array<string, mixed> $values */
                    public function __construct(private readonly array $values)
                    {
                        parent::__construct();
                    }

                    public function __isset($name): bool
                    {
                        return isset($this->values[$name]);
                    }

                    public function __get($name): mixed
                    {
                        return $this->values[$name] ?? parent::__get($name);
                    }
                };
            }
        };
        $plugin->packageName = $package;
        $plugin->itsSettings = $settings;

        return new class($plugin) extends Plugins {
            public function __construct(private readonly Plugin $plugin)
            {
                parent::__construct();
            }

            public function getAllPlugins(): array
            {
                return [$this->plugin];
            }
        };
    }

    /** A site can tell Craft there which header it is, and a visitor can send anything */
    public function testAHeadersNameInASettingIsFound(): void
    {
        $name = 'ABTESTCRAFT_TESTS_HEADER';
        $config = Craft::$app->getProjectConfig();
        $this->assertFalse(VisitorIp::isNamedInSettings());
        try {
            foreach (['X-Forwarded-For', 'HTTP_CF_CONNECTING_IP', 'CF-Connecting-IP, X-Real-IP'] as $value) {
                $_ENV[$name] = $value;
                $this->assertTrue(VisitorIp::isNamedInSettings(), $value);
            }
            foreach (['', 'X-Country', 'Says "client-ip" in a sentence: https://example.com/'] as $value) {
                $_ENV[$name] = $value;
                $this->assertFalse(VisitorIp::isNamedInSettings(), $value);
            }
            unset($_ENV[$name]);
            foreach (['CRAFT_IP_HEADERS', 'HTTP_X_ANYTHING', 'REDIRECT_QUERY_STRING'] as $other) {
                $_SERVER[$other] = 'X-Forwarded-For';
                $this->assertFalse(VisitorIp::isNamedInSettings(), $other);
                unset($_SERVER[$other]);
            }
            Craft::$app->set('projectConfig', new class extends ProjectConfig {
                public function get(?string $path = null, bool $getFromExternalConfig = false): mixed
                {
                    return ['geo' => ['enabled' => true, 'settings' => ['sources' => [['header' => 'X-Real-IP']]]]];
                }
            });
            $this->assertTrue(VisitorIp::isNamedInSettings());
        } finally {
            unset($_ENV[$name]);
            Craft::$app->set('projectConfig', $config);
        }
    }

    /**
     * What a site does before Craft starts, in its index.php or bootstrap.php, puts the address right for a proxy. If
     * it goes through all headers, nothing else would tell if it was for more than that.
     *
     * @dataProvider starts
     */
    public function testWhatRunsBeforeCraft(string $code, bool $isAsking): void
    {
        $folder = self::PACKAGE . '/site';
        foreach (['web/index.php', 'bootstrap.php', 'modules/Geo.php'] as $file) {
            FileHelper::writeToFile("$folder/$file", "<?php\n$code");
        }
        $folder = (string) realpath($folder);
        $mentionIp = static fn(string $file): bool => \Closure::bind(
            static fn(): bool => (new UsedFiles(["$folder/$file"]))->mentionIp(),
            null,
            UsedFiles::class,
        )();
        // (Every site has @root, but tests only since later versions of Craft)
        [$aliases, $script] = [Craft::$aliases, $_SERVER['SCRIPT_FILENAME'] ?? null];
        try {
            Craft::setAlias('@root', $folder);
            $_SERVER['SCRIPT_FILENAME'] = "$folder/web/index.php";
            $this->assertSame([$isAsking, $isAsking, true], [
                $mentionIp('web/index.php'), $mentionIp('bootstrap.php'), $mentionIp('modules/Geo.php'),
            ]);
        } finally {
            Craft::$aliases = $aliases;
            $_SERVER['SCRIPT_FILENAME'] = $script;
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function starts(): array
    {
        return [
            'its name' => ['$_SERVER["REMOTE_ADDR"] = $_SERVER["HTTP_CF_CONNECTING_IP"] ?? $_SERVER["REMOTE_ADDR"];', false],
            'a list of names' => [
                'foreach (["HTTP_CF_CONNECTING_IP", "HTTP_X_FORWARDED_FOR"] as $name) { $ip ??= $_SERVER[$name] ?? null; }',
                true,
            ],
            'all headers' => ['$ip = array_change_key_case(getallheaders())["cf-connecting-ip"] ?? "";', true],
        ];
    }

    public function testAPluginThatOnlyKnowsItsNamesIsNoHarm(): void
    {
        $this->keepReady([], explode(';', $this->package())[0] . '; $names = \abtestcraft\tests\Names::ALL;');
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
    }

    /**
     * Behind a proxy a site says which header has the visitor's IP address, and other plugins have settings with such
     * names: nobody asks for the address there
     *
     * @dataProvider mentions
     */
    public function testToSayWhereTheIpAddressIsIsNotToAskForIt(string $file, string $code): void
    {
        FileHelper::writeToFile(self::CONFIG . "/$file", "<?php\n$code");
        $this->keepReady([], 'require ' . var_export(self::CONFIG . "/$file", true) . ';');
        $this->createTest(['trafficSplit' => 100]);
        $this->makeReady();
        $this->assertTrue(self::isReady($this->visit(1)));
    }

    /** @return array<string, string[]> */
    public static function mentions(): array
    {
        return [
            'Craft\'s settings' => [
                'general.php',
                '\craft\config\GeneralConfig::create()->ipHeaders(["CF-Connecting-IP", "X-Real-IP"])->devMode(false);',
            ],
            'its request\'s' => [
                'app.web.php',
                '$request = ["trustedHosts" => ["10.0.0.0/8" => ["X-Forwarded-For"], "any"], "cookies" => []];'
                    . '$request["ipHeaders"] = array("Client-IP", "X-Forwarded-For");',
            ],
            'another plugin\'s' => ['retour.php', '$retour = ["recordRemoteIp" => true];'],
            'a comment' => ['site.php', '/* The visitor\'s address (REMOTE_ADDR) is the proxy\'s here */'],
        ];
    }

    /** What a site does once it has the address (ReadyVisits::visit(): 20 to 119, by who they are) */
    private const COUNTRY = 'Craft::$app->params["country"] = (int) $address < 60 ? "France" : "Germany";';

    private function seeTwoCountries(
        string $country = '{{ craft.app.params.country ?? craft.app.params.geo.country }}',
    ): void {
        $this->addToPage("<p id=\"extra\">Shipping from $country</p>");
        $this->createTest(['trafficSplit' => 100]);
        $this->assertSame('Shipping from France', $this->extra($this->makeReady()));
        $this->assertSame('Shipping from France', $this->extra($this->visit(5)));
        $this->assertSame('Shipping from Germany', $this->extra($this->visit(60)));
    }

    /** @return string The code that loads it */
    private function package(): string
    {
        $names = self::NAMES;
        FileHelper::writeToFile(self::PACKAGE . '/places/src/Names.php', <<<PHP
            <?php
            namespace abtestcraft\\tests;
            final class Names { public const ALL = [$names]; }
            PHP);
        FileHelper::writeToFile(self::PACKAGE . '/places/src/Headers.php', <<<'PHP'
            <?php
            namespace abtestcraft\tests;
            final class Headers {
                public static function first(array $names): string {
                    $found = array_filter(array_map(fn(string $name) => $_SERVER[$name] ?? '', $names));
                    return explode(',', reset($found) ?: '')[0];
                }
            }
            PHP);

        return implode(' ', array_map(
            static fn(string $file) => 'require_once ' . var_export(self::PACKAGE . "/places/src/$file.php", true) . ';',
            ['Names', 'Headers'],
        )) . ' ';
    }
}
