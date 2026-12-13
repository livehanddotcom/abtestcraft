<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use craft\queue\BaseJob;
use livehand\abtestcraft\records\ActivityRecord;
use livehand\abtestcraft\records\TestRecord;

/**
 * Adds an item to a test's history that couldn't be added when it happened, because the table was locked
 * (see ActivityService::record)
 */
class RecordActivityJob extends BaseJob
{
    /** @var array<string, mixed> The history item's columns */
    public array $attributes = [];

    public function execute($queue): void
    {
        // Deleted for good meanwhile, its history with it
        if (!TestRecord::find()->where(['id' => $this->attributes['testId'] ?? 0])->exists()) {
            return;
        }
        $record = new ActivityRecord();
        $record->setAttributes($this->attributes, false);
        $record->save(false);
    }

    protected function defaultDescription(): ?string
    {
        return 'Adding to an A/B test’s history';
    }
}
