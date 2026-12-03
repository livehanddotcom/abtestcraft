<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\LicenseService;

/**
 * The note on the Tests page when a newer version of ABTestCraft is out,
 * read from the update info Craft already saved
 */
class UpdateNoteIntegrationTest extends Unit
{
    /** Where Craft saves its license server's answers (App::CACHE_KEY_LICENSE_INFO, which Craft 5.0 lacks) */
    private const LICENSE_INFO_CACHE_KEY = 'licenseInfo';

    protected function _after(): void
    {
        Craft::$app->getCache()->delete(self::LICENSE_INFO_CACHE_KEY);
        Craft::$app->getUpdates()->cacheUpdates([]);
        Craft::$app->getCache()->delete(Craft::$app->getUpdates()->cacheKey);
        $this->forgetLicenseStatus();
    }

    public function testTheUpdateNoteOffersANewerVersion(): void
    {
        $license = ABTestCraft::getInstance()->license;
        $this->craftLicenseStatus('valid');

        // The license covers it: just update
        $this->craftUpdateInfo('eligible', ['9.2.0', '9.1.0']);
        $notice = $license->getUpdateNotice();
        $this->assertNotNull($notice);
        $this->assertSame(LicenseService::UPDATE_NOTICE_UPDATE, $notice['kind']);
        $this->assertSame('9.2.0', $notice['version']);
        $this->assertSame(2, $notice['count']);
        $this->assertFalse($notice['critical']);
        $this->assertNull($notice['renewUrl']);
        $this->assertStringContainsString('utilities/updates', $notice['notesUrl']);

        // A critical fix is called out
        $this->craftUpdateInfo('eligible', ['9.2.0', '9.1.0'], critical: '9.1.0');
        $this->assertTrue($license->getUpdateNotice()['critical'] ?? null);

        // The year of updates has ended: renew to get it
        $this->craftUpdateInfo('expired', ['9.2.0', '9.1.0']);
        $notice = $license->getUpdateNotice();
        $this->assertSame(LicenseService::UPDATE_NOTICE_RENEW, $notice['kind'] ?? null);
        $this->assertStringContainsString('99', $notice['price']);
        $this->assertSame('https://console.craftcms.com/renew/abtestcraft', $notice['renewUrl']);

        // No newer version
        $this->craftUpdateInfo('eligible', []);
        $this->assertNull($license->getUpdateNotice());

        // A trial gets Craft's trial notices instead
        $this->craftUpdateInfo('eligible', ['9.2.0']);
        $this->craftLicenseStatus('trial');
        $this->assertNull($license->getUpdateNotice());

        // Craft hasn't checked for updates: the note never asks Craft's servers itself
        $this->craftLicenseStatus('valid');
        Craft::$app->getUpdates()->cacheUpdates([]);
        Craft::$app->getCache()->delete(Craft::$app->getUpdates()->cacheKey);
        $this->assertNull($license->getUpdateNotice());
    }

    public function testAnAdminCanHideTheUpdateNoteUntilTheNextVersion(): void
    {
        $license = ABTestCraft::getInstance()->license;
        $previous = Craft::$app->getUser()->getIdentity();
        $admin = \craft\elements\User::find()->admin()->status(null)->one();
        if (!$admin) {
            $this->markTestSkipped('Needs an admin user');
        }
        Craft::$app->getUser()->setIdentity($admin);
        $this->craftLicenseStatus('valid');

        try {
            $this->craftUpdateInfo('eligible', ['9.2.0']);
            $notice = $license->getUpdateNoticeForCurrentUser();
            $this->assertSame('9.2.0', $notice['version'] ?? null);
            $config = Craft::$app->getConfig()->getGeneral();
            $this->assertSame($config->allowUpdates && $config->allowAdminChanges, $notice['canUpdate']);

            $license->hideUpdateNotice();
            $this->assertNull($license->getUpdateNoticeForCurrentUser(), 'Hidden for 9.2.0');

            $this->craftUpdateInfo('expired', ['9.3.0', '9.2.0']);
            $this->assertSame('9.3.0', $license->getUpdateNoticeForCurrentUser()['version'] ?? null, 'Back for 9.3.0');
        } finally {
            Craft::$app->getUsers()->saveUserPreferences($admin, ['abtestcraftUpdateNoteHiddenFor' => null]);
            Craft::$app->getUser()->setIdentity($previous);
        }
    }

    /**
     * What Craft saves from its license server's answer
     */
    private function craftLicenseStatus(string $status): void
    {
        $info = Craft::$app->getCache()->get(self::LICENSE_INFO_CACHE_KEY) ?: [];
        $info['plugin-abtestcraft'] = ['id' => 1, 'edition' => 'standard', 'status' => $status, 'timestamp' => time()];
        Craft::$app->getCache()->set(self::LICENSE_INFO_CACHE_KEY, $info);
        $this->forgetLicenseStatus();
    }

    /**
     * The license service remembers the status for the rest of a web request
     */
    private function forgetLicenseStatus(): void
    {
        (fn() => $this->status = null)->call(ABTestCraft::getInstance()->license);
    }

    /**
     * What Craft saves from its daily update check, for ABTestCraft
     *
     * @param string[] $versions Newer releases, newest first
     */
    private function craftUpdateInfo(string $status, array $versions, ?string $critical = null): void
    {
        Craft::$app->getUpdates()->cacheUpdates([
            'cms' => ['packageName' => 'craftcms/cms'],
            'plugins' => [
                'abtestcraft' => [
                    'packageName' => 'livehand/abtestcraft',
                    'status' => $status,
                    'renewalPrice' => 99.0,
                    'renewalCurrency' => 'USD',
                    'renewalUrl' => 'https://console.craftcms.com/renew/abtestcraft',
                    'releases' => array_map(
                        fn(string $v) => ['version' => $v, 'notes' => "Release $v", 'critical' => $v === $critical],
                        $versions,
                    ),
                ],
            ],
        ]);
    }
}
