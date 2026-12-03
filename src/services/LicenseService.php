<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\enums\LicenseKeyStatus;
use craft\helpers\Update as UpdateHelper;
use craft\helpers\UrlHelper;
use craft\models\Update;

/**
 * License service - checks plugin license status, and the update note
 *
 * Don't add checks for whether the site is live, or pause or block tests over
 * a missing license: Pixel & Tonic said no (2026-12), as it runs counter to
 * how the Plugin Store works. Craft's own trial notices handle that.
 */
class LicenseService extends Component
{
    private const PLUGIN_HANDLE = 'abtestcraft';

    /** User preference: the version whose update note the user hid */
    private const UPDATE_NOTICE_HIDDEN_PREFERENCE = 'abtestcraftUpdateNoteHiddenFor';

    /** Kinds of update note (getUpdateNotice()) */
    public const UPDATE_NOTICE_UPDATE = 'update';
    public const UPDATE_NOTICE_RENEW = 'renew';

    /**
     * Memoized for web requests only (getPluginInfo() does a fair amount of
     * work); long-running console processes such as queue workers re-read it
     * so a purchased or revoked license is picked up.
     */
    private ?LicenseKeyStatus $status = null;

    /**
     * Get the current license key status
     *
     * Craft 5 keeps license status in its cached Plugin Store license info,
     * exposed through Plugins::getPluginInfo(). Don't use
     * Plugins::getPluginLicenseKeyStatus(): it reads a `licenseKeyStatus`
     * column the `plugins` table no longer has, so it always returns Unknown.
     */
    public function getStatus(): LicenseKeyStatus
    {
        if ($this->status !== null) {
            return $this->status;
        }

        try {
            $info = Craft::$app->getPlugins()->getPluginInfo(self::PLUGIN_HANDLE);
            $status = LicenseKeyStatus::tryFrom((string) ($info['licenseKeyStatus'] ?? ''))
                ?? LicenseKeyStatus::Unknown;
        } catch (\Throwable $e) {
            Craft::warning('ABTestCraft: Could not read license status: ' . $e->getMessage(), __METHOD__);
            $status = LicenseKeyStatus::Unknown;
        }

        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->status = $status;
        }

