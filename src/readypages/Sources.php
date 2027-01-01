<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\caching\CacheInterface;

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

    /** Servers with the same files that share a cache: how many can have them from different times */
    private const MAX_TIMES = 12;

    /** 2010. An older file isn't: some tools that build servers give every file a time long ago, which says nothing. */
    private const FIRST_TIME = 1262304000;

    /**
     * @param string[] $tags
     * @param string $changes When they last changed, as one hash
     * @param string[] $files
     * @param string $contents What was in the files, as one hash
     * @param string[] $times When files with these contents were changed, as one hash for each server's
     */
    private function __construct(
        private readonly array $tags,
        public readonly string $changes,
        private readonly array $files,
        private readonly string $contents,
        private array $times,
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
            $data['times'],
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
            'times' => $this->times,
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
        $tags = self::allTags($tags, $others);
        if (count($tags) > self::MAX_TAGS) {
            return null;
        }
        $keys = CacheTags::keys($cache, $tags);
        $times = array_replace(array_fill_keys($keys, false), $cache->multiGet($keys));
        $missing = array_keys(array_filter($times, static fn($time) => !is_string($time)));
        if ($missing !== []) {
            // Not changed since the cache was emptied, whenever that was: it can be told from the next page on
            $cache->multiAdd(array_fill_keys($missing, microtime()));

            return null;
        }
        foreach ($times as $time) {
            if (CacheTags::seconds($time) >= $since) {
                return null;
            }
        }

        $files = array_values(array_unique([...($others->files ?? []), ...$files]));
        sort($files);

        return new self($tags, self::hash($times), $files, self::contentsOf($files), [self::timesOf($files)]);
    }

    /**
     * Whether that's why it can't be told: there's too much on the page
     *
     * @param string[] $tags
     */
    public static function areTooMany(array $tags, ?self $others): bool
    {
        return count(self::allTags($tags, $others)) > self::MAX_TAGS;
    }

    /**
     * @param string[] $tags
     * @return string[]
     */
    private static function allTags(array $tags, ?self $others): array
    {
        return array_values(array_unique([OtherCaches::TAG, ...($others->tags ?? []), ...$tags]));
    }

    /** @return string[] The cache entries to read for isCurrent() */
    public function keys(CacheInterface $cache): array
    {
        return CacheTags::keys($cache, $this->tags);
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
     *         With rememberTheirTimes(), their times are enough from then on.
     */
    public function hasSameFiles(): ?bool
    {
        // (On which server doesn't matter: a site can have a hundred, all started from the same copy of its files)
        if (in_array(self::timesOf($this->files), $this->times, true)) {
            return true;
        }

        return self::contentsOf($this->files) === $this->contents ? null : false;
    }

    public function rememberTheirTimes(): void
    {
        $this->times = [...array_slice($this->times, 1 - self::MAX_TIMES), self::timesOf($this->files)];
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

        return md5(implode("\n", array_map(static fn(string $file) => self::stateOf($file), $files)));
    }

    /** What tells whether a file is another than before: its time and size, or what's in it if its time says nothing */
    public static function stateOf(string $file): string
    {
        $time = @filemtime($file);

        return $time !== false && $time < self::FIRST_TIME ? self::contentOf($file) : $time . ' ' . @filesize($file);
    }

    /** @param string[] $files */
    private static function contentsOf(array $files): string
    {
        return md5(implode("\n", array_map(static fn(string $file) => self::contentOf($file), $files)));
    }

    /** Of a folder, which files are in it */
    private static function contentOf(string $file): string
    {
        return is_dir($file) ? implode('/', @scandir($file) ?: []) : (string) @md5_file($file);
    }
}
