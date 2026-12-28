<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What's known about one of a test's versions at one address: the pages visitors were seen to get, and what those
 * were made from
 */
final class KnownVersion
{
    /** Names that sent visitors the ordinary way, for Diagnostics */
    private const MAX_NAMES = 10;

    public readonly SeenPages $seen;

    public ?Sources $sources;

    /**
     * The database tables any of its pages was read from, besides Craft's own (OtherTables). They stay known when
     * the pages go: a plugin can keep what it read in a cache, and not read it again for the next one.
     *
     * @var string[]
     */
    public array $tables;

    /**
     * What Diagnostics says about it: `refused` (cookies, parameters and headers), `problem` (what a page did),
     * `difference` (where two pages differ)
     *
     * @var array{refused?: string[], problem?: string, difference?: array{string, string}}
     */
    public array $notes;

    /** @param array<string, mixed> $data What toArray() gave */
    public function __construct(array $data, string $salt)
    {
        $this->seen = new SeenPages($data['seen'] ?? [], $salt);
        $this->sources = Sources::fromArray($data['sources'] ?? null);
        $this->tables = $data['tables'] ?? [];
        $this->notes = $data['notes'] ?? [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'seen' => $this->seen->toArray(),
            'sources' => $this->sources?->toArray(),
            'tables' => $this->tables,
            'notes' => $this->notes,
        ];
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
        $names = $this->notes['refused'] ?? [];
        if (in_array($name, $names, true) || count($names) >= self::MAX_NAMES) {
            return false;
        }
        $this->notes['refused'] = [...$names, $name];

        return true;
    }
}
