<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\elements\GlobalSet;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\EarlyEnd;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\helpers\ShoppingCart;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\readypages\own\ScriptNonce;

/**
 * What a page that was watched while it was made (RenderWatch) teaches, once it has been sent: which visitors get
 * which page (SeenPages), and the page itself for the next ones (PageStore).
 */
final class PageLearner
{
    /** Renders in a row that gave no known page before we look what's different about them, for Diagnostics */
    private const COMPARE_AFTER = 3;

    private readonly int $now;

    public function __construct(
        private readonly PageRequest $view,
        private readonly PageStore $store,
        private readonly RenderWatch $watch,
    ) {
        $this->now = time();
    }

    /**
     * No tested page was shown: this visitor was sent elsewhere, or another page has the address. So none of the
     * pages known here is for the likes of them.
     */
    public function refuseAll(): void
    {
        foreach ($this->store->versions() as $label => $known) {
            if ($known->seen->placeFor($this->view->visitor) !== null) {
                $this->refuse($label, 'noPage');
            }
        }
    }

    /** @param string $label The version the page is of */
    public function learn(string $label, Test $test): void
    {
        $problem = $this->watch->problem();
        // The visitor has their page: they needn't wait for the rest
        EarlyEnd::now();
        if ($problem !== null) {
            $this->refuse($label, $problem);

            return;
        }
        if ($this->watch->isUnfinished()) {
            $this->store->change($label, function (KnownVersion $known): bool {
                $known->seen->miss('images', $this->now);

                return true;
            });

            return;
        }

        $headers = $this->watch->after?->ofPage($this->view->before) ?? [];
        $page = $this->withoutOwnValues();
        $files = UsedFiles::of((string) $this->watch->html);
        if ($files === null) {
            return;
        }
        $lines = array_map(static fn(array $lines) => array_map(ScriptNonce::withoutNonces(...), $lines), $headers);
        $same = $page['same'] . "\0" . serialize($lines);
        $isKnown = ($this->store->versions()[$label] ?? null)
            ?->seen->isFromOthers(Fingerprint::of($same), $this->view->visitor) ?? false;
        $problem = match (true) {
            $this->isByChance($files) => 'chance',
            // (Something others got too is on the page by coincidence)
            !$isKnown && $this->isPersonal($page['html'], serialize($headers)) => 'personal',
            $this->isMadeForIp($files) => 'ip',
            !$this->view->isHarmless('call') && UsedFiles::mentionCall($files) => 'call',
            default => null,
        };
        if ($problem !== null) {
            $this->refuse($label, $problem);

            return;
        }
        $hasOrders = in_array(ShoppingCart::TAG, $this->watch->tags, true);
        $tags = [...$this->watch->tags, ...self::tagsOf($test), ...($hasOrders ? [OtherCaches::ORDERS_TAG] : [])];
        LockWait::bounded(fn() => $this->store->change($label, fn(KnownVersion $known): bool => $this->add(
            $known,
            $label,
            ['html' => $page['html'], 'values' => $page['values'], 'headers' => $headers],
            $same,
            $tags,
            $files,
        )));
    }

    /**
     * @param array<string, mixed> $page To store
     * @param string $same What to compare it by
     * @param string[] $tags
     * @param string[] $files
     * @return bool Whether anything is known now that wasn't before
     */
    private function add(
        KnownVersion $known,
        string $label,
        array $page,
        string $same,
        array $tags,
        array $files,
    ): bool {
        $cache = Craft::$app->getCache();
        OtherCaches::hasMissedOne($cache->get(OtherCaches::LAST_CHANGE));
        $statements = $this->watch->statements();
        $tables = OtherTables::in($statements);
        $hasChanged = array_diff($tables, $known->tables) !== [];
        $known->tables = array_values(array_unique([...$known->tables, ...$tables]));
        $tags = [...$tags, ...OtherTables::tags($known->tables)];
        if ($known->sources !== null) {
            $hasSameFiles = $known->sources->hasSameFiles();
            $times = $cache->multiGet($known->sources->keys($cache));
            if ($hasSameFiles === false || !$known->sources->isCurrent($times)) {
                $known->forget(isNewCode: $hasSameFiles === false);
                $hasChanged = true;
            }
        }
        $sources = Sources::of($cache, $tags, $files, $this->watch->since, $known->sources);
        if ($sources === null) {
            return $hasChanged;
        }
        $known->sources = $sources;

        $isByChance = fn(): bool => $this->watch->drawn !== 0 || UsedFiles::mentionChance($files);
        $place = $known->seen->learn(Fingerprint::of($same), $this->view->visitor, $this->now, $isByChance);
        if ($place !== null) {
            $end = PageLife::end($this->watch->duration, $this->now, $statements);
            $seen = $known->seen->keepUntil($place, $end, $this->now);
            if (!$this->store->keep($label, $place, $page, $seen, $this->now)) {
                $known->seen->pause('cache', $this->now);
            }
            unset($known->notes['difference'], $known->notes['problem']);
        } elseif ($known->seen->missed() >= self::COMPARE_AFTER && !isset($known->notes['difference'])) {
            $known->notes['difference'] = $this->differenceFromLast($label, $same);
        }

        return true;
    }

