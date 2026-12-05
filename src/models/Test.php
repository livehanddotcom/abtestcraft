<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use Craft;
use craft\base\Model;
use craft\elements\Entry;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\VisitorGroups;

/**
 * Test model
 */
class Test extends Model
{
    public ?int $id = null;
    public ?int $siteId = null;
    public string $name = '';
    public string $handle = '';
    public ?string $hypothesis = null;
    public ?string $variantDescription = null;
    public ?string $learnings = null;
    public string $status = 'draft';
    public ?int $controlEntryId = null;

    /** @var string Where the variant comes from (VARIANT_TYPE_* constants) */
    public string $variantType = self::VARIANT_TYPE_ENTRY;

    /** @var int|null The variant entry, for an "entry" test */
    public ?int $variantEntryId = null;

    /** @var int|null The variant draft (Craft's draft ID), for a "draft" test; null once it's gone */
    public ?int $variantDraftId = null;

    /**
     * @var bool Create the variant draft when this test is saved (set when someone chooses to; not
     * stored). Without it, saving a test whose draft is gone (published or deleted) leaves it gone.
     */
    public bool $createVariantDraft = false;
    public int $trafficSplit = 50;
    public string $goalType = 'form';
    public ?string $goalValue = null;

    /** @var string|null The goal results are judged on; null means any goal */
    public ?string $primaryGoalType = null;
    public ?DateTime $startedAt = null;
    public ?DateTime $endedAt = null;

    /** @var DateTime|null When the current pause began (null while not paused) */
    public ?DateTime $pausedAt = null;

    /** @var int Time spent in earlier pauses, which doesn't count as running */
    public int $pausedSeconds = 0;
    public ?string $winnerVariant = null;
    public ?DateTime $significanceNotifiedAt = null;

    /** @var DateTime|null Start the test automatically at this time */
    public ?DateTime $scheduledStartAt = null;

    /** @var DateTime|null End the test automatically at this time */
    public ?DateTime $scheduledEndAt = null;

    /** @var bool Completed with the variant as winner: show it to everyone */
    public bool $serveWinner = false;

    /** @var string What happens when a winner is found (WINNER_* constants) */
    public string $whenWinnerFound = self::WINNER_NOTIFY;

    /** @var array|null Safety guardrail settings (see getGuardrail()) */
    public ?array $guardrail = null;

    public ?DateTime $guardrailTriggeredAt = null;
    public ?string $guardrailMessage = null;

    /**
     * @var array|null Who's in the test (VisitorGroups::normalizeTargeting());
     *     null when everyone is
     */
    public ?array $targeting = null;

    /**
     * @var string|null Where goals count (GOAL_SCOPE_* constants). Null for
     *     tests created before 1.7.0: clicks count on the tested page and
     *     Easy-mode forms anywhere, as they always did.
     */
    public ?string $goalScope = self::GOAL_SCOPE_ANY;

    /** @var bool A targeted test's winner is shown only to the visitors it was tested on */
    public bool $serveWinnerToGroup = false;

    /** Most variants a test can have (1.8.0) */
    public const MAX_VARIANTS = 3;

    /** @var Variant[]|null Loaded on demand (see getVariants()) */
    private ?array $variants = null;

    /** Whether setVariants() replaced the variants since loading */
    private bool $variantsChanged = false;

    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?DateTime $dateDeleted = null;
    public ?string $uid = null;

    // When a winner is found
    public const WINNER_NOTIFY = 'notify';
    public const WINNER_END = 'end';
    public const WINNER_SERVE = 'serve';

    // Guardrail actions
    /** Goals count on any page of the site */
    public const GOAL_SCOPE_ANY = 'any';
    /** Goals count only on the tested page (and its child pages, and the variant entry's own page) */
    public const GOAL_SCOPE_TESTED = 'tested';

    public const GUARDRAIL_PAUSE = 'pause';
    public const GUARDRAIL_END = 'end';

    /** Guardrail strictness options (confidence levels) */
    public const GUARDRAIL_CONFIDENCE_LEVELS = [0.995, 0.99, 0.975, 0.95];

