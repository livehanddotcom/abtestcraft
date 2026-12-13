<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use Craft;
use craft\base\Model;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;

/**
 * An item in a test's history: something that happened to it (started,
 * paused, settings changed, one of its pages edited...) or a note someone
 * added. Any item can carry a note.
 */
class Activity extends Model
{
    public const TYPE_CREATED = 'created';
    public const TYPE_STARTED = 'started';
    public const TYPE_RESUMED = 'resumed';
    public const TYPE_PAUSED = 'paused';
    public const TYPE_COMPLETED = 'completed';
    public const TYPE_SETTINGS = 'settingsChanged';
    public const TYPE_PAGE_EDITED = 'pageEdited';
    public const TYPE_WINNER_SHOWN = 'winnerShown';
    public const TYPE_TRASHED = 'trashed';
    public const TYPE_RESTORED = 'restored';
    public const TYPE_NOTE = 'note';
    public const TYPE_VARIANT_PUBLISHED = 'variantPublished';
    public const TYPE_VARIANT_DELETED = 'variantDeleted';
    public const TYPE_VARIANT_SWITCHED_OFF = 'variantSwitchedOff';

    /** What made something happen when no person did */
    public const BY_SCHEDULE = 'schedule';
    public const BY_GUARDRAIL = 'guardrail';
    public const BY_WINNER_RULE = 'winnerRule';

    public ?int $id = null;
    public ?int $testId = null;
    public string $type = self::TYPE_NOTE;
    public ?int $userId = null;

    /** @var array<string, mixed> Details, by type (changes, entry, winner, reason...) */
    public array $data = [];

    public ?string $note = null;
    public ?int $noteUserId = null;
    public ?DateTime $noteUpdatedAt = null;
    public ?DateTime $eventAt = null;
    public ?DateTime $dateCreated = null;

    public function isNote(): bool
    {
        return $this->type === self::TYPE_NOTE;
    }

    /**
     * Recorded by the upgrade to 1.4.0 from a test's dates: who did it isn't known
     */
    public function isRecordedBefore(): bool
    {
        return !empty($this->data['recordedBefore']);
    }

    public function getUser(): ?User
    {
        return self::findUser($this->userId);
    }

    public function getNoteUser(): ?User
    {
        return self::findUser($this->noteUserId);
    }

    /**
     * An account deleted since is still named, as long as Craft keeps it in the trash (R21-JP-4)
     */
    private static function findUser(?int $id): ?User
    {
        return $id ? User::find()->id($id)->status(null)->trashed(null)->one() : null;
    }

    /**
     * Who or what did it, for "Paused by ..." ("" when unknown)
     */
    public function getActorName(): string
    {
        return match ($this->data['by'] ?? null) {
            self::BY_SCHEDULE => 'the schedule',
            self::BY_GUARDRAIL => 'the safety guardrail',
            self::BY_WINNER_RULE => 'the "When a winner is found" setting',
            default => $this->getUser()?->getName() ?? '',
        };
    }

    /**
     * One line saying what happened
     */
    public function getSummary(): string
    {
        $winner = $this->data['winner'] ?? null;

        return match ($this->type) {
            self::TYPE_CREATED => 'Test created',
            self::TYPE_STARTED => 'Started',
            self::TYPE_RESUMED => 'Resumed' . (isset($this->data['pausedSeconds'])
                ? ' after ' . self::formatDuration((int) $this->data['pausedSeconds']) . ' paused'
                : ''),
            self::TYPE_PAUSED => 'Paused',
            self::TYPE_COMPLETED => 'Ended' . match (true) {
                // Any variant (1.8.0: "Variant B won"; the label is stored with the entry)
                Variant::isVariantKey($winner) => ': ' . $this->winnerName() . ' won'
                    . (!empty($this->data['served'])
                        ? (!empty($this->data['toGroup'])
                            ? ', shown to ' . lcfirst((string) $this->data['toGroup'])
                            : ', shown to everyone')
                        : ''),
                $winner === Test::VARIANT_CONTROL => ': the original won',
                default => ' with no winner',
            },
            self::TYPE_SETTINGS => 'Settings changed',
            self::TYPE_PAGE_EDITED => match (true) {
                isset($this->data['draftId']) => 'Variant draft edited',
                ($this->data['role'] ?? '') === Test::VARIANT_VARIANT => 'Variant page edited',
                default => 'Original page edited',
            },
            self::TYPE_VARIANT_PUBLISHED => ($this->data['label'] ?? 'Variant') . ' published to the page',
            self::TYPE_VARIANT_DELETED => (isset($this->data['label'])
                ? $this->data['label'] . '\'s draft'
                : 'Variant draft') . ' deleted',
            self::TYPE_VARIANT_SWITCHED_OFF => ($this->data['variant'] ?? 'A variant') . ' switched off',
            self::TYPE_WINNER_SHOWN => match (true) {
                !empty($this->data['serve']) && !empty($this->data['toGroup'])
                    => 'Started showing ' . $this->winnerName() . ' to ' . lcfirst((string) $this->data['toGroup']),
                !empty($this->data['serve']) => 'Started showing ' . $this->winnerName() . ' to everyone',
                default => 'Stopped showing ' . $this->winnerName() . ' to everyone',
            },
            self::TYPE_TRASHED => 'Moved to the trash',
            self::TYPE_RESTORED => 'Restored from the trash',
            default => 'Note',
        };
    }

