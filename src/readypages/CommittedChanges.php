<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\events\InvalidateElementCachesEvent;
use craft\helpers\ElementHelper;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\ShoppingCart;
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
            FailOpen::log('Telling that something changed', $e);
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
        if (!self::isWaiting($change) && self::isNews($tag)) {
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
        $transaction = Craft::$app->getDb()->getTransaction();
        if ($transaction === null) {
            return false;
        }
        self::$waiting ??= new \WeakMap();
        $waiting = self::$waiting[$transaction] ?? null;
        if ($waiting === null) {
            self::$waiting[$transaction] = $change;
            FailOpen::afterCommit('Dropping pages made before a change was there', fn() => $change->tell());

            return true;
        }
        $waiting->tags += $change->tags;
        $waiting->isForOthers = $waiting->isForOthers || $change->isForOthers;
        $waiting->drafts += $change->drafts;

        return true;
    }

    private function tell(): void
    {
        $this->tellOthers(CacheTags::drop(array_map('strval', array_keys($this->tags))));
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