    private function refuse(string $label, string $why): void
    {
        $this->store->change($label, function (KnownVersion $known) use ($why): bool {
            $known->seen->refuse($why, $this->view->visitor, $this->now);
            $known->notes['problem'] = $why;

            return true;
        });
    }

    /**
     * Where this page and the last one of a visitor with the same traits differ, for people. Null while there's none
     * to compare with: this one is then kept for the next.
     *
     * @return array{string, string}|null
     */
    private function differenceFromLast(string $label, string $same): ?array
    {
        $who = md5(serialize($this->view->visitor->traits));
        $last = $this->store->lastPage($label);
        if ($last !== null && $last['who'] === $who) {
            return Fingerprint::difference($last['page'], $same);
        }
        $this->store->keepLastPage($label, ['who' => $who, 'page' => $same]);

        return null;
    }

    /** @return array{html: string, values: list<array{int, string, array<int, mixed>}>, same: string} */
    private function withoutOwnValues(): array
    {
        $earlier = $this->view->before->policies();
        $ofPage = array_values(array_diff($this->watch->after?->policies() ?? [], $earlier));

        return (new OwnValues(new ScriptNonce($earlier, $ofPage)))->takeOut((string) $this->watch->html);
    }

    /**
     * Whether the site gave the page more by chance than IDs for its elements. (Craft and plugins use chance for what
     * isn't seen on a page too, as Commerce does for each of its price rules: then it only takes more visitors.)
     *
     * @param string[] $files What the page was made from
     */
    private function isByChance(array $files): bool
    {
        $drawn = $this->watch->drawn;
        $isMore = $drawn === null || $drawn > Fingerprint::countRandomIds((string) $this->watch->html);

        return $isMore && UsedFiles::mentionChance($files);
    }

    /** @param string[] $files What the page was made from */
    private function isMadeForIp(array $files): bool
    {
        return !$this->view->isHarmless('ip') && ($this->watch->askedForIp || UsedFiles::mentionIp($files));
    }

    /**
     * Whether there's something in the page that only this visitor has (their IP address, an ad's click ID, their
     * visitor ID), however it's written
     */
    private function isPersonal(string ...$texts): bool
    {
        $text = implode("\0", $texts);
        $id = ABTestCraft::getInstance()->assignment->getVisitorId();
        foreach ([...$this->view->secrets, ...($id === null ? [] : [$id])] as $secret) {
            $ways = [
                $secret,
                htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE),
                rawurlencode($secret),
                urlencode($secret),
                trim((string) json_encode($secret), '"'),
            ];
            foreach (array_unique($ways) as $way) {
                if ($way !== '' && str_contains($text, $way)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Craft's cache tags of what any of the test's pages is made from, whether it says so or not: the original and
     * every variant (also one that isn't there just now), global sets, and what Craft uses to drop everything
     *
     * @return string[]
     */
    private static function tagsOf(Test $test): array
    {
        $ids = [(int) $test->controlEntryId];
        foreach ($test->getVariantKeys() as $key) {
            if (Variant::isVariantKey($key)) {
                $ids[] = (int) $test->getVariantEntry($key)?->id;
            }
        }

        return [
            ...array_map(static fn(int $id) => "element::$id", array_filter($ids)),
            'element::' . GlobalSet::class . '::*',
            'element',
            'template',
        ];
    }
}
