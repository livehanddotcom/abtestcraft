<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use putyourlightson\blitz\drivers\storage\FileStorage;

final class VersionSupport
{
    // First release with both cancellable response saves and CacheOptionsModel::addTags().
    public const MINIMUM = '5.12.10';

    public static function enabled(mixed $settings): bool
    {
        // Keep the adapter disconnected until the storage and invalidation guards are installed.
        return false;
    }

    public static function supports(string $version): bool
    {
        return version_compare($version, self::MINIMUM, '>=') && version_compare($version, '6.0.0-dev', '<');
    }

    public static function reason(?object $blitz): ?string
    {
        try {
            if (!$blitz) {
                return 'Blitz is not enabled.';
            }
            if (!self::supports($blitz->version)) {
                return 'Requires Blitz 5.x from ' . self::MINIMUM . ' onwards.';
            }
            if (!$blitz->settings->cachingEnabled || !$blitz->settings->includedUriPatterns) {
                return 'Enable Blitz caching and include the page and its version paths.';
            }
            if (!$blitz->cacheStorage instanceof FileStorage) {
                return 'Requires Blitz file storage.';
            }
            if ($blitz->settings->esiEnabled || $blitz->settings->ssiEnabled) {
                return 'Server-side and edge-side includes require a full render.';
            }
            if (
                !defined($blitz->cacheRequest::class . '::EVENT_BEFORE_SAVE_AND_PREPARE_RESPONSE')
                || !method_exists($blitz->generateCache->options, 'addTags')
            ) {
                return 'Required Blitz cache events or tags are unavailable.';
            }
            return null;
        } catch (\Throwable) {
            return 'Could not check the Blitz configuration.';
        }
    }
}