    /** Guardrail defaults: built to avoid false alarms */
    public const GUARDRAIL_DEFAULTS = [
        'enabled' => false,
        'drop' => 25,
        'goalType' => null,
        'confidence' => 0.99,
        'minVisitors' => 250,
        'minConversions' => 25,
        'action' => self::GUARDRAIL_PAUSE,
    ];

    // Status constants
    public const STATUS_DRAFT = 'draft';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';

    /**
     * Valid test handle: starts with a lowercase letter; letters and digits,
     * optionally hyphen-separated. Accepts kebab-case (`homepage-hero`) and
     * camelCase (`homepageHero`, what the CP's Craft.HandleGenerator produces).
     * Shared with the tracking endpoint so the two can't drift apart.
     */
    public const HANDLE_PATTERN = '/^[a-z][A-Za-z0-9]*(?:-[A-Za-z0-9]+)*$/';

    // Variant constants
    public const VARIANT_CONTROL = 'control';
    public const VARIANT_VARIANT = 'variant';

    // Where the variant comes from: another entry, or a draft of the original page
    public const VARIANT_TYPE_ENTRY = 'entry';
    public const VARIANT_TYPE_DRAFT = 'draft';

    // Goal type constants
    public const GOAL_PHONE = 'phone';
    public const GOAL_FORM = 'form';
    public const GOAL_PAGE = 'page';
    public const GOAL_EMAIL = 'email';
    public const GOAL_DOWNLOAD = 'download';

    public function defineRules(): array
    {
        return [
            [['name', 'handle', 'controlEntryId', 'goalType'], 'required'],
            [['variantType'], 'in', 'range' => [self::VARIANT_TYPE_ENTRY, self::VARIANT_TYPE_DRAFT]],
            // A draft test's draft is created when it's first saved (VariantDraftsService)
            // Before the test starts: once started, a variant entry deleted for good (the column is set to null)
            // mustn't stop the test being paused, ended or its learnings saved
            [
                ['variantEntryId'],
                'required',
                'when' => fn(self $test) => !$test->isDraftVariant() && $test->status === self::STATUS_DRAFT,
            ],
            [['variantDraftId'], 'validateVariantDraft'],
            [['name', 'handle'], 'string', 'max' => 255],
            [['trafficSplit'], 'integer', 'min' => 0, 'max' => 100],
            [
                ['status'],
                'in',
                'range' => [self::STATUS_DRAFT, self::STATUS_RUNNING, self::STATUS_PAUSED, self::STATUS_COMPLETED],
            ],
            [
                ['goalType'],
                'in',
                'range' => [self::GOAL_PHONE, self::GOAL_FORM, self::GOAL_PAGE, self::GOAL_EMAIL, self::GOAL_DOWNLOAD],
            ],
            [['goalValue'], 'string', 'max' => 500],
            [['primaryGoalType'], 'in', 'range' => array_keys(Goal::getGoalTypeOptions()), 'skipOnEmpty' => true],
            [['winnerVariant'], 'in', 'range' => [self::VARIANT_CONTROL, ...Variant::KEYS, null]],
            [['whenWinnerFound'], 'in', 'range' => [self::WINNER_NOTIFY, self::WINNER_END, self::WINNER_SERVE]],
            [['serveWinner', 'serveWinnerToGroup'], 'boolean'],
            [['goalScope'], 'in', 'range' => [self::GOAL_SCOPE_ANY, self::GOAL_SCOPE_TESTED], 'skipOnEmpty' => true],
            [['scheduledEndAt'], 'validateSchedule'],
            [['guardrail'], 'validateGuardrail'],
            [['trafficSplit'], 'validateVariants'],
            [
                ['handle'],
                'match',
                'pattern' => self::HANDLE_PATTERN,
                'message' => 'Handle must start with a lowercase letter and contain only letters, numbers, ' .
                    'and hyphens (e.g. homepageHero or homepage-hero).',
            ],
            // Prevent same entry for control and variant
            [
                ['variantEntryId'],
                'compare',
                'compareAttribute' => 'controlEntryId',
                'operator' => '!=',
                'message' => 'Control and variant entries must be different',
                'when' => fn(self $test) => !$test->isDraftVariant(),
            ],
            // Prevent circular reference - variant cannot be a descendant of control
            [
                ['variantEntryId'],
                'validateNotDescendantOfControl',
                'when' => fn(self $test) => !$test->isDraftVariant(),
            ],
        ];
    }

