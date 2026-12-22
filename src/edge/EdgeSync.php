<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\App;
use craft\helpers\Queue;
use GuzzleHttp\ClientInterface;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\jobs\SyncCloudflareJob;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\versioncache\Generations;

/**
 * Sets up Cloudflare for edge delivery and keeps it in step: one Worker for this install, and a route for each page
 * under a running test. Every step compares what should be there with what is, so it can stop anywhere and run again.
 *
 * Visitors never depend on it. A page without a route, or with a route the Worker's signed map doesn't know, is served
 * by the site as usual.
 */
final class EdgeSync
{
    public const TOKEN = 'ABTESTCRAFT_CLOUDFLARE_TOKEN';
    public const STATE_KEY = 'cloudflare';
    private const LOCK = 'abtestcraft-cloudflare';
    /** Pages with their own route on each site. A zone holds 1,000 routes, the owner's own included. */
    public const PAGE_LIMIT = 100;
    /** Look at Cloudflare again after this long even if nothing changed here */
    private const REFRESH = 21600;
    /** A job that hasn't run by then is queued again */
    private const QUEUED_FOR = 600;

    /** @var \Closure(string): string Fetches a public HTTPS address of this site */
    private \Closure $fetch;
    /** @var \Closure(int): string */
    private \Closure $check;

    public function __construct(
        private readonly ABTestCraft $plugin,
        private readonly ?ClientInterface $http = null,
        ?\Closure $fetch = null,
        ?\Closure $check = null,
        private readonly int $pause = 2,
    ) {
        $this->fetch = $fetch ?? self::fetchPublic(...);
        $this->check = $check ?? EdgeBundle::check(...);
    }

    public static function hasToken(): bool
    {
        return self::token() !== '';
    }

    private static function token(): string
    {
        return trim((string)App::env(self::TOKEN));
    }

    /** Opens Cloudflare's form for an account token with the permissions already picked */
    public static function tokenUrl(): string
    {
        $permissions = json_encode([
            ['key' => 'workers_scripts', 'type' => 'edit'], ['key' => 'workers_routes', 'type' => 'edit'],
            ['key' => 'zone', 'type' => 'read'],
        ], JSON_THROW_ON_ERROR);
        return 'https://dash.cloudflare.com/?to=/:account/api-tokens&permissionGroupKeys='
            . rawurlencode($permissions) . '&name=ABTestCraft';
    }

    /** @return array<string, mixed>|null */
    public static function state(): ?array
    {
        $state = json_decode((string)ABTestCraft::getInstance()->state->get(self::STATE_KEY), true);
        return is_array($state) && isset($state['worker'], $state['sites']) ? $state : null;
    }

