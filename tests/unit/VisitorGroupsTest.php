<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\VisitorGroups;

/**
 * Working out a visitor's groups, and matching them against a test's targeting
 */
class VisitorGroupsTest extends Unit
{
    /**
     * Real User-Agent strings
     *
     * @return array<string, array{string, string}>
     */
    public static function userAgents(): array
    {
        return [
            'iPhone Safari' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'mobile'],
            'iPhone Chrome' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/126.0.6478.54 Mobile/15E148 Safari/604.1', 'mobile'],
            'Android Chrome phone' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36', 'mobile'],
            'Samsung Internet phone' => ['Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0.0.0 Mobile Safari/537.36', 'mobile'],
            'Firefox Android phone' => ['Mozilla/5.0 (Android 14; Mobile; rv:127.0) Gecko/127.0 Firefox/127.0', 'mobile'],
            'Opera Mini' => ['Opera/9.80 (J2ME/MIDP; Opera Mini/9.80 (S60; SymbOS; Opera Mobi/23.348; U; en) Presto/2.5.25 Version/10.54', 'mobile'],
            'Windows Phone' => ['Mozilla/5.0 (Windows Phone 10.0; Android 6.0.1; Microsoft; Lumia 950) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/52.0.2743.116 Mobile Safari/537.36 Edge/15.14977', 'mobile'],
            'iPad (iPadOS 17, desktop mode)' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15', 'desktop'],
            'iPad (older, says Mobile)' => ['Mozilla/5.0 (iPad; CPU OS 12_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/12.1 Mobile/15E148 Safari/604.1', 'desktop'],
            'Android tablet' => ['Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36', 'desktop'],
            'Firefox Android tablet' => ['Mozilla/5.0 (Android 13; Tablet; rv:127.0) Gecko/127.0 Firefox/127.0', 'desktop'],
            'Kindle Fire' => ['Mozilla/5.0 (Linux; Android 9; KFTRWI) AppleWebKit/537.36 (KHTML, like Gecko) Silk/126.3.1 like Chrome/126.0.6478.71 Safari/537.36', 'desktop'],
            'Mac Chrome' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36', 'desktop'],
            'Windows Edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0', 'desktop'],
            'Linux Firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:127.0) Gecko/20100101 Firefox/127.0', 'desktop'],
            'Empty' => ['', 'desktop'],
        ];
    }

    /**
     * @dataProvider userAgents
     */
    public function testDeviceFromUserAgent(string $userAgent, string $expected): void
    {
        $this->assertSame($expected, VisitorGroups::device($userAgent));
    }

    public function testMobileClientHintWins(): void
    {
        $desktopUa = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
        $this->assertSame('mobile', VisitorGroups::device($desktopUa, '?1'));
        $this->assertSame('desktop', VisitorGroups::device($desktopUa, '?0'));
    }

    public function testNewOrReturning(): void
    {
        $now = 1_800_000_000;
        $this->assertSame('new', VisitorGroups::visitorType(null, $now), 'No cookie: first visit');
        $this->assertSame('new', VisitorGroups::visitorType((string) ($now - 60), $now), 'Set a minute ago: same visit');
        $this->assertSame('new', VisitorGroups::visitorType((string) ($now - 1799), $now));
        $this->assertSame('returning', VisitorGroups::visitorType((string) ($now - 1800), $now));
        $this->assertSame('returning', VisitorGroups::visitorType((string) ($now - 86400 * 3), $now));
        $this->assertSame('new', VisitorGroups::visitorType((string) ($now + 3600), $now), 'A clock in the future');
        $this->assertSame('new', VisitorGroups::visitorType('garbage', $now));
    }

    public function testUtmValuesAreCleaned(): void
    {
        $this->assertSame('spring-sale', VisitorGroups::utmValue('  Spring-Sale '));
        $this->assertSame('black friday', VisitorGroups::utmValue("Black \t  Friday"));
        $this->assertSame('', VisitorGroups::utmValue(null));
        $this->assertSame('', VisitorGroups::utmValue(['nested' => ['x']]));
        $this->assertSame('first', VisitorGroups::utmValue(['first', 'second']), 'utm_campaign[]=...');
        $this->assertSame('ab', VisitorGroups::utmValue("a\x00b"));
        $this->assertSame(100, mb_strlen(VisitorGroups::utmValue(str_repeat('é', 150))));
    }

    public function testEveryoneIsStoredAsNull(): void
    {
        $this->assertNull(VisitorGroups::normalizeTargeting(null));
        $this->assertNull(VisitorGroups::normalizeTargeting(['enabled' => '']), 'Lightswitch off');
        $this->assertNull(VisitorGroups::normalizeTargeting([
            'enabled' => '1', 'device' => 'all', 'visitorType' => 'all', 'campaigns' => "\n ", 'sources' => '',
        ]), 'On, but nothing chosen');
    }

    public function testTargetingFromTheForm(): void
    {
        $targeting = VisitorGroups::normalizeTargeting([
            'enabled' => '1',
            'device' => 'mobile',
            'visitorType' => 'bogus',
            'campaigns' => "Spring-Sale\r\nspring-sale\n, black-friday ",
            'sources' => 'Newsletter',
        ]);

        $this->assertSame([
            'device' => 'mobile',
            'visitorType' => 'all',
            'campaigns' => ['spring-sale', 'black-friday'],
            'sources' => ['newsletter'],
        ], $targeting);
        $this->assertSame($targeting, VisitorGroups::normalizeTargeting($targeting), 'Stored targeting reads back the same');
    }

    public function testMatchingCombinesConditionsWithAnd(): void
    {
        $targeting = ['device' => 'mobile', 'visitorType' => 'new', 'campaigns' => ['spring-sale', 'easter'], 'sources' => []];
        $visitor = ['device' => 'mobile', 'visitorType' => 'new', 'campaign' => 'easter', 'source' => 'facebook'];

        $this->assertTrue(VisitorGroups::matches($targeting, $visitor));
        $this->assertFalse(VisitorGroups::matches($targeting, ['device' => 'desktop'] + $visitor));
        $this->assertFalse(VisitorGroups::matches($targeting, ['visitorType' => 'returning'] + $visitor));
        $this->assertFalse(VisitorGroups::matches($targeting, ['campaign' => ''] + $visitor));
        $this->assertFalse(VisitorGroups::matches(['sources' => ['newsletter']] + $targeting, $visitor));
        $this->assertTrue(VisitorGroups::matches(null, $visitor), 'Everyone');
    }

    public function testDescriptions(): void
    {
        $this->assertNull(VisitorGroups::describe(null));
        $this->assertSame('Mobile visitors', VisitorGroups::describe(
            ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []]
        ));
        $this->assertSame('Mobile, new visitors from the spring-sale campaign', VisitorGroups::describe(
            ['device' => 'mobile', 'visitorType' => 'new', 'campaigns' => ['spring-sale'], 'sources' => []]
        ));
        $this->assertSame('Visitors from the spring-sale or easter campaigns via newsletter (source)', VisitorGroups::describe(
            ['device' => 'all', 'visitorType' => 'all', 'campaigns' => ['spring-sale', 'easter'], 'sources' => ['newsletter']]
        ));
        $this->assertSame('Mobile only', VisitorGroups::shortLabel(
            ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []]
        ));
        $this->assertSame('Returning visitors, campaign traffic only', VisitorGroups::shortLabel(
            ['device' => 'all', 'visitorType' => 'returning', 'campaigns' => ['x'], 'sources' => []]
        ));
    }
}
