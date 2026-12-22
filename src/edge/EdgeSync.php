<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\App;
use craft\helpers\Queue;
use craft\queue\Queue as CraftQueue;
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
    private const PROOF_KEY = 'cloudflareProof';
    /** The update waiting in the queue. Apart from the connection, so writing it can't bring back a removed one. */
    private const QUEUED_KEY = 'cloudflareQueued';
    /** Why this wasn't allowed to change anything. Apart from the connection, which may be another copy's. */
    private const REFUSED_KEY = 'cloudflareRefused';
    /** What answered at a site's public address */
    private const HERE = 'here';
    private const SAME_DATABASE = 'same-database';
    private const ELSEWHERE = 'elsewhere';
    private const NOTHING = 'nothing';
    /** What an install says that didn't ask */
    public const NOT_ASKED = 'other';
    private const LOCK = 'abtestcraft-cloudflare';
    /** Pages with their own route on each site. A zone holds 1,000 routes, the owner's own included. */
    public const PAGE_LIMIT = 100;
    private const ZONE_LIMIT = 1000;
    /** Look at Cloudflare again after this long even if nothing changed here */
    private const REFRESH = 21600;
    /** A job that hasn't run by then is queued again */
    private const QUEUED_FOR = 600;

    /** @var \Closure(string): string Fetches a public HTTPS address of this site */
    private \Closure $fetch;
    /** @var \Closure(int): string */
    private \Closure $check;
    /** What this install looked like when the update was asked for */
    private string $seen = '';
    /** Whether this has proven to be the live site in this run, so the connection is its own to write to */
    private bool $isLive = false;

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

    /** Whether ABTestCraft sets up the Worker here, one way or the other */
    public static function hasAccess(): bool
    {
        return self::hasToken() || CloudflareLogin::exists();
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
     * @param ?\Closure(CloudflareLogin): void $signIn Finishes signing in, once this has proven to be the live site
     * @return list<string> What happened
     */
    public function connect(?\Closure $signIn = null): array
    {
        return $this->exclusively(function () use ($signIn): array {
            $all = self::sites();
            [$live, $elsewhere] = $this->live($all);
            $old = self::state();
            // A copied database brings the original's connection along: never take over its Worker
            $isSame = $old && self::moved($old, $all) === null;
            if ($old && !$isSame) {
                $this->refuseSharedDatabase($old);
            }
            $this->isLive = true;
            // Nor when another install runs one of its sites now
            $known = $isSame && !array_intersect_key($old['sites'], $elsewhere);
            $login = $this->login();
            if ($signIn) {
                $signIn($login);
            } elseif (!$known && !self::hasToken() && CloudflareLogin::exists()) {
                // It came with the copied database. Renewing it here could end the original's.
                throw new CloudflareException('Connect to Cloudflare again on the settings page.');
            }
            try {
                $api = $signIn ? new CloudflareApi($login->token(), $this->http) : $this->api();
                [$account, $zones] = $this->zones($api, $live);
            } catch (CloudflareException $e) {
                $login->discard(); // Such as the wrong account: what worked before still does
                throw $e;
            }
            $login->save();
            $sites = array_intersect_key($live, array_filter($zones));
            $id = $known ? $old['worker'] : 'abtestcraft-' . bin2hex(random_bytes(4));
            $state = ['worker' => $id, 'sites' => array_map(self::address(...), $sites)]
                + ($known ? $old : []);
            if ($account !== ($state['account'] ?? $account)) {
                $state['uploaded'] = ''; // The domain moved to another Cloudflare account
            }
            // (zones of sites deleted since stay until their routes are gone)
            $state['zones'] = $zones + ($state['zones'] ?? []) + array_map(static fn() => null, $all);
            $state = ['account' => $account] + $state;
            $this->save($state);
            return $this->apply($state, $api, $live);
        }, $signIn ? 60 : 0);
    }

    /**
     * Bring Cloudflare in step with the running tests
     *
     * @param bool $force Ask Cloudflare even if nothing changed here, or the last try failed a moment ago
     * @return list<string> What happened
     */
    public function sync(bool $force = false): array
    {
        return $this->exclusively(function () use ($force): array {
            $state = self::state();
            if (!$state) {
                return ['Not connected to Cloudflare.'];
            }
            if (!$force && ($state['retryAt'] ?? 0) > time()) {
                return ['The last try failed. ABTestCraft will try again later.'];
            }
            $all = self::sites();
            $moved = self::moved($state, $all);
            if ($moved !== null) {
                throw new CloudflareException(self::movedMessage($moved), CloudflareException::NOT_THIS_INSTALL);
            }
            $zoned = array_intersect_key($all, array_filter($state['zones']));
            $isCurrent = ($state['applied'] ?? '') === $this->fingerprint($state, $zoned)
                && ($state['syncedAt'] ?? 0) > time() - self::REFRESH && empty($state['error'])
                && !array_diff_key($all, $state['zones']);
            if ($isCurrent && !$force) {
                // Two servers that don't share a cache each see changes the other doesn't: don't go back and forth
                $idle = ($state['idleAt'] ?? 0) > time() - self::QUEUED_FOR ? ($state['idle'] ?? 0) + 1 : 1;
                $quiet = $idle > 2 ? time() + self::QUEUED_FOR : 0;
                $this->save(['signature' => $this->seen, 'idle' => $idle, 'idleAt' => time(), 'quietUntil' => $quiet]
                    + $state);
                return ['Nothing changed.'];
            }
            [$live, $elsewhere] = $this->live($all);
            $other = array_intersect_key($state['sites'], $elsewhere);
            if ($other) {
                throw new CloudflareException(
                    'Another install answers at https://' . reset($other) . ', which was connected here, so nothing '
                    . 'was changed at Cloudflare. If this is a copy of the site, leave it. If you split the sites '
                    . 'up, connect again.',
                    CloudflareException::NOT_THIS_INSTALL
                );
            }
            $this->isLive = true;
            $api = $this->api();
            // New sites, and the ones the token couldn't see before
            $new = array_diff_key($live, array_filter($state['zones']));
            if ($new) {
                [, $zones] = $this->zones($api, $new, $state['account']);
                $state['zones'] = $zones + $state['zones'];
            }
            $state['zones'] += array_map(static fn() => null, $all);
            $sites = array_intersect_key($live, array_filter($state['zones']));
            $state['sites'] = array_map(self::address(...), $sites) + array_intersect_key($state['sites'], $all);
            return $this->apply($state, $api, $live);
        });
    }

    /** @return list<string> What happened */
    public function disconnect(): array
    {
        return $this->exclusively(function (): array {
            $state = self::state();
            if (!$state) {
                CloudflareLogin::forget();
                return ['Not connected to Cloudflare.'];
            }
            $sites = self::sites();
            if (self::moved($state, $sites) !== null) {
                // A copy, or a new address: forget the connection here, and leave the Worker alone
                $this->refuseSharedDatabase($state);
                $this->plugin->state->delete(self::STATE_KEY);
                CloudflareLogin::forget(); // Not ended at Cloudflare: a copied database holds the live site's
                return ["Forgot the connection. The Worker {$state['worker']} is still at Cloudflare, as this isn't "
                    . 'the address it was connected for.'];
            }
            $connected = array_intersect_key($sites, $state['sites']);
            [$live] = $this->live($connected);
            $this->isLive = true;
            $isAll = count($live) === count($connected);
            try {
                $api = $this->api();
                if ($isAll) {
                    $api->deleteWorker($state['account'], $state['worker']);
                }
            } catch (CloudflareException $e) {
                if (!$e->isOutOfReach) {
                    throw $e;
                }
                $this->signOut(false);
                return ["Forgot the connection. ABTestCraft no longer has access to Cloudflare, so the Worker "
                    . "{$state['worker']} is still there. Its pages are served by your server. Delete it in "
                    . 'Cloudflare: its routes go with it.'];
            }
            if ($isAll) {
                $this->signOut();
                return ["Removed the Worker {$state['worker']} and its routes from Cloudflare."];
            }
            // Another install may use the same Worker for the sites that don't answer here
            $log = $skipped = [];
            $held = array_map(static fn() => true, array_diff_key($sites, $live));
            foreach (array_unique(array_filter(array_intersect_key($state['zones'], $live))) as $zone) {
                $this->routes($api, $state, $zone, [], $held, static fn() => null, true, $log, $skipped);
            }
            $this->signOut(false);
            $log[] = "The Worker {$state['worker']} is still at Cloudflare, as not every site it was made for answers "
                . 'as this install. If nothing else uses it, delete it there.';
            return $log;
        });
    }

    /** From the scheduled check: queue an update when something changed. Costs a small query or two while connected. */
    public static function queueIfNeeded(ABTestCraft $plugin): bool
    {
        $state = self::state();
        $now = time();
        if (!$state || max($state['retryAt'] ?? 0, $state['quietUntil'] ?? 0) > $now) {
            return false;
        }
        $signature = self::signature($plugin);
        $isCurrent = ($state['signature'] ?? '') === $signature && empty($state['error'])
            && ($state['syncedAt'] ?? 0) > $now - self::REFRESH;
        if ($isCurrent || self::isQueued()) {
            return false;
        }
        try {
            if (self::moved($state, self::sites()) !== null) {
                return false; // The settings page says so
            }
        } catch (CloudflareException) {
            return false;
        }
        $queued = ['at' => $now, 'signature' => $signature];
        $plugin->state->set(self::QUEUED_KEY, json_encode($queued, JSON_THROW_ON_ERROR));
        $queued['job'] = Queue::push(new SyncCloudflareJob());
        $plugin->state->set(self::QUEUED_KEY, json_encode($queued, JSON_THROW_ON_ERROR));
        return true;
    }

    private static function queued(): array
    {
        return json_decode((string)ABTestCraft::getInstance()->state->get(self::QUEUED_KEY), true) ?: [];
    }

    /** Whether an update is waiting. When the queue isn't running, one is enough. */
    private static function isQueued(): bool
    {
        $queued = self::queued();
        if (($queued['at'] ?? 0) > time() - self::QUEUED_FOR) {
            return true;
        }
        try {
            return !empty($queued['job']) && in_array(
                Craft::$app->getQueue()->status($queued['job']),
                [CraftQueue::STATUS_WAITING, CraftQueue::STATUS_RESERVED],
                true,
            );
        } catch (\Throwable) {
            return false; // Some queues can't tell
        }
    }

    /**
     * What this install says at its public address: that its database holds the value asked for, and how it's set up,
     * so that another copy on the same database can tell the difference. Null when it didn't ask.
     */
    public static function answer(string $id): ?string
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $id)) {
            return null;
        }
        [$value, $time] = explode('|', (string)ABTestCraft::getInstance()->state->get(self::proofKey($id))) + ['', '0'];
        if ($value === '' || (int)$time < time() - 120 || !hash_equals(hash('sha256', $value), $id)) {
            return null;
        }
        return implode('.', self::expected($value));
    }

    /** One for each request, so copies on the same database don't overwrite each other's */
    private static function proofKey(string $id): string
    {
        return self::PROOF_KEY . '.' . substr($id, 0, 16);
    }

    /** @return array{string, string, string} Proof of the value, the setup, and the environment ('' if it has no name) */
    private static function expected(string $value): array
    {
        $plugin = ABTestCraft::getInstance();
        $on = [];
        foreach (self::sites() as $id => $site) {
            $on[$id] = EdgePolicy::effective($plugin, Craft::$app->getSites()->getSiteById((int)$id));
        }
        // Not Craft::$app->env: without a name in the environment it's the domain on the web, and empty in the console
        $environment = (string)(App::env('CRAFT_ENVIRONMENT') ?: App::env('ENVIRONMENT'));
        return [
            hash('sha256', 'abtc-live|' . $value),
            hash('sha256', serialize([$value, EdgeBundle::render(true), EdgeProtocol::forWorker(), $on])),
            $environment === '' ? '' : hash('sha256', "abtc-env|$value|$environment"),
        ];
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
        try {
            $moved = self::moved($state, self::sites());
        } catch (CloudflareException) {
            $moved = null;
        }
        if ($moved !== null) {
            return $summary . "\n" . self::movedMessage($moved);
        }
        foreach ($state['skipped'] ?? [] as $page => $why) {
            $summary .= "\nServed by your server: $page, $why.";
        }
        $refused = json_decode((string)ABTestCraft::getInstance()->state->get(self::REFUSED_KEY), true);
        if (($refused['at'] ?? 0) >= ($state['syncedAt'] ?? 0) && isset($refused['message'])) {
            $summary .= "\nRefused " . gmdate('Y-m-d H:i', $refused['at']) . " UTC: {$refused['message']}";
        }
        return $summary . (empty($state['error']) ? '' : "\nLast try failed: {$state['error']}");
    }

    /**
     * @param \Closure(): list<string> $work
     * @return list<string>
     */
    private function exclusively(\Closure $work, int $wait = 0): array
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK, $wait)) {
            if ($wait) {
                throw new CloudflareException('Another Cloudflare update is running. Connect again in a minute.');
            }
            return ['Another Cloudflare update is running.'];
        }
        $this->isLive = false;
        try {
            $this->seen = self::queued()['signature'] ?? self::signature($this->plugin);
            $done = $work();
            $this->plugin->state->delete(self::QUEUED_KEY);
            $this->plugin->state->delete(self::REFUSED_KEY);
            return $done;
        } catch (\Throwable $e) {
            $message = $e instanceof CloudflareException ? $e->getMessage() : 'Unexpected error, see the logs.';
            if (!$e instanceof CloudflareException) {
                Craft::error('ABTestCraft: updating Cloudflare failed: ' . get_class($e) . ' ' . $e->getMessage()
                    . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', 'abtestcraft');
            }
            $state = self::state();
            if (!$this->isLive) {
                // Perhaps another copy's connection: leave it alone. (The queued update stays, which spaces the tries.)
                $this->plugin->state->set(self::REFUSED_KEY, json_encode(
                    ['at' => time(), 'message' => $message],
                    JSON_THROW_ON_ERROR
                ));
            } elseif ($state) {
                $this->plugin->state->delete(self::QUEUED_KEY);
                $fails = min(6, (int)($state['fails'] ?? 0) + 1);
                $wait = max(60 * 2 ** $fails, $e instanceof CloudflareException ? $e->retryAfter : 0);
                $this->save(['error' => $message, 'fails' => $fails, 'retryAt' => time() + $wait] + $state);
            }
            throw $e instanceof CloudflareException ? $e : new CloudflareException($message);
        } finally {
            $mutex->release(self::LOCK);
        }
    }

    private function login(): CloudflareLogin
    {
        return new CloudflareLogin($this->http);
    }

    /** @param bool $revoke End the access at Cloudflare too. Not when another install may hold the same. */
    private function signOut(bool $revoke = true): void
    {
        $this->plugin->state->delete(self::STATE_KEY);
        if ($revoke && CloudflareLogin::exists()) {
            $this->login()->revoke();
        }
        CloudflareLogin::forget();
    }

    /** Only once this has proven to be the live site: signing in anew can end what another copy holds */
    private function api(): CloudflareApi
    {
        if (!self::hasToken()) {
            if (CloudflareLogin::exists()) {
                return new CloudflareApi($this->login()->token(), $this->http);
            }
            throw new CloudflareException(
                'Set ' . self::TOKEN . ' in this site\'s environment first.',
                CloudflareException::NO_ACCESS,
                isOutOfReach: true,
            );
        }
        if (!preg_match('/^[\w.-]+$/D', self::token())) {
            throw new CloudflareException(self::TOKEN . ' has a space, line break or another character no token has.');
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

    private static function movedMessage(string $address): string
    {
        return "This site's address isn't the one that was connected ($address), so nothing was changed at Cloudflare. "
            . 'If this is a copy of the site, leave it. If the address changed, connect again.';
    }

    /**
     * A copy of the site (staging, a laptop) has the same database, often with the same addresses and keys. So ask for
     * a value over each site's public address that only this install's database holds, and leave out the sites where it
     * doesn't come back.
     *
     * @return array{array<int, array>, array<int, array>} The sites that are live here, and those another install runs
     */
    private function live(array $sites): array
    {
        $answers = $this->ask(array_map(static fn(array $site) => "https://{$site['host']}{$site['action']}", $sites));
        if (in_array(self::SAME_DATABASE, $answers, true)) {
            throw new CloudflareException(
                'The public site uses this database, but it\'s set up differently: other settings, site addresses or '
                . 'environment. Nothing was changed at Cloudflare. If this is a copy of the site, leave it. Otherwise '
                . 'check that no site address relies on @web, and that the web server, the console and the queue run '
                . 'the same code and settings.',
                CloudflareException::NOT_THIS_INSTALL
            );
        }
        $live = array_intersect_key($sites, array_flip(array_keys($answers, self::HERE, true)));
        if (!$live) {
            $site = (array)reset($sites);
            throw new CloudflareException(
                'https://' . ($site['host'] ?? '') . " didn't answer as this install, so nothing was changed at "
                . 'Cloudflare. Its domain must be proxied by Cloudflare and reach this site. Bot or access rules can '
                . 'block the check.'
            );
        }
        return [$live, array_intersect_key($sites, array_flip(array_keys($answers, self::ELSEWHERE, true)))];
    }

    /** A copy with its own address can still share the live site's database. Then the connection is the live site's. */
    private function refuseSharedDatabase(array $state): void
    {
        if (in_array(self::SAME_DATABASE, $this->ask($state['asked'] ?? []), true)) {
            throw new CloudflareException(
                'Another copy of this site uses the same database and is the one connected. Nothing was changed.',
                CloudflareException::NOT_THIS_INSTALL
            );
        }
    }

    /**
     * @param array<int, string> $urls Where actions are, by site ID
     * @return array<int, string> What answered at each
     */
    private function ask(array $urls): array
    {
        $value = bin2hex(random_bytes(16));
        $id = hash('sha256', $value);
        $this->plugin->state->set(self::proofKey($id), $value . '|' . time());
        try {
            [$proof, $setup, $environment] = self::expected($value);
            return array_map(function (string $url) use ($id, $proof, $setup, $environment): string {
                $answer = ($this->fetch)($url . 'abtestcraft/edge/live?id=' . $id);
                if ($answer === self::NOT_ASKED) {
                    return self::ELSEWHERE;
                }
                $parts = explode('.', $answer);
                if (count($parts) !== 3 || !hash_equals($proof, $parts[0])) {
                    return self::NOTHING;
                }
                // An environment without a name on either side says nothing
                $isSame = hash_equals($setup, $parts[1])
                    && ($environment === '' || $parts[2] === '' || hash_equals($environment, $parts[2]));
                return $isSame ? self::HERE : self::SAME_DATABASE;
            }, $urls);
        } finally {
            $this->plugin->state->delete(self::proofKey($id));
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
        return in_array($response->getStatusCode(), [200, 404], true) && $response->hasHeader('CF-RAY')
            ? $response->getBody()->read(256) : '';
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

    /**
     * @param array<int, array> $live The sites that are live here
     * @return list<string>
     */
    private function apply(array $state, CloudflareApi $api, array $live): array
    {
        $zoned = array_intersect_key(self::sites(), array_filter($state['zones']));
        $sites = array_intersect_key($live, $zoned);
        $log = $problems = $skipped = $wanted = [];
        $pages = 0;
        $applied = $this->fingerprint($state, $zoned);
        $worker = $state['worker'];
        $state['asked'] = array_map(static fn(array $site) => "https://{$site['host']}{$site['action']}", $sites);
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

        // Sites whose routes stay as they are in this run
        $held = array_map(static fn() => true, array_diff_key(self::sites(), $sites));
        foreach (array_intersect_key(self::sites(), $held) as $id => $site) {
            $skipped[self::address($site)] = isset($live[$id])
                ? 'the token can\'t see its domain, or it\'s in another Cloudflare account'
                : 'its public address didn\'t answer as this install';
            if (isset($state['sites'][$id])) {
                $problems[] = "https://{$site['host']}{$site['base']} is left as it was: "
                    . $skipped[self::address($site)] . '.';
            }
        }
        // One site or zone that fails doesn't keep the others from being updated
        $failed = static function (CloudflareException $e) use (&$problems): void {
            if ($e->retryAfter) {
                throw $e; // Cloudflare wants no more requests for now
            }
            $problems[] = $e->getMessage();
        };
        foreach ($sites as $id => $site) {
            $wanted[$id] = [];
            $address = self::address($site) . '_abtc-edge-check';
            if (!EdgePolicy::effective($this->plugin, Craft::$app->getSites()->getSiteById((int)$id))) {
                continue;
            }
            try {
                // The Check address first: page routes only once the Worker has answered there with our secret
                $this->routes($api, $state, $state['zones'][$id], [$address], $held, $upload, false, $log, $skipped);
                if (isset($skipped[$address])) {
                    continue;
                }
                $wanted[$id][] = $address;
                if (empty($state['proved'][$id])) {
                    $log[] = $this->prove((int)$id, $site);
                    $state['proved'][$id] = true;
                    $this->save($state);
                }
            } catch (CloudflareException $e) {
                $failed($e);
                $held[$id] = true;
                $wanted[$id] = [];
                continue;
            }
            [$paths, $left] = self::pages($this->plugin, $site);
            array_push($wanted[$id], ...array_map(static fn(string $path) => $site['host'] . $path, $paths));
            $skipped += $left;
        }
        foreach (array_unique(array_filter($state['zones'])) as $zone) {
            $inZone = array_keys($state['zones'], $zone, true);
            $all = array_merge([], ...array_values(array_intersect_key($wanted, array_flip($inZone))));
            $gone = !array_intersect_key(self::sites(), array_flip($inZone));
            try {
                $pages += $this->routes($api, $state, $zone, $all, $held, $upload, true, $log, $skipped);
                if ($gone) {
                    $state['zones'] = array_diff_key($state['zones'], array_flip($inZone));
                }
            } catch (CloudflareException $e) {
                if ($e->isOutOfReach && $gone) {
                    // The deleted sites' domain left Cloudflare, or the token
                    $state['zones'] = array_diff_key($state['zones'], array_flip($inZone));
                    continue;
                }
                $failed($e);
                if ($e->isOutOfReach) {
                    // Look the domain up again next time
                    $state['zones'] = array_fill_keys($inZone, null) + $state['zones'];
                }
            }
        }
        $checks = count(array_filter($wanted));
        $this->save([
            'applied' => $applied, 'signature' => $this->seen, 'syncedAt' => time(),
            'pages' => max(0, $pages - $checks), 'skipped' => array_slice($skipped, 0, 20, true), 'error' => null,
            'fails' => $problems ? $state['fails'] ?? 0 : 0, 'retryAt' => 0, 'idle' => 0, 'quietUntil' => 0,
        ] + $state);
        if ($problems) {
            throw new CloudflareException(implode("\n", array_unique($problems)));
        }
        if (!$this->plugin->getSettings()->edgeMode) {
            $log[] = 'No routes yet: "Serve test visitors from Cloudflare" is off.';
        }
        return $log ?: ['Cloudflare was already up to date.'];
    }

    /**
     * @param array<int, bool> $held Sites whose routes stay
     * @return int How many of the wanted routes are there now
     */
    private function routes(
        CloudflareApi $api,
        array &$state,
        string $zone,
        array $wanted,
        array $held,
        \Closure $upload,
        bool $remove,
        array &$log,
        array &$skipped,
    ): int {
        $worker = $state['worker'];
        $existing = $api->routes($zone);
        $addresses = $former = [];
        foreach (self::sites() as $id => $site) {
            if (($state['zones'][$id] ?? null) !== $zone) {
                continue;
            }
            $address = self::address($site);
            $addresses[$address] = isset($held[$id]);
            $before = isset($held[$id]) ? null : EdgeRoutePlan::formerWorker($existing, $address, $worker);
            if ($before !== null && ($state['former'][$address] ?? '') !== $before) {
                // Kept, as the Check route that shows it is the first one to be taken over
                $state['former'][$address] = $before;
                $this->save($state);
                $log[] = "Taking over the pages of $address from $before, the Worker of an earlier connection. If "
                    . 'nothing else uses that Worker, delete it in Cloudflare.';
            }
            if (isset($state['former'][$address])) {
                $former[$address] = $state['former'][$address];
            }
        }
        $plan = new EdgeRoutePlan($wanted, $existing, $worker, $addresses, $former);
        // Room first: a zone holds a limited number of routes
        foreach ($remove ? $plan->remove : [] as $id => $pattern) {
            $api->deleteRoute($zone, (string)$id);
            $log[] = "Removed the route for $pattern.";
        }
        $put = static function (string $address, ?string $id = null) use ($api, $zone, $worker, $upload): void {
            try {
                $api->putRoute($zone, $address, $worker, $id);
            } catch (CloudflareException $e) {
                if ($e->getCode() !== CloudflareException::WORKER_MISSING) {
                    throw $e;
                }
                $upload(); // Deleted in Cloudflare's dashboard
                $api->putRoute($zone, $address, $worker, $id);
            }
        };
        foreach ($plan->repair as $id => $address) {
            $put($address, (string)$id);
            $log[] = "Repaired the route for $address.";
        }
        $room = $remove ? max(0, self::ZONE_LIMIT - count($existing) + count($plan->remove)) : self::ZONE_LIMIT;
        foreach ($plan->add as $n => $address) {
            if ($n >= $room) {
                $plan->skipped[$address] = 'the domain has as many Worker routes as Cloudflare allows';
                continue;
            }
            $put($address);
            $log[] = "Added a route for $address.";
        }
        if ($remove) {
            // (kept for a site that isn't done: its Check route no longer shows the earlier Worker)
            $done = array_filter($former, static fn($address) => !$addresses[$address], ARRAY_FILTER_USE_KEY);
            $state['former'] = array_diff_key($state['former'] ?? [], $done);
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
            static fn($site) => [$site->id, $site->getBaseUrl(), $site->hasUrls],
            Craft::$app->getSites()->getAllSites(false),
        );
        $config = Craft::$app->getConfig()->getGeneral();
        return hash('sha256', serialize([
            $config->cpTrigger, $config->actionTrigger, $config->addTrailingSlashesToUrls, $plugin->version,
            $plugin->getSettings()->getAttributes(), $addresses, EdgeProtocol::forWorker(),
            Generations::revision(), Craft::$app->getCache()->get(PageCacheService::TESTED_PAGES_GENERATION_KEY),
        ]));
    }
}
