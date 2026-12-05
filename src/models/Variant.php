<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use craft\base\Model;
use DateTime;

/**
 * One of a test's variants (1.8.0: a test can have up to three).
 *
 * The first variant's key is "variant", the key every test has used since
 * 1.0.0 (cookies, daily stats, group stats, winnerVariant and history all
 * store it), so tests from before 1.8.0 need nothing rewritten. Further
 * variants are "variant2" and "variant3". The original page is "control".
 */
class Variant extends Model
{
    public const KEY_FIRST = 'variant';

    /** Every key a variant can have, in order */
    public const KEYS = ['variant', 'variant2', 'variant3'];

    public ?int $id = null;
    public ?int $testId = null;
    public string $key = self::KEY_FIRST;
    public int $sortOrder = 0;

    /** @var int|null Another entry ("Use a different entry" tests) */
    public ?int $entryId = null;

    /** @var int|null A draft of the original page ("Change this page" tests) */
    public ?int $draftId = null;

    /** @var int Percentage of visitors who get this variant */
    public int $trafficShare = 50;

    /** @var DateTime|null When the safety guardrail switched this variant off */
    public ?DateTime $disabledAt = null;
    public ?string $disabledReason = null;

    /** @var bool Create a draft of the original page for this variant when the test is saved */
    public bool $createDraft = false;

    public function isDisabled(): bool
    {
        return $this->disabledAt !== null;
    }

    /**
     * Whether a string is a variant key (not "control")
     */
    public static function isVariantKey(?string $key): bool
    {
        return $key !== null && in_array($key, self::KEYS, true);
    }
}
