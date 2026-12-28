<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What's known about one version of a page at one address: the pages visitors were seen to get, and which visitors'
 * traits gave each. Only decides; PageStore keeps it in Craft's cache.
 *
 * - A page is sent to others once two different visitors got exactly the same one, a minute or more apart (or it could
 *   show the time). Only then is it stored. One made with chance (`random()`) takes more of them.
 * - A visitor gets it only if every trait they have was seen to give it, and every trait they lack was seen lacking.
 *   A site that shows phones another page so gets two pages, on its own.
 * - It stays within the networks it was seen in until there are three of them: what a site shows only to its office's
 *   IP address is the same page for two colleagues too.
 * - Someone who should have got a known page and was made another: that page is wrong or old, and goes. When this
 *   keeps happening the page differs by itself (a random quote, a clock), and it's left alone for an hour.
 */
final class SeenPages
{
    public const MAX_PAGES = 6;

    /** Visitors who have to get the same page in a row, and with chance involved */
    public const VISITORS = 2;
    public const VISITORS_BY_CHANCE = 6;

    /** Networks a page has to be seen in before it's for everyone */
    public const NETWORKS = 3;

    /** ... and how far apart the first and the last of them, in seconds */
    private const APART = 60;

    /** Renders in a row that gave none of the known pages, before nothing new is remembered for a while */
    private const MISSES = 8;

    /** Shared pages found wrong within an hour, before the page is left alone for an hour */
    private const WRONG_PAGES = 3;

    /** A page is made again after this long, and kept longer once it's the same then */
    private const FIRST_LIFE = 300;

    private const PAUSE = 3600;
    private const MAX_TRAITS = 2000;
    private const HASH_BYTES = 6;

    public const PAUSED_VARIES = 'varies';
    public const PAUSED_DIFFERS = 'differs';

    /** @var string[] Every trait's name seen so far */
    private array $names;

    /**
     * @var array<int, array{
     *     id: string, hash: string, by: string[], networks: string[], shared: bool, made: int, until: int, same: string
     * }> By the place the page is stored in. `by`: who got it so far; `networks`: where they were; `same`: the traits
     *    seen to give it (as hashes)
     */
    private array $pages;

    private int $misses;

    /** @var int[] When a shared page was found wrong */
    private array $wrong;

    /** @var array{until: int, why: string}|null */
    private ?array $pause;

