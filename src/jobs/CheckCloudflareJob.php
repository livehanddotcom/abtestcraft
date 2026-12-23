<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;

/**
 * Checks that Cloudflare keeps a tested page's copies, and keeps its versions apart (EdgeCheck)
 */
class CheckCloudflareJob extends BaseJob
{
    public string $address = '';

    public function execute($queue): void
    {
        if (ABTestCraft::getInstance()->edgeCopies->isOn()) {
            ABTestCraft::getInstance()->edgeCheck->run($this->address);
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Checking Cloudflare for an A/B test';
    }
}
