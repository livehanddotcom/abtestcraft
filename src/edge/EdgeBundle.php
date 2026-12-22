<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use livehand\abtestcraft\ABTestCraft;

final class EdgeBundle
{
    /** @return array<int, string> Sites that cannot go into a downloadable Worker. */
    public static function addressProblems(): array
    {
        $problems = [];
        foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
            if ($site->hasUrls && !EdgeProtocol::site($site)) {
                $problems[(int)$site->id] = "$site->name. Use a canonical HTTPS site URL.";
            }
        }
        return $problems;
    }

    public static function routes(bool $skipInvalid = false): array
    {
        $routes = [];
        $config = Craft::$app->getConfig()->getGeneral();
        foreach (Craft::$app->getSites()->getAllSites(false) as $site) {
            if (!$site->hasUrls) {
                continue;
            }
            $parts = EdgeProtocol::site($site);
            if (!$parts) {
                if ($skipInvalid) {
                    continue;
                }
                throw new \yii\base\InvalidConfigException("$site->name. Use a canonical HTTPS site URL.");
            }
            $base = $parts['base'];
            $index = $parts['host'] . $base;
            if (isset($routes[$index])) {
                throw new \yii\base\InvalidConfigException('Each site needs its own URL.');
            }
            $routes[$index] = [
                'site' => (string)$site->id, 'host' => $parts['host'], 'base' => $base,
                'action' => $base . $config->actionTrigger . '/',
                'cp' => $base . $config->cpTrigger . '/',
            ];
        }
        return array_values($routes);
    }

    /** @param bool $skipInvalid Leave out sites without an HTTPS address, rather than refuse */
    public static function render(bool $skipInvalid = false): string
    {
        $dir = dirname(__DIR__) . '/resources/edge/';
        $script = file_get_contents($dir . 'worker.mjs');
        $manifest = json_decode((string)file_get_contents($dir . 'manifest.json'), true, 8, JSON_THROW_ON_ERROR);
        if (
            !$script || $manifest['build'] !== EdgeProtocol::BUILD || $manifest['sha256'] !== hash('sha256', $script)
            || substr_count($script, '__ABTC_ROUTES__') !== 1
        ) {
            throw new \RuntimeException('Worker bundle mismatch.');
        }
        return str_replace('__ABTC_ROUTES__', json_encode(self::routes($skipInvalid), JSON_THROW_ON_ERROR), $script);
    }

    public static function compatibilityDate(): string
    {
        $manifest = (string)file_get_contents(dirname(__DIR__) . '/resources/edge/manifest.json');
        return json_decode($manifest, true, 8, JSON_THROW_ON_ERROR)['compatibilityDate'];
    }

    /** A host's public address. Private ones are refused, so a check can't be sent into the server's own network. */
    public static function address(string $host): string
    {
        $address = gethostbyname($host);
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new \RuntimeException('Use a public HTTPS hostname.');
        }
        return $address;
    }

    public static function check(int $siteId): string
    {
        foreach (self::routes(true) as $route) {
            if ((int)$route['site'] !== $siteId) {
                continue;
            }
            $host = $route['host'];
            $address = self::address($host);
            $path = $route['base'] . '_abtc-edge-check';
            $time = time();
            $nonce = EdgeProtocol::encode(random_bytes(16));
            $mac = EdgeProtocol::mac([
                'ABTC1', 'check', EdgeProtocol::KID, $time, $nonce, 'GET', 'https',
                $host, $siteId, $route['base'], $path, '-', EdgeProtocol::BUILD,
            ]);
            $response = Craft::createGuzzleClient()->get("https://$host$path", [
                'headers' => [EdgeProtocol::HEADER => "1.1.$time.$nonce.$mac"],
                'timeout' => 14, 'allow_redirects' => false, 'cookies' => false, 'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => ["$host:443:$address"]],
            ]);
            $body = $response->getBody()->read(EdgeProtocol::LIMIT);
            $proof = EdgeProtocol::mac([
                'ABTC1/check-result', $nonce, $host, $siteId, $route['base'], EdgeProtocol::BUILD,
                EdgeProtocol::KID, hash('sha256', $body),
            ]);
            if (!hash_equals($proof, $response->getHeaderLine('X-ABTestCraft-Proof'))) {
                throw new \RuntimeException('Worker proof missing.');
            }
            $result = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            $status = match ($result['status']) {
                'verified' => 'Two versions verified.',
                'second-failed' => "Second copy failed. Set Cloudflare's Caching Level to Standard and check again.",
                'no-pair' => 'No page with two active versions. Delivery unverified.',
                'incomplete' => 'Check could not try every page. Review the map size and server response time.',
                default => 'Copy unavailable. Check Blitz and page eligibility.',
            };
            // Older Workers did not send the addresses and might have stopped after the first pair.
            $tried = $result['tried'] ?? null;
            if (is_array($tried) && in_array($result['status'], ['no-pair', 'fill-failed', 'second-failed'], true)) {
                $status = 'No page with two versions that can be copied. ' . match ($result['status']) {
                    'no-pair' => 'The map has no eligible pair of active versions.',
                    'second-failed' => "A second copy failed. Check the page and Cloudflare's Standard caching level.",
                    default => 'Check Blitz and the page settings.',
                };
            }
            $summary = sprintf(
                '%s Key %s. Map age %ds, %d bytes, %d paths. %s',
                EdgeProtocol::BUILD,
                EdgeProtocol::KID,
                $result['age'],
                $result['bytes'],
                $result['count'],
                $status
            );
            Craft::$app->getCache()->set('abtc.check.' . $siteId, gmdate('c') . ' ' . $summary, 86400);
            // Keep addresses out of the saved message shared by both versions of Diagnostics.
            if ($tried) {
                $summary .= "\nTried " . implode(', ', $tried) . '.';
                if ($result['status'] === 'verified') {
                    $summary .= ' Verified ' . end($tried) . '.';
                }
            }
            if ($result['status'] !== 'verified') {
                foreach (EdgeRefusals::active($siteId) as $page => $reason) {
                    $summary .= "\n{$page}: served by your server, $reason";
                }
            }
            return $summary;
        }
        throw new \RuntimeException('Unknown site.');
    }

    public static function summary(int $siteId, bool $hideNames = false): string
    {
        $plugin = ABTestCraft::getInstance();
        if (!$plugin->getSettings()->edgeMode) {
            return '';
        }
        $site = Craft::$app->getSites()->getSiteById($siteId);
        if (!$site || !EdgeProtocol::site($site)) {
            $name = $hideNames || !$site ? "Site $siteId" : $site->name;
            return "\nEdge " . EdgeProtocol::BUILD . " unavailable for $name. Use a canonical HTTPS site URL.";
        }
        $state = EdgePolicy::effective($plugin, $site)
            ? 'active' : 'unavailable (verify site, secret and version cache)';
        if (EdgeMap::waitingForRebuild()) {
            $state = 'waiting for a rebuild of pages below a test. Run the Craft queue to update the map';
        }
        $check = Craft::$app->getCache()->get('abtc.check.' . $siteId) ?: 'No recent Check';
        $summary = "\nEdge " . EdgeProtocol::BUILD . " $state. Map 60s, copy 120s. $check";
        $connection = EdgeSync::state();
        if ($connection) {
            // Counts only: the summary on the settings page names pages
            $summary .= sprintf(
                "\nCloudflare set up by ABTestCraft: %d pages with a route, %d left out, last updated %s%s",
                $connection['pages'] ?? 0,
                count($connection['skipped'] ?? []),
                ($connection['syncedAt'] ?? 0) ? gmdate('Y-m-d H:i', $connection['syncedAt']) . ' UTC' : 'never',
                empty($connection['error']) ? '.' : '. The last try failed.'
            );
        }
        foreach (EdgeRefusals::active($siteId) as $path => $reason) {
            $address = $hideNames ? '[page]' : $path;
            $summary .= "\nSite $siteId {$address}: served by your server, $reason";
        }
        return $summary;
    }
}
