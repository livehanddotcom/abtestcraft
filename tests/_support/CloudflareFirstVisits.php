<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Probe;

/**
 * Visits of people who are new to a site that's connected to Cloudflare. It has drawn a number for each of them.
 */
trait CloudflareFirstVisits
{
    use CloudflareVisits {
        _after as private leaveCloudflare;
    }

    /** The numbers of each version's visitors at 50/50 */
    private const NUMBERS = ['control' => [0, 1], 'variant' => [2, 3]];

    private const AD = 'utm_source=mail&utm_campaign=spring';

    /** Cookie banners do this. Nobody new has the cookie. */
    private const BANNER = "{{ craft.app.request.rawCookies.has('banner') ? 'Hello again' }}";

    /** In the script that puts someone new in the test */
    private const JOINS = 'A._first=A._joining=';

    protected function _after(): void
    {
        $this->checksQueued(isTaken: true);
        $this->leaveCloudflare();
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

    /**
     * The site is connected, and the page has passed the check. Enough new visitors came to it for everyone new to get
     * the same page in these versions, on computers and on phones, and one's browser reported it.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $test
     * @param string[] $versions
     * @param string $code The site's own (keepReady())
     */
    private function haveCopies(
        string $twig = '',
        array $settings = [],
        array $test = [],
        array $versions = ['control', 'variant'],
        string $code = '',
    ): void {
        $this->keepReady($settings, $code);
        $this->test = $this->createTest($test);
        if ($twig !== '') {
            $this->addToPage($twig);
        }
        Connection::begin(Address::host($this->baseUrl));
        $this->check(Probe::PASSED, Probe::PASSED);
        $this->visitorsCome($versions);
        $this->browsersReport(...$versions);
    }

    /** The page was reported in these versions: nobody new gets a copy before */
    private function browsersReport(string ...$versions): void
    {
        foreach ($versions as $version) {
            ABTestCraft::getInstance()->cloudflareCheck->refresh($this->baseUrl . self::PAGE, $version);
        }
    }

    /**
     * @param string[] $versions
     * @param string[] $headers
     */
    private function visitorsCome(
        array $versions = ['control', 'variant'],
        string $query = '',
        array $headers = [],
    ): void {
        foreach ($versions as $version) {
            foreach ([self::BROWSER, self::PHONE, self::BROWSER, self::PHONE] as $i => $browser) {
                $this->later($i === 2 ? 61 : 0);
                $this->open(101 + $i, self::NUMBERS[$version][0], $query, $browser, $headers);
            }
        }
    }

    /** Someone of a kind that wasn't there before in each of the versions: their page is made and compared */
    private function firstOfAKindCome(string $query = '', array $headers = [], bool $isCountedHere = false): void
    {
        foreach (self::NUMBERS as $version => $numbers) {
            $page = $this->open(40 + $numbers[0], $numbers[0], $query, headers: $headers);
            $this->assertIsTheirOwn($page, $version, $isCountedHere);
        }
    }

    /**
     * Someone new opens the page, as Cloudflare passes it on
     *
     * @param string $query What an ad had added to its address
     * @param string[] $headers
     * @return array<string, mixed>
     */
    private function open(
        int $who,
        int $number,
        string $query = '',
        string $browser = self::BROWSER,
        array $headers = [],
    ): array {
        $path = self::PAGE . '?__abtc=' . ($query === '' ? 'r' : 'ra') . $number;

        return $this->visit($who, [], $path, $browser, [self::RAY, "X-ABTestCraft-Query: ?$query", ...$headers]);
    }

    /**
     * What the script in someone's page does: it gives them the cookies, and reports them
     *
     * @param array<string, mixed> $page
     * @param array<string, string>|null $cookies Other ones than the script's
     * @return array<string, mixed>
     */
    private function join(array $page, string $query = '', ?array $cookies = null, bool $isView = true): array
    {
        $this->assertSame(1, preg_match("/\\.append\\('mark',(\"[^\"]+\")\\)/", $page['body'], $mark), $page['body']);
        $cookies ??= $this->cookiesFrom($page);

        return $this->reportMark(Json::decode($mark[1]), $cookies, $isView, $query === '' ? '' : "?$query");
    }

    /**
     * @param array<string, mixed> $page
     * @return array<string, string> The cookies that its script gives someone new
     */
    private function cookiesFrom(array $page): array
    {
        $this->assertSame(1, preg_match('/\bvar c=(\[[^]]+\]),isIn=/', $page['body'], $found), $page['body']);
        [$name, $value] = Json::decode($found[1]);

        return [$name => $value, '_abtestcraft_on' => '1', '_abtestcraft_vid' => StringHelper::UUID()];
    }

    /**
     * @param array<string, mixed> $page For one person
     * @param bool $isCountedHere Whether they're in the test now, or their browser puts them in it
     */
    private function assertIsTheirOwn(array $page, string $version, bool $isCountedHere = false): void
    {
        $this->assertSame('no-store', $page['headers'][self::SAYS] ?? null);
        // (Craft's own for a page with a form's token)
        $this->assertMatchesRegularExpression('/private|no-store/', $page['headers']['cache-control']);
        $this->assertStringContainsString("<p id=\"page-version\">$version", $page['body']);
        $this->assertSame($isCountedHere ? 0 : 1, substr_count($page['body'], self::JOINS));
        $this->assertSame($isCountedHere, $this->abtestcraftCookies($page) !== []);
    }

    /** @param array<string, mixed> $page */
    private static function isCopy(array $page): bool
    {
        return str_starts_with($page['headers'][self::SAYS] ?? '', 'public');
    }
}
