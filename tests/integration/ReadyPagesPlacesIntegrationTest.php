<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use craft\helpers\FileHelper;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Pages made for where their visitor is, by the IP address: nobody else may get one (ReadyPagesService). Craft can
 * tell when it's asked for the address, but a site's own code and other plugins find it without Craft, too.
 */
final class ReadyPagesPlacesIntegrationTest extends Unit
{
    use ReadyVisits {
        _after as private leaveReadyVisits;
    }

    private const NAMES = "'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'";

    /** A plugin's folder next to the site's others */
    private const PACKAGE = CRAFT_ROOT_PATH . '/vendor/abtestcraft-tests';

    /** A folder of the site's config, for one of its environments */
    private const CONFIG = CRAFT_ROOT_PATH . '/config/_ready-pages';

    protected function _after(): void
    {
        foreach ([self::PACKAGE, self::CONFIG] as $folder) {
            if (is_dir($folder)) {
                FileHelper::removeDirectory($folder);
            }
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

    private function seeTwoCountries(): void
    {
        $this->addToPage('<p id="extra">Shipping from {{ craft.app.params.country }}</p>');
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