    private function save(array $state): void
    {
        $this->plugin->state->set(self::STATE_KEY, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Connect this install and set everything up
     *
     * @return list<string> What happened
     */
    public function connect(): array
    {
        return $this->exclusively(function (): array {
            $api = $this->api();
            [$account, $zones] = $this->zones($api, self::sites());
            $sites = array_intersect_key(self::sites(), array_filter($zones));
            $this->proveLive($sites);
            $old = self::state();
            // A copied database brings the original's connection along: never take over its Worker
            $known = $old && self::moved($old, $sites) === null;
            $id = $known ? $old['worker'] : 'abtestcraft-' . bin2hex(random_bytes(4));
            $state = ['worker' => $id, 'sites' => array_map(self::address(...), $sites)]
                + ($known ? $old : []);
            if ($account !== ($state['account'] ?? $account)) {
                $state['uploaded'] = ''; // The domain moved to another Cloudflare account
            }
            $state = ['account' => $account, 'zones' => $zones] + $state;
            $this->save($state);
            return $this->apply($state, $api, $sites);
        });
    }

    /**
     * Bring Cloudflare in step with the running tests
     *
     * @param bool $force Ask Cloudflare even if nothing changed here
     * @return list<string> What happened
     */
    public function sync(bool $force = false): array
    {
        return $this->exclusively(function () use ($force): array {
            $state = self::state();
            if (!$state) {
                return ['Not connected to Cloudflare.'];
            }
            $all = self::sites();
            $moved = self::moved($state, $all);
            if ($moved !== null) {
                throw new CloudflareException(
                    "This site's address isn't the one that was connected ($moved), so nothing was changed at "
                    . 'Cloudflare. If this is a copy of the site, leave it. If the address changed, connect again.'
                );
            }
            $api = $this->api();
            $new = array_diff_key($all, $state['zones']);
            if ($new) {
                [, $zones] = $this->zones($api, $new, $state['account']);
                $state['zones'] += $zones;
            }
            $sites = array_intersect_key($all, array_filter($state['zones']));
            $isCurrent = ($state['applied'] ?? '') === $this->fingerprint($state, $sites)
                && ($state['syncedAt'] ?? 0) > time() - self::REFRESH && empty($state['error']);
            if ($isCurrent && !$force) {
                $this->save(['signature' => self::signature($this->plugin), 'queuedAt' => 0] + $state);
                return ['Nothing changed.'];
            }
            $this->proveLive($sites);
            $state['sites'] = array_map(self::address(...), $sites);
            return $this->apply($state, $api, $sites);
        });
    }

    /** @return list<string> What happened */
    public function disconnect(): array
    {
        return $this->exclusively(function (): array {
            $state = self::state();
            if (!$state) {
                return ['Not connected to Cloudflare.'];
            }
            $sites = self::sites();
            if (self::moved($state, $sites) !== null) {
                // A copy: forget the connection here, and leave the original's Worker alone
                $this->plugin->state->delete(self::STATE_KEY);
                return ['Forgot the connection. Nothing was changed at Cloudflare, as this isn\'t the connected site.'];
            }
            $this->proveLive(array_intersect_key($sites, $state['sites']));
            $this->api()->deleteWorker($state['account'], $state['worker']);
            $this->plugin->state->delete(self::STATE_KEY);
            return ["Removed the Worker {$state['worker']} and its routes from Cloudflare."];
        });
    }

    /** From the scheduled check: queue an update when something changed. Costs one small query while connected. */
    public static function queueIfNeeded(ABTestCraft $plugin): bool
    {
        $state = self::state();
        $now = time();
        if (!$state || ($state['queuedAt'] ?? 0) > $now - self::QUEUED_FOR || ($state['retryAt'] ?? 0) > $now) {
            return false;
        }
        $isCurrent = ($state['signature'] ?? '') === self::signature($plugin) && empty($state['error'])
            && ($state['syncedAt'] ?? 0) > $now - self::REFRESH;
        if ($isCurrent) {
            return false;
        }
        $plugin->state->set(self::STATE_KEY, json_encode(
            ['queuedAt' => $now] + $state,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        ));
        Queue::push(new SyncCloudflareJob());
        return true;
    }

    /** Whether the public address reaches this very install: only its own database knows the value asked for */
    public static function answer(string $id): ?string
    {
        [$value, $time] = explode('|', (string)ABTestCraft::getInstance()->state->get('cloudflareProof')) + ['', '0'];
        if ($value === '' || (int)$time < time() - 120 || !hash_equals(hash('sha256', $value), $id)) {
            return null;
        }
        return hash('sha256', 'abtc-live|' . $value);
    }

    /** What the settings page and Diagnostics show */
    public static function summary(): string
    {
        $state = self::state();
        if (!$state) {
            return '';
        }
        $at = ($state['syncedAt'] ?? 0) ? gmdate('Y-m-d H:i', $state['syncedAt']) . ' UTC' : 'never';
        $summary = "Worker {$state['worker']}. Pages with a route: " . ($state['pages'] ?? 0) . ". Last updated: $at.";
        foreach ($state['skipped'] ?? [] as $page => $why) {
            $summary .= "\nServed by your server: $page, $why.";
        }
        return $summary . (empty($state['error']) ? '' : "\nLast try failed: {$state['error']}");
    }

    /**
     * @param \Closure(): list<string> $work
     * @return list<string>
     */
    private function exclusively(\Closure $work): array
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK)) {
            return ['Another Cloudflare update is running.'];
        }
        try {
            return $work();
        } catch (\Throwable $e) {
            $message = $e instanceof CloudflareException ? $e->getMessage() : 'Unexpected error, see the logs.';
            if (!$e instanceof CloudflareException) {
                Craft::error('ABTestCraft: updating Cloudflare failed: ' . get_class($e) . ' ' . $e->getMessage()
                    . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', 'abtestcraft');
            }
            $state = self::state();
            if ($state) {
                $fails = min(6, (int)($state['fails'] ?? 0) + 1);
                $wait = max(60 * 2 ** $fails, $e instanceof CloudflareException ? $e->retryAfter : 0);
                $this->save(['error' => $message, 'fails' => $fails, 'retryAt' => time() + $wait, 'queuedAt' => 0]
                    + $state);
            }
            throw $e instanceof CloudflareException ? $e : new CloudflareException($message);
        } finally {
            $mutex->release(self::LOCK);
        }
    }

