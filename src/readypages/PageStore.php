<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use yii\caching\CacheInterface;
use yii\mutex\Mutex;

/**
 * The ready pages of one address, in Craft's cache: one entry with what's known about each of the test's versions
 * there, and one for each page.
 *
 * What a cache does to an entry (drops it early, refuses it for its size, cuts it off) can only make a visitor get
 * the page the ordinary way.
 */
final class PageStore
{
    /** What's known is kept this long after it was last added to; without a page to send, shorter */
    private const KNOWN_LIFE = 7 * 86400;
    private const FIRST_LIFE = 3600;

    /** Once a page is due to be made again, one visitor has this long to have it made; others get the old one */
    private const MAKING_IT_AGAIN = 10;
    private const GRACE = 60;

    /** Pages longer than this are stored compressed */
    private const COMPRESS_FROM = 32768;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $known = null;

    /** Says that it's this visitor's turn to have a page made again (its key in the cache) */
    private ?string $turn = null;

    /** @param \Closure(mixed): bool $hasMissedChange OtherCaches::hasMissedOne() */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly Mutex $mutex,
        private readonly string $key,
        private readonly string $salt,
        private readonly \Closure $hasMissedChange,
    ) {
    }

    /** @return array<string, KnownVersion> What's known, by the version's label */
    public function versions(): array
    {
        $this->known ??= $this->read();

        return array_map(fn(array $data) => new KnownVersion($data, $this->salt), $this->known);
    }

    /**
     * The page this visitor gets, if one is known to be theirs and nothing on it changed
     *
     * @return array<string, mixed>|null As keep() was given it, and `until` when it's right
     */
    public function pageFor(string $label, Visitor $visitor, int $now): ?array
    {
        $place = ($this->versions()[$label] ?? null)?->seen->placeFor($visitor);

        return $place === null ? null : $this->pageAt($label, $place, $now);
    }

    /**
     * The page in this place, if nothing on it changed
     *
     * @return array<string, mixed>|null See pageFor()
     */
    public function pageAt(string $label, int $place, int $now): ?array
    {
        $version = $this->versions()[$label] ?? null;
        if ($version === null || $version->sources === null) {
            return null;
        }
        ['id' => $id, 'until' => $until] = $version->seen->pages()[$place];
        $key = $this->pageKey($label, $place);
        if ($until <= $now && ($until + self::GRACE <= $now || $this->takeTurn("$key.again.$until"))) {
            return null;
        }

        $tags = $version->sources->keys($this->cache);
        $found = $this->multiGet([$key, OtherCaches::LAST_CHANGE, ...$tags]);
        $page = $found[$key] ?? null;
        $lastChange = $found[OtherCaches::LAST_CHANGE] ?? null;
        unset($found[$key], $found[OtherCaches::LAST_CHANGE]);
        $hasSameFiles = $version->sources->hasSameFiles();
        // (The database is asked last)
        $isCurrent = $hasSameFiles !== false
            && $version->sources->isCurrent($found)
            && !($this->hasMissedChange)($lastChange);
        if (!$isCurrent) {
            $seen = $version->sources->changes;
            $this->change($label, static function (KnownVersion $known) use ($seen, $hasSameFiles): bool {
                // (Unless another visitor's page already began it anew)
                if ($known->sources?->changes !== $seen) {
                    return false;
                }
                $known->forget(isNewCode: $hasSameFiles === false);

                return true;
            });

            return null;
        }
        if ($hasSameFiles === null) {
            $this->change($label, static function (KnownVersion $known): bool {
                $known->sources?->rememberTheirTimes();

                return true;
            });
        }
        if (!is_array($page) || $page['id'] !== $id) {
            $this->change($label, static function (KnownVersion $known) use ($id): bool {
                $known->seen->lost($id);

                return true;
            });

            return null;
        }
        $page['html'] = $page['isCompressed'] ? (string) gzuncompress($page['html']) : $page['html'];

        return ['until' => $until] + $page;
    }

    /**
     * Whether this visitor would get a page at once whichever of these versions they were given. If not, none is sent
     * to them: how long a page takes changes what people do on it, so no version may be the faster one. (One that few
     * visitors get is ready less often, and one that shows a random quote never is.)
     *
     * @param string[] $labels
     */
    public function isReadyInEach(array $labels, Visitor $visitor, int $now): bool
    {
        $versions = $this->versions();
        foreach ($labels as $label) {
            $place = ($versions[$label] ?? null)?->seen->placeFor($visitor);
            if ($place === null || $versions[$label]->seen->pages()[$place]['until'] + self::GRACE <= $now) {
                return false;
            }
        }

        return $labels !== [];
    }

    /**
     * Whether it can come to that. If not, there's no use in watching any of them.
     *
     * @param string[] $labels
     */
    public function isWorthWatchingInEach(array $labels, Visitor $visitor, int $now): bool
    {
        $versions = array_intersect_key($this->versions(), array_flip($labels));

        return array_filter($versions, fn($known) => !$known->seen->isWorthWatching($visitor, $now)) === [];
    }

    /**
     * Change what's known about a version, starting from what the cache has now. Not when another request is doing
     * that at this moment: the next visitor's page teaches as much.
     *
     * @param \Closure(KnownVersion): bool $change Whether there's anything to keep
     */
    public function change(string $label, \Closure $change): void
    {
        if (!$this->mutex->acquire($this->key, 0)) {
            return;
        }
        try {
            $this->known = $this->read();
            $version = new KnownVersion($this->known[$label] ?? [], $this->salt);
            if ($change($version)) {
                $this->known[$label] = $version->toArray();
                $shared = array_filter($this->versions(), static fn(KnownVersion $known) => $known->seen->hasShared());
                $this->set($this->key, $this->known, $shared === [] ? self::FIRST_LIFE : self::KNOWN_LIFE);
            }
        } finally {
            $this->mutex->release($this->key);
        }
    }

    /**
     * Store a page in its version's place
     *
     * @param array<string, mixed> $page With its `html`
     * @param array{id: string, until: int} $seen What SeenPages says about it
     * @return bool Whether the cache took it, as it is: some refuse a long entry, some cut it off
     */
    public function keep(string $label, int $place, array $page, array $seen, int $now): bool
    {
        $isCompressed = strlen($page['html']) > self::COMPRESS_FROM;
        $page = ['id' => $seen['id'], 'isCompressed' => $isCompressed] + $page;
        if ($isCompressed) {
            $page['html'] = (string) gzcompress($page['html'], 1);
        }
        $key = $this->pageKey($label, $place);
        $life = max(1, $seen['until'] - $now) + 2 * self::GRACE;

        return $this->set($key, $page, $life) && ($this->multiGet([$key])[$key] ?? null) === $page;
    }

    /**
     * Whether this visitor has a page made again that's due
     *
     * @param string $turn For this one time: the page they get can be due a second later, and then it's another's turn
     */
    private function takeTurn(string $turn): bool
    {
        // (get(): see RoutingService::noteTemplateUse())
        if ($this->cache->get($turn) !== false || !$this->cache->add($turn, 1, self::MAKING_IT_AGAIN)) {
            return false;
        }
        $this->turn = $turn;

        return true;
    }

    /** They have it. If nothing came of that for others, it's still due, and the next visitor has it made. */
    public function endTurn(): void
    {
        if ($this->turn !== null) {
            $this->cache->delete($this->turn);
            $this->turn = null;
        }
    }

    /** @return array{who: string, page: string}|null What keepLastPage() was given last, for an hour */
    public function lastPage(string $label): ?array
    {
        $key = "$this->key.$label.last";
        $last = $this->multiGet([$key])[$key] ?? null;

        return is_array($last) ? ['who' => $last['who'], 'page' => (string) gzuncompress($last['page'])] : null;
    }

    /** @param array{who: string, page: string} $last A visitor's traits as a hash, and what they got */
    public function keepLastPage(string $label, array $last): void
    {
        $last['page'] = (string) gzcompress($last['page'], 1);
        $this->set("$this->key.$label.last", $last, self::FIRST_LIFE);
    }

    /** @return array<string, array<string, mixed>> */
    private function read(): array
    {
        $known = $this->multiGet([$this->key])[$this->key] ?? null;

        return is_array($known) ? $known : [];
    }

    private function set(string $key, mixed $value, int $life): bool
    {
        $isSet = $this->cache->set($key, $value, $life);
        // Craft's file cache goes by the files' times, and PHP remembers the one an entry had before: one that had run
        // out would still count as that, for as long as this request lasts (Yii 2.0.52 does this itself)
        clearstatcache();

        return $isSet;
    }

    /**
     * @param string[] $keys
     * @return array<string, mixed>
     */
    private function multiGet(array $keys): array
    {
        try {
            return $this->cache->multiGet($keys);
        } catch (\ErrorException) {
            // An entry the cache cut off can't be read
            return [];
        }
    }

    private function pageKey(string $label, int $place): string
    {
        return "$this->key.$label.$place";
    }
}
