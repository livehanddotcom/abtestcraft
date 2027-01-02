<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use livehand\abtestcraft\readypages\AskingCode;
use livehand\abtestcraft\readypages\KnownNames;
use PHPUnit\Framework\TestCase;

/**
 * What code asks about the visitor without Craft: missed here, two visitors could share a page made for one of them.
 */
class AskingCodeTest extends TestCase
{
    public function testWhatPhpIsAskedIsFound(): void
    {
        $asked = [
            '$_SERVER["HTTP_DNT"]' => ['header dnt'],
            "\$_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? ''" => ['header sec-ch-ua-mobile'],
            '$_SERVER[ \'GEOIP_COUNTRY\' ]' => ['server GEOIP_COUNTRY'],
            '$_SERVER["REDIRECT_OFFICE"]' => ['server OFFICE'],
            '$_SERVER["REDIRECT_HTTP_AUTHORIZATION"]' => ['header authorization'],
            'apache_getenv("OFFICE")' => ['server OFFICE'],
            '$_SERVER["REMOTE_ADDR"]' => ['ip'],
            '$_SERVER["GEOIP_ADDR"]' => ['ip'],
            '$_SERVER["REMOTE_ADDR"] ?? getenv("REMOTE_HOST")' => ['ip'],
            '$_SERVER[$name]' => ['server *'],
            '$_SERVER["HTTP_$name"]' => ['server *'],
            'foreach ($_SERVER as $name => $value)' => ['server *'],
            '$GLOBALS["_SERVER"]["HTTP_DNT"]' => ['server *'],
            '$_COOKIE["popup"] === "closed"' => ['cookie popup'],
            '$_COOKIE[$name]' => ['cookie *'],
            'array_keys($_COOKIE)' => ['cookie *'],
            '$_GET["utm_term"]' => ['parameter utm_term'],
            '$_REQUEST[\'gclid\']' => ['parameter gclid'],
            '$_GET[$name]' => ['parameter *'],
            'filter_input(INPUT_COOKIE, "popup")' => ['cookie popup'],
            'filter_input(INPUT_SERVER, \'HTTP_DNT\', FILTER_DEFAULT)' => ['header dnt'],
            'filter_input_array(INPUT_COOKIE)' => ['cookie *'],
            'getenv("GEOIP_COUNTRY")' => ['server GEOIP_COUNTRY'],
            '$_ENV["GEOIP_COUNTRY"]' => ['server GEOIP_COUNTRY'],
            'App::env(\'HTTP_DNT\')' => ['header dnt'],
            'getallheaders()' => ['header *'],
            'get_browser(null, true)' => ['header user-agent'],
            '$request->getQueryParams()' => ['parameter *'],
            '$request->getQueryParam($name)' => ['parameter *'],
            '$request->getQueryParam("utm_term")' => ['parameter utm_term'],
            '{{ craft.app.request.queryParams|keys|join }}' => ['parameter *'],
            '{{ craft.app.request.getParam(name) }}' => ['parameter *'],
            '{{ getenv("GEOIP_COUNTRY") }}' => ['server GEOIP_COUNTRY'],
        ];
        foreach ($asked as $code => $questions) {
            $this->assertSame($questions, AskingCode::in($code), $code);
        }
    }

    public function testWhatIsTheSameForEveryoneIsNoQuestion(): void
    {
        foreach ([
            '$_SERVER["REQUEST_URI"] . $_SERVER[\'SERVER_NAME\'] . $_SERVER["HTTPS"]',
            '$_GET["page"]', '$_POST["name"]', 'filter_input(INPUT_POST, "name")', '$server = $this->_server;',
            '$request->getParams(); $field->params; "param" => 1', 'getenv($name)', '$this->getCookie("popup")',
            '$_SERVERS["HTTP_DNT"]', '"_get"', '{{ entry.server }}', 'getenv("HOSTNAME")', 'App::env("AWS_SESSION_TOKEN")',
        ] as $code) {
            $this->assertSame([], AskingCode::in($code), $code);
        }
    }

    /** A module's init() runs before the plugin can listen */
    public function testWhatCraftIsAskedIsFoundInCodeThatRanBefore(): void
    {
        $asked = [
            'Craft::$app->getRequest()->isMobileBrowser(true)' => ['mobile'],
            'Craft::$app->request->userAgent' => ['header user-agent'],
            '$request->getUserAgent()' => ['header user-agent'],
            '$request->getReferrer()' => ['header referer'],
            '$request->getAcceptableLanguages()' => ['header accept-language'],
            '$request->getPreferredLanguage($languages)' => ['header accept-language'],
            '$request->getHeaders()->get("Save-Data")' => ['header save-data'],
            'Craft::$app->request->headers->has(\'Save-Data\')' => ['header save-data'],
            '$request->headers->get($name)' => ['header *'],
            '$headers = Craft::$app->getRequest()->getHeaders();' => ['header *'],
            '$request->getCookies()->getValue("popup")' => ['cookie popup'],
            '$request->getRawCookies()->get(\'popup\')' => ['cookie popup'],
            'foreach ($request->rawCookies as $cookie)' => ['cookie *'],
        ];
        foreach ($asked as $code => $questions) {
            $this->assertSame($questions, AskingCode::askingCraft($code), $code);
        }
        // What's told the browser asks nothing
        foreach ([
            'Craft::$app->getResponse()->getHeaders()->set("X-Frame-Options", "DENY")',
            '$event->sender->getHeaders()->set($name, $value)', '$response->getCookies()->add($cookie)',
            '$headers = $response->getHeaders();', '$this->headers = [];', '$site->language',
        ] as $code) {
            $this->assertSame($code === '$this->headers = [];' ? ['header *'] : [], AskingCode::askingCraft($code), $code);
        }
    }

