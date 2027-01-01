<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use livehand\abtestcraft\readypages\AskingCode;
use livehand\abtestcraft\readypages\VisitorIp;
use PHPUnit\Framework\TestCase;

/**
 * A page made for where its visitor is must never be someone else's. Nothing tells when code finds the IP address
 * without asking Craft for it, so it's told by what it's called.
 */
class VisitorIpTest extends TestCase
{
    private const LIST = "['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR']";

    /** How a site's own code finds it, whatever it calls things */
    private const WAYS = [
        '$ip = $_SERVER["REMOTE_ADDR"];',
        'foreach (' . self::LIST . ' as $name) { $ip ??= $_SERVER[$name] ?? null; }',
        '$ipHeaders = ' . self::LIST . '; foreach ($ipHeaders as $name) { $ip ??= $_SERVER[$name] ?? null; }',
        'class Place { private array $trustedHosts = ' . self::LIST . '; }',
        '$settings = ["ipHeaders" => ' . self::LIST . ']; $ip = first($settings["ipHeaders"], $_SERVER);',
        '$from = ["HTTP_CF_CONNECTING_IP" => "Cloudflare", "REMOTE_ADDR" => "direct"];',
        '["HTTP_X_FORWARDED_FOR" => $ip] = $_SERVER + ["HTTP_X_FORWARDED_FOR" => ""];',
        'foreach (Craft::$app->getRequest()->ipHeaders as $name) { $ip ??= $headers->get($name); }',
        'foreach ($config->secureHeaders as $name) { $all[$name] = $headers->get($name); }',
        '$ip = $request->getUserIP();', '$isOffice = gethostbyaddr($address) === "office.example";',
        '$names = ["X-Remote-Addr", "office"];', '$names = ["X-Azure-ClientIP"];', '$names = ["CF-Connecting-IPv6"];',
        '$names = ["CloudFront-Viewer-Address"];', '$names = ["HTTP_X_FORWARDED"];', '$ip = getenv("remote_addr");',
        '$names = ["X-Envoy-External-Address"];', '$names = ["CF-Pseudo-IPv4"];', '$names = ["X-Azure-SocketIP"];',
        '$ip = $_SERVER["GEOIP_ADDR"];',
        'return ["ipHeaders" => array_merge($a, ["X-Real-IP"]), "isOffice" => $_SERVER["HTTP_X_REAL_IP"] === "192.0.2.7"];',
        '$config->trustedHosts(array_fill_keys($ips, ["X-Real-IP"])); $country = country($_SERVER["HTTP_X_REAL_IP"]);',
    ];