        return $status;
    }

    /**
     * Check if the license is valid (not trial, invalid, etc.)
     */
    public function isValid(): bool
    {
        return $this->getStatus() === LicenseKeyStatus::Valid;
    }

    /**
     * Check if the plugin is running in trial mode
     */
    public function isTrial(): bool
    {
        return $this->getStatus() === LicenseKeyStatus::Trial;
    }

    /**
     * Check if there are license issues requiring attention
     */
    public function hasIssues(): bool
    {
        return in_array($this->getStatus(), [
            LicenseKeyStatus::Invalid,
            LicenseKeyStatus::Mismatched,
            LicenseKeyStatus::Astray,
        ], true);
    }

    /**
     * Get human-readable status label
     */
    public function getStatusLabel(): string
    {
        return match ($this->getStatus()) {
            LicenseKeyStatus::Valid => Craft::t('abtestcraft', 'Licensed'),
            LicenseKeyStatus::Trial => Craft::t('abtestcraft', 'Trial'),
            LicenseKeyStatus::Invalid => Craft::t('abtestcraft', 'Invalid License'),
            LicenseKeyStatus::Mismatched => Craft::t('abtestcraft', 'License Mismatched'),
            LicenseKeyStatus::Astray => Craft::t('abtestcraft', 'License Not Allowed'),
            LicenseKeyStatus::Unknown => Craft::t('abtestcraft', 'Unknown'),
        };
    }

    /**
     * Get status color class for UI display
     */
    public function getStatusColor(): string
    {
        return match ($this->getStatus()) {
            LicenseKeyStatus::Valid => 'green',
            LicenseKeyStatus::Trial => 'orange',
            LicenseKeyStatus::Invalid, LicenseKeyStatus::Mismatched, LicenseKeyStatus::Astray => 'red',
            LicenseKeyStatus::Unknown => 'gray',
        };
    }

    /**
     * Get detailed status information for display
     *
     * @return array{status: LicenseKeyStatus, label: string, color: string, message: string|null}
     */
    public function getStatusInfo(): array
    {
        $status = $this->getStatus();

        $message = match ($status) {
            LicenseKeyStatus::Trial => Craft::t(
                'abtestcraft',
                'You are using ABTestCraft in trial mode. Purchase a license to remove this message.'
            ),
            LicenseKeyStatus::Invalid => Craft::t('abtestcraft', 'Your license key is invalid.'),
            LicenseKeyStatus::Mismatched => Craft::t('abtestcraft', 'This license is tied to another Craft install.'),
            LicenseKeyStatus::Astray => Craft::t('abtestcraft', 'This license does not cover this version.'),
            default => null,
        };

        return [
            'status' => $status,
            'label' => $this->getStatusLabel(),
            'color' => $this->getStatusColor(),
            'message' => $message,
        ];
    }

    /**
     * A newer version of ABTestCraft than this site runs, for the note on the
     * Tests page (null when there's none). Two kinds:
     * - "update": the license covers it, so the site just needs updating
     * - "renew": the license's year of updates has ended, so it needs renewing first
     *
     * Only reads the update info Craft already saved (from its daily update
     * check), so it never contacts Craft's servers itself. Craft lists the same
     * on its Updates screen, which people rarely open.
     *
     * @return array{
     *     kind: string, version: string, count: int, critical: bool, price: string,
     *     renewUrl: string|null, notesUrl: string, packageName: string, phpConstraint: string|null
     * }|null
     */
    public function getUpdateNotice(): ?array
    {
        if (!$this->isValid()) {
            return null;
        }

        try {
            $updatesService = Craft::$app->getUpdates();
            if (!$updatesService->getIsUpdateInfoCached()) {
                return null;
            }

            $update = $updatesService->getUpdates()->plugins[self::PLUGIN_HANDLE] ?? null;
            $latest = $update?->getLatest();
            if (!$update || !$latest) {
                return null;
            }

            $installed = (string) Craft::$app->getPlugins()->getPlugin(self::PLUGIN_HANDLE)?->getVersion();
            if ($installed !== '' && version_compare($latest->version, $installed, '<=')) {
                return null;
            }

            $renew = $update->status === Update::STATUS_EXPIRED;
            if ($renew && !$update->renewalUrl) {
                return null;
            }

            $critical = false;
            foreach ($update->releases as $release) {
                $critical = $critical || $release->critical;
            }

            return [
                'kind' => $renew ? self::UPDATE_NOTICE_RENEW : self::UPDATE_NOTICE_UPDATE,
                'version' => $latest->version,
                'count' => count($update->releases),
                'critical' => $critical,
                'price' => $renew && $update->renewalPrice !== null
                    ? Craft::$app->getFormatter()->asCurrency($update->renewalPrice, $update->renewalCurrency)
                    : '',
                'renewUrl' => $renew ? UrlHelper::url((string) $update->renewalUrl) : null,
                'notesUrl' => UrlHelper::cpUrl('utilities/updates'),
                // For the Update button, which posts the same form as Craft's own on its Updates screen
                'packageName' => $update->packageName,
                'phpConstraint' => $update->phpConstraint,
            ];
        } catch (\Throwable $e) {
            Craft::warning('ABTestCraft: Could not read update info: ' . $e->getMessage(), __METHOD__);
            return null;
        }
    }

    /**
     * The update note for the current user: admins only (they can update or
     * pay), not after they've hidden it for this version, and saying whether
     * they can update from the control panel here (Craft only allows it where
     * allowUpdates and allowAdminChanges are on, usually not in production)
     *
     * @return array{
     *     kind: string, version: string, count: int, critical: bool, price: string,
     *     renewUrl: string|null, notesUrl: string, packageName: string, phpConstraint: string|null,
     *     canUpdate: bool
     * }|null
     */
    public function getUpdateNoticeForCurrentUser(): ?array
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user || !$user->admin) {
            return null;
        }

        $notice = $this->getUpdateNotice();
        if ($notice === null || $user->getPreference(self::UPDATE_NOTICE_HIDDEN_PREFERENCE) === $notice['version']) {
            return null;
        }

        // As on Craft's Updates screen: updating from the control panel is allowed here, the user
        // may install updates, and the new version's PHP requirement is met
        $config = Craft::$app->getConfig()->getGeneral();
        $phpOk = $notice['phpConstraint'] === null
            || $notice['phpConstraint'] === ''
            || UpdateHelper::checkPhpConstraint($notice['phpConstraint']);
        $notice['canUpdate'] = $config->allowUpdates
            && $config->allowAdminChanges
            && Craft::$app->getUser()->checkPermission('performUpdates')
            && $phpOk;

        return $notice;
    }

    /**
     * Hide the update note until a newer version than the current one is out
     */
    public function hideUpdateNotice(): void
    {
        $user = Craft::$app->getUser()->getIdentity();
        $notice = $this->getUpdateNotice();
        if ($user && $notice !== null) {
            Craft::$app->getUsers()->saveUserPreferences($user, [
                self::UPDATE_NOTICE_HIDDEN_PREFERENCE => $notice['version'],
            ]);
        }
    }
}
