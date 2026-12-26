<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use Craft;
use craft\helpers\Queue as QueueHelper;
use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;

/**
 * Brings what was edited on a tested page while ABTestCraft was switched off into its tests' variants (see
 * VariantDraftsService::catchUpWithPages). If it fails, a new job tries again: the page may be being saved just then,
 * or the database busy. Craft's own way to retry a job would keep all others waiting for minutes on a site without a
 * queue worker.
 */
class UpdateVariantDraftsJob extends BaseJob
{
    private const ATTEMPTS = 3;

    /** Seconds until the next attempt */
    private const RETRY_DELAY = 60;

    public int $pageId;

    public int $attempt = 1;

    public function execute($queue): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('abtestcraft')) {
            // Switched off again: switching it on queues this again
            return;
        }
        try {
            ABTestCraft::getInstance()->variantDrafts->catchUpWithPage($this->pageId);
        } catch (\Throwable $e) {
            if ($this->attempt >= self::ATTEMPTS) {
                throw $e;
            }
            Craft::warning("ABTestCraft: Trying again later: {$e->getMessage()}", __METHOD__);
            QueueHelper::push(
                new self(['pageId' => $this->pageId, 'attempt' => $this->attempt + 1]),
                delay: self::RETRY_DELAY,
            );
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Updating A/B test variants with their page’s changes';
    }
}
