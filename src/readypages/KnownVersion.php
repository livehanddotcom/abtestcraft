<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\caching\CacheInterface;

/**
 * What's known about one of a test's versions at one address: the pages visitors were seen to get, and what those
 * were made from
 */
final class KnownVersion
{
    /** Names that sent visitors the ordinary way, for Diagnostics: how many, and how long */
    private const MAX_NAMES = 10;
    private const MAX_LENGTH = 60;

    public readonly SeenPages $seen;

    public ?Sources $sources;

    /**
     * What any of its pages was read from in the database that Craft may not say (OtherTables::in()), as cache tags.
     * They stay known when the pages go: a plugin can keep what it read in a cache, and not read it again for the next
     * one.
     *
     * @var string[]
     */
    public array $read;

    /**
     * What Diagnostics says about it: `refused` (cookies, parameters and headers), `problem` (what a page did),
     * `difference` (what's just before two pages differ), `secret` (what a page asked that only one visitor can
     * answer)
     *
     * @var array{refused?: string[], problem?: string, difference?: string, secret?: string[]}
     */
    public array $notes;

    /** @param array<string, mixed> $data What toArray() gave */
    public function __construct(array $data, string $salt)
    {
        $this->seen = new SeenPages($data['seen'] ?? [], $salt);
        $this->sources = Sources::fromArray($data['sources'] ?? null);
        $this->read = $data['read'] ?? [];
        $this->notes = $data['notes'] ?? [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'seen' => $this->seen->toArray(),
            'sources' => $this->sources?->toArray(),
            'read' => $this->read,
            'notes' => $this->notes,
        ];
    }

    /** Whether nothing its pages were made from changed since, as far as this cache was told */
    public function isCurrent(CacheInterface $cache): bool
    {
        return $this->sources !== null
            && $this->sources->hasSameFiles() !== false
            && $this->sources->isCurrent($cache->multiGet($this->sources->keys($cache)));
    }

    /** Something the pages were made from changed */
    public function forget(bool $isNewCode): void
    {
        $this->seen->forget($isNewCode);
        $this->sources = null;
        if ($isNewCode) {
            $this->notes = [];
        }
    }

    /** @return bool Whether it's news */
    public function noteRefused(string $name): bool
    {
        return $this->noteName('refused', $name);
    }

    /** @return bool Whether it's news */
    public function noteSecret(string $question): bool
    {
        return $this->noteName('secret', $question);
    }

    /** @param 'refused'|'secret' $as */
    private function noteName(string $as, string $name): bool
    {
        $name = mb_substr(mb_scrub($name, 'UTF-8'), 0, self::MAX_LENGTH);
        $names = $this->notes[$as] ?? [];
        if (in_array($name, $names, true) || count($names) >= self::MAX_NAMES) {
            return false;
        }
        $this->notes[$as] = [...$names, $name];

        return true;
    }
}
