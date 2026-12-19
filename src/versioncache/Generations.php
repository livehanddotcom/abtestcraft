<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;

final class Generations
{
    private const PREFIX = 'abtestcraft.version.';

    public static function read(int $testId): ?string
    {
        $cache = Craft::$app->getCache();
        $keys = [self::PREFIX . '0', self::PREFIX . $testId];
        $values = $cache->multiGet($keys);
        $generation = '';
        foreach ($keys as $key) {
            $value = $values[$key] ?? false;
            if ($value === false) {
                // add() cannot resurrect a generation that was rotated during this read.
                $cache->add($key, bin2hex(random_bytes(8)), 0);
                $value = $cache->get($key);
            }
            if (!is_string($value) || !preg_match('/^[a-f0-9]{16}$/D', $value)) {
                return null;
            }
            $generation .= $value;
        }
        return $generation;
    }

    public static function rotate(int $testId = 0): void
    {
        $cache = Craft::$app->getCache();
        $key = self::PREFIX . $testId;
        if (!$cache->set($key, bin2hex(random_bytes(8)), 0)) {
            $cache->delete($key);
            throw new \RuntimeException('Could not refresh the version cache generation.');
        }
    }
}
