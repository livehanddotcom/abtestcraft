<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What's known about one version of a page at one address: the pages visitors were seen to get, and which visitors
 * got each. Only decides; PageStore keeps it in Craft's cache.
 *
 * - A page is sent to others once two different people got exactly the same one, a minute or more apart (or it could
 *   show the time). Only then is it stored. One made with chance (`random()`) takes more of them, and one on which
 *   something failed ten minutes.
 * - A visitor gets it only if someone was seen to get it who'd answer everything the page asks about its visitor
 *   (Questions) as they would, all of it together. A page has nothing else to choose by. In case something was asked
 *   that wasn't noticed: every trait they have must have been seen to give it too, and every one they lack lacking.
 * - It stays within the networks it was seen in until there are three of them: what a site shows only to its office's
 *   IP address is the same page for two colleagues too.
 * - Someone who should have got a known page and was made another: that page is wrong or old, and goes. When this
 *   keeps happening the page differs by itself (a random quote, a clock), and it's left alone for an hour.
 * - Pages that differ in nothing but an ID that looks random count as different too, until visitors of the same kind
 *   were seen to get another one each time.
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

    /**
     * ... if something failed on it. That's over soon (PHP takes two minutes to see that a folder is there again), or
     * it fails at each visit: then that's what the page is like.
     */
    private const APART_WITH_ERRORS = 600;

    /** Renders in a row that gave none of the known pages, before nothing new is remembered for a while */
    private const MISSES = 8;

    /** Shared pages found wrong within an hour, before the page is left alone for an hour */
    private const WRONG_PAGES = 3;

    /** A page is made again after this long, and kept longer once it's the same then */
    private const FIRST_LIFE = 300;

    private const PAUSE = 3600;

    /** ... or only this long for images that are still to be made: Craft's queue does that in a minute or so */
    private const PAUSE_FOR_IMAGES = 300;

    private const MAX_TRAITS = 2000;
    private const HASH_BYTES = 6;

    /** Pages that ask more than this are for nobody else. (Each of a site's settings its code asks for is one too.) */
    private const MAX_QUESTIONS = 200;

    /** What one person is known by, at most */
    private const MAX_IDS = 20;

    /** Times an element's ID was another one for the same kind of visitor, before it counts as random */
    private const RANDOM_AFTER = 2;
    private const MAX_RANDOM = 200;

    public const PAUSED_VARIES = 'varies';
    public const PAUSED_DIFFERS = 'differs';
    public const PAUSED_FOR_IMAGES = 'images';

    /** @var string[] Every trait's name seen so far */
    private array $names;

    /** @var string[] What the pages here ask about their visitors */
    private array $asked;

    /** @var array<string, int> How often an ID that looks random was another one, by its place (Fingerprint) */
    private array $random;

    /**
     * @var array<int, array{
     *     id: string, hash: string, ids: array<string, string>, kind: string, by: list<string[]>, networks: string[],
     *     shared: bool, made: int, until: int, same: string, name?: string
     * }> By the place the page is stored in. `ids`: the values of IDs that may not be random; `kind`: of its first
     *    visitor; `by`: who got it so far; `networks`: where they were; `same`: the traits and answers seen to give it,
     *    and whether that was someone new (as hashes); `name`: what keepUntil() was given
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
        $this->asked = $state['asked'] ?? [Questions::UNNOTICED];
        $this->random = $state['random'] ?? [];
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
            'asked' => $this->asked,
            'random' => $this->random,
            'pages' => $this->pages,
            'misses' => $this->misses,
            'wrong' => $this->wrong,
            'pause' => $this->pause,
        ];
    }

    /**
     * @return array<int, array{
     *     id: string, hash: string, by: list<string[]>, networks: string[], shared: bool, made: int, until: int,
     *     name?: string
     * }> By place
     */
    public function pages(): array
    {
        return $this->pages;
    }

    /** @return string[] */
    public function asked(): array
    {
        return $this->asked;
    }

    /**
     * What a page asked about its visitor, before anything else is learned from it. (Someone who got a page before
     * that wasn't asked this: it takes another one who'd answer it before the page is sent to anyone again.)
     *
     * @param string[] $questions
     */
    public function ask(array $questions): void
    {
        $asked = array_values(array_unique([...$this->asked, ...$questions]));
        $this->asked = count($asked) > self::MAX_QUESTIONS ? [Questions::TOO_MANY] : $asked;
    }

    /** What the pages here ask that only this visitor can answer: a page made for them is never for others */
    public function secretAskedOf(Visitor $visitor): ?string
    {
        return $visitor->secretAskedIn($this->asked);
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
        if ($this->secretAskedOf($visitor) !== null) {
            return null;
        }
        $theirs = $this->hashes($visitor);
        foreach ($this->pages as $place => $page) {
            $isForTheirNetwork = count($page['networks']) >= self::NETWORKS
                || in_array($visitor->network, $page['networks'], true);
            if ($page['shared'] && $isForTheirNetwork && self::has($page['same'], $theirs)) {
                return $place;
            }
        }

        return null;
    }

    /**
     * Where the page is that everyone gets who's new to the site, as far as can be seen: such people got this one and
     * no other, and it's the same on phones and on computers. Null if there's none, or not yet for everyone.
     *
     * @param bool $hasParameters Whether an ad or a newsletter added something to the address they came to
     * @param Visitor|null $visitor Who asks the server: only one of them gets it, and each kind of them has to have
     *        been seen to get it
     */
    public function placeForNew(bool $hasParameters, int $now, ?Visitor $visitor = null): ?int
    {
        $new = Traits::link($hasParameters);
        if ($visitor !== null && $visitor->new !== $new) {
            return null;
        }
        // (Another page that nobody got a second time doesn't count for long)
        $pages = array_filter($this->pages, fn(array $page) => self::has($page['same'], $this->hashesOfNew($new))
            && ($page['shared'] || $page['made'] > $now - self::PAUSE));
        $place = array_key_first($pages);
        $kinds = array_map(fn(string $device) => $this->hash("mobile=$device"), [Traits::COMPUTER, Traits::PHONE]);
        if ($visitor !== null) {
            array_push($kinds, ...$this->traitHashes($visitor, static fn(string $name) => !Traits::isOfLink($name)));
        }
        $isForAll = count($pages) === 1 && $pages[$place]['shared']
            && count($pages[$place]['networks']) >= self::NETWORKS && self::has($pages[$place]['same'], $kinds);

        return $isForAll ? $place : null;
    }

    /**
     * Whether someone got the page in this place whose address had these parameters, in this order: then it uses none
     * of them
     *
     * @param string[] $parameters
     */
    public function isSameWith(int $place, array $parameters): bool
    {
        $traits = Traits::ofParameters($parameters);

        return self::has($this->pages[$place]['same'], array_map(
            fn(string $name) => $this->hash("$name=$traits[$name]"),
            array_keys($traits),
        ));
    }

    /** Whether a page is known that someone else got */
    public function isFromOthers(Fingerprint $page, Visitor $visitor): bool
    {
        foreach ($this->pages as $known) {
            if ($this->isSame($known, $page)) {
                return $known['shared'] || count(self::withPerson($known['by'], $visitor->ids)) > 1;
            }
        }

        return false;
    }

    /** Whether anything would be learned from this visitor's page, made the ordinary way */
    public function isWorthWatching(Visitor $visitor, int $now): bool
    {
        return $this->secretAskedOf($visitor) === null
            && ($this->pausedAt($now) === null || $this->placeFor($visitor) !== null);
    }

    /**
     * This visitor's page was made the ordinary way.
     *
     * @param Fingerprint $made The page, without what's this visitor's own in it
     * @param (\Closure(): bool)|null $isByChance Whether chance had a part in it, asked only when it matters
     * @param bool $hasErrors Whether something failed on it
     * @return int|null Where to store the page, when it's shared from now on or was due to be made again. How long
     *         for is said with keepUntil().
     */
    public function learn(
        Fingerprint $made,
        Visitor $visitor,
        int $now,
        ?\Closure $isByChance = null,
        bool $hasErrors = false,
    ): ?int {
        if (!$this->isWorthWatching($visitor, $now)) {
            return null;
        }
        $isFirst = $this->pages === [];
        $theirs = $this->withNames($visitor);
        $same = [...$theirs, ...$this->hashesOfNew($visitor->new)];
        $kind = $this->hash($visitor->kind . $visitor->answersTo($this->asked));
        $this->compareIds($made, $visitor, $kind, $same);
        $this->drop($theirs, $now, $made);
        if ($this->pausedAt($now) !== null && $this->pages === []) {
            return null;
        }

        foreach ($this->pages as $at => $page) {
            if (!$this->isSame($page, $made)) {
                continue;
            }
            $this->misses = 0;
            $people = $page['shared'] ? [] : self::withPerson($page['by'], $visitor->ids);
            $networks = array_values(array_unique([...$page['networks'], $visitor->network]));
            $apart = $hasErrors ? self::APART_WITH_ERRORS : self::APART;
            $isNew = count($people) >= self::VISITORS && $now - $page['made'] >= $apart
                && (count($people) >= self::VISITORS_BY_CHANCE || $isByChance === null || !$isByChance());
            $this->pages[$at]['same'] = self::add($page['same'], $same);
            $this->pages[$at]['by'] = array_slice($people, 0, self::VISITORS_BY_CHANCE);
            $this->pages[$at]['networks'] = array_slice($networks, 0, self::NETWORKS);
            if (!$isNew && (!$page['shared'] || $page['until'] > $now)) {
                return null;
            }
            $this->pages[$at]['shared'] = true;
            $this->pages[$at]['by'] = [];
            $this->pages[$at]['made'] = $now;

            return $at;
        }

        // (Another one only by an ID: that may turn out to be random)
        $isMiss = !$isFirst && !in_array($made->hash, array_column($this->pages, 'hash'), true);
        if ($isMiss && $this->miss(self::PAUSED_DIFFERS, $now)) {
            return null;
        }
        $this->pages[$this->freePlace()] = [
            'id' => bin2hex(random_bytes(6)),
            'hash' => $made->hash,
            'ids' => $this->withoutRandom($made->ids),
            'kind' => $kind,
            'by' => self::withPerson([], $visitor->ids),
            'networks' => [$visitor->network],
            'shared' => false,
            'made' => $now,
            'until' => 0,
            'same' => implode('', $same),
        ];

        return null;
    }

    /**
     * How long the page learn() just gave the place of may be kept at most. The first time it's made again sooner: if
     * it's the same then, it's kept that long.
     *
     * @param string $name What its copies at Cloudflare are named after, or why there are none (Names). It keeps the
     *        first one, although made again it can have other random IDs.
     * @return array{id: string, until: int}
     */
    public function keepUntil(int $place, int $until, int $now, string $name = ''): array
    {
        $isFirstTime = $this->pages[$place]['until'] === 0;
        $this->pages[$place]['until'] = $isFirstTime ? min($until, $now + self::FIRST_LIFE) : $until;
        $this->pages[$place]['name'] ??= $name;

        return ['id' => $this->pages[$place]['id'], 'until' => $this->pages[$place]['until']];
    }

    /**
     * This visitor's request made no page others could get: it ended in a redirect, or the page did more than show
     * something. So no page they'd have got is for them, or the likes of them.
     */
    public function refuse(string $why, Visitor $visitor, int $now): void
    {
        if ($this->secretAskedOf($visitor) === null) {
            $this->drop($this->withNames($visitor), $now);
        }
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

    /** Leave the page alone for a while. What's known stays: visitors who fit a known page still get it. */
    public function pause(string $why, int $now): void
    {
        $until = $now + ($why === self::PAUSED_FOR_IMAGES ? self::PAUSE_FOR_IMAGES : self::PAUSE);
        $this->pause = ['until' => $until, 'why' => $why];
        $this->misses = 0;
        $this->wrong = [];
    }

    /**
     * A visitor's hashes, after what's new about them is added to what's known: no one before had it, so every page
     * was seen without it
     *
     * @return string[]
     */
    private function withNames(Visitor $visitor): array
    {
        $new = array_values(array_diff(array_keys($visitor->traits), $this->names));
        if ($new !== []) {
            array_push($this->names, ...$new);
            $hashes = array_map(fn(string $name) => $this->hash($name), $new);
            foreach ($this->pages as $place => $page) {
                $this->pages[$place]['same'] = self::add($page['same'], $hashes);
            }
        }

        return $this->hashes($visitor);
    }

    /**
     * The same page, but with other IDs for its elements: were they chosen, or are they others each time? If visitors
     * of the same kind get others again and again, they're random. Not where two people got the same ones.
     *
     * @param string[] $same What's kept of the visitor
     */
    private function compareIds(Fingerprint $made, Visitor $visitor, string $kind, array $same): void
    {
        $alike = array_filter($this->pages, static fn(array $page) => $page['hash'] === $made->hash);
        $ids = $this->withoutRandom($made->ids);
        if ($alike === [] || in_array(true, array_column($alike, 'shared'), true)) {
            return;
        }
        foreach ($alike as $place => $page) {
            $others = array_diff_assoc($page['ids'] + $ids, array_intersect_assoc($page['ids'], $ids));
            if ($others === [] || $page['kind'] !== $kind || count($page['by']) > 1) {
                continue;
            }
            foreach (array_keys($others) as $id) {
                $this->random[$id] = ($this->random[$id] ?? 0) + 1;
            }
            $this->random = array_slice($this->random, -self::MAX_RANDOM, null, true);
            foreach ($this->pages as $at => $known) {
                $this->pages[$at]['ids'] = $this->withoutRandom($known['ids']);
            }
            if (!$this->isSame($this->pages[$place], $made)) {
                // (To compare the next one with. The text was seen since then.)
                $this->pages[$place] = [
                    'ids' => $this->withoutRandom($ids),
                    'by' => [],
                    'networks' => [],
                    'same' => implode('', $same),
                ] + $page;
            }
        }
        $this->mergeSame(array_keys($alike));
    }

    /**
     * Pages that turned out to be one, as only random IDs set them apart. None of them is shared yet.
     *
     * @param int[] $places
     */
    private function mergeSame(array $places): void
    {
        while (($place = array_shift($places)) !== null) {
            foreach ($places as $i => $other) {
                [$page, $same] = [$this->pages[$place], $this->pages[$other]];
                if ($page['ids'] !== $same['ids']) {
                    continue;
                }
                foreach ($same['by'] as $ids) {
                    $page['by'] = self::withPerson($page['by'], $ids);
                }
                $page['networks'] = array_values(array_unique([...$page['networks'], ...$same['networks']]));
                $page['same'] = self::add($page['same'], str_split($same['same'], self::HASH_BYTES));
                $page['made'] = min($page['made'], $same['made']);
                $this->pages[$place] = $page;
                unset($this->pages[$other], $places[$i]);
            }
        }
    }

    /** @param array{hash: string, ids: array<string, string>} $page */
    private function isSame(array $page, Fingerprint $made): bool
    {
        return $page['hash'] === $made->hash
            && $this->withoutRandom($page['ids']) === $this->withoutRandom($made->ids);
    }

    /**
     * @param array<string, string> $ids
     * @return array<string, string>
     */
    private function withoutRandom(array $ids): array
    {
        return array_filter(
            $ids,
            fn(string $id) => ($this->random[$id] ?? 0) < self::RANDOM_AFTER,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * People, with one more: whoever shares an ID with them is them
     *
     * @param list<string[]> $people
     * @param string[] $ids
     * @return list<string[]>
     */
    private static function withPerson(array $people, array $ids): array
    {
        $others = [];
        foreach ($people as $known) {
            if (array_intersect($known, $ids) === []) {
                $others[] = $known;
            } else {
                $ids = [...$ids, ...$known];
            }
        }
        // (The first is their address and browser)
        $others[] = array_slice(array_values(array_unique($ids)), 0, self::MAX_IDS);

        return $others;
    }

    /**
     * Pages a visitor should have got, who was made another
     *
     * @param string[] $theirs
     */
    private function drop(array $theirs, int $now, ?Fingerprint $made = null): void
    {
        foreach ($this->pages as $place => $page) {
            $isOther = $made === null || !$this->isSame($page, $made);
            if ($isOther && self::has($page['same'], $theirs)) {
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
            $this->asked = [Questions::UNNOTICED];
            $this->random = [];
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
     * What a visitor has and lacks, one hash each, and one for all their answers
     *
     * @return string[]
     */
    private function hashes(Visitor $visitor): array
    {
        return [...$this->traitHashes($visitor), $this->hash('=' . $visitor->answersTo($this->asked))];
    }

    /**
     * What's kept of someone who's new, besides that: it's no trait, or a page would have to be seen by them before
     * anyone else got it
     *
     * @return string[]
     */
    private function hashesOfNew(string $new): array
    {
        return $new === '' ? [] : [$this->hash("new=$new")];
    }

    /**
     * @param (\Closure(string): bool)|null $isCounted Which traits, by name: all if it isn't given
     * @return string[]
     */
    private function traitHashes(Visitor $visitor, ?\Closure $isCounted = null): array
    {
        $names = array_unique([...$this->names, ...array_keys($visitor->traits)]);
        $traits = $visitor->traits;

        return array_map(
            fn(string $name) => $this->hash(isset($traits[$name]) ? "$name=$traits[$name]" : $name),
            $isCounted === null ? $names : array_filter($names, $isCounted),
        );
    }

    private function hash(string $text): string
    {
        return substr(hash_hmac('sha256', $text, $this->salt, true), 0, self::HASH_BYTES);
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
