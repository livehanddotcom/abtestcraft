<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;
use yii\queue\RetryableJobInterface;

/**
 * Brings what was edited on a tested page while ABTestCraft was switched off into its tests' variants (see
 * VariantDraftsService::catchUpWithPages). The queue tries it again if it fails: the page may be being saved just then,
 * or the database busy.
 */
class UpdateVariantDraftsJob extends BaseJob implements RetryableJobInterface
{
    public int $pageId;

    public function execute($queue): void
    {
        ABTestCraft::getInstance()->variantDrafts->catchUpWithPage($this->pageId);
    }

    /** How long it may take, in seconds, and how long after a failure it's tried again */
    public function getTtr(): int
    {
        return 300;
    }

    /**
     * @param int $attempt
     * @param \Throwable $error
     */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < 3;
    }

    protected function defaultDescription(): ?string
    {
        return 'Updating A/B test variants with their page’s changes';
    }
}
