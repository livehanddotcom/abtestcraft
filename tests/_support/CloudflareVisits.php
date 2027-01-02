<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\App;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\GivenCopies;
use livehand\abtestcraft\cloudflare\Probe;
use livehand\abtestcraft\models\Test;

/**
 * Visits to a site that's connected to Cloudflare, from the server's side: the requests are the ones Cloudflare passes
 * on. (tests/cloudflare tests the whole way.)
 */
trait CloudflareVisits
{
    use ReadyVisits {
        _after as private leaveReadySite;
    }

    private const COOKIE = '_abtestcraft_copy';
    private const SAYS = 'cloudflare-cdn-cache-control';
    private const RAY = 'CF-Ray: 8f0c1d2e3a4b5c6d-SEA';

    private Test $test;

    private ?User $admin = null;

    /** @var array<string, string> The admin's */
    private array $session = [];

    protected function _after(): void
    {
        if ($this->admin !== null) {
            Craft::$app->getElements()->deleteElement($this->admin, true);
        }
        if (isset($this->baseUrl)) {
            Connection::end(Address::host($this->baseUrl));
            ABTestCraft::getInstance()->cloudflareCheck->forget();
            $this->haveNoCopiesLeft();
        }
        $this->checksQueued(isTaken: true);
        $this->leaveReadySite();
    }

    /** How many checks wait in the site's queue */
    private function checksQueued(bool $isTaken = false): int
    {
        $checks = ['description' => 'Checking Cloudflare for an A/B test'];
        $queued = (int) (new Query())->from(Table::QUEUE)->where($checks)->count();
        if ($isTaken) {
            Craft::$app->getDb()->createCommand()->delete(Table::QUEUE, $checks)->execute();
        }

        return $queued;
    }

    /** Eleven minutes after the last one: Cloudflare has none of the page any more, and doesn't ask for the next */
    private function haveNoCopiesLeft(): void
    {
        GivenCopies::forget($this->baseUrl . self::PAGE);
    }

    /** What the check of the page found: for people who come back, and for new ones */
    private function check(
        string $result = Probe::PASSED,
        ?string $forNew = null,
        string $detail = '',
        string $path = self::PAGE,
    ): void {
        $save = new \ReflectionMethod(Check::class, 'save');
        $check = ABTestCraft::getInstance()->cloudflareCheck;
        $save->invoke($check, $this->baseUrl . $path, $result, $detail, $forNew);
    }

    /** The part of the check that opens the page's versions with all that ads can add to its address */
    private function checkForAds(): void
    {
        $this->withSitesKey(function (): void {
            $client = Craft::createGuzzleClient(['timeout' => 30, 'http_errors' => false]);
            (new Probe($this->baseUrl . self::PAGE, $client))->openWithParameters();
        });
    }

    /**
     * What the site's own check signs
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    private function withSitesKey(\Closure $do): mixed
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $was = $general->securityKey;
        $general->securityKey = (string) App::env('SECURITY_KEY');
        try {
            return $do();
        } finally {
            $general->securityKey = $was;
        }
    }

    /** @param string[] $headers */
    private function inControlPanel(string $path, string $accept, array $headers = []): array
    {
        if ($this->admin === null) {
            [$this->session, $this->admin] = $this->editorSession();
        }
        $headers = ["Accept: $accept", ...$headers];
        $response = $this->request('GET', "/admin/$path", [], $this->session, self::BROWSER, $headers);
        $this->assertSame(200, $response['status'], substr($response['body'], 0, 500));

        return $response;
    }

    /**
     * What "Get help" says about ready pages
     *
     * @param string[] $headers
     */
    private function getHelp(string $which = 'full', array $headers = []): string
    {
        $page = $this->inControlPanel('actions/abtestcraft/tests/diagnostics', 'application/json', $headers);
        $text = $page['json'][$which];
        $this->assertSame(1, preg_match('/^## Ready pages\n(.*?)\n\n/ms', $text, $found), $text);

        return $found[1];
    }

    private function checksKey(string $what): string
    {
        $key = new \ReflectionMethod(Check::class, 'key');

        return $key->invoke(null, $what, $this->baseUrl . self::PAGE, $what === 'pause');
    }

    /**
     * What a page says to report, if anything
     *
     * @param array<string, mixed> $page
     */
    private function mark(array $page): string
    {
        preg_match('/<script data-abtc-mark="([^"]+)">/', $page['body'], $match);

        return html_entity_decode($match[1] ?? '');
    }

    /**
     * What a page's script sends once it was shown
     *
     * @param string $mark What the page says to report
     * @param array<string, string> $cookies
     * @param string $query What the visitor's own address has after the page's
     * @return array<string, mixed>
     */
    private function reportMark(string $mark, array $cookies, bool $isView = true, string $query = ''): array
    {
        $data = ['url' => $this->baseUrl . self::PAGE . $query, 'mark' => $mark] + ($isView ? ['view' => '1'] : []);

        return $this->post('/actions/abtestcraft/track/page', $data, $cookies, [self::RAY]);
    }

    /** @return array{0: int, 1: int} The test's visitors and views so far */
    private function counted(): array
    {
        return [$this->visitorCount($this->test), $this->impressions($this->test)];
    }

    /** @param array<string, mixed> $page */
    private function assertIsCopy(array $page, string $version = 'variant'): void
    {
        $this->assertMatchesRegularExpression(
            '/^public, max-age=60, stale-while-revalidate=\d+, stale-if-error=0$/',
            $page['headers'][self::SAYS] ?? '',
        );
        $this->assertStringContainsString("<p id=\"page-version\">$version", $page['body']);
        $this->assertSame([], $page['newCookies']);
    }
}
