<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\events\ModelEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\Queue;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\helpers\ResultFacts;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\helpers\VisitorRequest;
use livehand\abtestcraft\jobs\RecordActivityJob;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\ActivityRecord;
use livehand\abtestcraft\records\TestRecord;

/**
 * Each test's history (table abtestcraft_activity): what happened to it and
 * when, who did it, and notes people add.
 *
 * Recorded automatically: created, started, paused, resumed, ended, the
 * winner shown to everyone or not, trashed, restored, settings changed (with
 * before and after), and edits to its original or variant page while it runs
 * or is paused.
 */
class ActivityService extends Component
{
    /** What a change of the traffic split is called in the history */
    public const TRAFFIC_SPLIT = 'Traffic split';

    /**
     * What's making things happen when no person is (Activity::BY_*): set
     * around scheduled starts, the guardrail and the winner rule, which can
     * run during anyone's request
     */
    private ?string $by = null;

    /** Page edits already recorded in this request (one save can fire several events) */
    private array $recordedEdits = [];

    /**
     * Run $fn with history attributed to a rule rather than the current user
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function by(string $by, callable $fn): mixed
    {
        $previous = $this->by;
        $this->by = $by;
        try {
            return $fn();
        } finally {
            $this->by = $previous;
        }
    }

    /**
     * Add an item to a test's history. Failing to (its table locked) never stops what it's about: the change is
     * made already, and the email or the rest of a scheduled check comes after. A queue job adds it then, with the
     * time and person of now (R19-Q6).
     */
    public function record(Test $test, string $type, array $data = []): ?Activity
    {
        if (!$test->id) {
            return null;
        }

        $record = new ActivityRecord();
        $record->testId = (int) $test->id;
        $record->type = $type;
        if ($this->by !== null) {
            $data['by'] ??= $this->by;
        }
        // A rule acting during someone's request didn't act for them
        $record->userId = isset($data['by']) ? null : $this->currentUserId();
        $record->data = $data ?: null;
        $record->eventAt = Db::prepareDateForDb(new DateTime());
        $what = "Recording '$type' in the history of test #{$test->id}";
        if (!FailOpen::run($what, fn() => $record->save(false), false)) {
            FailOpen::run($what . ' later', fn() => Queue::push(new RecordActivityJob([
                'attributes' => $record->getAttributes(['testId', 'type', 'userId', 'data', 'eventAt']),
            ])));

            return null;
        }

        return $this->createModel($record);
    }

