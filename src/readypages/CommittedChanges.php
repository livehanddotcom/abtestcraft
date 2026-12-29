<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\events\InvalidateElementCachesEvent;
use craft\helpers\ElementHelper;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\helpers\TestedPages;
use yii\caching\DbCache;
use yii\db\Transaction;

/**
 * What changed is told to Craft's cache, and if need be to those of other servers (OtherCaches), once it's there for
 * visitors. What's changed in a database transaction is there when that's committed: a page made before shows what was
 * there until then, and nothing would tell it from a new one.
 */
final class CommittedChanges
{
    /**
     * How long a change needn't be told again, in seconds: an import can write thousands of rows. (No page begun this
     * soon after a change is kept: RenderWatch::$clocksDiffer.)
     */
    public static float $toldFor = 1;

    /** @var array<string, float> When each change was last told */
    private static array $told = [];

    /** @var \WeakMap<Transaction, self>|null What changed in each */
    private static ?\WeakMap $waiting = null;

    /** What changed in one that the site began by itself (SitesTurn) */
    private static ?self $uncommitted = null;

    /**
     * @param array<string, true> $tags The cache tags of what changed
     * @param bool $isForOthers Whether other caches should know
     * @param array<int, true> $drafts ... if one of these is a variant
     */
    private function __construct(
        private array $tags = [],
        private bool $isForOthers = false,
        private array $drafts = [],
    ) {
    }

    /** Craft told its cache that elements changed. In a transaction, that's told once more when it's committed. */
    public static function ofElements(InvalidateElementCachesEvent $event): void
    {
        try {
            $isOf = static fn(string $kind): bool => preg_grep("/::$kind$/", $event->tags) !== [];
            $draftId = $isOf('drafts') ? self::draftOf($event) : null;
            $isForOthers = match (true) {
                $draftId !== null, $isOf('revisions') => false,
                // (Every visitor who puts something in their cart changes an order)
                in_array(ShoppingCart::TAG, $event->tags, true) => OtherCaches::mayShow(OtherCaches::ORDERS_TAG),
                default => true,
            };
            $drafts = $draftId === null ? [] : [$draftId => true];
            $change = new self(array_fill_keys($event->tags, true), $isForOthers, $drafts);
            if (!self::isWaiting($change)) {
                $change->tellOthers(CacheTags::wereDropped($event->tags));
            }
        } catch (\Throwable $e) {
            self::failed('Telling that something changed', $e);
        }
    }

    /**
     * Something changed that Craft doesn't tell of
     *
     * @param string $tag Its cache tag
     */
    public static function of(string $tag, bool $isForOthers): void
    {
        $change = new self([$tag => true], $isForOthers);
        if (!self::isWaiting($change)) {
            if (self::isNews($tag)) {
                $change->tell();
            }
        } elseif (self::mayBeCommitted()) {
            self::tellNow([$tag]);
        }
    }

    /**
     * Whether what waits for the site's own transaction is told now as well: with PDO's own methods, the site can have
     * begun the next one before this is found out
     */
    private static function mayBeCommitted(): bool
    {
        return self::$uncommitted !== null && !Craft::$app->getCache() instanceof DbCache;
    }

    /**
     * @param string[] $tags
     * @return bool Whether this process's cache was told
     */
    private static function tellNow(array $tags): bool
    {
        $news = array_filter($tags, static fn(string $tag): bool => self::isNews($tag));

        return $news === [] || CacheTags::drop(array_values($news));
    }

    /**
     * Telling what changed failed: so everything is forgotten once the request is over. (Craft's cache can be in the
     * database, and out of reach while the site has other tables locked.)
     */
    public static function failed(string $what, \Throwable $e): void
    {
        if (self::isNews($what)) {
            FailOpen::log($what, $e);
        }
        SitesTurn::atTheEnd(TestedPages::class, static fn() => TestedPages::forget());
    }

    /** Whether a change wasn't told a moment ago. It counts as told from now on. */
    public static function isNews(string $what): bool
    {
        $now = hrtime(true) / 1e9;
        if ($now - (self::$told[$what] ?? -INF) < self::$toldFor) {
            return false;
        }
        self::$told[$what] = $now;

        return true;
    }

    /** Whether it's told later, when the transaction it was changed in is committed */
    private static function isWaiting(self $change): bool
    {
        $what = 'Dropping pages made before a change was there';
        $transaction = Craft::$app->getDb()->getTransaction();
        if ($transaction !== null) {
            self::$waiting ??= new \WeakMap();
            $waiting = self::$waiting[$transaction] ?? null;
            if ($waiting === null) {
                self::$waiting[$transaction] = $change;
                FailOpen::afterCommit($what, static fn() => $change->tell());
            }
        } elseif (SitesTurn::isInTransaction()) {
            $waiting = self::$uncommitted;
            if ($waiting === null) {
                self::$uncommitted = $change;
                SitesTurn::afterCommit(static function () use ($what): void {
                    [$change, self::$uncommitted] = [self::$uncommitted, null];
                    FailOpen::run($what, static fn() => $change?->tell());
                });
            }
        } else {
            return false;
        }
        $waiting?->add($change);

        return true;
    }

    private function add(self $change): void
    {
        $this->tags += $change->tags;
        $this->isForOthers = $this->isForOthers || $change->isForOthers;
        $this->drafts += $change->drafts;
    }

    private function tell(): void
    {
        try {
            $this->tellOthers(CacheTags::drop(array_map('strval', array_keys($this->tags))));
        } catch (\Throwable $e) {
            self::failed('Dropping pages made from something that changed', $e);
        }
    }

    /** @param bool $isToldHere Whether this process's cache was told */
    private function tellOthers(bool $isToldHere): void
    {
        if ($this->isForOthers || !$isToldHere) {
            OtherCaches::tell($isToldHere);
        } elseif ($this->drafts !== []) {
            OtherCaches::tellOfDrafts(array_keys($this->drafts));
        }
    }

    /** The draft a changed element is, or is in. Null when it can't be told (before Craft 5.2). */
    private static function draftOf(InvalidateElementCachesEvent $event): ?int
    {
        $element = $event->element ?? null;
        try {
            return $element === null ? null : ElementHelper::rootElement($element)->draftId;
        } catch (\Throwable) {
            return null;
        }
    }
}
