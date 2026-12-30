<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;

/**
 * Checks that Cloudflare keeps a tested page's copies, and keeps its versions apart (cloudflare\Check)
 */
class CheckCloudflareJob extends BaseJob
{
    public string $address = '';

    public function execute($queue): void
    {
        // (It can have waited in the queue since)
        if (Connection::since(Address::host($this->address)) !== null) {
            ABTestCraft::getInstance()->cloudflareCheck->run($this->address);
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Checking Cloudflare for an A/B test';
    }
}