    /** Where Craft finds it, and what other plugins do with it */
    private const CRAFTS = [
        'return GeneralConfig::create()->ipHeaders(["CF-Connecting-IP", "X-Real-IP"])->devMode(false);',
        'return ["*" => ["ipHeaders" => ["CF-Connecting-IP"], "trustedHosts" => ["10.0.0.0/8" => ["X-Forwarded-For"], "any"]]];',
        '$request = []; $request["ipHeaders"] = array("Client-IP", "X-Forwarded-For"); return ["request" => $request];',
        '$config->secureHeaders = [\'X-Forwarded-For\', \'X-Forwarded-Host\']; $config->trustedHosts = ["any"];',
        'return ["trustedHosts" => explode(",", App::env("PROXIES")), "isSecure" => ($_SERVER["HTTPS"] ?? "") === "on"];',
        // (Cloudflare's addresses in a variable: R57-C2-M2)
        '$ips = ["173.245.48.0/20"]; return ["trustedHosts" => array_fill_keys($ips, ["X-Forwarded-For"]) + ["any"]];',
        'return GeneralConfig::create()->secureHeaders(array_merge($more, ["CF-Connecting-IP"]))->trustedHosts('
            . "\n" . 'array_fill_keys(explode(" ", $ips), ["X-Forwarded-For", "CF-Connecting-IP"])' . "\n)->devMode(false);",
    ];

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = (string) realpath(sys_get_temp_dir()) . '/' . uniqid('ip', true);
        mkdir("$this->folder/config/staging", recursive: true);
        mkdir("$this->folder/modules");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("$this->folder/{*,*/*,*/*/*}.{php,twig}", GLOB_BRACE) ?: []);
        array_map('rmdir', ["$this->folder/config/staging", "$this->folder/config", "$this->folder/modules", $this->folder]);
    }

    public function testASitesOwnCodeThatCanKnowItIsFound(): void
    {
        foreach (self::WAYS as $code) {
            foreach (['modules/Place.php', 'config/site.php', 'config/general.php'] as $file) {
                $this->assertTrue($this->mentions($file, $code), "$file: $code");
            }
        }
        foreach ([
            '{{ craft.app.request.userIP }}', '{{ craft.app.request.headers.get("X-Forwarded-For") }}',
            '{% for name in craft.app.config.custom.ipHeaders %}{{ craft.app.request.headers.get(name) }}{% endfor %}',
        ] as $code) {
            $this->assertTrue($this->mentions('page.twig', $code), $code);
        }
    }

    public function testToTellCraftWhereItIsIsntToAskForIt(): void
    {
        foreach (self::CRAFTS as $code) {
            foreach (['config/general.php', 'config/app.php', 'config/app.web.php', 'config/staging/general.php'] as $file) {
                $this->assertFalse($this->mentions($file, $code), "$file: $code");
            }
        }
        // The same names anywhere else can be for anything
        foreach (array_slice(self::CRAFTS, 0, 3) as $code) {
            foreach (['modules/general.php', 'config/geo.php', 'app.php'] as $file) {
                $this->assertTrue($this->mentions($file, $code), "$file: $code");
            }
        }
    }

    /** Whoever goes through headers by the names in a list can mean those Craft is told of */
    public function testAConfigThatLooksAtHeadersItselfIsAskingForIt(): void
    {
        foreach ([
            'foreach ($config->ipHeaders as $name) { $ip ??= $_SERVER[$name] ?? null; }',
            '$all = getallheaders();', '$name = "x"; $value = getenv($name);', '$all = getenv();',
            '$value = Craft::$app->getRequest()->getHeaders()->get($name);',
        ] as $code) {
            $this->assertFalse($this->mentions('config/general.php', self::CRAFTS[0]));
            $this->assertTrue($this->mentions('config/general.php', "$code " . self::CRAFTS[0]), $code);
        }
    }

    public function testAPluginsSettingIsNoQuestion(): void
    {
        $code = 'return ["recordRemoteIp" => true, \'anonymizeUserIP\' => false];';
        $this->assertFalse($this->mentions('config/retour.php', $code));
        $this->assertTrue($this->mentions('modules/Stats.php', $code), 'This says what its own code does');
        $this->assertTrue($this->mentions('config/retour.php', 'return ["header" => "X-Real-IP"];'));
        $this->assertTrue($this->mentions('config/retour.php', 'return ["remote_addr" => "first"];'));
    }

    public function testACommentIsNoQuestion(): void
    {
        $this->assertFalse($this->mentions('modules/Place.php', '/* REMOTE_ADDR is the proxy\'s */ // X-Forwarded-For' . "\n"));
        $this->assertFalse($this->mentions('page.twig', '{# Not by X-Forwarded-For #}<p>Hello</p>'));
        $this->assertFalse($this->mentions('page.twig', '<p>Zip code, tip, membership</p>'));
    }

    /** Most plugins ask Craft for it if at all, and that's noticed */
    public function testAPackageThatKnowsItsNamesIsFound(): void
    {
        foreach ([
            'const NAMES = ' . self::LIST . ';', '$ip = $params["REMOTE_ADDR"];', 'foreach ($request->ipHeaders as $name) {}',
            '$names = ["X-Real-IP"];', '$names = ["client-ip"];',
        ] as $code) {
            $this->assertTrue($this->names($code), $code);
        }
        foreach ([
            '$ip = $request->getUserIP();', '$clientIp = null;', '// X-Forwarded-For' . "\n",
            '$request->secureHeaders = array_diff($request->secureHeaders, ["X-Forwarded-Host"]);', '$trustedHosts = [];',
        ] as $code) {
            $this->assertFalse($this->names($code), $code);
        }
    }

    /** Craft remembers only the first way, and not who it was */
    public function testAPackageThatAsksCraftIsFound(): void
    {
        foreach ([
            '$ip = Craft::$app->getRequest()->getUserIP();', '$ip = $request?->userIP;', '$ip = $this->request->getUserIp();',
            '$ip = $request
                ->getUserIP(FILTER_FLAG_IPV4);',
        ] as $code) {
            $this->assertSame([true, false], $this->asks($code), $code);
        }
        foreach ([
            '$ip = Craft::$app->getRequest()->getRemoteIP();', '$isLocal = $request->remoteIP === "127.0.0.1";',
            '$name = $request->getRemoteHost();', '$name = Yii::$app->request->userHost;',
        ] as $code) {
            $this->assertSame([false, true], $this->asks($code), $code);
        }
        foreach ([
            '// $request->getUserIP() and $request->getRemoteIP()' . "\n", '$stats->remoteIp = $ip; $params = ["remoteip" => $ip];',
            '$this->remoteIp = $remoteIp; return $this->getUserIp();', 'function getRemoteIp(): string {}',
        ] as $code) {
            $this->assertSame([false, false], $this->asks($code), $code);
        }
        $this->assertTrue(VisitorIp::isAskedIn(...$this->write('a.twig', '{{ craft.app.request.userIP }}')));
        $this->assertTrue(VisitorIp::isAskedUnnoticedIn(...$this->write('b.twig', '{{ craft.app.request.getRemoteIP() }}')));
        $this->assertFalse(VisitorIp::isAskedUnnoticedIn(...$this->write('c.twig', '{# request.remoteIP #}<b>remoteIP</b>')));
    }

    public function testWhoeverGoesThroughAllHeadersCanMeanIt(): void
    {
        foreach (['$_SERVER[$name]', 'getallheaders()', 'getenv($name)', '$request->getHeaders()->get($name)'] as $code) {
            $this->assertTrue(AskingCode::isByAnyName($code), $code);
        }
        foreach (['$_SERVER["HTTP_DNT"]', 'getenv("HTTP_DNT")', "getenv( 'X' )", '$request->getHeaders()->get("DNT")'] as $code) {
            $this->assertFalse(AskingCode::isByAnyName($code), $code);
        }
        // (Only together: to go through them all is no harm where nobody knows its name, and the other way round)
        $this->assertSame(['server *', 'ip'], AskingCode::withIp(['server *', 'names ip']));
        $this->assertSame(['header *', 'mobile', 'ip'], AskingCode::withIp(['names ip', 'header *', 'mobile']));
        $this->assertSame(['server *'], AskingCode::withIp(['server *']));
        $this->assertSame(['header dnt', 'cookie *'], AskingCode::withIp(['header dnt', 'names ip', 'cookie *']));
    }

    private function mentions(string $file, string $code): bool
    {
        return VisitorIp::isMentionedIn(...$this->write($file, $code), configFolder: "$this->folder/config");
    }

    /** @return bool[] Whether it asks Craft, and whether in a way that Craft doesn't remember */
    private function asks(string $code): array
    {
        $file = $this->write('package.php', $code);

        return [VisitorIp::isAskedIn(...$file), VisitorIp::isAskedUnnoticedIn(...$file)];
    }

    private function names(string $code): bool
    {
        return VisitorIp::isNamedIn(...$this->write('package.php', $code));
    }

    /** @return array{file: string, code: string} */
    private function write(string $name, string $code): array
    {
        $file = "$this->folder/$name";
        $code = str_ends_with($name, '.php') ? "<?php\n$code\n" : $code;
        file_put_contents($file, $code);

        return ['file' => $file, 'code' => $code];
    }
}