    private function api(): CloudflareApi
    {
        if (!self::hasToken()) {
            throw new CloudflareException('Set ' . self::TOKEN . ' in this site\'s environment first.');
        }
        return new CloudflareApi(self::token(), $this->http);
    }

    /** @return array<int, array> Each site's Worker route, by site ID */
    private static function sites(): array
    {
        try {
            $sites = array_filter(
                array_column(EdgeBundle::routes(true), null, 'site'),
                static fn(array $site) => !str_starts_with($site['host'], '127.0.0.1'),
            );
        } catch (\yii\base\InvalidConfigException $e) {
            throw new CloudflareException($e->getMessage());
        }
        if (!$sites) {
            // (in the console, a site URL that relies on @web can't be worked out)
            throw new CloudflareException('No site has an HTTPS address that can be read here.');
        }
        return $sites;
    }

    private static function address(array $site): string
    {
        return $site['host'] . $site['base'];
    }

    /** The first connected site whose address is different now, or null */
    private static function moved(array $state, array $sites): ?string
    {
        foreach ($state['sites'] as $id => $address) {
            // A site that was deleted since is fine, as long as another connected one is still where it was
            if (isset($sites[$id]) && self::address($sites[$id]) !== $address) {
                return $address;
            }
        }
        return array_intersect_key($state['sites'], $sites) ? null : (string)reset($state['sites']);
    }

    /**
     * A copy of the site (staging, a laptop) has the same database, often with the same addresses and keys. So ask for
     * a value over each public address that only this install's database holds, and go on only if it comes back.
     */
    private function proveLive(array $sites): void
    {
        $value = bin2hex(random_bytes(16));
        $this->plugin->state->set('cloudflareProof', $value . '|' . time());
        try {
            $hosts = [];
            foreach ($sites as $site) {
                $hosts[$site['host']] ??= $site;
            }
            foreach ($hosts as $host => $site) {
                $url = "https://$host{$site['action']}abtestcraft/edge/live?id=" . hash('sha256', $value);
                if (!hash_equals(hash('sha256', 'abtc-live|' . $value), ($this->fetch)($url))) {
                    throw new CloudflareException(
                        "https://$host didn't answer as this install, so nothing was changed at Cloudflare. Its domain "
                        . 'must be proxied by Cloudflare and reach this site. Bot or access rules can block the check.'
                    );
                }
            }
        } finally {
            $this->plugin->state->delete('cloudflareProof');
        }
    }

