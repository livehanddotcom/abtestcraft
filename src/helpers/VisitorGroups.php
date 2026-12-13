<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * The groups a visitor belongs to, for results by group and for targeting
 * ("who's in the test"). Pure functions, so they're easy to test.
 *
 * Groups are worked out once, on the request that assigns the visitor:
 * - device: mobile (phones) or desktop (computers and tablets). Tablets can't
 *   be told apart reliably on the server: iPad Safari identifies itself as a
 *   Mac by default, so they all count as desktop.
 * - visitor type: new (no first-visit cookie, or one set less than 30 minutes
 *   ago, so still the first visit) or returning
 * - campaign and source: the landing request's utm_campaign and utm_source,
 *   lower-cased and trimmed ('' when there's none)
 */
final class VisitorGroups
{
    public const DIMENSION_DEVICE = 'device';
    public const DIMENSION_VISITOR_TYPE = 'visitorType';
    public const DIMENSION_CAMPAIGN = 'campaign';
    public const DIMENSION_SOURCE = 'source';

    public const DIMENSIONS = [
        self::DIMENSION_DEVICE,
        self::DIMENSION_VISITOR_TYPE,
        self::DIMENSION_CAMPAIGN,
        self::DIMENSION_SOURCE,
    ];

    public const DEVICE_MOBILE = 'mobile';
    public const DEVICE_DESKTOP = 'desktop';

    public const VISITOR_NEW = 'new';
    public const VISITOR_RETURNING = 'returning';

    /** Targeting values meaning "no restriction" */
    public const ALL = 'all';

    /** A first visit lasts this long after the first-visit cookie is set */
    public const NEW_VISIT_SECONDS = 1800;

    public const UTM_MAX_LENGTH = 100;

    /** Most campaigns or sources one test can be limited to */
    public const MAX_TARGET_VALUES = 50;

    /**
     * Phone or not, from the User-Agent and the Sec-CH-UA-Mobile client hint
     * (sent by Chromium browsers: "?1" on phones).
     */
    public static function device(?string $userAgent, ?string $mobileHint = null): string
    {
        if ($mobileHint !== null && trim($mobileHint) === '?1') {
            return self::DEVICE_MOBILE;
        }

        $ua = (string) $userAgent;
        if ($ua === '') {
            return self::DEVICE_DESKTOP;
        }

        // Tablets first: older iPads and some Android tablets also say "Mobile"
        if (preg_match('/iPad|Tablet|PlayBook|Silk|Kindle|Nexus (?:7|9|10)\b/i', $ua)) {
            return self::DEVICE_DESKTOP;
        }

        // "Mobi" is the token browsers use for phones (Mozilla's advice), plus
        // phones that don't send it
        if (preg_match('/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone|IEMobile|BlackBerry|BB10|Opera Mini/i', $ua)) {
            return self::DEVICE_MOBILE;
        }

        return self::DEVICE_DESKTOP;
    }

    /**
     * New or returning, from the first-visit cookie (a Unix timestamp in
     * seconds, set by the page script on the visitor's first page view)
     */
    public static function visitorType(?string $firstVisitCookie, ?int $now = null): string
    {
        $now ??= time();
        if ($firstVisitCookie === null || !preg_match('/^\d{9,11}$/', $firstVisitCookie)) {
            return self::VISITOR_NEW;
        }

        $firstVisit = (int) $firstVisitCookie;

        // A timestamp from the future (a wrong clock) is treated as now
        return $now - min($firstVisit, $now) < self::NEW_VISIT_SECONDS
            ? self::VISITOR_NEW
            : self::VISITOR_RETURNING;
    }

    /**
     * A UTM tag as stored and compared: lower-cased, trimmed, inner whitespace
     * collapsed, control characters removed, at most 100 characters
     */
    public static function utmValue(mixed $value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }
        if (!is_string($value)) {
            return '';
        }

        $value = preg_replace('/[\x00-\x1F\x7F]+/u', '', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        $value = mb_strtolower(trim($value));

        return mb_substr($value, 0, self::UTM_MAX_LENGTH);
    }

    /**
     * Targeting as stored, from the form or from JSON: null when everyone is
     * in the test.
     *
     * @return array{device: string, visitorType: string, campaigns: string[], sources: string[]}|null
     */
    public static function normalizeTargeting(mixed $input): ?array
    {
        if (!is_array($input) || empty($input['enabled'] ?? true)) {
            return null;
        }

        $device = in_array($input['device'] ?? null, [self::DEVICE_MOBILE, self::DEVICE_DESKTOP], true)
            ? $input['device']
            : self::ALL;
        $visitorType = in_array($input['visitorType'] ?? null, [self::VISITOR_NEW, self::VISITOR_RETURNING], true)
            ? $input['visitorType']
            : self::ALL;

        $targeting = [
            'device' => $device,
            'visitorType' => $visitorType,
            'campaigns' => self::valueList($input['campaigns'] ?? []),
            'sources' => self::valueList($input['sources'] ?? []),
        ];

        return self::isEveryone($targeting) ? null : $targeting;
    }

    /**
     * Whether targeting (as normalizeTargeting() returns it) lets everyone in
     */
    public static function isEveryone(?array $targeting): bool
    {
        return $targeting === null || (
            ($targeting['device'] ?? self::ALL) === self::ALL
            && ($targeting['visitorType'] ?? self::ALL) === self::ALL
            && empty($targeting['campaigns'])
            && empty($targeting['sources'])
        );
    }

    /**
     * Whether a visitor's groups match a test's targeting. Conditions combine
     * with AND; a list matches any of its values.
     *
     * @param array{device: string, visitorType: string, campaign: string, source: string} $groups
     */
    public static function matches(?array $targeting, array $groups): bool
    {
        if (self::isEveryone($targeting)) {
            return true;
        }

        $device = $targeting['device'] ?? self::ALL;
        if ($device !== self::ALL && $device !== $groups[self::DIMENSION_DEVICE]) {
            return false;
        }

        $visitorType = $targeting['visitorType'] ?? self::ALL;
        if ($visitorType !== self::ALL && $visitorType !== $groups[self::DIMENSION_VISITOR_TYPE]) {
            return false;
        }

        $campaigns = $targeting['campaigns'] ?? [];
        if (!empty($campaigns) && !in_array($groups[self::DIMENSION_CAMPAIGN], $campaigns, true)) {
            return false;
        }

        $sources = $targeting['sources'] ?? [];
        if (!empty($sources) && !in_array($groups[self::DIMENSION_SOURCE], $sources, true)) {
            return false;
        }

        return true;
    }

    /**
     * Who a targeted test is for, in words: "Mobile, new visitors from the
     * spring-sale campaign". Null for everyone.
     */
    public static function describe(?array $targeting): ?string
    {
        if (self::isEveryone($targeting)) {
            return null;
        }

        $who = [];
        if (($targeting['device'] ?? self::ALL) !== self::ALL) {
            $who[] = $targeting['device'] === self::DEVICE_MOBILE ? 'Mobile' : 'Desktop';
        }
        if (($targeting['visitorType'] ?? self::ALL) !== self::ALL) {
            $who[] = $targeting['visitorType'] === self::VISITOR_NEW ? 'new' : 'returning';
        }

        $text = $who ? ucfirst(implode(', ', $who)) . ' visitors' : 'Visitors';

        $from = [];
        if (!empty($targeting['campaigns'])) {
            $from[] = self::listPhrase($targeting['campaigns'], 'the ', ' campaign', ' campaigns');
        }
        if (!empty($targeting['sources'])) {
            $from[] = self::listPhrase($targeting['sources'], '', ' (source)', ' (sources)');
        }

        return $from ? $text . ' from ' . implode(' via ', $from) : $text;
    }

    /**
     * A short label for the Tests list: "Mobile only", "New visitors only",
     * "Targeted"
     */
    public static function shortLabel(?array $targeting): ?string
    {
        if (self::isEveryone($targeting)) {
            return null;
        }

        $parts = [];
        if (($targeting['device'] ?? self::ALL) !== self::ALL) {
            $parts[] = $targeting['device'] === self::DEVICE_MOBILE ? 'Mobile' : 'Desktop';
        }
        if (($targeting['visitorType'] ?? self::ALL) !== self::ALL) {
            $parts[] = $targeting['visitorType'] === self::VISITOR_NEW ? 'new visitors' : 'returning visitors';
        }
        if (!empty($targeting['campaigns']) || !empty($targeting['sources'])) {
            $parts[] = empty($targeting['campaigns']) ? 'traffic from chosen sources' : 'campaign traffic';
        }

        return ucfirst(implode(', ', $parts)) . ' only';
    }

    /**
     * Label for a group value in the breakdown
     */
    public static function valueLabel(string $dimension, string $value): string
    {
        return match ($dimension) {
            self::DIMENSION_DEVICE => $value === self::DEVICE_MOBILE ? 'Mobile' : 'Desktop',
            self::DIMENSION_VISITOR_TYPE => $value === self::VISITOR_NEW ? 'New visitors' : 'Returning visitors',
            default => $value === '' ? '(none)' : $value,
        };
    }

    /**
     * Comma- or newline-separated values (or a list) as a clean, unique list
     *
     * @return string[]
     */
    private static function valueList(mixed $values): array
    {
        if (is_string($values)) {
            $values = preg_split('/[\r\n,]+/', $values) ?: [];
        }
        if (!is_array($values)) {
            return [];
        }

        $clean = [];
        foreach ($values as $value) {
            $value = self::utmValue($value);
            if ($value !== '' && !in_array($value, $clean, true)) {
                $clean[] = $value;
            }
        }

        return array_slice($clean, 0, self::MAX_TARGET_VALUES);
    }

    /**
     * @param string[] $values
     */
    private static function listPhrase(array $values, string $before, string $one, string $many): string
    {
        if (count($values) === 1) {
            return $before . $values[0] . $one;
        }
        $last = array_pop($values);

        return $before . implode(', ', $values) . ' or ' . $last . $many;
    }
}
