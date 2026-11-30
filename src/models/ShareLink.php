<?php

declare(strict_types=1);

namespace livehand\abtestcraft\models;

use craft\base\Model;
use DateTime;

/**
 * A link that lets someone without control panel access preview a test's
 * versions (TYPE_PREVIEW) or read its results (TYPE_REPORT)
 */
class ShareLink extends Model
{
    public const TYPE_PREVIEW = 'preview';
    public const TYPE_REPORT = 'report';

    /** Choices offered when creating a link, in days (null = no expiry) */
    public const EXPIRY_OPTIONS = [1, 7, 30, 90, null];

    public ?int $id = null;
    public ?int $testId = null;
    public string $type = self::TYPE_PREVIEW;
    public string $token = '';
    public ?string $label = null;
    public ?DateTime $expiresAt = null;
    public ?DateTime $lastUsedAt = null;
    public ?int $createdById = null;
    public ?DateTime $dateCreated = null;

    public function isExpired(): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= new DateTime();
    }

    public function isPreview(): bool
    {
        return $this->type === self::TYPE_PREVIEW;
    }

    public function isReport(): bool
    {
        return $this->type === self::TYPE_REPORT;
    }
}
