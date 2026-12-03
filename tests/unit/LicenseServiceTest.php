<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use craft\enums\LicenseKeyStatus;
use livehand\abtestcraft\services\LicenseService;

/**
 * Unit tests for LicenseService
 *
 * getStatus() is stubbed so license states can be tested without Craft's
 * plugin service or a Plugin Store connection.
 */
class LicenseServiceTest extends Unit
{
    public function testIsTrialAndHasIssues(): void
    {
        $trial = $this->serviceWithStatus(LicenseKeyStatus::Trial);
        $this->assertTrue($trial->isTrial());
        $this->assertFalse($trial->hasIssues());

        $invalid = $this->serviceWithStatus(LicenseKeyStatus::Invalid);
        $this->assertFalse($invalid->isTrial());
        $this->assertTrue($invalid->hasIssues());
    }

    private function serviceWithStatus(LicenseKeyStatus $status): LicenseService
    {
        return new class ($status) extends LicenseService {
            public function __construct(private LicenseKeyStatus $stubStatus)
            {
                parent::__construct();
            }

            public function getStatus(): LicenseKeyStatus
            {
                return $this->stubStatus;
            }
        };
    }
}
