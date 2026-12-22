<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\models\Site;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\services as Services;
use livehand\abtestcraft\versioncache\VersionSupport;

final class EdgePolicy
{
    public static function effective(ABTestCraft $plugin, ?Site $site = null): bool
    {
        $settings = $plugin->getSettings();
        if (
            !$settings instanceof Settings || !$settings->edgeMode || !$settings->versionCache
            || $settings->edgeMinutes < 1 || $settings->edgeMinutes > 120
        ) {
            return false;
        }
        return EdgeProtocol::available() && EdgeProtocol::site($site)
            && $plugin->routing::class === Services\RoutingService::class
            && $plugin->assignment::class === Services\AssignmentService::class
            && $plugin->tests::class === Services\TestsService::class
            && $plugin->decider::class === Services\VersionDecider::class
            && $plugin->consent::class === Services\ConsentService::class
            && $plugin->visitorFilter::class === Services\VisitorFilterService::class
            && $plugin->pageCache::class === Services\PageCacheService::class
            && VersionSupport::reason(Craft::$app->getPlugins()->getPlugin('blitz')) === null;
    }

    public static function metadata(ABTestCraft $plugin, array $site): array
    {
        $config = Craft::$app->getConfig()->getGeneral();
        /** @var Settings $settings */
        $settings = $plugin->getSettings();
        /** @var string[] $names */
        $names = [
            '_abtestcraft_consent', 'CookieConsent', 'cookieyes-consent', 'cmplz_statistics',
            'cmplz_rt_statistics', 'OptanonConsent', 'cc_cookie',
        ];
        if ($settings->consentCookie === 'custom' && $settings->consentCookieName !== '') {
            $names[] = $settings->consentCookieName;
            $names[] = str_replace('.', '_', $settings->consentCookieName);
        }
        $byName = array_fill_keys($names, true);
        ksort($byName, SORT_STRING);
        $cookies = [
            'session' => Craft::$app->getSession()->getName(),
            'identity' => Craft::$app->getUser()->identityCookie['name'] ?? '',
            'consent' => array_map('strval', array_keys($byName)), 'days' => $settings->cookieDuration,
            'minutes' => $settings->edgeMinutes,
        ];
        $data = [
            'protocol' => 1, 'build' => EdgeProtocol::BUILD, 'plugin' => $plugin->version, 'kid' => EdgeProtocol::KID,
            'host' => $site['host'], 'site' => (string)$site['id'], 'base' => $site['base'],
            'action' => $site['base'] . $config->actionTrigger . '/', 'cp' => $site['base'] . $config->cpTrigger . '/',
            'cookies' => $cookies, 'dev' => $config->devMode,
        ];
        $data['policy'] = hash('sha256', serialize([$data, $settings->getAttributes()]));
        return $data;
    }
}