    /**
     * Validate that the variant entry is not a descendant of the control entry
     * Prevents circular references that could cause infinite loops
     */
    public function validateNotDescendantOfControl(string $attribute): void
    {
        if (!$this->controlEntryId || !$this->variantEntryId) {
            return;
        }

        // Check if variant is a descendant of control
        $isDescendant = Entry::find()
            ->descendantOf($this->controlEntryId)
            ->id($this->variantEntryId)
            ->siteId($this->siteId)
            ->status(null) // variants are often disabled
            ->exists();

        if ($isDescendant) {
            $this->addError(
                $attribute,
                'The variant entry cannot be a child/descendant of the control entry. '
                . 'This would create a circular reference.'
            );
        }
    }

    /**
     * A chosen variant draft must be a draft of this test's original page, and
     * not the variant of another test
     */
    public function validateVariantDraft(string $attribute): void
    {
        if (!$this->isDraftVariant() || !$this->controlEntryId) {
            return;
        }

        // Every variant's draft must be a draft of this page. Not found: it's in the trash with its page,
        // or gone (the test shows that variant as missing)
        foreach ($this->getVariants() as $variant) {
            $draft = $variant->draftId ? $this->getVariantEntry($variant->key) : null;
            if ($draft && (int) $draft->getCanonicalId() !== (int) $this->controlEntryId) {
                $this->addError($attribute, 'Choose a draft of this test\'s original page.');
                return;
            }
        }

        $drafts = ABTestCraft::getInstance()->variantDrafts;
        $seen = [];
        foreach ($this->getVariants() as $variant) {
            if (!$variant->draftId) {
                continue;
            }
            if (in_array($variant->draftId, $seen, true)) {
                $this->addError($attribute, 'Each variant needs its own draft.');
                return;
            }
            $seen[] = $variant->draftId;
            $other = $drafts->getTestUsingDraft($variant->draftId, $this->id);
            if ($other && $other->locksDraft($variant->draftId)) {
                $this->addError($attribute, "That draft is already the variant of the test \"{$other->name}\".");
                return;
            }
        }
    }

    public function attributeLabels(): array
    {
        return [
            'name' => 'Test Name',
            'handle' => 'Handle',
            'hypothesis' => 'Hypothesis',
            'variantDescription' => 'Variant Changes',
            'learnings' => 'Learnings',
            'controlEntryId' => 'Control Entry (Original)',
            'variantEntryId' => 'Variant Entry (Test)',
            'trafficSplit' => 'Traffic to Variant (%)',
            'goalType' => 'Goal Type',
            'goalValue' => 'Goal Value',
            'primaryGoalType' => 'Primary Goal',
        ];
    }

    /**
     * Generate a handle from the name
     */
    public function generateHandle(): void
    {
        if (empty($this->handle) && !empty($this->name)) {
            $this->handle = StringHelper::toKebabCase($this->name);
        }
    }

    /**
     * Get the control entry
     */
    public function getControlEntry(): ?Entry
    {
        if (!$this->controlEntryId) {
            return null;
        }
        // Any status: tested entries are often disabled or scheduled
        return Entry::find()->id($this->controlEntryId)->siteId($this->siteId)->status(null)->one();
    }

