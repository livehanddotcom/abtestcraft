<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\versioncache\Generations;

/** Short-lived, site-local exceptions to the edge map. Never used for ordinary page requests. */
final class EdgeRefusals
{
    private const PREFIX = 'edgeRefusals.';
    private const REASONS = [
        'session' => 'starts a session',
        'cookie' => 'sets a cookie',
        'private' => 'marks the response private',
        'no-store' => 'sends Cache-Control: no-store',
        'nonce' => 'uses a one-time nonce',
        'vary' => 'sends a Vary header that prevents sharing',
        'size' => 'is too large to copy (512 KiB limit)',
        'redirect' => 'redirects to another page',
        'status' => 'returns an HTTP status other than 200',
    ];

    private static function stored(int $site): array
    {
        $json = ABTestCraft::getInstance()->state->get(self::PREFIX . $site);
        return $json ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : [];
    }

    private static function matches(array $row, int $test, string $generation): bool
    {
        return $row['until'] > time() && $row['test'] === $test && $row['g'] === $generation;
    }

    /** A location may still be using the previous minute's map. */
    public static function contains(int $site, string $path, int $test, string $generation): bool
    {
        $row = self::stored($site)[$path] ?? null;
        return $row && self::matches($row, $test, $generation);
    }

    public static function remember(int $site, string $path, int $test, string $generation, string $reason): void
    {
        $mutex = Craft::$app->getMutex();
        $key = self::PREFIX . $site;
        if (!isset(self::REASONS[$reason]) || !$mutex->acquire('abtestcraft-' . $key, 1)) {
            return;
        }
        try {
            if ($generation !== Generations::read($test) || EdgeMap::waitingForRebuild()) {
                return;
            }
            $rows = array_filter(self::stored($site), static fn($row) => $row['until'] > time());
            if (isset($rows[$path]) && self::matches($rows[$path], $test, $generation)) {
                return; // A concurrent refusal mustn't restart the hour.
            }
            unset($rows[$path]);
            $rows[$path] = ['test' => $test, 'g' => $generation, 'reason' => $reason, 'until' => time() + 3600];
            // MySQL's TEXT holds at most 65,535 bytes. Long paths can reach that before 500 pages.
            $json = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            while (count($rows) > 500 || strlen($json) > 65535) {
                array_shift($rows);
                $json = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
            ABTestCraft::getInstance()->state->set($key, $json);
        } finally {
            $mutex->release('abtestcraft-' . $key);
        }
    }

    /** Filter a copy of the cached map. The same map can include the page again as soon as the hour ends. */
    public static function filter(int $site, array $map): array
    {
        $paths = (array)$map['paths'];
        $tests = (array)$map['tests'];
        foreach (self::stored($site) as $path => $row) {
            $id = $paths[$path] ?? null;
            if ($id !== null && self::matches($row, (int)$id, $tests[$id]['g'])) {
                unset($paths[$path]);
            }
        }
        // Even a test with no remaining paths can be in a visitor's grant on a different test's page.
        // The Worker needs all those test rows to validate the grant. Only paths enable delivery.
        $map['paths'] = (object)$paths;
        return $map;
    }

    public static function active(int $site): array
    {
        $rows = $generations = [];
        foreach (self::stored($site) as $path => $row) {
            $id = $row['test'];
            if ($row['until'] > time() && $row['g'] === ($generations[$id] ??= Generations::read($id))) {
                $rows[$path] = self::REASONS[$row['reason']] . ' (until ' . date('H:i T', $row['until']) . ')';
            }
        }
        return $rows;
    }
}
