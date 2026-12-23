<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeCopies;

/** Small best-effort counters. No addresses, test identities or visitor data. */
final class VersionDiagnostics
{
    private const PREFIX = 'abtestcraft.version.usage.';

    private static function today(int $siteId): array
    {
        $stats = Craft::$app->getCache()->get(self::PREFIX . $siteId);
        $day = date('Y-m-d');
        if (!is_array($stats) || ($stats['day'] ?? null) !== $day) {
            return [
                'day' => $day, 'hit' => 0, 'miss' => 0, 'bypass' => 0,
                'recent' => is_array($stats) ? ($stats['recent'] ?? []) : [],
            ];
        }
        return $stats;
    }

    public static function record(Response $response, int $siteId, string $result, string $reason): void
    {
        try {
            if (Craft::$app->getConfig()->getGeneral()->devMode) {
                $response->headers->set('X-ABTestCraft-Cache', $result);
                $response->headers->set('X-ABTestCraft-Cache-Reason', $reason);
            }
            $stats = self::today($siteId);
            $stats[$result]++;
            if ($result === 'bypass') {
                array_unshift($stats['recent'], gmdate('Y-m-d H:i:s') . ' UTC ' . $reason);
                $stats['recent'] = array_slice($stats['recent'], 0, 5);
            }
            Craft::$app->getCache()->set(self::PREFIX . $siteId, $stats, 7 * 86400);
        } catch (\Throwable) {
            // Statistics must never affect delivery.
        }
    }

    /** A returning visitor was shown the copy Cloudflare keeps, as their browser reported */
    public static function copyShown(int $siteId): void
    {
        try {
            $stats = self::today($siteId);
            $stats['cloudflare'] = ($stats['cloudflare'] ?? 0) + 1;
            Craft::$app->getCache()->set(self::PREFIX . $siteId, $stats, 7 * 86400);
        } catch (\Throwable) {
        }
    }

    /** Of all sites: whether Cloudflare does anything for real visitors, which a passed check can't say */
    public static function copiesShownToday(): int
    {
        return array_sum(array_map(
            static fn(int $siteId) => (int) (self::today($siteId)['cloudflare'] ?? 0),
            Craft::$app->getSites()->getAllSiteIds(true),
        ));
    }

    /** Without the site's address, as Diagnostics can be shown with those hidden */
    private static function cloudflare(int $siteId, int $shown): string
    {
        $plugin = ABTestCraft::getInstance();
        if (!$plugin->edgeCopies->isOn()) {
            return '';
        }
        $address = EdgeCopies::address($siteId, '');
        $last = $address === null ? null : $plugin->edgeCheck->last($address);
        $check = match (true) {
            $address === null => 'the site has no fixed base URL',
            $last === null => 'not checked yet',
            default => "$last[reason] on " . gmdate('Y-m-d H:i:s', $last['time']) . ' UTC',
        };

        return "\nCloudflare copies on, check: $check. Today (approx.) $shown views from Cloudflare";
    }

    public static function summary(int $siteId): string
    {
        $enabled = VersionSupport::enabled(ABTestCraft::getInstance()->getSettings());
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        // Without Blitz and with the switch off, Diagnostics reads as it did before the switch existed
        if (!$blitz && !$enabled) {
            return '';
        }
        $reason = VersionSupport::reason($blitz);
        $mode = $enabled ? 'On' : 'Off';
        $effective = $enabled && !$reason ? 'On' : 'Off';
        $summary = "\nVersion cache configured $mode, effective $effective";
        if ($reason) {
            $summary .= "\n" . $reason;
        }
        if ($enabled && !$reason) {
            try {
                $stats = self::today($siteId);
                $summary .= "\nToday (approx.) {$stats['hit']} hits, {$stats['miss']} misses, ";
                $summary .= "{$stats['bypass']} bypasses";
                foreach ($stats['recent'] as $item) {
                    $summary .= "\n  " . $item;
                }
                $summary .= self::cloudflare($siteId, (int) ($stats['cloudflare'] ?? 0));
            } catch (\Throwable) {
                $summary .= "\nCache statistics unavailable";
            }
        }
        return $summary;
    }
}
