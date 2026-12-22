<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\EdgeSync;

/** Brings the Worker and its routes at Cloudflare in step with the running tests */
class SyncCloudflareJob extends BaseJob
{
    public function execute($queue): void
    {
        try {
            foreach ((new EdgeSync(ABTestCraft::getInstance()))->sync() as $line) {
                Craft::info("ABTestCraft Cloudflare: $line", 'abtestcraft');
            }
        } catch (CloudflareException $e) {
            // Kept for the settings page and tried again later, so the queue isn't left with a failed job
            Craft::warning('ABTestCraft Cloudflare: ' . $e->getMessage(), 'abtestcraft');
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('abtestcraft', 'Updating Cloudflare for tested pages');
    }
}
