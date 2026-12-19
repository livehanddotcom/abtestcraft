<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;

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
            } catch (\Throwable) {
                $summary .= "\nCache statistics unavailable";
            }
        }
        return $summary;
    }
}