    /** @param array<string, mixed> $state What toArray() gave */
    public function __construct(array $state, private readonly string $salt)
    {
        $this->names = $state['names'] ?? [];
        $this->pages = $state['pages'] ?? [];
        $this->misses = $state['misses'] ?? 0;
        $this->wrong = $state['wrong'] ?? [];
        $this->pause = $state['pause'] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'names' => $this->names,
            'pages' => $this->pages,
            'misses' => $this->misses,
            'wrong' => $this->wrong,
            'pause' => $this->pause,
        ];
    }

    /**
     * @return array<int, array{
     *     id: string, hash: string, by: string[], networks: string[], shared: bool, made: int, until: int
     * }> By place
     */
    public function pages(): array
    {
        return $this->pages;
    }

    /** Whether there's any page to send to others */
    public function hasShared(): bool
    {
        return in_array(true, array_column($this->pages, 'shared'), true);
    }

    /** How many visitors in a row got a page that isn't known, or none others could get */
    public function missed(): int
    {
        return $this->misses;
    }

    /** @return array{until: int, why: string}|null */
    public function pausedAt(int $now): ?array
    {
        return $this->pause !== null && $this->pause['until'] > $now ? $this->pause : null;
    }

    /** Where the page is that this visitor gets, if one is known to be theirs */
    public function placeFor(Visitor $visitor): ?int
    {
        $theirs = $this->hashes($visitor->traits, [...$this->names, ...array_keys($visitor->traits)]);
        foreach ($this->pages as $place => $page) {
            $isForTheirNetwork = count($page['networks']) >= self::NETWORKS
                || in_array($visitor->network, $page['networks'], true);
            if ($page['shared'] && $isForTheirNetwork && self::has($page['same'], $theirs)) {
                return $place;
            }
        }

        return null;
    }

    /** Whether a page is known that someone else got */
    public function isFromOthers(string $hash, Visitor $visitor): bool
    {
        foreach ($this->pages as $page) {
            if ($page['hash'] === $hash) {
                return $page['shared'] || array_diff($page['by'], [$visitor->id]) !== [];
            }
        }

        return false;
    }

    /** Whether anything would be learned from this visitor's page, made the ordinary way */
    public function isWorthWatching(Visitor $visitor, int $now): bool
    {
        return $this->pausedAt($now) === null || $this->placeFor($visitor) !== null;
    }

    /**
     * This visitor's page was made the ordinary way.
     *
     * @param string $hash The page, without what's this visitor's own in it
     * @param (\Closure(): bool)|null $isByChance Whether chance had a part in it, asked only when it matters
     * @return int|null Where to store the page, when it's shared from now on or was due to be made again. How long
     *         for is said with keepUntil().
     */
    public function learn(string $hash, Visitor $visitor, int $now, ?\Closure $isByChance = null): ?int
    {
        if (!$this->isWorthWatching($visitor, $now)) {
            return null;
        }
        $isFirst = $this->pages === [];
        $theirs = $this->withNames($visitor->traits);
        $this->drop($theirs, $now, $hash);
        if ($this->pausedAt($now) !== null && $this->pages === []) {
            return null;
        }

        foreach ($this->pages as $at => $page) {
            if ($page['hash'] !== $hash) {
                continue;
            }
            $this->misses = 0;
            $visitors = $page['shared'] ? [] : array_values(array_unique([...$page['by'], $visitor->id]));
            $networks = array_values(array_unique([...$page['networks'], $visitor->network]));
            $isNew = count($visitors) >= self::VISITORS && $now - $page['made'] >= self::APART
                && (count($visitors) >= self::VISITORS_BY_CHANCE || $isByChance === null || !$isByChance());
            $this->pages[$at]['same'] = self::add($page['same'], $theirs);
            $this->pages[$at]['by'] = array_slice($visitors, 0, self::VISITORS_BY_CHANCE);
            $this->pages[$at]['networks'] = array_slice($networks, 0, self::NETWORKS);
            if (!$isNew && (!$page['shared'] || $page['until'] > $now)) {
                return null;
            }
            $this->pages[$at]['shared'] = true;
            $this->pages[$at]['by'] = [];
            $this->pages[$at]['made'] = $now;

            return $at;
        }

        if (!$isFirst && $this->miss(self::PAUSED_DIFFERS, $now)) {
            return null;
        }
        $this->pages[$this->freePlace()] = [
            'id' => bin2hex(random_bytes(6)),
            'hash' => $hash,
            'by' => [$visitor->id],
            'networks' => [$visitor->network],
            'shared' => false,
            'made' => $now,
            'until' => 0,
            'same' => implode('', $theirs),
        ];

        return null;
    }

    /**
     * How long the page learn() just gave the place of may be kept at most. The first time it's made again sooner: if
     * it's the same then, it's kept that long.
     *
     * @return array{id: string, until: int}
     */
    public function keepUntil(int $place, int $until, int $now): array
    {
        $isFirstTime = $this->pages[$place]['until'] === 0;
        $this->pages[$place]['until'] = $isFirstTime ? min($until, $now + self::FIRST_LIFE) : $until;

        return ['id' => $this->pages[$place]['id'], 'until' => $this->pages[$place]['until']];
    }

    /**
     * This visitor's request made no page others could get: it ended in a redirect, or the page did more than show
     * something. So no page they'd have got is for them, or the likes of them.
     */
    public function refuse(string $why, Visitor $visitor, int $now): void
    {
        $this->drop($this->withNames($visitor->traits), $now);
        $this->miss($why, $now);
    }

    /** Whether it's left alone from now on */
    public function miss(string $why, int $now): bool
    {
        if (++$this->misses < self::MISSES) {
            return false;
        }
        $this->pause($why, $now);

        return true;
    }

    /** Leave the page alone for an hour. What's known stays: visitors who fit a known page still get it. */
    public function pause(string $why, int $now): void
    {
        $this->pause = ['until' => $now + self::PAUSE, 'why' => $why];
        $this->misses = 0;
        $this->wrong = [];
    }

    /**
     * A visitor's traits as hashes, after what's new about them is added to what's known: no one before had it, so
     * every page was seen without it
     *
     * @param array<string, string> $traits
     * @return string[]
     */
    private function withNames(array $traits): array
    {
        $new = array_values(array_diff(array_keys($traits), $this->names));
        if ($new !== []) {
            array_push($this->names, ...$new);
            foreach ($this->pages as $place => $page) {
                $this->pages[$place]['same'] = self::add($page['same'], $this->hashes([], $new));
            }
        }

        return $this->hashes($traits, $this->names);
    }

    /**
     * Pages a visitor should have got, who was made another
     *
     * @param string[] $theirs
     */
    private function drop(array $theirs, int $now, ?string $hash = null): void
    {
        foreach ($this->pages as $place => $page) {
            if ($page['hash'] !== $hash && self::has($page['same'], $theirs)) {
                if ($page['shared'] && $page['until'] > $now) {
                    $this->wrong[] = $now;
                }
                unset($this->pages[$place]);
            }
        }
        $this->wrong = array_values(array_filter($this->wrong, static fn(int $at) => $at > $now - self::PAUSE));
        if (count($this->wrong) >= self::WRONG_PAGES) {
            $this->pause(self::PAUSED_VARIES, $now);
            $this->pages = [];
        }
    }

    /** A page is known but wasn't in the cache any more: the next one like it is stored again */
    public function lost(string $id): void
    {
        foreach ($this->pages as $place => $page) {
            if ($page['id'] === $id) {
                $this->pages[$place]['until'] = 0;
            }
        }
    }

    /**
     * Something on the page changed: what was seen says nothing about it any more
     *
     * @param bool $isNewCode Its templates did: what made it different each time may be gone too
     */
    public function forget(bool $isNewCode = false): void
    {
        $this->names = $this->pages = $this->wrong = [];
        if ($isNewCode) {
            $this->misses = 0;
            $this->pause = null;
        }
    }

    /** A place for another page: a free one, or the one of the page that says least */
    private function freePlace(): int
    {
        for ($place = 0; $place < self::MAX_PAGES; $place++) {
            if (!isset($this->pages[$place])) {
                return $place;
            }
        }
        $worth = array_map(
            static fn(array $page) => [$page['shared'], strlen($page['same']), $page['made']],
            $this->pages,
        );
        asort($worth);
        $place = (int) array_key_first($worth);
        unset($this->pages[$place]);

        return $place;
    }

    /**
     * What a visitor has and lacks, one hash each
     *
     * @param array<string, string> $traits
     * @param string[] $names
     * @return string[]
     */
    private function hashes(array $traits, array $names): array
    {
        $hashes = [];
        foreach ($names as $name) {
            $trait = isset($traits[$name]) ? "$name=$traits[$name]" : $name;
            $hashes[$name] = substr(hash_hmac('sha256', $trait, $this->salt, true), 0, self::HASH_BYTES);
        }

        return $hashes;
    }

    /** @param string[] $hashes */
    private static function has(string $same, array $hashes): bool
    {
        return array_diff($hashes, str_split($same, self::HASH_BYTES)) === [];
    }

    /**
     * With more hashes; the oldest go when there are too many (their visitors get the page the ordinary way once more)
     *
     * @param string[] $hashes
     */
    private static function add(string $same, array $hashes): string
    {
        $same .= implode('', array_diff($hashes, str_split($same, self::HASH_BYTES)));

        return substr($same, -self::MAX_TRAITS * self::HASH_BYTES);
    }
}
