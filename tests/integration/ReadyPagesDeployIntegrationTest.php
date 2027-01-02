<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use livehand\abtestcraft\tests\Support\GeoPlugin;
use livehand\abtestcraft\tests\Support\ReadyVisits;

/**
 * Tested pages kept ready (ReadyPagesService) where PHP doesn't look for new files at once, or at all, as on many live
 * servers: a deployment puts them there, and starts PHP again a while later. The visits here go to a server like that.
 */
final class ReadyPagesDeployIntegrationTest extends Unit
{
    use GeoPlugin;
    use ReadyVisits {
        _before as private openSite;
        _after as private leaveReadySite;
    }

    /** @var resource|null */
    private $server = null;

    /** When it was started */
    private float $startedAt = 0;

    /** The site's own address, on whichever server */
    private string $host = '';

    protected function _before(): void
    {
        $this->openSite();
        if (!extension_loaded('Zend OPcache')) {
            $this->markTestSkipped('Needs OPcache');
        }
        $this->host = 'Host: ' . preg_replace('#^https?://#', '', $this->baseUrl);
    }

    protected function _after(): void
    {
        $this->stopServer();
        $this->removeGeoPlugin();
        $this->leaveReadySite();
    }

    /**
     * @dataProvider servers
     * @param string[] $settings
     */
    public function testWhatTheOldCodeMadeIsntKept(array $settings, bool $tellsWhenItWasStarted): void
    {
        $this->showHours("'9 to 5'");
        $this->startServer($settings);
        $this->makeReady(headers: [$this->host]);
        $this->assertSeen('9 to 5', $tellsWhenItWasStarted, 1);

        $this->deploy("'9 to 5'", "'10 to 6'");
        foreach ([2, 3, 4] as $who) {
            $this->assertSeen('9 to 5', false, $who);
            $this->later(61);
        }

        $this->startServer($settings);
        foreach ([5, 6, 7] as $who) {
            $this->assertSeen('10 to 6', false, $who);
            $this->later(61);
        }
        $this->assertSeen('10 to 6', $tellsWhenItWasStarted, 8);
    }

    /** @return array<string, array{string[], bool}> PHP's settings, and whether it says when it was started */
    public static function servers(): array
    {
        return [
            'never looks' => [['opcache.validate_timestamps=0'], true],
            'never looks, and doesn\'t tell' => [['opcache.validate_timestamps=0', 'opcache.restrict_api=/no'], false],
            'looks every hour' => [['opcache.revalidate_freq=3600'], true],
        ];
    }

    public function testWhoeverGotAPageFromTheOldCodeMayGetAnotherNow(): void
    {
        $this->showHours("'9 to 5'");
        $this->startServer(['opcache.revalidate_freq=30']);
        $this->makeReady(headers: [$this->host]);
        $this->assertSeen('9 to 5', true, 1);

        $this->deploy("'9 to 5'", "isset(\$_COOKIE['club']) ? 'always' : '9 to 5'");
        $this->assertSeen('9 to 5', false, 2, ['club' => 'yes']);

        // Half a minute later
        $this->startServer(['opcache.revalidate_freq=30']);
        foreach ([3, 4, 5] as $who) {
            $this->visit($who, headers: [$this->host]);
            $this->later(61);
        }
        $this->assertSeen('9 to 5', true, 6);
        $this->assertSeen('always', false, 7, ['club' => 'yes']);
    }

    /**
     * A plugin's file is another, and Composer's list of packages isn't (a patch, a folder that's copied again): what
     * the new file asks says nothing about the pages that the old code still makes
     */
    public function testNobodyGetsThePageOfAnotherCountryFromAPluginsOldCode(): void
    {
        $geo = $this->geoPlugin('$_SERVER["HTTP_X_FORWARDED_FOR"]');
        $this->keepReady(code: $geo . 'Craft::$app->params["geo"] = new \\abtestcraft\\tests\\Geo();');
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.app.params.geo.getCountry() }}</p>');
        $this->startServer(['opcache.validate_timestamps=0']);
        $this->assertSeen('France', false, 1);

        $this->waitASecond();
        $file = glob(self::PACKAGE . '/*/src/Geo.php')[0];
        file_put_contents($file, preg_replace('/return .*;/', 'return "Europe";', file_get_contents($file), -1, $count));
        $this->assertSame(1, $count);
        // (What's known of the page would be there still, and with it that somebody asked)
        Craft::$app->getCache()->flush();
        $this->seeForMinutes('France', [2, 3, 4, 5, 6, 7]);
        $this->assertSeen('Germany', false, 50);

        $this->startServer(['opcache.validate_timestamps=0']);
        $this->seeForMinutes('Europe', [10, 11, 12, 13]);
        $this->assertSeen('Europe', true, 51);
    }

    /** The page shows something the site's own code says */
    private function showHours(string $hours): void
    {
        $this->keepReady(code: "Craft::\$app->params['hours'] = $hours;");
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.app.params.hours }}</p>');
    }

    private function deploy(string $old, string $new): void
    {
        $this->waitASecond();
        $code = file_get_contents((string) $this->configFile);
        file_put_contents((string) $this->configFile, str_replace($old, $new, $code, $count));
        $this->assertSame(1, $count);
    }

    /**
     * Visitors, a minute apart, who all get the page made for them
     *
     * @param int[] $visitors
     */
    private function seeForMinutes(string $text, array $visitors): void
    {
        foreach ($visitors as $i => $who) {
            $this->assertSeen($text, false, $who);
            $this->later(61);
            // (With the cache just emptied, it can be told from the first one on when things on the page last changed,
            // give or take two seconds)
            sleep($i === 0 ? 3 : 0);
        }
    }

    /** A file's time is in whole seconds: what's changed after this has a later one than PHP's start */
    private function waitASecond(): void
    {
        usleep((int) max(0, 1_000_000 * (floor($this->startedAt) + 1.01 - microtime(true))));
    }

    /** @param array<string, string> $cookies */
    private function assertSeen(string $hours, bool $isReady, int $who, array $cookies = []): void
    {
        $response = $this->visit($who, $cookies, headers: [$this->host]);
        $this->assertSame([$hours, $isReady], [$this->extra($response), self::isReady($response)], "Visitor $who");
    }

    /**
     * Starts PHP (again) for the site, with settings of its own. The next visits go there.
     *
     * @param string[] $settings
     */
    private function startServer(array $settings): void
    {
        $this->stopServer();
        // (A port that's free)
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $command = [PHP_BINARY];
        // (PHP doesn't keep files that are only a second old otherwise)
        foreach (['opcache.file_update_protection=0', ...$settings] as $setting) {
            array_push($command, '-d', $setting);
        }
        $log = ['file', CRAFT_TESTS_PATH . '/_output/deploy-server.log', 'a'];
        $this->server = proc_open(
            [...$command, '-S', $address, '-t', CRAFT_ROOT_PATH . '/web'],
            [['file', '/dev/null', 'r'], $log, $log],
            $pipes,
            CRAFT_ROOT_PATH,
            ['PATH' => (string) getenv('PATH')],
        );
        for ($i = 0; $i < 100 && !@stream_socket_client("tcp://$address"); $i++) {
            usleep(50_000);
        }
        $this->startedAt = microtime(true);
        $this->baseUrl = "http://$address";
    }

    private function stopServer(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }
}
