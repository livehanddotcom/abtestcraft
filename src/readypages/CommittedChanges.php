<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\events\InvalidateElementCachesEvent;
use livehand\abtestcraft\helpers\FailOpen;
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
     * @param bool $isLost Whether telling it failed. So all caches forget everything.
     */
    private function __construct(
        private array $tags = [],
        private bool $isForOthers = false,
        private array $drafts = [],
        private bool $isLost = false,
    ) {
    }

    /** Craft told its cache that elements changed. In a transaction, that's told once more when it's committed. */
    public static function ofElements(InvalidateElementCachesEvent $event): void
    {
        try {
            $element = new ChangedElement($event);
            $draftId = $element->draftId();
            $isForOthers = match (true) {
                $draftId !== null, $element->isRevision => false,
                // (Every visitor who puts something in their cart changes an order)
                $element->isOrder => OtherCaches::mayShow(OtherCaches::ORDERS_TAG),
                default => true,
            };
            $untold = $element->alsoChanged();
            $change = new self(
                array_fill_keys([...$event->tags, ...$untold], true),
                $isForOthers,
                $draftId === null ? [] : [$draftId => true],
            );
            if (!self::isWaiting($change)) {
                $isToldHere = self::tellNow($untold) && CacheTags::wereDropped($event->tags);
                $change->tellOthers($isToldHere);
            } elseif (self::mayBeCommitted()) {
                self::tellNow($untold);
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
     * Telling what changed failed: so everything is forgotten, now and once the request is over. (Craft's cache can be
     * out of reach: Redis while it's restarted, the database while the site has other tables locked.)
     */
    public static function failed(string $what, \Throwable $e): void
    {
        if (self::isNews($what)) {
            FailOpen::log($what, $e);
        }
        SitesTurn::atTheEnd(TestedPages::class, static fn() => TestedPages::forget());
        $change = new self(isLost: true);
        if (!self::isWaiting($change)) {
            $change->tell();
        }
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
        $db = Craft::$app->getDb();
        $transaction = $db->getTransaction();
        if ($transaction !== null && $db->pdo?->inTransaction() === true) {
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

    /**
     * MySQL ends a transaction by itself when a table is emptied (`TRUNCATE`) or changed, and Yii doesn't know. Once
     * the statement just sent was one of these, whatever was changed before it is there, even if the rest fails.
     */
    public static function checkTransaction(): void
    {
        $db = Craft::$app->getDb();
        $transaction = $db->getTransaction();
        $change = $transaction === null ? null : self::$waiting[$transaction] ?? null;
        if ($change !== null && $db->pdo?->inTransaction() !== true) {
            unset(self::$waiting[$transaction]);
            SitesTurn::after(static fn() => $change->tell());
        }
    }

    private function add(self $change): void
    {
        $this->tags += $change->tags;
        $this->isForOthers = $this->isForOthers || $change->isForOthers;
        $this->drafts += $change->drafts;
        $this->isLost = $this->isLost || $change->isLost;
    }

    private function tell(): void
    {
        try {
            $isTold = $this->tags === [] || CacheTags::drop(array_map('strval', array_keys($this->tags)));
            $this->tellOthers($isTold && !$this->isLost);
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
}
