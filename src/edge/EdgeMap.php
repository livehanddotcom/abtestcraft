<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\Entry;
use yii\db\Expression;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\CascadeService;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\versioncache\Generations;
use livehand\abtestcraft\versioncache\VersionInvalidation;
use livehand\abtestcraft\versioncache\VersionKey;

final class EdgeMap
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public static function owner(ABTestCraft $plugin, int $entry, int $site): ?Test
    {
        $roles = $plugin->tests->getLiveRolesForEntry($entry, $site);
        if ($roles['variant'] || (!$roles['control'] && !$roles['descendant'])) {
            return null;
        }
        $test = $plugin->tests->getTestByControlEntryId($entry, $site);
        if (!$test?->isRunning()) {
            $info = $plugin->cascade->getCascadeInfo($entry, $site);
            $test = $info ? $plugin->tests->getTestById($info['testId']) : null;
        }
        return $test?->isRunning() && $test->siteId === $site ? $test : null;
    }

    public static function waitingForRebuild(): bool
    {
        return (new Query())->from('{{%abtestcraft_state}}')->where(['like', 'key', CascadeService::QUEUED_REBUILD_KEY])
            ->andWhere(['<>', 'value', '']) // RebuildCascadeJob leaves an empty row when it takes the job.
            ->exists();
    }

    private static function revision(): ?array
    {
        if (self::waitingForRebuild()) {
            return null;
        }
        $revision = Generations::revision();
        $generation = Craft::$app->getCache()->get(PageCacheService::TESTED_PAGES_GENERATION_KEY);
        return $revision && is_string($generation) ? [$revision, $generation] : null;
    }

    public static function path(array $site, string $uri): ?string
    {
        $path = $uri === Element::HOMEPAGE_URI ? '' : $uri;
        if ($path !== '' && !preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $path)) {
            return null;
        }
        $slash = $path !== '' && Craft::$app->getConfig()->getGeneral()->addTrailingSlashesToUrls;
        return $site['base'] . $path . ($slash ? '/' : '');
    }

    public static function body(ABTestCraft $plugin, array $site): ?string
    {
        $start = time();
        if (!VersionInvalidation::configurationIsCurrent($plugin)) {
            return null;
        }
        $id = $site['id'];
        PageCacheService::isTestedPageUri($id, '');
        $revision = self::revision();
        $cache = Craft::$app->getCache();
        $snapshot = $cache->get(PageCacheService::TESTED_PAGES_CACHE_KEY . $id);
        if (!$revision || ($snapshot['generation'] ?? null) !== $revision[1] || !is_array($snapshot['uris'] ?? null)) {
            return null;
        }
        $meta = EdgePolicy::metadata($plugin, $site);
        $key = 'abtc.edge.' . hash('sha256', serialize([$revision, $meta, $snapshot['uris']]));
        $map = $cache->get($key);
        if (!is_array($map)) {
            // One cold build per site at a time. A large site can take seconds, longer than the Worker
            // waits, and every location asks on its own; the rest go to PHP until the map is stored.
            $mutex = Craft::$app->getMutex();
            $lock = 'abtestcraft-edge-map-' . $id;
            if (!$mutex->acquire($lock)) {
                return null;
            }
            try {
                $map = $cache->get($key);
                if (!is_array($map)) {
                    $map = self::build($plugin, $site, $snapshot['uris'], $meta);
                    if (self::revision() !== $revision || !$cache->set($key, $map, 300)) {
                        return null;
                    }
                }
            } finally {
                $mutex->release($lock);
            }
        }
        if (self::revision() !== $revision || time() >= $start + 60) {
            return null;
        }
        $map = EdgeRefusals::filter($id, $map);
        $body = json_encode($map + ['issued' => $start, 'validUntil' => $start + 60], self::FLAGS);
        return strlen($body) <= EdgeProtocol::LIMIT ? $body : null;
    }

    private static function build(ABTestCraft $plugin, array $site, array $uris, array $meta): array
    {
        $id = $site['id'];
        $paths = $tests = [];
        $size = strlen(json_encode($meta, self::FLAGS)) + 128;
        $truncated = count($uris) >= 2000;
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        foreach (array_chunk(array_keys($uris), 100) as $chunk) {
            // The layer 1 snapshot folds case for routing. Only publish the spelling stored by Craft.
            $entries = Entry::find()->siteId($id)->status(Entry::STATUS_LIVE)
                ->andWhere(['in', new Expression('LOWER([[elements_sites.uri]])'), array_map('strtolower', $chunk)])
                ->select(['elements.id', 'elements_sites.uri'])->asArray()->all();
            $lookup = [];
            foreach ($entries as $entry) {
                $lookup[strtolower($entry['uri'])][] = $entry;
            }
            foreach ($chunk as $address) {
                $matches = $lookup[strtolower((string)$address)] ?? [];
                if (count($matches) !== 1) {
                    continue;
                }
                $uri = $matches[0]['uri'];
                $path = self::path($site, $uri);
                if (!$path || VersionKey::reserved($path)) {
                    continue;
                }
                $test = self::owner($plugin, (int)$matches[0]['id'], $id);
                if (!$test || !$test->id || !$test->dateUpdated) {
                    continue;
                }
                $tid = $test->id;
                $g = Generations::read($tid);
                $labels = $test->getActiveVersionKeys();
                if (!$g || !$labels) {
                    continue;
                }
                foreach ($labels as $label) {
                    $decision = new Decision(Decision::IN_TEST, $test, $label);
                    $plain = $uri === Element::HOMEPAGE_URI ? '' : (string)$uri;
                    $key = VersionKey::forEdgeCopy($decision, $id, $plain, $g);
                    if (
                        !$key || !$blitz->cacheRequest->getIsCacheableSiteUri($key->model())
                        || !$blitz->cacheStorage->getFilePaths($key->model())
                    ) {
                        continue 2;
                    }
                }
                $row = [
                    'code' => substr(str_replace('-', '', strtolower((string)$test->uid)), 0, 12),
                    'cookie' => "_abtestcraft_{$id}_{$test->handle}", 'labels' => array_values($labels),
                    'g' => $g, 'updated' => dechex($test->dateUpdated->getTimestamp()),
                ];
                if (isset($tests[$tid]) && $tests[$tid] !== $row) {
                    throw new \RuntimeException('Owner changed during map construction.');
                }
                $size += strlen(json_encode([$path => (string)$tid], self::FLAGS));
                if (!isset($tests[$tid])) {
                    $size += strlen(json_encode([$tid => $row], self::FLAGS));
                }
                if ($size > EdgeProtocol::LIMIT || count($paths) >= 2000) {
                    $truncated = true;
                    break 2;
                }
                $paths[$path] = (string)$tid;
                $tests[$tid] = $row;
            }
        }
        return $meta + ['paths' => (object)$paths, 'tests' => (object)$tests, 'truncated' => $truncated];
    }
}
