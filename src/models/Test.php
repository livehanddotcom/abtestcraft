<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use Craft;
use craft\base\Model;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\DraftQuery;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\helpers\SiteTime;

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

    /**
     * @var bool Create the first variant's draft when this test is saved (set when someone chooses to;
     * not stored). Without it, saving a test whose draft is gone (published or deleted) leaves it gone.
     */
    public bool $createVariantDraft = false;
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

    /**
     * The most characters in the hypothesis, variant changes and learnings (and
     * a History note): fits MySQL's text column (64 KB) whatever the characters
     */
    public const MAX_TEXT_LENGTH = 16000;

    /** @var Variant[]|null Loaded on demand (see getVariants()) */
    private ?array $variants = null;

    /** What people choose for a test. (The rest is its state, which is read again before every change.) */
    private const SETTINGS = [
        'siteId', 'name', 'handle', 'hypothesis', 'variantDescription', 'learnings', 'controlEntryId', 'variantType',
        'goalType', 'goalValue', 'primaryGoalType', 'scheduledStartAt', 'scheduledEndAt', 'whenWinnerFound',
        'guardrail', 'targeting', 'goalScope',
    ];

    /** @var array<string, mixed>|null The settings as they were read or last saved (null: not from the database) */
    private ?array $storedSettings = null;

    /** @var array<string, array<string, mixed>>|null Its variants likewise, by key (null: not read) */
    private ?array $storedVariants = null;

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

    /**
     * The text without Unicode's direction embedding, override and isolate
     * characters (U+202A–U+202E, U+2066–U+2069), which reverse or reorder the
     * text after them, beyond the name itself (the rest of an email's line).
     * Right-to-left names are unaffected: they don't need these.
     */
    public static function withoutDirectionOverrides(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? $value;
    }

    public function defineRules(): array
    {
        return [
            [['name', 'handle', 'controlEntryId', 'goalType'], 'required'],
            [['variantType'], 'in', 'range' => [self::VARIANT_TYPE_ENTRY, self::VARIANT_TYPE_DRAFT]],
            // The variants' errors go under each variant's own field (variantEntries_<key>), the drafts'
            // under variantDraftIds and the split's under trafficShares
            [['variantDraftIds'], 'validateVariantDraft', 'skipOnEmpty' => false],
            // Names show in lists and email subjects: an override character would reverse the text after it
            [['name'], 'filter', 'filter' => [self::class, 'withoutDirectionOverrides'], 'skipOnEmpty' => true],
            [['name', 'handle'], 'string', 'max' => 255],
            [['hypothesis', 'variantDescription', 'learnings'], 'string', 'max' => self::MAX_TEXT_LENGTH],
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
            [['trafficShares'], 'validateVariants', 'skipOnEmpty' => false],
            [
                ['handle'],
                'match',
                'pattern' => self::HANDLE_PATTERN,
                'message' => 'Handle must start with a lowercase letter and contain only letters, numbers, ' .
                    'and hyphens (e.g. homepageHero or homepage-hero).',
            ],
        ];
    }

    /**
     * A chosen variant draft must be a draft of this test's original page, and
     * while the test holds it, not the variant of another test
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
            if (!$this->locksDraft($variant->draftId)) {
                // An ended test's, a regular draft since: a new test may be using it, which is no reason to refuse
                // what's still changed in this one (its learnings)
                continue;
            }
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
            // As the form labels it, so "Original Page cannot be blank." names the field you see
            'controlEntryId' => 'Original Page',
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
     * How publishing could move the page, take it offline or undo edits of it. Checked again on submit.
     * The words go into single-quoted JavaScript strings in the results page.
     */
    public function getDraftPublishWarning(?Entry $draft): string
    {
        if (!$draft) {
            return '';
        }
        $warnings = [];
        // A draft can still have the old URI even after a slug edit or a move in a structure.
        $sites = (new Query())->from(['draft' => '{{%elements_sites}}'])
            ->select([
                'page.siteId', 'page.slug', 'page.uri', 'page.enabled',
                'newSlug' => 'draft.slug', 'newEnabled' => 'draft.enabled',
            ])
            ->innerJoin(['page' => '{{%elements_sites}}'], '[[page.siteId]] = [[draft.siteId]]')
            ->innerJoin(['site' => '{{%sites}}'], '[[site.id]] = [[draft.siteId]]')
            ->where([
                'draft.elementId' => $draft->id, 'page.elementId' => $this->controlEntryId, 'site.dateDeleted' => null,
            ])
            ->all();
        $disabledHere = $disabledElsewhere = $slugChanged = false;
        foreach ($sites as $site) {
            if ($site['enabled'] && !$site['newEnabled']) {
                if ((int) $site['siteId'] === (int) $draft->siteId) {
                    $disabledHere = true;
                } else {
                    $disabledElsewhere = true;
                }
            }
            if ($site['uri'] !== null && $site['slug'] !== $site['newSlug']) {
                $slugChanged = true;
            }
        }
        if (!$draft->enabled) {
            $warnings[] = 'This draft is disabled on all sites. Publishing it can take the page offline.';
        } else {
            if ($disabledHere) {
                $warnings[] = 'This draft is disabled on this site. Publishing it can take the page offline.';
            }
            if ($disabledElsewhere) {
                $warnings[] = 'This draft is disabled on another site. Publishing it can take the page offline there.';
            }
        }
        $now = time();
        if ($draft->expiryDate && $draft->expiryDate->getTimestamp() <= $now) {
            $warnings[] = 'This draft has expired. Publishing it can take the page offline.'
                . ' Check its expiry date first.';
        } elseif ($draft->postDate && $draft->postDate->getTimestamp() > $now) {
            $warnings[] = 'The post date of this draft is in the future.'
                . ' Publishing it takes the page offline until then. Check the date first.';
        }

        $page = $draft->structureId ? $this->getControlEntry() : null;
        if ($slugChanged || ($page && (int) $draft->getParentId() !== (int) $page->getParentId())) {
            $warnings[] = 'This draft changes the slug or parent. Publishing it may change the page address.'
                . ' Check redirects, links and Page Visits goals first.';
        }
        if ($this->isAnyOfAnotherType([(int) $draft->draftId])) {
            $warnings[] = 'This draft has another entry type than the page. Edits made to the page during the test can'
                . ' be missing from it, and publishing it undoes them. Compare the two first.';
        }

        return implode(' ', $warnings);
    }

    /**
     * Whether any of the drafts has another entry type than the page. Craft merges fields by their place in the type's
     * layout, so such a draft only gets what's changed in the page's title and blocks (R45-E1-6)
     *
     * @param int[]|null $draftIds Or those of all variants
     */
    public function isAnyOfAnotherType(?array $draftIds = null): bool
    {
        return (new Query())
            ->from(['draft' => Table::ELEMENTS])
            ->innerJoin(['its' => Table::ENTRIES], '[[its.id]] = [[draft.id]]')
            ->innerJoin(['page' => Table::ENTRIES], '[[page.id]] = [[draft.canonicalId]]')
            ->where(['draft.draftId' => $draftIds ?? $this->getVariantDraftIds()])
            ->andWhere('[[its.typeId]] <> [[page.typeId]]')
            ->exists();
    }

    /** Whether the original page is on other sites too, where publishing its variant draft changes it as well */
    public function isPageOnSeveralSites(): bool
    {
        // A deleted site's rows stay until Craft empties its trash
        return $this->controlEntryId && (new Query())->from(['page' => '{{%elements_sites}}'])
            ->innerJoin(['site' => '{{%sites}}'], '[[site.id]] = [[page.siteId]]')
            ->where(['page.elementId' => $this->controlEntryId, 'site.dateDeleted' => null])->count() > 1;
    }

    /**
     * Whether the original page still exists, but not on the test's site (switched off for it, not deleted)
     */
    public function isControlOffSite(): bool
    {
        return $this->controlEntryId
            && !$this->getControlEntry()
            && Entry::find()->id($this->controlEntryId)->site('*')->status(null)->exists();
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
            foreach ($variants as $variant) {
                // Shown under that variant's own field in the form
                $field = 'variantEntries_' . $variant->key;
                $label = $this->getVersionLabel($variant->key);
                if (!$variant->entryId) {
                    // Required before the test starts: once started, a variant entry deleted for good (the
                    // database sets it to null) mustn't stop the test being paused, ended or its learnings saved
                    if ($this->status === self::STATUS_DRAFT) {
                        $this->addError($field, "Choose an entry for {$label}.");
                    }
                    continue;
                }
                $onSite = Entry::find()->id($variant->entryId)->siteId($this->siteId)->status(null)->exists();
                if (!$onSite) {
                    // Likewise once started: a variant page moved to the trash (it keeps its ID) mustn't
                    // stop the test being paused or ended
                    if ($this->status === self::STATUS_DRAFT) {
                        $this->addError($field, "Choose an entry for {$label} from this test's site.");
                    }
                    continue;
                }
                $isDescendant = $this->controlEntryId && Entry::find()
                    ->descendantOf($this->controlEntryId)
                    ->id($variant->entryId)
                    ->siteId($this->siteId)
                    ->status(null)
                    ->exists();
                if ($isDescendant) {
                    // Only before it starts (variants are fixed then): a variant page moved under the
                    // original later mustn't stop the test being paused (by the guardrail too) or ended
                    if ($this->status === self::STATUS_DRAFT) {
                        $this->addError($field, "{$label} can't be a child page of the original.");
                    }
                    continue;
                }
                $taken = [$this->controlEntryId, ...$seen];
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
            $query = new DraftQuery(Entry::class);

            return $query->draftId($variant->draftId)->siteId($this->siteId)->status(null)->one();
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
     * The test's variants, in order (a new test has one, with no page yet)
     *
     * @return Variant[]
     */
    public function getVariants(): array
    {
        if ($this->variants === null) {
            $stored = $this->id ? ABTestCraft::getInstance()->variants->getStoredVariants((int) $this->id) : [];
            if ($stored !== []) {
                $this->setStoredVariants($stored);

                return $stored;
            }
            $this->variants = [new Variant([
                'testId' => $this->id,
                'key' => Variant::KEY_FIRST,
                'createDraft' => $this->createVariantDraft,
            ])];
        }

        return $this->variants;
    }

    /**
     * The first variant ("Variant", or "Variant A" with several)
     */
    public function getFirstVariant(): Variant
    {
        return $this->getVariants()[0] ?? new Variant(['testId' => $this->id]);
    }

    /**
     * Replace the test's variants (saved with the test)
     *
     * @param Variant[] $variants
     */
    public function setVariants(array $variants): void
    {
        $this->variants = array_values($variants);
    }

    /**
     * The variants as they're stored now
     *
     * @param Variant[] $variants
     */
    public function setStoredVariants(array $variants): void
    {
        $this->setVariants($variants);
        $this->storedVariants = self::variantValues($variants);
    }

    /**
     * Whether this copy's variants were changed since they were read
     */
    public function hasChangedVariants(): bool
    {
        return $this->variants !== null
            && ($this->storedVariants === null || $this->storedVariants !== self::variantValues($this->variants));
    }

    /**
     * Note that this is how the test is stored now: read just now, or saved
     */
    public function rememberStored(): void
    {
        $this->storedSettings = $this->settingValues();
        $this->storedVariants = $this->variants !== null ? self::variantValues($this->variants) : null;
    }

    /**
     * Take the settings as they're stored now, except those changed in this copy since it was read. Saving it then
     * makes this copy's change, and nothing else: a check that had read the test before someone saved its settings
     * put the old name, split and end time back.
     */
    public function takeStoredSettings(self $stored): void
    {
        if ($this->storedSettings === null) {
            // Not read from the database: everything in it is meant
            return;
        }
        $current = $this->settingValues();
        foreach (self::SETTINGS as $name) {
            if ($current[$name] === $this->storedSettings[$name]) {
                $this->$name = $stored->$name;
            }
        }
        $this->storedSettings = $stored->settingValues();
    }

    /**
     * @return array<string, mixed> The settings, to compare later (dates as timestamps: one can be changed in place)
     */
    private function settingValues(): array
    {
        $values = [];
        foreach (self::SETTINGS as $name) {
            $values[$name] = $this->$name instanceof DateTime ? $this->$name->getTimestamp() : $this->$name;
        }

        return $values;
    }

    /**
     * @param Variant[] $variants
     * @return array<string, array<string, mixed>> What's stored of them, by key
     */
    private static function variantValues(array $variants): array
    {
        $values = [];
        foreach ($variants as $variant) {
            $values[$variant->key] = [
                'entryId' => $variant->entryId,
                'draftId' => $variant->draftId,
                'trafficShare' => $variant->trafficShare,
                'disabledAt' => $variant->disabledAt?->getTimestamp(),
                'disabledReason' => $variant->disabledReason,
                // (not stored: a draft still to be made for it)
                'createDraft' => $variant->createDraft,
            ];
        }

        return $values;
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

    // ========================================
    // Deprecated (the tests table's columns until 1.9.0)
    // ========================================

    /**
     * The first variant's entry ID (null for a "Change this page" test)
     *
     * @deprecated in 1.9.0. Use `getVariants()` (each variant's `entryId`) or `getVariantEntry()`.
     */
    public function getVariantEntryId(): ?int
    {
        self::logDeprecated('variantEntryId', 'test.getVariants() (each variant’s entryId) or test.getVariantEntry()');

        return $this->isDraftVariant() ? null : $this->getFirstVariant()->entryId;
    }

    /**
     * The first variant's draft ID (Craft's draft ID, for a "Change this page" test)
     *
     * @deprecated in 1.9.0. Use `getVariants()` (each variant's `draftId`) or `getVariantEntry()`.
     */
    public function getVariantDraftId(): ?int
    {
        self::logDeprecated('variantDraftId', 'test.getVariants() (each variant’s draftId) or test.getVariantEntry()');

        return $this->isDraftVariant() ? $this->getFirstVariant()->draftId : null;
    }

    /**
     * The first variant's share of the traffic, in percent
     *
     * @deprecated in 1.9.0. Use `getTrafficShares()`.
     */
    public function getTrafficSplit(): int
    {
        self::logDeprecated('trafficSplit', 'test.getTrafficShares()');

        return $this->getFirstVariant()->trafficShare;
    }

    private static function logDeprecated(string $property, string $instead): void
    {
        Craft::$app->getDeprecator()->log(
            "abtestcraft.Test.{$property}",
            "ABTestCraft: `test.{$property}` is deprecated and will be removed in 2.0. Use {$instead} instead."
        );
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
     * How to publish a draft this test holds, for what Craft and the entry editor say, by the test's state: one
     * sentence, without "the draft" named (the caller does)
     */
    public function getDraftReleaseAdvice(): string
    {
        $pick = $this->isMultiVariant()
            ? 'choose it as the winner, then “Publish it”'
            : 'choose “Variant wins, publish it”';

        return match (true) {
            $this->isTrashed() && $this->status === self::STATUS_DRAFT => 'The test is in ABTestCraft’s trash: to use '
                . 'it as a regular draft, delete the test there for good (its drafts are kept as regular drafts).',
            $this->isTrashed() => 'To publish it, restore the test from ABTestCraft’s trash and end it, '
                . 'or delete the test there for good (its drafts are kept as regular drafts).',
            $this->status === self::STATUS_COMPLETED => 'To publish it, use “Publish” on the test’s results page.',
            $this->status === self::STATUS_DRAFT => 'The test hasn’t started: to use it as a regular draft, choose '
                . 'another draft for the variant in the test’s settings, or delete the test.',
            default => "To publish it, end the test and {$pick}.",
        };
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
     * Seconds from one time to another by the site's clock, for time paused:
     * paused from noon to noon over a clock change is 2 days, not an hour more
     * or less, so the day count doesn't take the clock change off a second time
     */
    public static function siteClockSeconds(DateTime $from, DateTime $to): int
    {
        // PHP's own time zone without the app, in unit tests
        $timeZone = SiteTime::zone();
        $clockChange = $timeZone->getOffset($to) - $timeZone->getOffset($from);

        return max(0, $to->getTimestamp() - $from->getTimestamp() + $clockChange);
    }

    /**
     * Time spent paused so far, including a pause still going on
     */
    public function getPausedSecondsTotal(?DateTime $now = null): int
    {
        $current = $this->pausedAt !== null
            ? self::siteClockSeconds($this->pausedAt, $now ?? new DateTime())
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
        $days = $this->getActiveDays();

        return $days === null ? null : max(1, $days);
    }

    /**
     * Whole days the test has run, not counting time paused, by the site's
     * clock: started at 10:00 the day before the clocks go forward, it has run
     * 7 days at 10:00 a week later, though that week is an hour short. Time
     * paused is kept by the site's clock too (see siteClockSeconds). Null if
     * it hasn't started.
     */
    public function getActiveDays(?DateTime $now = null): ?int
    {
        $seconds = $this->getActiveSeconds($now);
        if ($seconds === null || $this->startedAt === null) {
            return null;
        }

        $end = $this->pausedAt ?? $this->endedAt ?? $now ?? new DateTime();
        // The site's clock, whoever is looking (PHP's own time zone without the app, in unit tests)
        $timeZone = SiteTime::zone();
        $clockChange = $timeZone->getOffset($end) - $timeZone->getOffset($this->startedAt);

        return intdiv(max(0, $seconds + $clockChange), 86400);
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
     * Goals from a form that didn't save, shown again in place of the stored ones
     *
     * @var Goal[]|null
     */
    private ?array $postedGoals = null;

    /**
     * Show these goals (from a form that didn't save) in place of the stored ones
     *
     * @param Goal[] $goals
     */
    public function setPostedGoals(array $goals): void
    {
        $this->postedGoals = $goals;
    }

    /**
     * Get all goals for this test
     *
     * @return Goal[]
     */
    public function getGoals(): array
    {
        if ($this->postedGoals !== null) {
            return $this->postedGoals;
        }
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
     *
     * @param Goal[]|null $goals The enabled goals, when they're loaded already
     */
    public function getGoalsJsConfig(?array $goals = null): array
    {
        if (!$this->id) {
            return [];
        }

        return ABTestCraft::getInstance()->goals->getGoalsJsConfig($this->id, $goals);
    }
}
