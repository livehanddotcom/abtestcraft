<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;

/**
 * Visits to a running Craft site that shares this suite's database, with a test on its "Original page". All of it is
 * deleted after each test.
 *
 * Needs ABTESTCRAFT_TEST_SITE_URL (in tests/.env) pointing at the site, and the "Pages" section that tests/ci/seed.php
 * creates (pages/{slug}, template _page). Skipped otherwise. tests/ci/setup-site.sh sets both up.
 */
trait SiteVisits
{
    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 '
        . '(KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    private string $baseUrl;

    /** @var array<string, Entry> */
    private array $pages = [];

    /** @var int[] Guides pages a test made */
    private array $guidePageIds = [];

    /** @var int[] */
    private array $testIds = [];

    private ?string $configFile = null;

    protected function _before(): void
    {
        $url = App::env('ABTESTCRAFT_TEST_SITE_URL');
        if (!$url) {
            $this->markTestSkipped('Set ABTESTCRAFT_TEST_SITE_URL to run the front-end tests (see tests/ci/setup-site.sh)');
        }
        $this->baseUrl = rtrim((string) $url, '/');
        $this->useSitesCache();

        foreach (['original-page', 'variant-page', 'contact'] as $slug) {
            $entry = Entry::find()->section('pages')->slug($slug)->status(null)->one();
            if (!$entry) {
                $this->markTestSkipped('Needs the Pages section from tests/ci/seed.php');
            }
            $this->pages[$slug] = $entry;
        }

        // Another test on the original page would take over its requests
        $others = TestRecord::find()->where(['controlEntryId' => $this->pages['original-page']->id])->count();
        $this->assertSame(0, (int) $others, 'No other tests on the original page');
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_visitor_goals}}', ['testId' => $id])->execute();
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_segment_stats}}', ['testId' => $id])->execute();
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        if ($this->configFile !== null) {
            @unlink($this->configFile);
        }
        foreach (array_reverse($this->guidePageIds) as $id) {
            $guide = Entry::find()->id($id)->status(null)->one();
            if ($guide) {
                Craft::$app->getElements()->deleteElement($guide, true);
            }
        }
        // Variant drafts made by the same-page tests
        if (isset($this->pages['original-page'])) {
            foreach (Entry::find()->draftOf($this->pages['original-page']->id)->status(null)->all() as $draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
        }
    }

    /** One site, one cache: what a test saves here, the site knows of at once */
    private function useSitesCache(): void
    {
        $env = (string) @file_get_contents(CRAFT_ROOT_PATH . '/.env');
        $id = preg_match('/^CRAFT_APP_ID=["\']?([^"\'\s]+)/m', $env, $m) === 1 ? $m[1] : 'CraftCMS';
        Craft::configure(Craft::$app->getCache(), [
            'cachePath' => CRAFT_ROOT_PATH . '/storage/runtime/cache',
            'keyPrefix' => $id,
        ]);
    }

    private function createTest(array $attributes = []): Test
    {
        $record = new TestRecord();
        $record->siteId = (int) $this->pages['original-page']->siteId;
        $record->name = 'Front-end test';
        $record->handle = $attributes['handle'] ?? 'frontEnd' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $this->pages['original-page']->id;
        $record->variantType = isset($attributes['variantDraftId']) ? Test::VARIANT_TYPE_DRAFT : Test::VARIANT_TYPE_ENTRY;
        $record->goalType = Goal::TYPE_PHONE;
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        $record->winnerVariant = $attributes['winnerVariant'] ?? null;
        $record->serveWinner = $attributes['serveWinner'] ?? false;
        $record->serveWinnerToGroup = $attributes['serveWinnerToGroup'] ?? false;
        $record->targeting = $attributes['targeting'] ?? null;
        $record->goalScope = $attributes['goalScope'] ?? Test::GOAL_SCOPE_ANY;
        $record->startedAt = Db::prepareDateForDb(new DateTime('-1 day'));
        $record->endedAt = isset($attributes['endedAt']) ? Db::prepareDateForDb(new DateTime($attributes['endedAt'])) : null;
        $record->save(false);
        $this->testIds[] = (int) $record->id;
        TestVariants::add(
            $record->id,
            isset($attributes['variantDraftId']) ? null : $this->pages['variant-page']->id,
            $attributes['variantDraftId'] ?? null,
            $attributes['trafficSplit'] ?? 50,
        );

        $goals = [
            Goal::TYPE_PHONE => [],
            Goal::TYPE_PAGE => ['pageUrl' => '/pages/contact', 'matchType' => Goal::MATCH_EXACT],
        ];
        $order = 0;
        foreach ($goals as $type => $config) {
            $goal = new GoalRecord();
            $goal->testId = $record->id;
            $goal->goalType = $type;
            $goal->isEnabled = true;
            $goal->config = $config;
            $goal->sortOrder = $order++;
            $goal->save(false);
        }

        $test = \livehand\abtestcraft\ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
        $this->assertNotNull($test);

        return $test;
    }

    /**
     * Store a test's variants: key => [draftId, share]
     *
     * @param array<string, array{int|null, int}> $variants
     */
    private function addVariants(Test $test, array $variants): void
    {
        $i = 0;
        foreach ($variants as $key => [$draftId, $share]) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_variants}}', ['testId' => $test->id, 'key' => $key])->execute();
            Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_variants}}', [
                'testId' => $test->id,
                'key' => $key,
                'sortOrder' => $i++,
                'draftId' => $draftId,
                'trafficShare' => $share,
            ])->execute();
        }
        ABTestCraft::getInstance()->variants->forget((int) $test->id);
    }

    /**
     * A page in the Guides structure (deleted after the test)
     */
    private function guidePage(string $title, ?Entry $parent = null): Entry
    {
        $section = Craft::$app->getEntries()->getSectionByHandle('guides');
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => (int) $this->pages['original-page']->siteId,
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title) . '-' . strtolower(StringHelper::randomString(6)),
        ]);
        if ($parent !== null) {
            $entry->setParentId((int) $parent->id);
        }
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), json_encode($entry->getErrors()));
        $this->guidePageIds[] = (int) $entry->id;

        return $entry;
    }

    /**
     * A draft of the original page with another title
     */
    private function variantDraft(string $title): Entry
    {
        $draft = Craft::$app->getDrafts()->createDraft($this->pages['original-page'], null, 'A/B test variant');
        $draft->title = $title;
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));

        return $draft;
    }

    /**
     * Settings in the site's config/abtestcraft.php (read on every request)
     *
     * @param array<string, mixed> $settings
     * @param string $before PHP to run first, once a request, as a site's own module does. (The file is read twice as
     *        the plugin starts, and once more in the middle of a page when its once-a-minute checks are due.)
     */
    private function useSiteConfig(array $settings, string $before = ''): void
    {
        $file = CRAFT_ROOT_PATH . '/config/abtestcraft.php';
        if (file_exists($file) && $file !== $this->configFile) {
            $this->markTestSkipped("The site already has {$file}");
        }
        $isRead = "'config-" . bin2hex(random_bytes(8)) . "'";
        $return = 'return ' . var_export($settings, true) . ';';
        file_put_contents($file, "<?php if (defined($isRead)) { $return } define($isRead, true); $before $return");
        $this->configFile = $file;
    }

    /**
     * @param array<string, string> $cookies
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function get(string $path, array $cookies = [], string $userAgent = self::BROWSER): array
    {
        return $this->request('GET', $path, [], $cookies, $userAgent);
    }

    /**
     * @param array<string, string> $data
     * @param array<string, string> $cookies
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function post(string $path, array $data, array $cookies = [], array $headers = []): array
    {
        return $this->request('POST', $path, $data, $cookies, self::BROWSER, $headers);
    }

    /**
     * @param array<string, string> $data
     * @param array<string, string> $cookies
     * @param (\Closure(): void)|null $meanwhile Happens while the site works on the answer
     * @return array{status: int, headers: array<string, string>, cookies: array<string, string>, newCookies: array<string, string>, body: string, json: mixed}
     */
    private function request(
        string $method,
        string $path,
        array $data,
        array $cookies,
        string $userAgent,
        array $extraHeaders = [],
        bool $allowServerError = false,
        ?\Closure $meanwhile = null,
    ): array {
        $headers = [];
        $setCookies = [];
        $cookieLines = [];
        $curl = curl_init($this->baseUrl . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/json', ...$extraHeaders],
            CURLOPT_HEADERFUNCTION => function($curl, string $line) use (&$headers, &$setCookies, &$cookieLines): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    if ($name === 'set-cookie') {
                        $cookieLines[] = $value;
                        // name=value; attributes. A removed cookie comes back empty.
                        [$pair] = explode(';', $value, 2);
                        [$cookieName, $cookieValue] = array_pad(explode('=', $pair, 2), 2, '');
                        $removed = preg_match('/max-age=0|expires=[^;]*19[67]0/i', $value) === 1;
                        $setCookies[urldecode($cookieName)] = $removed ? '' : urldecode($cookieValue);
                    } else {
                        // A header sent more than once (Vary, Link), as one list
                        $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
                    }
                }

                return strlen($line);
            },
        ]);
        if ($cookies) {
            curl_setopt($curl, CURLOPT_COOKIE, implode('; ', array_map(
                fn($name, $value) => $name . '=' . rawurlencode((string) $value),
                array_keys($cookies),
                $cookies,
            )));
        }
        if ($method === 'HEAD') {
            curl_setopt($curl, CURLOPT_NOBODY, true);
        }
        if ($method === 'POST' || $data !== []) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        }

        $body = $meanwhile === null ? curl_exec($curl) : self::executeWhile($curl, $meanwhile);
        $this->assertIsString($body, "{$method} {$path}: " . curl_error($curl));
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$allowServerError) {
            $this->assertLessThan(500, $status, "{$method} {$path} returned {$status}: " . substr(strip_tags($body), 0, 500));
        }

        return [
            'status' => $status,
            'headers' => $headers,
            // What the browser holds now, and what this response set
            'cookies' => array_merge($cookies, $setCookies),
            'newCookies' => $setCookies,
            'cookieLines' => $cookieLines,
            'body' => $body,
            'json' => json_decode($body, true),
        ];
    }

    private static function executeWhile(\CurlHandle $curl, \Closure $meanwhile): ?string
    {
        $requests = curl_multi_init();
        curl_multi_add_handle($requests, $curl);
        $started = microtime(true);
        do {
            curl_multi_exec($requests, $running);
            curl_multi_select($requests, 0.05);
        } while ($running && microtime(true) - $started < 0.2);
        $meanwhile();
        do {
            curl_multi_exec($requests, $running);
            curl_multi_select($requests, 0.05);
        } while ($running);

        return curl_multi_getcontent($curl);
    }

    /**
     * A logged-in admin's session cookies (a temporary user: delete it after)
     *
     * @return array{0: array<string, string>, 1: \craft\elements\User}
     */
    private function editorSession(): array
    {
        $password = bin2hex(random_bytes(12));
        $user = new \craft\elements\User();
        $user->username = 'r11editor' . strtolower(\craft\helpers\StringHelper::randomString(6));
        $user->email = $user->username . '@example.com';
        $user->admin = true;
        $user->active = true;
        $user->pending = false;
        $user->newPassword = $password;
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false), 'Temporary editor');

        try {
            $info = $this->request('GET', '/actions/users/session-info', [], [], self::BROWSER, ['Accept: application/json']);
            // (Craft lets an IP address log in ten times a minute)
            $ip = '198.51.' . random_int(0, 255) . '.' . random_int(1, 254);
            $login = $this->post('/actions/users/login', [
                'loginName' => $user->username,
                'password' => $password,
                'CRAFT_CSRF_TOKEN' => $info['json']['csrfTokenValue'] ?? '',
            ], $info['cookies'], ['Accept: application/json', "X-Forwarded-For: $ip"]);
            $this->assertTrue(
                (bool) ($login['json']['success'] ?? isset($login['json']['returnUrl'])),
                'Logged in: ' . substr($login['body'], 0, 200)
            );
        } catch (\Throwable $e) {
            // A failed login mustn't leave the temporary admin behind
            Craft::$app->getElements()->deleteElement($user, true);
            throw $e;
        }

        return [$login['cookies'], $user];
    }

    /**
     * A test's cookie: the version, a dot, and the first 12 characters of the test's UID
     */
    private function cookieFor(Test $test, string $version): string
    {
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertNotEmpty($test?->uid);

        return $version . '.' . substr(str_replace('-', '', strtolower($test->uid)), 0, 12);
    }

    /** @param array{body: string} $response */
    private function title(array $response): string
    {
        $this->assertMatchesRegularExpression('#<h1 id="page-title">(.*?)</h1>#', $response['body'], 'Page title');
        preg_match('#<h1 id="page-title">(.*?)</h1>#', $response['body'], $match);

        return html_entity_decode($match[1]);
    }

    /**
     * ABTestCraft cookies the response set
     *
     * @param array<string, mixed> $response
     * @return array<string, string>
     */
    private function abtestcraftCookies(array $response): array
    {
        return array_filter(
            $response['newCookies'],
            fn($name) => str_starts_with((string) $name, '_abtestcraft_'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param array{headers: array<string, string>} $response
     */
    private function assertPrivate(array $response): void
    {
        $cacheControl = strtolower($response['headers']['cache-control'] ?? '');
        $this->assertStringContainsString('private', $cacheControl, 'Not stored by shared caches');
        $this->assertStringContainsString('no-cache', $cacheControl);
    }

    private function visitorCount(Test $test): int
    {
        return (int) VisitorRecord::find()->where(['testId' => $test->id])->count();
    }

    /**
     * @return array{control: int, variant: int}
     */
    private function dailyVisitors(Test $test): array
    {
        $counts = ['control' => 0, 'variant' => 0];
        $rows = (new Query())->select(['variant', 'visitors' => 'SUM([[visitors]])'])
            ->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => null])
            ->groupBy(['variant'])->all();
        foreach ($rows as $row) {
            $counts[$row['variant']] = (int) $row['visitors'];
        }

        return $counts;
    }

    private function impressions(Test $test): int
    {
        return (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => null])->sum('[[impressions]]');
    }

    private function convertedVisitors(Test $test, string $goalType): int
    {
        return (int) (new Query())->from('{{%abtestcraft_daily_stats}}')
            ->where(['testId' => $test->id, 'goalType' => $goalType])
            ->sum('[[convertedVisitors]]');
    }
}