    /**
     * The variants: at most three, each with its own page, and shares that
     * leave the original something (or nothing) without going over 100%
     */
    public function validateVariants(string $attribute): void
    {
        $variants = $this->getVariants();
        if (count($variants) > self::MAX_VARIANTS) {
            $this->addError($attribute, 'A test can have at most ' . self::MAX_VARIANTS . ' variants.');
        }

        $total = 0;
        foreach ($variants as $variant) {
            if ($variant->trafficShare < 0 || $variant->trafficShare > 100) {
                $this->addError($attribute, 'Each version\'s share of the traffic must be between 0% and 100%.');
                return;
            }
            $total += $variant->trafficShare;
        }
        if ($total > 100) {
            $this->addError($attribute, 'The versions\' shares of the traffic add up to more than 100%.');
        }

        if (!$this->isDraftVariant()) {
            $seen = [];
            foreach (array_slice($variants, 1) as $variant) {
                // Shown under that variant's own field in the form
                $field = 'variantEntries_' . $variant->key;
                $label = $this->getVersionLabel($variant->key);
                if (!$variant->entryId) {
                    // Required before the test starts (afterwards it may have been deleted for good)
                    if ($this->status === self::STATUS_DRAFT) {
                        $this->addError($field, "Choose an entry for {$label}.");
                    }
                    continue;
                }
                $onSite = Entry::find()->id($variant->entryId)->siteId($this->siteId)->status(null)->exists();
                if (!$onSite) {
                    $this->addError($field, "Choose an entry for {$label} from this test's site.");
                    continue;
                }
                $isDescendant = $this->controlEntryId && Entry::find()
                    ->descendantOf($this->controlEntryId)
                    ->id($variant->entryId)
                    ->siteId($this->siteId)
                    ->status(null)
                    ->exists();
                if ($isDescendant) {
                    $this->addError($field, "{$label} can't be a child page of the original.");
                    continue;
                }
                $taken = [$this->controlEntryId, $this->variantEntryId, ...$seen];
                if (in_array($variant->entryId, $taken, true)) {
                    $this->addError($field, 'Each variant needs a different entry, other than the original.');
                }
                $seen[] = $variant->entryId;
            }
        }
    }

    /**
     * A variant's entry: its draft for a draft test, or the other entry.
     * Without a key, the first variant's.
     */
    public function getVariantEntry(?string $key = null): ?Entry
    {
        $variant = $key === null ? ($this->getVariants()[0] ?? null) : $this->getVariant($key);
        if ($variant === null) {
            return null;
        }

        if ($this->isDraftVariant()) {
            if (!$variant->draftId) {
                return null;
            }

            // The draft in the test's site (drafts exist in every site of their page)
            return Entry::find()->draftId($variant->draftId)->siteId($this->siteId)->status(null)->one();
        }

        if (!$variant->entryId) {
            return null;
        }
        // Any status: a variant is usually kept disabled so it isn't public at
        // its own URL; it's only ever shown through the test
        return Entry::find()->id($variant->entryId)->siteId($this->siteId)->status(null)->one();
    }

    // ========================================
    // Variants (1.8.0)
    // ========================================

    /**
     * The test's variants, in order. Tests saved before 1.8.0's migration (or
     * written straight to the database) have one, from the variant columns.
     *
     * @return Variant[]
     */
    public function getVariants(): array
    {
        if ($this->variants === null) {
            $stored = $this->id ? ABTestCraft::getInstance()->variants->getStoredVariants((int) $this->id) : [];
            $this->variants = $stored ?: [$this->firstVariantFromColumns()];
        }

        // Code that sets the variant columns (from before 1.8.0, or a one-variant form) decides
        // the first variant, unless the variants were replaced as a whole
        if (!$this->variantsChanged) {
            $first = $this->variants[0];
            $first->entryId = $this->isDraftVariant() ? null : $this->variantEntryId;
            $first->draftId = $this->isDraftVariant() ? $this->variantDraftId : null;
            if (count($this->variants) === 1) {
                $first->trafficShare = $this->trafficSplit;
            }
        }

        return $this->variants;
    }

    /**
     * Replace the test's variants (saved with the test). The first one is
     * copied to the variant columns.
     *
     * @param Variant[] $variants
     */
    public function setVariants(array $variants): void
    {
        $this->variants = array_values($variants);
        $this->variantsChanged = true;
        $this->syncColumnsFromFirstVariant();
    }