    /** Craft and Yii are listened to, and a plugin's controllers are for other requests than a page view */
    public function testPackagesThatCantAskForAPage(): void
    {
        foreach ([
            'craftcms/cms/src/web/View.php', 'composer/autoload_static.php', 'symfony/yaml/Yaml.php',
            'solspace/craft-freeform/packages/plugin/src/Bundles/Form/Limiting/FormLimiting.php',
            'putyourlightson/craft-blitz/src/services/CacheRequestService.php',
            'some/plugin/src/controllers/PageController.php', 'some/plugin/src/Queue/jobs/Sync.php',
        ] as $path) {
            $this->assertFalse(AskingCode::canAskForAPage($path), $path);
        }
        foreach ([
            'craftcms/commerce/src/services/Carts.php', 'mobiledetect/mobiledetectlib/src/MobileDetect.php',
            'symfony/http-foundation/Request.php', 'some/plugin/src/Integrations.php', 'verbb/hyper/src/Hyper.php',
            'putyourlightson/craft-sprig-core/src/services/RequestsService.php',
            // (What finds out where a visitor is, or which ways to pay there are for them: R58-C3-4)
            'some/plugin/src/Integrations/geo/IpApi.php', 'some/plugin/src/gateways/Gateway.php',
            'some/plugin/src/logs/Visit.php', 'some/plugin/src/webhooks/Geo.php',
        ] as $path) {
            $this->assertTrue(AskingCode::canAskForAPage($path), $path);
        }
    }

    /** The site's own code can choose something by the campaign, which no copy at Cloudflare could follow */
    public function testWhatTemplatesAskAboutAds(): void
    {
        $asked = [
            '{{ craft.app.request.getParam("utm_source") }}' => ['ad utm_source'],
            '{% if craft.app.request.getQueryParam(\'gclid\') %}' => ['ad gclid'],
            "{% set ad = {\n  source: craft.app.request.getParam('utm_source'),\n} %}" => ['ad utm_source'],
            '{{ craft.app.request.get("utm_term") }}' => ['ad utm_term'],
            '{{ craft.app.request.getParam(name) }}{{ craft.app.request.queryParams|keys|join }}' => ['ad *'],
            '<a href="{{ entry.url }}?{{ craft.app.request.queryString }}">' => ['ad *'],
            '{% set ad = craft.app.request.getQueryStringWithoutPath() %}' => ['ad *'],
            '{% set all = craft.app.request.get() %}' => ['ad *'],
            // Other parameters send their visitors to the server anyway, and a script reads the address for itself
            '{{ craft.app.request.getParam("color") }}{{ craft.app.request.get("page") }}' => [],
            '<script>if (location.search.includes("utm_source")) {}</script>{{ entry.utm_source }}' => [],
            '{% js %}new URLSearchParams(location.search).get("gclid"){% endjs %}' => [],
            '{# {{ craft.app.request.getParam("utm_source") }} #}<form data-field="utm_source">' => [],
        ];
        foreach ($asked as $code => $questions) {
            $this->assertSame($questions, AskingCode::aboutAds('/templates/page.twig', $code), $code);
        }
    }

    public function testWhatCodeAsksAboutAds(): void
    {
        $asked = [
            '$isAd = $_GET["gclid"] ?? null;' => ['ad gclid'],
            '$ad = Craft::$app->getRequest()->getQueryParam("utm_campaign");' => ['ad utm_campaign'],
            '$ad = Craft::$app->request->get("utm_campaign"); $color = $request->get("color");' => ['ad utm_campaign'],
            '$ad = $this->request->getQueryString();' => ['ad *'],
            'parse_str($_SERVER["QUERY_STRING"], $ad);' => ['ad *'],
            '// $ad = $request->getQueryString(); and $_SERVER["QUERY_STRING"]' => [],
            '$page = $client->get("https://example.com"); $value = $request->getBodyParam("utm_source");' => [],
            // Blitz's settings, and its own line in web/index.php
            'return ["queryStringCaching" => 2, "excludedQueryStringParams" => [["queryStringParam" => "gclid"]]];' => [],
            'define("BLITZ_INCLUDE_QUERY_STRING", false);' => [],
        ];
        $file = sys_get_temp_dir() . '/' . uniqid('asks', true) . '.php';
        try {
            foreach ($asked as $code => $questions) {
                file_put_contents($file, "<?php\n$code\n");
                $this->assertSame($questions, AskingCode::aboutAds($file, (string) file_get_contents($file)), $code);
            }
        } finally {
            @unlink($file);
        }
    }

    /** Which parameter is looked at can't be noticed when Craft gives out all of them at once */
    public function testKnownParametersAreFoundByTheirNames(): void
    {
        $this->assertSame(
            ['utm_term', 'gclid'],
            KnownNames::parametersIn('{% if craft.app.request.getParam("utm_term") or \'gclid\' in keys %}'),
        );
        $this->assertSame(['hsa_cam'], KnownNames::parametersIn('data-field="hsa_cam"'));
        $this->assertSame([], KnownNames::parametersIn('data-gad gadget _gallery utm-term my_gclid_field'));
    }
}
