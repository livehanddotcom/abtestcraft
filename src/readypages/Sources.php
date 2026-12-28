<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\caching\CacheInterface;
use yii\caching\TagDependency;

/**
 * What a version's pages were made from, to see that it's all still as it was:
 * - the elements on them: for each of these, and each list of them, Craft's cache keeps when it last changed (its
 *   tags, which `{% cache %}` goes by too);
 * - the site's files: templates, config files, the pages' own scripts and styles. And folders, by what files are in
 *   them: a page can use another template once there is one (`{% include [...] ignore missing %}`).
 */
final class Sources
{
    /** With more, looking whether they changed takes longer than it saves */
    private const MAX_TAGS = 3000;

    /** Servers that share a cache, and their containers since the last change */
    private const MAX_HOSTS = 12;

    /**
     * @param string[] $tags
     * @param string $changes When they last changed, as one hash
     * @param string[] $files
     * @param string $contents What was in the files, as one hash
     * @param array<string, string> $hosts On each server with these contents, the files' times as one hash
     */
    private function __construct(
        private readonly array $tags,
        public readonly string $changes,
        private readonly array $files,
        private readonly string $contents,
        private array $hosts,
    ) {
    }

    /** @param array<string, mixed>|null $data What toArray() gave */
    public static function fromArray(?array $data): ?self
    {
        return $data === null ? null : new self(
            explode("\n", $data['tags']),
            $data['changes'],
            $data['files'] === '' ? [] : explode("\n", $data['files']),
            $data['contents'],
            $data['hosts'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tags' => implode("\n", $this->tags),
            'changes' => $this->changes,
            'files' => implode("\n", $this->files),
            'contents' => $this->contents,
            'hosts' => $this->hosts,
        ];
    }

    /**
     * What a page just made was made from, with what others of the same version were. Null when it can't be told, or
     * something changed while it was being made: it could show what was there before (an edit saved meanwhile).
     *
     * @param string[] $tags
     * @param string[] $files
     * @param float $since When making it began, less what servers' clocks may differ by
     */
    public static function of(CacheInterface $cache, array $tags, array $files, float $since, ?self $others): ?self
    {
        $tags = array_values(array_unique([...($others->tags ?? []), ...$tags]));
        if ($tags === [] || count($tags) > self::MAX_TAGS) {
            return null;
        }
        $keys = self::keysOf($cache, $tags);
        $times = array_replace(array_fill_keys($keys, false), $cache->multiGet($keys));
        $missing = array_keys(array_filter($times, static fn($time) => !is_string($time)));
        if ($missing !== []) {
            // Not changed since the cache was emptied, whenever that was: it can be told from the next page on
            $cache->multiAdd(array_fill_keys($missing, microtime()));

            return null;
        }
        foreach ($times as $time) {
            // (As microtime() has it: "0.12345600 1767000000")
            if (array_sum(array_map('floatval', explode(' ', $time))) >= $since) {
                return null;
            }
        }

        $files = array_values(array_unique([...($others->files ?? []), ...$files]));
        sort($files);
        $hosts = [self::host() => self::timesOf($files)];

        return new self($tags, self::hash($times), $files, self::contentsOf($files), $hosts);
    }

    /** @return string[] The cache entries to read for isCurrent() */
    public function keys(CacheInterface $cache): array
    {
        return self::keysOf($cache, $this->tags);
    }

    /**
     * Whether nothing on the page changed
     *
     * @param array<string, mixed> $times What the cache has for keys()
     */
    public function isCurrent(array $times): bool
    {
        return $this->changes === self::hash($times);
    }

    /**
     * Whether the site's files are the same as when the page was made, on this server
     *
     * @return bool|null Null: they are, but it had to read them all to tell (another server, or files copied again).
     *         With rememberThisHost(), their times are enough from then on.
     */
    public function hasSameFiles(): ?bool
    {
        if (($this->hosts[self::host()] ?? null) === self::timesOf($this->files)) {
            return true;
        }

        return self::contentsOf($this->files) === $this->contents ? null : false;
    }

    public function rememberThisHost(): void
    {
        unset($this->hosts[self::host()]);
        $this->hosts = array_slice($this->hosts, 1 - self::MAX_HOSTS, null, true);
        $this->hosts[self::host()] = self::timesOf($this->files);
    }

    /**
     * The entries Yii's TagDependency keeps for tags
     *
     * @param string[] $tags
     * @return string[]
     */
    private static function keysOf(CacheInterface $cache, array $tags): array
    {
        return array_map(static fn(string $tag) => $cache->buildKey([TagDependency::class, $tag]), $tags);
    }

    /** @param array<string, mixed> $times */
    private static function hash(array $times): string
    {
        return md5(implode("\n", array_map(static fn($time) => is_string($time) ? $time : '', $times)));
    }

    /** @param string[] $files */
    private static function timesOf(array $files): string
    {
        clearstatcache();

        return md5(implode("\n", array_map(static fn($file) => @filemtime($file) . ' ' . @filesize($file), $files)));
    }

    /** @param string[] $files */
    private static function contentsOf(array $files): string
    {
        return md5(implode("\n", array_map(static fn($file) => is_dir($file)
            ? implode('/', @scandir($file) ?: [])
            : (string) @md5_file($file), $files)));
    }

    private static function host(): string
    {
        return (string) gethostname();
    }
}