    /**
     * A test's history, newest first
     *
     * @return Activity[]
     */
    public function getForTest(int $testId): array
    {
        /** @var ActivityRecord[] $records */
        $records = ActivityRecord::find()
            ->where(['testId' => $testId])
            ->orderBy(['eventAt' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        return array_map(fn(ActivityRecord $record) => $this->createModel($record), $records);
    }

    public function getById(int $id): ?Activity
    {
        $record = ActivityRecord::findOne($id);

        return $record ? $this->createModel($record) : null;
    }

    // ========================================
    // Notes
    // ========================================

    /**
     * Add a note of its own to a test's history, now or on an earlier date
     */
    public function addNote(Test $test, string $text, ?DateTime $at = null): ?Activity
    {
        $text = trim($text);
        if ($text === '' || !$test->id) {
            return null;
        }

        $now = new DateTime();
        $record = new ActivityRecord();
        $record->testId = (int) $test->id;
        $record->type = Activity::TYPE_NOTE;
        $record->userId = $this->currentUserId();
        $record->note = $text;
        $record->noteUserId = $record->userId;
        $record->noteUpdatedAt = Db::prepareDateForDb($now);
        // A day picked for it (not in the future: a note says what happened)
        $dated = $at !== null && $at < $now;
        $record->eventAt = Db::prepareDateForDb($dated ? $at : $now);
        // (the day as picked: the moment alone is the day before for people further west)
        $record->data = $dated ? ['dateOnly' => true, 'day' => $at->format('Y-m-d')] : null;
        $record->save(false);

        return $this->createModel($record);
    }

    /**
     * Set, change or clear the note on a history item. Clearing a note that
     * is an item of its own removes it.
     */
    public function saveNote(Activity $activity, ?string $text): bool
    {
        $record = ActivityRecord::findOne($activity->id);
        if (!$record) {
            return false;
        }

        $text = trim((string) $text);
        if ($text === '' && $record->type === Activity::TYPE_NOTE) {
            return (bool) $record->delete();
        }

        $record->note = $text !== '' ? $text : null;
        $record->noteUserId = $text !== '' ? $this->currentUserId() : null;
        $record->noteUpdatedAt = $text !== '' ? Db::prepareDateForDb(new DateTime()) : null;

        return $record->save(false);
    }

    // ========================================
    // Settings changes
    // ========================================

    /**
     * A test's settings as people read them, to compare before and after a save
     *
     * Entries come with their IDs too (a reader who can't view one doesn't get its name), dates with the moment itself
     * (each reader sees it in their own time zone), and variant drafts with theirs (all named alike by the plugin).
     *
     * @return array<string, array{
     *     label: string,
     *     value: string,
     *     detail?: bool,
     *     keptOnly?: bool,
     *     entries?: array<int, array{id: int, name: string}>,
     *     date?: string|null,
     *     drafts?: array<string, int|null>
     * }>
     */
    public function describeSettings(Test $test): array
    {
        // In a fixed order: saving the form can store the same goals in another order
        $order = array_flip(array_keys(Goal::getGoalTypeOptions()));
        $goals = array_values(array_filter($test->getGoals(), fn(Goal $goal) => $goal->isEnabled));
        usort($goals, fn(Goal $a, Goal $b) => ($order[$a->goalType] ?? 99) <=> ($order[$b->goalType] ?? 99));
        $guardrail = $test->getGuardrail();

        $settings = [
            'name' => ['label' => 'Name', 'value' => $test->name],
            'hypothesis' => ['label' => 'Hypothesis', 'value' => (string) $test->hypothesis],
            'variantDescription' => [
                'label' => $test->isMultiVariant() ? 'What the variants change' : 'What the variant changes',
                'value' => (string) $test->variantDescription,
            ],
            'controlEntryId' => [
                'label' => 'Original page',
                'value' => $this->entryName($test->controlEntryId, $test->siteId),
                'entries' => $this->namedEntries([$test->controlEntryId], $test->siteId),
            ],
            'variantEntryId' => [
                'label' => $test->isMultiVariant() ? 'Variants' : 'Variant',
                'value' => $test->isDraftVariant()
                    ? ($test->isMultiVariant()
                        ? count($test->getVariants()) . ' drafts of the original page'
                        : 'A draft of the original page')
                    : implode(', ', array_map(
                        fn($variant) => $this->entryName($variant->entryId, $test->siteId),
                        $test->getVariants()
                    )),
                'entries' => $test->isDraftVariant() ? [] : $this->namedEntries(array_map(
                    fn($variant) => $variant->entryId,
                    $test->getVariants()
                ), $test->siteId),
                'drafts' => $test->isDraftVariant()
                    ? array_column(array_map(
                        fn($variant) => ['key' => $variant->key, 'draftId' => $variant->draftId],
                        $test->getVariants()
                    ), 'draftId', 'key')
                    : [],
            ],
            'trafficSplit' => [
                'label' => self::TRAFFIC_SPLIT,
                'value' => implode(', ', array_map(
                    fn(string $key, int $share) => $share . '% ' . lcfirst($test->getVersionLabel($key)),
                    array_keys($test->getTrafficShares()),
                    $test->getTrafficShares()
                )),
            ],
            'goals' => [
                'label' => 'Goals',
                'value' => implode(', ', array_map(fn(Goal $goal) => self::goalLabel($goal->goalType), $goals))
                    ?: 'None',
            ],
            // Goal details (forms, URLs, file types...) are said to have changed, without listing them.
            // Only for goals kept: adding or removing a goal is on the Goals line already.
            'goalSettings' => [
                'label' => 'Goal settings',
                'value' => Json::encode((object) array_combine(
                    array_map(fn(Goal $goal) => $goal->goalType, $goals),
                    // Purchases' only setting has its own line (judgeOn, below)
                    array_map(
                        fn(Goal $goal) => $goal->goalType === Goal::TYPE_PURCHASE
                            ? []
                            : self::normalizeConfig($goal->config ?? []),
                        $goals,
                    ),
                )),
                'detail' => false,
                'keptOnly' => true,
            ],
            'goalScope' => [
                'label' => 'Count goals on',
                'value' => match ($test->goalScope) {
                    Test::GOAL_SCOPE_ANY => 'Any page of the site',
                    Test::GOAL_SCOPE_TESTED => 'Only the tested page',
                    default => 'As before 1.7.0',
                },
            ],
            'targeting' => [
                'label' => 'Who’s in the test',
                'value' => $test->getTargetingDescription() ?? 'Everyone',
            ],
            'primaryGoalType' => [
                'label' => 'Primary goal',
                'value' => $test->primaryGoalType ? self::goalLabel($test->primaryGoalType) : 'Any goal',
            ],
            // Empty without a Purchases goal, so tests without one never show it as changed
            'judgeOn' => [
                'label' => 'Purchases judged on',
                'value' => ($purchase = $this->findGoal($goals, Goal::TYPE_PURCHASE)) === null
                    ? ''
                    : ($purchase->getJudgeOn() === Goal::JUDGE_RATE ? 'Purchase rate' : 'Revenue per visitor'),
            ],
            'scheduledStartAt' => [
                'label' => 'Scheduled start',
                'value' => self::formatDate($test->scheduledStartAt),
                'date' => $test->scheduledStartAt ? DateTimeHelper::toIso8601($test->scheduledStartAt) ?: null : null,
            ],
            'scheduledEndAt' => [
                'label' => 'Scheduled end',
                'value' => self::formatDate($test->scheduledEndAt),
                'date' => $test->scheduledEndAt ? DateTimeHelper::toIso8601($test->scheduledEndAt) ?: null : null,
            ],
            'whenWinnerFound' => [
                'label' => 'When a winner is found',
                'value' => match ($test->whenWinnerFound) {
                    Test::WINNER_END => 'End the test',
                    Test::WINNER_SERVE => 'End the test, and show the winning variant to everyone',
                    default => 'Email, and keep the test running',
                },
            ],
            'guardrail' => [
                'label' => 'Safety guardrail',
                'value' => !$guardrail['enabled'] ? 'Off' : sprintf(
                    '%s if the variant converts %d%% worse on %s (%s%% sure), '
                        . 'after %d visitors and %d conversions per version',
                    $guardrail['action'] === Test::GUARDRAIL_END ? 'End the test' : 'Pause',
                    $guardrail['drop'],
                    strtolower(self::goalLabel($test->getGuardrailGoalType() ?? '')),
                    rtrim(rtrim(number_format($guardrail['confidence'] * 100, 1), '0'), '.'),
                    $guardrail['minVisitors'],
                    $guardrail['minConversions'],
                ),
            ],
        ];

        return $settings;
    }

    /**
     * Record what a save of the test's settings changed, if anything
     *
     * @param array<string, array<string, mixed>> $before From describeSettings()
     */
    public function recordSettingsChanges(Test $test, array $before): ?Activity
    {
        $changes = [];
        foreach ($this->describeSettings($test) as $key => $after) {
            $old = $before[$key]['value'] ?? '';
            $keptOnly = $after['keptOnly'] ?? false;
            if ($key === 'variantEntryId' && $old === $after['value']) {
                // The test compares something else from then on (R18-JF-2)
                $draftsBefore = $before[$key]['drafts'] ?? [];
                array_push($changes, ...self::draftChanges($test, $draftsBefore, $after['drafts'] ?? []));
            }
            // Another entry with the same title is another page all the same (R23-R-F5)
            $idsBefore = array_column($before[$key]['entries'] ?? [], 'id');
            $idsAfter = array_column($after['entries'] ?? [], 'id');
            if ($old === $after['value'] && $idsBefore !== $idsAfter && $idsBefore !== [] && $idsAfter !== []) {
                $withId = fn(array $entries) => array_map(
                    fn(array $entry) => ['id' => $entry['id'], 'name' => "{$entry['name']} (entry {$entry['id']})"],
                    $entries
                );
                $before[$key]['entries'] = $withId($before[$key]['entries'] ?? []);
                $after['entries'] = $withId($after['entries'] ?? []);
                $old = implode(', ', array_column($before[$key]['entries'], 'name'));
                $after['value'] = implode(', ', array_column($after['entries'], 'name'));
            }
            if ($old === $after['value'] || ($keptOnly && self::sameForKept($old, $after['value']))) {
                continue;
            }
            $changes[] = ($after['detail'] ?? true)
                ? ['label' => $after['label'], 'from' => $old, 'to' => $after['value']] + array_filter([
                    'fromEntries' => $before[$key]['entries'] ?? null,
                    'toEntries' => $after['entries'] ?? null,
                    'fromDrafts' => $before[$key]['drafts'] ?? null,
                    'toDrafts' => $after['drafts'] ?? null,
                    'fromDate' => $before[$key]['date'] ?? null,
                    'toDate' => $after['date'] ?? null,
                ])
                : ['label' => $after['label'], 'from' => '', 'to' => '', 'goals' => self::changedKeys(
                    $old,
                    $after['value']
                )];
        }

        return $changes ? $this->record($test, Activity::TYPE_SETTINGS, ['changes' => $changes]) : null;
    }

    /**
     * When a goal was last added, or what it counts last changed (a corrected address, "Count goals on"), after the
     * test started (null for any goal: the last one), or null: visitors from before count as not having converted on it
     */
    public function goalAddedAt(Test $test, ?string $goalType): ?DateTime
    {
        return ResultFacts::during([$test->id], fn(): ?DateTime => $this->findGoalAddedAt($test, $goalType));
    }

    private function findGoalAddedAt(Test $test, ?string $goalType): ?DateTime
    {
        $label = $goalType ? self::goalLabel($goalType) : null;
        $found = [];
        foreach ($this->changesSinceStart($test, 'Goals') as [$at, $change]) {
            $added = array_diff(explode(', ', $change['to'] ?? ''), explode(', ', $change['from'] ?? ''), ['None']);
            if ($label === null ? $added !== [] : in_array($label, $added, true)) {
                $found[] = $at;
                break;
            }
        }
        // (R22-F-3)
        foreach ($this->changesSinceStart($test, 'Goal settings') as [$at, $change]) {
            $changed = (array) ($change['goals'] ?? []);
            if ($goalType === null ? $changed !== [] : in_array($goalType, $changed, true)) {
                $found[] = $at;
                break;
            }
        }
        // Not for goals that count on every page, whatever is chosen
        $types = $goalType !== null ? [$goalType] : array_map(
            fn(Goal $goal) => $goal->goalType,
            $test->id !== null ? ResultFacts::goals((int) $test->id) : []
        );
        $hasScope = array_diff($types, [Goal::TYPE_PAGE, Goal::TYPE_PURCHASE, Goal::TYPE_ADD_TO_CART]) !== [];
        if ($hasScope && ($scope = $this->changesSinceStart($test, 'Count goals on')[0][0] ?? null) !== null) {
            $found[] = $scope;
        }

        return $found === [] ? null : max($found);
    }

    /**
     * Whether a goal was switched off while the test ran
     */
    public function wasGoalSwitchedOff(Test $test, string $goalType): bool
    {
        $label = self::goalLabel($goalType);
        foreach ($this->changesSinceStart($test, 'Goals') as [, $change]) {
            $off = array_diff(explode(', ', $change['from'] ?? ''), explode(', ', $change['to'] ?? ''));
            if (in_array($label, $off, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The times since its start when the test had another original page or variant than it has now: visitors from then
     * saw something else (R22-F-5). Not the time before a mistake that was put right: they saw what it has now
     * (R23-R-F2).
     *
     * @return array<array{0: DateTime, 1: DateTime}> From and to
     */
    public function otherPagesShown(Test $test): array
    {
        return ResultFacts::during([$test->id], fn(): array => $this->findOtherPagesShown($test));
    }

    /**
     * @return array<array{0: DateTime, 1: DateTime}>
     */
    private function findOtherPagesShown(Test $test): array
    {
        $times = [];
        foreach (array_unique(['Original page', 'Variant', 'Variants', ...$test->getVersionLabels()]) as $label) {
            $changes = array_reverse($this->changesSinceStart($test, $label));
            $now = $changes === [] ? null : self::pagesOf($changes[array_key_last($changes)][1], 'to');
            $since = $test->startedAt;
            foreach ($changes as [$at, $change]) {
                $pages = self::pagesOf($change, 'from');
                if ($since !== null && ($pages === null || $pages !== $now)) {
                    $times[] = [$since, $at];
                }
                $since = $at;
            }
        }

        return $times;
    }

    /**
     * The entries or drafts on one side of a recorded change, or null when it isn't known which (before 1.10.0)
     *
     * @param array<string, mixed> $change
     */
    private static function pagesOf(array $change, string $side): ?string
    {
        $entries = array_column((array) ($change[$side . 'Entries'] ?? []), 'id');
        $drafts = array_values(array_filter((array) ($change[$side . 'Drafts'] ?? [])));

        return match (true) {
            $entries !== [] => 'entries ' . implode(',', $entries),
            $drafts !== [] => 'drafts ' . implode(',', $drafts),
            default => null,
        };
    }

    /**
     * @return string[] The goal types whose settings differ between two JSON maps (goal type => settings)
     */
    private static function changedKeys(string $before, string $after): array
    {
        $before = (array) Json::decodeIfJson($before);
        $after = (array) Json::decodeIfJson($after);

        return array_map('strval', array_keys(array_filter(
            array_intersect_key($after, $before),
            fn(mixed $settings, string $key) => $settings !== $before[$key],
            ARRAY_FILTER_USE_BOTH
        )));
    }

    /**
     * Whether the traffic split was changed after the test started
     */
    public function hasSplitChanged(Test $test): bool
    {
        return $this->splitChangedAt($test) !== null;
    }

    /**
     * When the traffic split was last changed after the test started, or null
     */
    public function splitChangedAt(Test $test): ?DateTime
    {
        return $this->changesSinceStart($test, self::TRAFFIC_SPLIT)[0][0] ?? null;
    }

    /**
     * The traffic split on some days by the site's clock: each version's share in percent. On average, if it was
     * changed that day.
     *
     * @param string[] $dates
     * @param bool $onlyWholeDays Whether to leave out the days it was changed on
     * @return array<string, array<string, float>> By date, without those the history doesn't tell it of
     */
    public function splitsOn(Test $test, array $dates, bool $onlyWholeDays = false): array
    {
        // Each split with its first and last second, the last one first
        $splits = [];
        $to = PHP_INT_MAX;
        $shares = $test->getTrafficShares();
        $versions = array_keys($shares);
        foreach ($this->changesSinceStart($test, self::TRAFFIC_SPLIT) as [$at, $change]) {
            $splits[] = [$at->getTimestamp(), $to, $shares];
            $to = $at->getTimestamp();
            // "50% original, 30% variant A, 20% variant B" (describeSettings())
            preg_match_all('/(\d+)%/', (string) ($change['from'] ?? ''), $before);
            $isKnown = count($before[1]) === count($versions);
            $shares = $isKnown ? array_combine($versions, array_map('intval', $before[1])) : null;
        }
        $splits[] = [0, $to, $shares];
        $last = (($test->isCompleted() ? $test->endedAt : null) ?? new DateTime())->getTimestamp();

        $found = [];
        foreach ($dates as $date) {
            $midnight = new DateTime($date, SiteTime::zone());
            $start = $midnight->getTimestamp();
            $end = $midnight->modify('+1 day')->getTimestamp();
            // Today, or the day it ended
            $end = $last > $start ? min($end, $last) : $end;
            $sums = array_fill_keys($versions, 0);
            foreach ($splits as [$from, $to, $shares]) {
                $seconds = max(0, min($end, $to) - max($start, $from));
                $isPart = $seconds > 0 && $seconds < $end - $start;
                if (($seconds > 0 && $shares === null) || ($isPart && $onlyWholeDays)) {
                    continue 2;
                }
                foreach ($versions as $version) {
                    $sums[$version] += $seconds * ($shares[$version] ?? 0);
                }
            }
            $found[$date] = array_map(fn(int $sum): float => round($sum / ($end - $start), 2), $sums);
        }

        return $found;
    }

    /**
     * Changes to one of a test's settings while it ran, the last one first
     *
     * @return array<array{0: DateTime, 1: array<string, mixed>}>
     */
    private function changesSinceStart(Test $test, string $label): array
    {
        if ($test->id === null || $test->startedAt === null) {
            return [];
        }
        $from = Db::prepareDateForDb($test->startedAt);
        $to = $test->isCompleted() ? Db::prepareDateForDb($test->endedAt) : null;
        $changes = [];
        foreach (ResultFacts::settingsChanges((int) $test->id) as $event) {
            $isMeanwhile = $event['at'] > $from && ($to === null || $event['at'] <= $to);
            $at = $isMeanwhile ? DateTimeHelper::toDateTime($event['at']) : false;
            foreach ($at ? $event['changes'] : [] as $change) {
                if (($change['label'] ?? '') === $label) {
                    $changes[] = [$at, $change];
                }
            }
        }

        return $changes;
    }

    /**
     * Variants given another draft of the page
     *
     * @param array<string, int|null> $before Variant key => draft ID
     * @param array<string, int|null> $after
     * @return array<int, array<string, mixed>>
     */
    private static function draftChanges(Test $test, array $before, array $after): array
    {
        $changes = [];
        foreach (array_intersect_key($after, $before) as $key => $draftId) {
            if ($draftId !== null && (int) $draftId !== (int) $before[$key]) {
                $changes[] = [
                    'label' => $test->isMultiVariant() ? $test->getVersionLabel((string) $key) : 'Variant',
                    'from' => $before[$key] === null ? 'None' : 'A draft of the original page',
                    'to' => 'Another draft of the original page',
                    'fromDrafts' => [$before[$key]],
                    'toDrafts' => [$draftId],
                ];
            }
        }

        return $changes;
    }

    /**
     * @param array<int|null> $ids
     * @return array<int, array{id: int, name: string}>
     */
    private function namedEntries(array $ids, ?int $siteId): array
    {
        return array_values(array_map(
            fn(int $id) => ['id' => $id, 'name' => $this->entryName($id, $siteId)],
            array_map('intval', array_filter($ids))
        ));
    }

    /**
     * Whether two JSON maps (goal type => settings) agree on every key they share
     */
    private static function sameForKept(string $before, string $after): bool
    {
        $old = Json::decodeIfJson($before);
        $new = Json::decodeIfJson($after);
        if (!is_array($old) || !is_array($new)) {
            return false;
        }
        foreach (array_intersect_key($new, $old) as $type => $settings) {
            if ($old[$type] !== $settings) {
                return false;
            }
        }

        return true;
    }

    // ========================================
    // Page edits
    // ========================================

    /**
     * Whether an entry's save can go in a test's history at all: someone changed a published entry
     */
    public static function isPageEdit(ModelEvent $event): bool
    {
        $entry = $event->sender;

        return $entry instanceof Entry
            && !$event->isNew
            && !$entry->getIsDraft()
            && !$entry->getIsRevision()
            && !$entry->propagating
            && !$entry->resaving;
    }

    /**
     * An entry was saved: if it's the original or variant page of a running or
     * paused test (or content inside one), record the edit in that test's history
     */
    public function handleEntrySaved(ModelEvent $event): void
    {
        $entry = $event->sender;
        if (!$entry instanceof Entry || !self::isPageEdit($event)) {
            return;
        }

        // Content the page shares with a draft, saved as part of saving the draft (CKEditor saves every entry in
        // its field): the draft was edited, not the page (R16-J3-F2)
        if ($entry->fieldId !== null) {
            $owner = $entry->getOwnerId() !== null && $entry->getOwnerId() !== $entry->getPrimaryOwnerId()
                ? $entry->getOwner()
                : null;
            if ($owner !== null && ($owner->getIsDraft() || $owner->getIsRevision())) {
                return;
            }
        }

        // Content inside a page (e.g. a Matrix entry) counts as editing the page
        $ids = array_values(array_unique(array_filter([(int) $entry->id, (int) $entry->getPrimaryOwnerId()])));

        // Tests where the entry is the original or one of the variants
        $variantTestIds = [];
        foreach ($ids as $id) {
            array_push($variantTestIds, ...ABTestCraft::getInstance()->variants->getTestIdsByEntryId($id));
        }

        /** @var TestRecord[] $tests */
        $tests = TestRecord::find()
            ->where(['status' => [Test::STATUS_RUNNING, Test::STATUS_PAUSED], 'dateDeleted' => null])
            ->andWhere(['siteId' => $entry->siteId])
            ->andWhere(['or', ['controlEntryId' => $ids], ['id' => $variantTestIds]])
            ->all();

        foreach ($tests as $testRecord) {
            $isControl = in_array((int) $testRecord->controlEntryId, $ids, true);
            $role = $isControl ? Test::VARIANT_CONTROL : Test::VARIANT_VARIANT;
            $pageId = (int) $testRecord->controlEntryId;
            if (!$isControl) {
                // Whichever of the test's variant entries this is (the entry, or the page it's inside)
                $variantEntryIds = array_map(
                    fn($variant) => (int) $variant->entryId,
                    (new Test(['id' => (int) $testRecord->id, 'variantType' => (string) $testRecord->variantType]))
                        ->getVariants()
                );
                $pageId = (int) (array_values(array_intersect($ids, $variantEntryIds))[0] ?? $entry->id);
            }
            // One save can fire several events (the page and content inside it)
            $key = $testRecord->id . ':' . $pageId . ':' . ($entry->dateUpdated?->getTimestamp() ?? '');
            if (isset($this->recordedEdits[$key])) {
                continue;
            }
            $this->recordedEdits[$key] = true;

            $test = new Test(['id' => (int) $testRecord->id]);
            $this->record($test, Activity::TYPE_PAGE_EDITED, [
                'role' => $role,
                'entryId' => $pageId,
                'title' => $this->entryName($pageId, (int) $testRecord->siteId),
            ] + ($testRecord->status === Test::STATUS_PAUSED ? ['paused' => true] : []));
        }
    }

    /**
     * A test's variant draft was saved: variant visitors see the change at
     * once. Craft autosaves drafts as people type, so saves by the same
     * person within half an hour count as one edit.
     */
    public function recordVariantDraftEdit(Test $test, Entry $draft): void
    {
        $userId = $this->currentUserId();
        /** @var ActivityRecord|null $last */
        $last = ActivityRecord::find()
            ->where(['testId' => $test->id])
            ->orderBy(['eventAt' => SORT_DESC, 'id' => SORT_DESC])
            ->one();
        if ($last && $last->type === Activity::TYPE_PAGE_EDITED && (int) $last->userId === (int) $userId) {
            $lastData = is_string($last->data) ? (Json::decodeIfJson($last->data) ?: []) : ($last->data ?? []);
            $lastAt = DateTimeHelper::toDateTime($last->eventAt);
            // (another variant's draft is another edit: R21-JR-F2)
            $isSameDraft = isset($lastData['draftId']) && (int) $lastData['draftId'] === (int) $draft->draftId;
            if ($isSameDraft && $lastAt && $lastAt->getTimestamp() > time() - 1800) {
                return;
            }
        }

        $this->record($test, Activity::TYPE_PAGE_EDITED, [
            'role' => Test::VARIANT_VARIANT,
            'draftId' => (int) $draft->draftId,
            'title' => (string) VariantDraftsService::draftBehavior($draft)?->draftName,
        ] + ($test->status === Test::STATUS_PAUSED ? ['paused' => true] : []));
    }

    // ========================================
    // Helpers
    // ========================================

    private function currentUserId(): ?int
    {
        // (Nor the person whose browser happens to run a queue job: R19-Q2)
        if (Craft::$app->getRequest()->getIsConsoleRequest() || VisitorRequest::inJob()) {
            return null;
        }

        $id = Craft::$app->getUser()->getId();

        return $id !== null ? (int) $id : null;
    }

    private function entryName(?int $id, ?int $siteId): string
    {
        if (!$id) {
            return 'None';
        }
        $entry = Entry::find()->id($id)->siteId($siteId)->status(null)->one();

        return $entry ? (string) $entry->title : "Entry #{$id} (deleted)";
    }

    /**
     * @param Goal[] $goals
     */
    private function findGoal(array $goals, string $type): ?Goal
    {
        foreach ($goals as $goal) {
            if ($goal->goalType === $type) {
                return $goal;
            }
        }

        return null;
    }

    public static function goalLabel(string $type): string
    {
        return Goal::getGoalTypeOptions()[$type]['label'] ?? ($type !== '' ? ucfirst($type) : 'Any goal');
    }

    /**
     * A goal's config in a comparable form: keys sorted, empty values left
     * out, and values as strings ('1' and 1 are the same setting)
     */
    private static function normalizeConfig(array $config): array
    {
        $normalized = [];
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $value = self::normalizeConfig($value);
                if ($value === []) {
                    continue;
                }
            } elseif ($value === null || $value === '') {
                continue;
            } else {
                $value = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
            $normalized[$key] = $value;
        }
        if (!array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }

    private static function formatDate(?DateTime $date): string
    {
        return $date ? (string) Craft::$app->getFormatter()->asDatetime($date, 'short') : 'None';
    }

    private function createModel(ActivityRecord $record): Activity
    {
        $data = is_string($record->data) ? Json::decodeIfJson($record->data) : $record->data;

        return new Activity([
            'id' => (int) $record->id,
            'testId' => (int) $record->testId,
            'type' => $record->type,
            'userId' => $record->userId !== null ? (int) $record->userId : null,
            'data' => is_array($data) ? $data : [],
            'note' => $record->note,
            'noteUserId' => $record->noteUserId !== null ? (int) $record->noteUserId : null,
            'noteUpdatedAt' => self::toDate($record->noteUpdatedAt),
            'eventAt' => self::toDate($record->eventAt),
            'dateCreated' => self::toDate($record->dateCreated),
        ]);
    }

    private static function toDate(mixed $value): ?DateTime
    {
        if ($value instanceof DateTime) {
            return $value;
        }

        return $value ? (DateTimeHelper::toDateTime($value) ?: null) : null;
    }
}