    /**
     * "the variant", or the stored name of one of several ("Variant B")
     */
    private function winnerName(): string
    {
        return isset($this->data['label']) ? (string) $this->data['label'] : 'the variant';
    }

    /**
     * Settings changes: label, before and after
     *
     * @return array<int, array{label: string, from: string, to: string}>
     */
    public function getChanges(): array
    {
        $changes = $this->data['changes'] ?? [];

        return is_array($changes) ? array_values(array_filter($changes, 'is_array')) : [];
    }

    /**
     * The changes as one person may read them: entries they can't view without their names (R18-X3), and dates in
     * their own time zone (the text that's stored was in the editor's, R18-JD-3)
     *
     * @return array<int, array{label: string, from: string, to: string}>
     */
    public function getChangesFor(?User $user): array
    {
        return array_map(function (array $change) use ($user): array {
            $shown = ['label' => (string) ($change['label'] ?? '')];
            $isEntry = in_array($shown['label'], ['Original page', 'Variant', 'Variants'], true);
            foreach (['from', 'to'] as $side) {
                $shown[$side] = (string) ($change[$side] ?? '');
                $entries = $change[$side . 'Entries'] ?? null;
                if (is_array($entries)) {
                    $shown[$side] = implode(', ', array_map(
                        fn($entry) => $this->canSeeEntryName($user, (int) ($entry['id'] ?? 0))
                            ? (string) ($entry['name'] ?? '')
                            : 'An entry you can’t view',
                        $entries
                    ));
                } elseif (
                    $isEntry && !str_ends_with($shown[$side], 'of the original page') && $shown[$side] !== 'None'
                    && !$this->canSeeTestedPage($user)
                ) {
                    // Recorded before 1.10.0, without which entry it was
                    $shown[$side] = 'An entry you can’t view';
                }
                if (isset($change[$side . 'Date'])) {
                    $date = DateTimeHelper::toDateTime($change[$side . 'Date']);
                    $shown[$side] = $date
                        ? (string) Craft::$app->getFormatter()->asDatetime($date, 'short')
                        : $shown[$side];
                }
            }

            return $shown;
        }, $this->getChanges());
    }

    /**
     * Whether a person may read the name of an entry in the history. One that's gone for good can't be checked, so
     * only admins can.
     */
    public function canSeeEntryName(?User $user, ?int $entryId): bool
    {
        if ($user === null || $user->admin) {
            return $user !== null;
        }
        $entry = $entryId
            ? Entry::find()->id($entryId)->site('*')->unique()->status(null)->trashed(null)->one()
            : null;

        return $entry !== null && Craft::$app->getElements()->canView($entry, $user);
    }

    private function canSeeTestedPage(?User $user): bool
    {
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $this->testId);

        return $this->canSeeEntryName($user, $test?->controlEntryId);
    }

    /**
     * The day a note is for ("2026-12-10"), when one was picked and recorded (1.10.0 on)
     */
    public function getDay(): ?string
    {
        $day = $this->data['day'] ?? null;

        return is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : null;
    }

    /**
     * "3 days", "5 hours", "20 minutes"
     */
    public static function formatDuration(int $seconds): string
    {
        $units = [86400 => 'day', 3600 => 'hour', 60 => 'minute'];
        foreach ($units as $size => $unit) {
            if ($seconds >= $size) {
                $count = (int) round($seconds / $size);

                return $count . ' ' . $unit . ($count !== 1 ? 's' : '');
            }
        }

        return 'less than a minute';
    }
}
