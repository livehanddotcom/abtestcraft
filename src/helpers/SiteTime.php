<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\helpers\App;
use DateTime;
use DateTimeZone;

/**
 * The site's own time zone and dates. In the control panel, Craft switches to
 * the logged-in person's time zone if they've chosen one in their account
 * (Craft::$app->getTimeZone() and PHP's default both change). The daily
 * stats, the weekly summary's Monday and test days follow the site's clock
 * whoever is logged in: a refund made in Tokyo still lands on the day the
 * site counted the order.
 */
final class SiteTime
{
    /**
     * The time zone in Settings → General (or the timezone config setting),
     * whatever the current person's own time zone
     */
    public static function zone(): DateTimeZone
    {
        // Without Craft (unit tests): PHP's own time zone
        if (!class_exists(Craft::class, false) || !isset(Craft::$app)) {
            return new DateTimeZone(date_default_timezone_get());
        }
        try {
            $name = Craft::$app->getConfig()->getGeneral()->timezone
                ?? Craft::$app->getProjectConfig()->get('system.timeZone');
            if (is_string($name) && $name !== '') {
                return new DateTimeZone((string) App::parseEnv($name));
            }
        } catch (\Throwable) {
            // An unknown name: Craft's own fallback below
        }

        return new DateTimeZone(Craft::$app->getTimeZone());
    }

    /**
     * A moment's date on the site's clock (now, if none is given)
     */
    public static function date(?DateTime $moment = null): string
    {
        return (clone ($moment ?? new DateTime()))->setTimezone(self::zone())->format('Y-m-d');
    }

    /**
     * A moment (now, if none is given) on the site's clock
     */
    public static function at(?DateTime $moment = null): DateTime
    {
        return (clone ($moment ?? new DateTime()))->setTimezone(self::zone());
    }
}
