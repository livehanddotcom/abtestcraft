<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Setup;

/**
 * Checks that Cloudflare keeps a tested page's copies, and keeps its versions apart (cloudflare\Check). Before that,
 * the list of tested pages there is renewed, if it isn't right and there's a token for it.
 */
class CheckCloudflareJob extends BaseJob
{
    public string $address = '';

    public function execute($queue): void
    {
        $host = Address::host($this->address);
        // (It can have waited in the queue since)
        if (Connection::since($host) === null) {
            return;
        }
        $check = ABTestCraft::getInstance()->cloudflareCheck;
        Setup::renewList($host) ? $check->runAll([$host => $this->address]) : $check->run($this->address);
    }

    protected function defaultDescription(): ?string
    {
        return 'Checking Cloudflare for an A/B test';
    }
}