    public function haveVariantsChanged(): bool
    {
        return $this->variantsChanged;
    }

    /**
     * Before saving: when only the variant columns were set (code from
     * before 1.8.0, or a one-variant form), carry them into the first
     * variant; otherwise copy the first variant into the columns
     */
    public function prepareVariantsForSave(): void
    {
        // Only one kind of variant is stored, as in the tests table: an entry test keeps no draft
        // (one it had has been let go), a draft test no entry
        if ($this->isDraftVariant()) {
            $this->variantEntryId = null;
        } else {
            $this->variantDraftId = null;
        }

        if ($this->variantsChanged) {
            $this->syncColumnsFromFirstVariant();
            return;
        }

        // (getVariants() carries the columns into the first variant)
        $this->getVariants();
    }

    public function getVariant(string $key): ?Variant
    {
        foreach ($this->getVariants() as $variant) {
            if ($variant->key === $key) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * @return string[] The variants' keys, in order
     */
    public function getVariantKeys(): array
    {
        return array_map(fn(Variant $variant) => $variant->key, $this->getVariants());
    }

    /**
     * @return string[] "control", then the variants' keys
     */
    public function getVersionKeys(): array
    {
        return [self::VARIANT_CONTROL, ...$this->getVariantKeys()];
    }

    /**
     * @return string[] Versions new visitors can be given: the original and
     *     every variant the guardrail hasn't switched off
     */
    public function getActiveVersionKeys(): array
    {
        $keys = [self::VARIANT_CONTROL];
        foreach ($this->getVariants() as $variant) {
            if (!$variant->isDisabled()) {
                $keys[] = $variant->key;
            }
        }

        return $keys;
    }

    public function isMultiVariant(): bool
    {
        return count($this->getVariants()) > 1;
    }

    /**
     * Whether a version can still be shown and counted: the original, or a
     * variant the guardrail hasn't switched off
     */
    public function isVersionActive(string $key): bool
    {
        return in_array($key, $this->getActiveVersionKeys(), true);
    }

    /**
     * Each version's share of the traffic, in percent; the original gets
     * what the variants don't
     *
     * @return array<string, int>
     */
    public function getTrafficShares(): array
    {
        $shares = [];
        foreach ($this->getVariants() as $variant) {
            $shares[$variant->key] = $variant->trafficShare;
        }

        return [self::VARIANT_CONTROL => max(0, 100 - array_sum($shares))] + $shares;
    }

    /**
     * A version's name: "Original", "Variant" (the only variant), or
     * "Variant A", "Variant B"...
     */
    public function getVersionLabel(string $key): string
    {
        if ($key === self::VARIANT_CONTROL) {
            return 'Original';
        }

        $keys = $this->getVariantKeys();
        if (count($keys) <= 1) {
            return 'Variant';
        }
        $index = array_search($key, $keys, true);

        return 'Variant ' . chr(65 + ($index === false ? (int) array_search($key, Variant::KEYS, true) : $index));
    }

    /**
     * @return array<string, string> Every version's name, by key
     */
    public function getVersionLabels(): array
    {
        $labels = [];
        foreach ($this->getVersionKeys() as $key) {
            $labels[$key] = $this->getVersionLabel($key);
        }

        return $labels;
    }

    private function firstVariantFromColumns(): Variant
    {
        return new Variant([
            'testId' => $this->id,
            'key' => Variant::KEY_FIRST,
            'entryId' => $this->isDraftVariant() ? null : $this->variantEntryId,
            'draftId' => $this->isDraftVariant() ? $this->variantDraftId : null,
            'trafficShare' => $this->trafficSplit,
            'createDraft' => $this->createVariantDraft,
        ]);
    }

    private function syncColumnsFromFirstVariant(): void
    {
        $first = $this->variants[0] ?? null;
        if ($first === null) {
            return;
        }
        $this->variantEntryId = $this->isDraftVariant() ? null : $first->entryId;
        $this->variantDraftId = $this->isDraftVariant() ? $first->draftId : null;
        $this->trafficSplit = $first->trafficShare;
    }

    /**
     * Whether a variant's draft was published to the page after the test
     * ended (the page itself now has its content)
     */
    public function wasVariantPublished(): bool
    {
        return $this->id !== null && \livehand\abtestcraft\records\ActivityRecord::find()
            ->where(['testId' => $this->id, 'type' => Activity::TYPE_VARIANT_PUBLISHED])
            ->exists();
    }

    /**
     * Another test that holds this test's (ended) variant draft now, having reused it
     */
    public function getOtherTestHoldingDraft(?string $key = null): ?Test
    {
        $variant = $key === null ? ($this->getVariants()[0] ?? null) : $this->getVariant($key);
        if (!$this->isDraftVariant() || !$variant?->draftId) {
            return null;
        }
        $other = ABTestCraft::getInstance()->variantDrafts->getTestUsingDraft($variant->draftId, $this->id);

        return $other?->locksDraft($variant->draftId) ? $other : null;
    }

    /**
     * The variant is a draft of the original page ("Change this page")
     */
    public function isDraftVariant(): bool
    {
        return $this->variantType === self::VARIANT_TYPE_DRAFT;
    }

    /**
     * Whether the test still holds its variant draft, so it can't be applied
     * or deleted in the entry editor: until the test ends, and while an ended
     * test shows the variant to everyone. Trashed tests hold it too, as they
     * can be restored.
     */
    public function locksVariantDraft(): bool
    {
        return $this->getHeldDraftIds() !== [];
    }

    /**
     * The variant drafts the test holds: all of them until it ends; after
     * that, only the winning variant's draft while it's shown
     *
     * @return int[]
     */
    public function getHeldDraftIds(): array
    {
        if (!$this->isDraftVariant()) {
            return [];
        }
        if ($this->status === self::STATUS_COMPLETED) {
            $winner = $this->serveWinner && Variant::isVariantKey($this->winnerVariant)
                ? $this->getVariant((string) $this->winnerVariant)
                : null;

            return $winner?->draftId ? [$winner->draftId] : [];
        }

        return $this->getVariantDraftIds();
    }

    /**
     * Whether the test holds this draft (see getHeldDraftIds())
     */
    public function locksDraft(int $draftId): bool
    {
        return in_array($draftId, $this->getHeldDraftIds(), true);
    }

    /**
     * @return int[] Every variant's draft (draft tests)
     */
    public function getVariantDraftIds(): array
    {
        if (!$this->isDraftVariant()) {
            return [];
        }

        return array_values(array_filter(array_map(fn(Variant $variant) => $variant->draftId, $this->getVariants())));
    }

    /**
     * Each variant draft's variant name ("Variant B"), by draft ID: null with
     * only one variant
     *
     * @return array<int, string|null>
     */
    public function getVariantDraftLabels(): array
    {
        $labels = [];
        foreach ($this->isDraftVariant() ? $this->getVariants() : [] as $variant) {
            if ($variant->draftId) {
                $labels[$variant->draftId] = $this->isMultiVariant() ? $this->getVersionLabel($variant->key) : null;
            }
        }

        return $labels;
    }

    /**
     * The variant whose draft this is
     */
    public function getVariantByDraftId(int $draftId): ?Variant
    {
        foreach ($this->getVariants() as $variant) {
            if ($variant->draftId === $draftId) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Check if test is running
     */
    public function isRunning(): bool
    {
        // A trashed test is inert even if its status is still "running":
        // no variant swapping, tracking, SEO tags or page-cache exclusion
        return $this->status === self::STATUS_RUNNING && $this->dateDeleted === null;
    }

    /**
     * Check if test is completed
     */
    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    /**
     * Check if test has been soft deleted
     */
    public function isTrashed(): bool
    {
        return $this->dateDeleted !== null;
    }

    /**
     * How long the test has been running, in seconds, leaving out time paused
     * (or in the trash). Null if it hasn't started.
     */
    public function getActiveSeconds(?DateTime $now = null): ?int
    {
        if (!$this->startedAt) {
            return null;
        }

        $end = $this->pausedAt ?? $this->endedAt ?? $now ?? new DateTime();

        return max(0, $end->getTimestamp() - $this->startedAt->getTimestamp() - $this->pausedSeconds);
    }

    /**
     * Time spent paused so far, including a pause still going on
     */
    public function getPausedSecondsTotal(?DateTime $now = null): int
    {
        $current = $this->pausedAt !== null
            ? max(0, ($now ?? new DateTime())->getTimestamp() - $this->pausedAt->getTimestamp())
            : 0;

        return $this->pausedSeconds + $current;
    }

    /**
     * "3 days", for "(3 days paused)", or null when it was paused for less than an hour
     */
    public function getPausedLabel(): ?string
    {
        $seconds = $this->getPausedSecondsTotal();

        return $seconds >= 3600 ? Activity::formatDuration($seconds) : null;
    }

    /**
     * How many days the test ran (not counting time paused), at least 1 once
     * it has started; null if it hasn't
     */
    public function getDurationDays(): ?int
    {
        $seconds = $this->getActiveSeconds();

        return $seconds === null ? null : max(1, intdiv($seconds, 86400));
    }

    /**
     * Check if test can be started (status only)
     */
    public function canStart(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_PAUSED]);
    }

    /**
     * Check if test has enabled goals configured
     */
    public function hasEnabledGoals(): bool
    {
        return !empty($this->getEnabledGoals());
    }

    /**
     * The end date must come after the start date
     */
    public function validateSchedule(string $attribute): void
    {
        if ($this->scheduledStartAt && $this->scheduledEndAt && $this->scheduledEndAt <= $this->scheduledStartAt) {
            $this->addError($attribute, 'The end date must be after the start date.');
        }
    }

    /**
     * Guardrail settings within safe ranges
     */
    public function validateGuardrail(string $attribute): void
    {
        $guardrail = $this->getGuardrail();
        if (!$guardrail['enabled']) {
            return;
        }

        if ($guardrail['drop'] < 5 || $guardrail['drop'] > 90) {
            $this->addError($attribute, 'The guardrail drop must be between 5% and 90%.');
        }
        if (!in_array($guardrail['confidence'], self::GUARDRAIL_CONFIDENCE_LEVELS, true)) {
            $this->addError($attribute, 'Choose one of the guardrail strictness levels.');
        }
        if ($guardrail['minVisitors'] < 100) {
            $this->addError($attribute, 'The guardrail needs at least 100 visitors per version before it can act.');
        }
        if ($guardrail['minConversions'] < 10) {
            $this->addError($attribute, 'The guardrail needs at least 10 control conversions before it can act.');
        }
        if (!in_array($guardrail['action'], [self::GUARDRAIL_PAUSE, self::GUARDRAIL_END], true)) {
            $this->addError($attribute, 'Choose what the guardrail does when it triggers.');
        }
        if ($guardrail['goalType'] !== null && !array_key_exists($guardrail['goalType'], Goal::getGoalTypeOptions())) {
            $this->addError($attribute, 'Choose a valid goal for the guardrail.');
        }
    }

    /**
     * Guardrail settings with defaults filled in, and typed
     *
     * @return array{enabled: bool, drop: int, goalType: ?string, confidence: float, minVisitors: int,
     *     minConversions: int, action: string}
     */
    public function getGuardrail(): array
    {
        $values = array_merge(self::GUARDRAIL_DEFAULTS, array_filter(
            $this->guardrail ?? [],
            fn($value) => $value !== null && $value !== ''
        ));

        return [
            'enabled' => (bool) $values['enabled'],
            'drop' => (int) $values['drop'],
            'goalType' => $values['goalType'] ? (string) $values['goalType'] : null,
            'confidence' => (float) $values['confidence'],
            'minVisitors' => (int) $values['minVisitors'],
            'minConversions' => (int) $values['minConversions'],
            'action' => (string) $values['action'],
        ];
    }

    /**
     * The goal the guardrail watches: its own choice, or the primary goal
     */
    public function getGuardrailGoalType(): ?string
    {
        return $this->getGuardrail()['goalType'] ?? $this->primaryGoalType;
    }

    /**
     * Whether a completed test is showing its variant to everyone
     */
    public function isServingWinner(): bool
    {
        return $this->status === self::STATUS_COMPLETED
            && $this->serveWinner
            && Variant::isVariantKey($this->winnerVariant)
            && $this->dateDeleted === null;
    }

    /**
     * Whether the test is limited to some visitors
     */
    public function isTargeted(): bool
    {
        return !VisitorGroups::isEveryone($this->targeting);
    }

    /**
     * Who the test is for, in words ("Mobile visitors from the spring-sale
     * campaign"), or null when everyone is in it
     */
    public function getTargetingDescription(): ?string
    {
        return VisitorGroups::describe($this->targeting);
    }

    /**
     * Short label for the Tests list ("Mobile only"), or null
     */
    public function getTargetingLabel(): ?string
    {
        return VisitorGroups::shortLabel($this->targeting);
    }

    /**
     * Whether a completed test is showing its winner only to the visitors it
     * was tested on (rather than to everyone)
     */
    public function isServingWinnerToGroup(): bool
    {
        return $this->isServingWinner() && $this->serveWinnerToGroup && $this->isTargeted();
    }

    /**
     * Whether click, form and custom goals count on any page of the site
     */
    public function countsGoalsAnywhere(): bool
    {
        return $this->goalScope === self::GOAL_SCOPE_ANY;
    }

    /**
     * Whether the test predates the "Count goals on" setting
     */
    public function hasLegacyGoalScope(): bool
    {
        return $this->goalScope === null;
    }

    /**
     * Label of the goal results are judged on
     */
    public function getPrimaryGoalLabel(): string
    {
        if ($this->primaryGoalType === null) {
            return 'Any goal';
        }

        return Goal::getGoalTypeOptions()[$this->primaryGoalType]['label'] ?? ucfirst($this->primaryGoalType);
    }

    /**
     * Check if test is ready to start (status + goals)
     */
    public function isReadyToStart(): bool
    {
        return $this->canStart() && $this->hasEnabledGoals();
    }

    /**
     * Check if test can be paused
     */
    public function canPause(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    /**
     * Get available goal types
     */
    public static function getGoalTypes(): array
    {
        return [
            self::GOAL_PHONE => 'Phone Click (tel: links)',
            self::GOAL_FORM => 'Form Submission',
            self::GOAL_PAGE => 'Page Visit',
            self::GOAL_EMAIL => 'Email Click (mailto: links)',
            self::GOAL_DOWNLOAD => 'File Download',
        ];
    }

    /**
     * Get available statuses
     */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_RUNNING => 'Running',
            self::STATUS_PAUSED => 'Paused',
            self::STATUS_COMPLETED => 'Completed',
        ];
    }

    /**
     * Get all goals for this test
     *
     * @return Goal[]
     */
    public function getGoals(): array
    {
        if (!$this->id) {
            return [];
        }

        return ABTestCraft::getInstance()->goals->getGoalsByTestId($this->id);
    }

    /**
     * Get enabled goals for this test
     *
     * @return Goal[]
     */
    public function getEnabledGoals(): array
    {
        if (!$this->id) {
            return [];
        }

        return ABTestCraft::getInstance()->goals->getEnabledGoalsByTestId($this->id);
    }

    /**
     * Check if test has any goals configured
     */
    public function hasGoals(): bool
    {
        return !empty($this->getGoals());
    }

    /**
     * Get goals configuration for JavaScript tracking
     */
    public function getGoalsJsConfig(): array
    {
        if (!$this->id) {
            return [];
        }

        return ABTestCraft::getInstance()->goals->getGoalsJsConfig($this->id);
    }
}