    private static function fetchPublic(string $url): string
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        try {
            $response = Craft::createGuzzleClient()->get($url, [
                'timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false, 'cookies' => false, 'proxy' => '',
                'http_errors' => false, 'curl' => [CURLOPT_RESOLVE => ["$host:443:" . EdgeBundle::address($host)]],
            ]);
        } catch (\Throwable) {
            return '';
        }
        // Only an answer that came through Cloudflare counts: a laptop can send the domain to itself
        return $response->getStatusCode() === 200 && $response->hasHeader('CF-RAY')
            ? $response->getBody()->read(128) : '';
    }

    /**
     * Each site's zone, null where the token can't see its domain or it's in another account than the first site's
     *
     * @return array{string, array<int, ?string>} The account, and the zones by site ID
     */
    private function zones(CloudflareApi $api, array $sites, ?string $account = null): array
    {
        $isFirst = $account === null;
        $zones = $byHost = [];
        foreach ($sites as $id => $site) {
            $host = $site['host'];
            $zone = $byHost[$host] ??= $api->zone($host) ?? [];
            $account ??= $zone['account'] ?? null;
            $zones[$id] = $zone && $zone['account'] === $account ? $zone['id'] : null;
        }
        if ($isFirst && !array_filter($zones)) {
            throw new CloudflareException('The token can\'t see an active Cloudflare domain for '
                . implode(', ', array_keys($byHost)) . '.');
        }
        return [(string)$account, $zones];
    }

    /** @return list<string> */
    private function apply(array $state, CloudflareApi $api, array $sites): array
    {
        $log = [];
        $signature = self::signature($this->plugin);
        $applied = $this->fingerprint($state, $sites);
        $worker = $state['worker'];
        [$code, $date] = [EdgeBundle::render(true), EdgeBundle::compatibilityDate()];
        $secret = EdgeProtocol::forWorker() ?? throw new CloudflareException('No secret: set Craft\'s security key.');
        $upload = function () use ($api, &$state, $worker, $code, $date, $secret, &$log): void {
            $api->putWorker($state['account'], $worker, $code, $date, $secret);
            $state['uploaded'] = hash('sha256', $code . $date . $secret);
            $state['proved'] = [];
            $this->save($state);
            $log[] = "Uploaded the Worker $worker.";
        };
        if (($state['uploaded'] ?? '') !== hash('sha256', $code . $date . $secret)) {
            $upload();
        }

        $skipped = $wanted = [];
        $pages = 0;
        foreach (array_diff_key(self::sites(), $sites) as $site) {
            $skipped[self::address($site)] = 'the token can\'t see its domain, or it\'s in another Cloudflare account';
        }
        foreach ($sites as $id => $site) {
            $wanted[$id] = [];
            $address = self::address($site) . '_abtc-edge-check';
            if (!EdgePolicy::effective($this->plugin, Craft::$app->getSites()->getSiteById((int)$id))) {
                continue;
            }
            // The Check address first: page routes only once the Worker has answered there with our secret
            $this->routes($api, $state['zones'][$id], [$address], $worker, $upload, false, $log, $skipped);
            if (isset($skipped[$address])) {
                continue;
            }
            $wanted[$id][] = $address;
            if (empty($state['proved'][$id])) {
                $log[] = $this->prove((int)$id, $site);
                $state['proved'][$id] = true;
                $this->save($state);
            }
            [$paths, $left] = self::pages($this->plugin, $site);
            array_push($wanted[$id], ...array_map(static fn(string $path) => $site['host'] . $path, $paths));
            $skipped += $left;
        }
        foreach (array_unique(array_filter($state['zones'])) as $zone) {
            $all = array_merge(...array_map(
                static fn(int|string $id) => $state['zones'][$id] === $zone ? $wanted[$id] : [],
                array_keys($wanted),
            ));
            $pages += $this->routes($api, $zone, $all, $worker, $upload, true, $log, $skipped);
        }
        $checks = count(array_filter($wanted));
        $this->save([
            'applied' => $applied, 'signature' => $signature, 'syncedAt' => time(), 'pages' => max(0, $pages - $checks),
            'skipped' => array_slice($skipped, 0, 20, true), 'error' => null, 'fails' => 0, 'retryAt' => 0,
            'queuedAt' => 0,
        ] + $state);
        if (!$this->plugin->getSettings()->edgeMode) {
            $log[] = 'No routes yet: "Serve test visitors from Cloudflare" is off.';
        }
        return $log ?: ['Cloudflare was already up to date.'];
    }

    /** @return int How many of the wanted routes are there now */
    private function routes(
        CloudflareApi $api,
        string $zone,
        array $wanted,
        string $worker,
        \Closure $upload,
        bool $remove,
        array &$log,
        array &$skipped,
    ): int {
        $plan = new EdgeRoutePlan($wanted, $api->routes($zone), $worker);
        foreach ($plan->add as $address) {
            try {
                $api->putRoute($zone, $address, $worker);
            } catch (CloudflareException $e) {
                if ($e->getCode() !== CloudflareException::WORKER_MISSING) {
                    throw $e;
                }
                $upload(); // Deleted in Cloudflare's dashboard
                $api->putRoute($zone, $address, $worker);
            }
            $log[] = "Added a route for $address.";
        }
        foreach ($plan->repair as $id => $address) {
            $api->putRoute($zone, $address, $worker, (string)$id);
            $log[] = "Set the route for $address to fail open.";
        }
        foreach ($remove ? $plan->remove : [] as $id => $pattern) {
            $api->deleteRoute($zone, (string)$id);
            $log[] = "Removed the route for $pattern.";
        }
        $skipped += $plan->skipped;
        return count(array_unique($wanted)) - count($plan->skipped);
    }

    /** The Worker answers its Check address with a signed reply. A new route takes a moment to reach every location. */
    private function prove(int $id, array $site): string
    {
        $try = 0;
        while (true) {
            $try++;
            try {
                return "Site $id. " . strtok(($this->check)($id), "\n");
            } catch (\Throwable) {
                if ($try === 5) {
                    throw new CloudflareException("The Worker didn't answer on {$site['host']}. Check that Blitz can "
                        . 'store pages, and that no bot or access rule covers ' . $site['base'] . '_abtc-edge-check.');
                }
                sleep($this->pause);
            }
        }
    }

    /**
     * The pages under a site's running tests: the tested pages, then the pages below them
     *
     * @return array{list<string>, array<string, string>} Paths, and pages left out with the reason
     */
    public static function pages(ABTestCraft $plugin, array $site): array
    {
        $id = (int)$site['site'];
        $tests = array_filter(
            $plugin->tests->getActiveTests($id),
            static fn(Test $test) => $test->isRunning() && (int)$test->siteId === $id,
        );
        if (!$tests) {
            return [[], []];
        }
        $direct = array_map(static fn(Test $test) => (int)$test->controlEntryId, $tests);
        $below = (new Query())->select(['descendantEntryId'])->distinct()
            ->from('{{%abtestcraft_test_descendants}}')
            ->where(['testId' => array_map(static fn(Test $test) => (int)$test->id, $tests)])
            ->orderBy(['descendantEntryId' => SORT_ASC])->limit(2000)->column();
        $paths = $left = [];
        foreach ([$direct, array_map('intval', $below)] as $ids) {
            $uris = Entry::find()->siteId($id)->id($ids ?: [0])->status(Entry::STATUS_LIVE)
                ->orderBy(['elements.id' => SORT_ASC])->select(['elements_sites.uri'])->column();
            foreach (array_filter($uris, 'is_string') as $uri) {
                $path = EdgeMap::path($site, $uri);
                if ($path === null) {
                    $left[$site['host'] . $site['base'] . $uri] = 'its address has characters the Worker leaves alone';
                } elseif (count($paths) >= self::PAGE_LIMIT && !isset($paths[$path])) {
                    $left[$site['host'] . $path] = 'over the limit of ' . self::PAGE_LIMIT . ' pages for each site';
                } else {
                    $paths[$path] = true;
                }
            }
        }
        return [array_map('strval', array_keys($paths)), $left];
    }

    /** Everything here that decides what belongs at Cloudflare */
    private function fingerprint(array $state, array $sites): string
    {
        $wanted = [];
        foreach ($sites as $id => $site) {
            $isOn = EdgePolicy::effective($this->plugin, Craft::$app->getSites()->getSiteById((int)$id));
            $wanted[$id] = $isOn ? self::pages($this->plugin, $site) : null;
        }
        return hash('sha256', serialize([
            $state['worker'], EdgeBundle::render(true), EdgeBundle::compatibilityDate(), EdgeProtocol::forWorker(),
            $wanted,
        ]));
    }

    /** A cheap sign that the fingerprint may have changed, for the check that runs every minute */
    private static function signature(ABTestCraft $plugin): string
    {
        $addresses = array_map(
            static fn($site) => [$site->id, $site->getBaseUrl(false), $site->hasUrls],
            Craft::$app->getSites()->getAllSites(false),
        );
        return hash('sha256', serialize([
            $plugin->version, $plugin->getSettings()->getAttributes(), $addresses, EdgeProtocol::forWorker(),
            Generations::revision(), Craft::$app->getCache()->get(PageCacheService::TESTED_PAGES_GENERATION_KEY),
        ]));
    }
}
