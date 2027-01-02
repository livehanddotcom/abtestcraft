<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\elements\GlobalSet;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\JoinScript;
use livehand\abtestcraft\cloudflare\Mark;
use livehand\abtestcraft\cloudflare\Names;
use livehand\abtestcraft\cloudflare\PagePolicy;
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

    /** When the visitor asked for the page */
    private readonly int $begun;

    public function __construct(
        private readonly PageRequest $view,
        private readonly PageStore $store,
        private readonly RenderWatch $watch,
    ) {
        $this->now = time();
        $this->begun = $this->now - (\time() - (int) ($_SERVER['REQUEST_TIME_FLOAT'] ?? \time()));
    }

    /**
     * No tested page was shown: this visitor was sent elsewhere, or another page has the address. So none of the
     * pages known here is for the likes of them.
     *
     * @param bool $isGone Whether there's none for anyone any more
     */
    public function refuseAll(bool $isGone): void
    {
        foreach ($this->store->versions() as $label => $known) {
            if ($isGone) {
                $this->store->change($label, static function (KnownVersion $known): bool {
                    $known->forget(isNewCode: false);

                    return true;
                });
            } elseif ($known->seen->placeFor($this->view->visitor) !== null) {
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

        $headers = $this->watch->after?->ofPage($this->view->before) ?? [];
        $page = $this->withoutOwnValues();
        $files = UsedFiles::of((string) $this->watch->html);
        if ($files === null) {
            return;
        }
        $lines = array_map(static fn(array $lines) => array_map(ScriptNonce::withoutNonces(...), $lines), $headers);
        $isChanged = $this->watch->isChangedAtTheEnd;
        $same = $page['same'] . "\0" . serialize($lines) . ($isChanged ? "\0changed" : '');
        $made = Fingerprint::of($same);
        $isKnown = ($this->store->versions()[$label] ?? null)
            ?->seen->isFromOthers($made, $this->view->visitor) ?? false;
        $stated = $this->watch->isOverruled ? $files->statedLifetime() : null;
        $this->watch->endsAfter($stated);
        $problem = match (true) {
            $stated === 0 => 'private',
            $this->isByChance($files) => 'chance',
            // (Something others got too is on the page by coincidence)
            !$isKnown && $this->isPersonal($page['html'], serialize($headers)) => 'personal',
            $this->isMadeForIp($files) => 'ip',
            !$this->view->isHarmless('call') && $files->mentionCall() => 'call',
            default => null,
        };
        if ($problem !== null) {
            $this->refuse($label, $problem);

            return;
        }
        $hasOrders = in_array(ShoppingCart::TAG, $this->watch->tags, true);
        $tags = [
            ...$this->watch->tags,
            ...OtherTables::ofPluginsElements($this->watch->tags),
            ...self::tagsOf($test),
            ...($hasOrders ? [OtherCaches::ORDERS_TAG] : []),
        ];
        LockWait::bounded(fn() => $this->store->change($label, fn(KnownVersion $known): bool => $this->add(
            $known,
            $label,
            [
                'html' => $page['html'],
                'values' => $page['values'],
                'headers' => $headers,
                'isChanged' => $isChanged,
                'mark' => Mark::placeIn($page['html']),
                'join' => JoinScript::placeIn($page['html']),
                'isBlocked' => !PagePolicy::allowsReports(
                    $page['html'],
                    $this->watch->after?->policies(isEnforced: true) ?? [],
                    $this->view->address,
                ),
            ],
            $same,
            $made,
            $tags,
            $files,
        )));
    }

    /**
     * @param array{
     *     html: string, headers: array<string, string[]>, values: list<mixed>, isChanged: bool, mark: int|null,
     *     join: int|null, isBlocked: bool
     * } $page To store
     * @param string $same What to compare it by
     * @param Fingerprint $made The same, in short
     * @param string[] $tags
     * @return bool Whether anything is known now that wasn't before
     */
    private function add(
        KnownVersion $known,
        string $label,
        array $page,
        string $same,
        Fingerprint $made,
        array $tags,
        UsedFiles $files,
    ): bool {
        $cache = Craft::$app->getCache();
        OtherCaches::hasMissedOne($cache->get(OtherCaches::LAST_CHANGE));
        $before = $this->watch->questions->filesBefore();
        $statements = [...$this->watch->statements(), ...$files->statements($before)];
        $read = array_diff(OtherTables::in($statements), $known->read, $this->watch->tags);
        $hasChanged = $read !== [];
        $known->read = [...$known->read, ...array_values($read)];
        $tags = [...$tags, ...$known->read];
        if ($known->sources !== null) {
            $hasSameFiles = $known->sources->hasSameFiles();
            $times = $cache->multiGet($known->sources->keys($cache));
            if ($hasSameFiles === false || !$known->sources->isCurrent($times)) {
                $known->forget(isNewCode: $hasSameFiles === false);
                $hasChanged = true;
            }
        }
        // (The packages' too: what they ask is found by reading them, and the old code can have asked something else)
        $ran = [...$files->all, ...UsedFiles::ofPackages()];
        $isRunning = RunningCode::ofThisServer()->isOf($ran, $this->watch->askedSince);
        if ($isRunning !== true) {
            $isNews = $isRunning === false && ($known->notes['problem'] ?? null) !== 'code';
            if ($isNews) {
                $known->notes['problem'] = 'code';
            }

            return $isNews || $hasChanged;
        }
        $known->seen->ask($this->asked($files));
        $secret = $known->seen->secretAskedOf($this->view->visitor);
        if ($secret !== null) {
            $known->noteSecret($secret);

            return true;
        }
        $sources = Sources::of($cache, $tags, $files->all, $this->watch->since, $known->sources);
        if ($sources === null) {
            $isTooMuch = Sources::areTooMany($tags, $known->sources);
            if ($isTooMuch) {
                $known->seen->miss('elements', $this->now);
                $known->notes['problem'] = 'elements';
            }

            return $isTooMuch || $hasChanged;
        }
        $known->sources = $sources;

        $isByChance = fn(): bool => $this->watch->drawn !== 0 || $files->mentionChance();
        $hasErrors = $this->watch->hasErrors;
        $place = $known->seen->learn($made, $this->view->visitor, $this->now, $isByChance, $hasErrors);
        if ($place !== null) {
            $end = PageLife::end($this->watch->duration, $this->begun, $statements, $tags);
            if ($end <= $this->now) {
                // It shows what was there before that
                return true;
            }
            $name = Names::ofPage($this->view->address, $this->view->testId, $label, $page, $this->view->salt);
            $seen = $known->seen->keepUntil($place, $end, $this->now, $name);
            if (!$this->store->keep($label, $place, $page, $seen, $this->now)) {
                $known->seen->pause('cache', $this->now);
            }
            unset($known->notes['difference'], $known->notes['problem']);
        } elseif ($known->seen->missed() >= self::COMPARE_AFTER && !isset($known->notes['difference'])) {
            $known->notes['difference'] = $this->differenceFromLast($label, $same);
        }
        if ($hasErrors) {
            $known->notes['problem'] = 'error';
        }

        return true;
    }

    /** @return string[] What the page asked about its visitor, apart from what the site says no page depends on */
    private function asked(UsedFiles $files): array
    {
        $questions = AskingCode::withIp([...$this->watch->asked, ...$files->questions(
            $this->watch->questions->filesBefore(),
            $this->watch->cartAskedForIp ? null : $this->view->filesBeforeIp,
        )]);
        $name = static fn(string $question): string => explode(' ', $question, 2)[1] ?? $question;

        return array_filter($questions, fn(string $question) => !$this->view->isHarmless($name($question)));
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
     */
    private function differenceFromLast(string $label, string $same): ?string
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
     */
    private function isByChance(UsedFiles $files): bool
    {
        $drawn = $this->watch->drawn;
        $isMore = $drawn === null || $drawn > Fingerprint::countRandomIds((string) $this->watch->html);

        return $isMore && $files->mentionChance();
    }

    private function isMadeForIp(UsedFiles $files): bool
    {
        return !$this->view->isHarmless('ip') && ($this->watch->askedForIp || $files->mentionIp());
    }

    /**
     * Whether there's something in the page that only this visitor has (their IP address, an ad's click ID, their
     * visitor ID)
     */
    private function isPersonal(string ...$texts): bool
    {
        $id = ABTestCraft::getInstance()->assignment->getVisitorId();

        return Secrets::areIn(implode("\0", $texts), [...$this->view->secrets, ...($id === null ? [] : [$id])]);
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
            ...($test->isDraftVariant() ? [OtherTables::VARIANTS] : []),
            'element::' . GlobalSet::class . '::*',
            'element',
            'template',
        ];
    }
}
