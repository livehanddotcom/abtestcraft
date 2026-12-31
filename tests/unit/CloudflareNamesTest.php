<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\cloudflare\Names;
use livehand\abtestcraft\readypages\Fingerprint;
use livehand\abtestcraft\readypages\KnownVersion;
use livehand\abtestcraft\readypages\Questions;
use livehand\abtestcraft\readypages\Traits;
use livehand\abtestcraft\readypages\Visitor;

/**
 * Which copy of a page Cloudflare hands a visitor the next time: only one of a page that nothing about them can change
 */
final class CloudflareNamesTest extends Unit
{
    private const NOW = 1_800_000_000;
    private const MAC = ['device' => 'Mac'];
    private const HALF = ['control' => 50, 'variant' => 50];

    /** A version's page, seen by visitors in this many networks */
    private function version(string $page, array $asked = [], int $networks = 3, ?string $name = null): KnownVersion
    {
        $known = new KnownVersion([], 'salt');
        $known->seen->ask($asked);
        foreach (range(1, max(2, $networks)) as $i) {
            $visitor = new Visitor(self::MAC, ["person $i"], 'network ' . min($i, $networks));
            $now = self::NOW + 60 * $i;
            $place = $known->seen->learn(new Fingerprint($page), $visitor, $now);
            if ($place !== null) {
                $known->seen->keepUntil($place, $now + 1800, $now, $name ?? substr(sha1($page), 0, 20));
            }
        }

        return $known;
    }

    /** @param array<string, KnownVersion> $versions */
    private function nameFor(array $versions, string $label, string $id = 'ann', array $shares = self::HALF): ?string
    {
        // (Someone from the first network, who gets a page that's only for those as well)
        return Names::forVisitor($versions, $shares, $label, new Visitor(self::MAC, [$id], 'network 1'), $id);
    }

    public function testEveryoneInAVersionGetsTheSameCopy(): void
    {
        $versions = ['control' => $this->version('one'), 'variant' => $this->version('other')];

        $control = $this->nameFor($versions, 'control');

        $this->assertMatchesRegularExpression('/^c[a-f0-9]{19}$/D', (string) $control);
        $this->assertSame($control, $this->nameFor($versions, 'control', 'bob'));
        $this->assertNotSame($control, $this->nameFor($versions, 'variant'));
        $this->assertNull($this->nameFor($versions, 'someone in no version'));
        $versions['control'] = $this->version('one, edited');
        $this->assertNotSame($control, $this->nameFor($versions, 'control'));
    }

    /**
     * @dataProvider versionsWithout
     * @param string[]|null $why
     */
    public function testNobodyGetsOneUntilEveryVersionHasOne(\Closure $other, ?array $why): void
    {
        $versions = array_filter(['control' => $this->version('one'), 'variant' => $other($this)]);

        $this->assertNull($this->nameFor($versions, 'control'));
        $this->assertNull($this->nameFor($versions, 'variant'));
        $this->assertSame([], Names::obstacles($versions['control']));
        if ($why !== null) {
            $this->assertSame($why, Names::obstacles($versions['variant']));
        }
        // (Nobody gets a version whose share is 0)
        $this->assertNotNull($this->nameFor($versions, 'control', shares: ['control' => 100]));
    }

    public static function versionsWithout(): array
    {
        return [
            'nothing known' => [static fn() => null, null],
            'seen in two networks' => [static fn(self $test) => $test->version('other', networks: 2), [Names::NETWORKS]],
            'it asks for a cookie' => [static fn(self $test) => $test->version('other', ['cookie popup']), [Names::ASKS]],
            'a form token in it' => [static fn(self $test) => $test->version('other', name: Names::TOKEN), [Names::TOKEN]],
            'without the script' => [
                static fn(self $test) => $test->version('other', name: Names::NO_SCRIPT), [Names::NO_SCRIPT],
            ],
            // (Whoever changes one of them shouldn't have to wait to hear of the other)
            'a form token and a cookie' => [
                static fn(self $test) => $test->version('other', ['cookie popup'], name: Names::TOKEN),
                [Names::ASKS, Names::TOKEN],
            ],
        ];
    }

    /**
     * A copy that nine times as many visitors ask for would nearly always be there, and the other version's often not
     */
    public function testALargerVersionHasMoreCopiesSoThatEachIsAskedForAsOften(): void
    {
        $versions = ['control' => $this->version('one'), 'variant' => $this->version('other')];
        $count = function (int $control, int $variant) use ($versions): array {
            $names = [];
            for ($i = 0; $i < 3000; $i++) {
                $label = $i % 100 < $control ? 'control' : 'variant';
                $names[$label][] = $this->nameFor($versions, $label, "v$i", ['control' => $control, 'variant' => $variant]);
            }

            return array_map(static fn(array $of) => array_values(array_count_values($of)), $names);
        };
        $counts = $count(90, 10);
        $this->assertCount(9, $counts['control']);
        $this->assertSame([300], $counts['variant']);
        $this->assertGreaterThan(200, min($counts['control']));
        $this->assertLessThan(400, max($counts['control']));

        $counts = $count(99, 1);
        $this->assertSame([10, 1], [count($counts['control']), count($counts['variant'])], 'No more than ten');
        $counts = $count(40, 60);
        $this->assertSame([1, 2], [count($counts['control']), count($counts['variant'])]);

        $shares = ['control' => 90, 'variant' => 10];
        $this->assertSame(
            $this->nameFor($versions, 'control', 'ann', $shares),
            $this->nameFor($versions, 'control', 'ann', $shares),
            'A visitor always gets the same one',
        );
    }

    /** @dataProvider questions */
    public function testWhatCanHaveAnotherAnswerTheNextTime(string $question, bool $isSame): void
    {
        $known = $this->version('page', [$question]);

        $this->assertSame($isSame ? [] : [$question], Names::askedAgain($known));
    }

    public static function questions(): array
    {
        $same = [
            Questions::UNNOTICED, 'parameter color', 'parameter *', 'ad utm_source', 'header accept', 'header Accept-Encoding',
            'header x-requested-with', 'header hx-request', 'header turbo-frame', 'header x-craft-token',
            'header x-form-monitor-form-id',
            'header sec-fetch-dest', 'header host', 'header x-forwarded-proto', 'server SITE_ENV',
        ];
        $other = [
            'mobile', 'cookie popup', 'cookie *', 'header *', 'header cookie', 'header user-agent', 'header referer',
            'header accept-language', 'header dnt', 'header sec-gpc', 'header sec-ch-ua-mobile',
            'header sec-ch-prefers-color-scheme', 'header sec-fetch-site', 'header cf-ipcountry',
            'header x-forwarded-for', 'header if-modified-since', 'server *', 'server GEOIP_COUNTRY_CODE',
            'server REMOTE_USER', 'ip', Questions::TOO_MANY, 'something new',
        ];

        return array_merge(
            array_combine($same, array_map(static fn(string $question) => [$question, true], $same)),
            array_combine($other, array_map(static fn(string $question) => [$question, false], $other)),
        );
    }

    /**
     * Whoever gets a page under a number that Cloudflare drew, it has to be the same for all of them
     *
     * @dataProvider questionsForNew
     */
    public function testWhatIsTheSameForEveryoneNew(string $question, bool $isSame, ?bool $isSameFromAds = null): void
    {
        $known = $this->versionForNew([$question]);

        $this->assertSame($isSame ? 0 : null, Names::placeForNew($known, false, self::NOW));
        $this->assertSame($isSameFromAds ?? $isSame ? 0 : null, Names::placeForNew($known, true, self::NOW));
    }

    public static function questionsForNew(): array
    {
        $same = [
            Questions::UNNOTICED, 'cookie popup', 'cookie *', 'header cookie', 'header x-requested-with', 'header host',
            // (Where a package asks: FirstCopies knows whether the page shows any of them)
            'parameter utm_source', 'parameter *', 'server SITE_ENV',
        ];
        $other = [
            'mobile', 'ip', 'header *', 'header user-agent', 'header referer', 'header accept-language', 'header accept',
            'header sec-ch-prefers-color-scheme', 'header cf-ipcountry', 'server *', 'server REMOTE_USER',
            Questions::TOO_MANY, 'something new',
        ];

        return array_merge(
            array_combine($same, array_map(static fn(string $question) => [$question, true], $same)),
            array_combine($other, array_map(static fn(string $question) => [$question, false], $other)),
            ['ad utm_source' => ['ad utm_source', true, false], 'ad *' => ['ad *', true, false]],
        );
    }

    /** A page that's ready but can't have copies has none for new visitors either */
    public function testNobodyNewGetsACopyOfAPageWithoutAName(): void
    {
        $this->assertSame(0, Names::placeForNew($this->versionForNew(), false, self::NOW));
        $this->assertNull(Names::placeForNew($this->versionForNew(name: Names::TOKEN), false, self::NOW));
    }

    /** What keeps a version from having copies for some doesn't always do so for others */
    public function testWhyNewVisitorsGetNone(): void
    {
        $why = static fn(KnownVersion $known) => [Names::obstacleForNew($known, self::NOW), Names::isForNewOnly($known)];
        $this->assertSame([null, false], $why($this->versionForNew()), 'Everyone can');
        $this->assertSame([null, true], $why($this->versionForNew(['cookie popup', 'header host'])));
        $this->assertSame([Names::DIFFERS, false], $why($this->versionForNew(['cookie popup', 'mobile'])));
        $this->assertSame(['mobile'], Names::askedOfNew($this->versionForNew(['cookie popup', 'ad x', 'mobile'])));
        $this->assertSame([Names::DIFFERS, false], $why($this->versionForNew(['header accept'])));
        $this->assertSame([Names::FREEFORM, false], $why($this->versionForNew(name: Names::FREEFORM)));
        $this->assertSame([Names::FREEFORM, false], $why($this->versionForNew(['cookie popup'], Names::FREEFORM)));
        $this->assertSame([Names::NOT_FOR_ALL_NEW, false], $why($this->versionForNew(name: '')), 'Never that it can');
        $this->assertSame([Names::NOT_FOR_ALL_NEW, false], $why($this->version('page')), 'Not on phones');
        $this->assertSame([Names::NOT_FOR_ALL_NEW, true], $why($this->version('page', ['cookie popup'])));
        $this->assertSame([Names::NOT_FOR_ALL_NEW, false], $why(new KnownVersion([], 'salt')));
    }

    public function testWhichParametersOfAdsAreAskedFor(): void
    {
        $known = $this->versionForNew(['parameter utm_source', 'ad utm_source', 'cookie ad', 'ad *']);
        $this->assertSame(['utm_source', '*'], Names::askedOfAds($known));
        $this->assertSame([], Names::askedOfAds($this->versionForNew(['parameter *'])));
    }

    public function testWhatAPageMaySayItDependsOn(): void
    {
        foreach (['Accept-Encoding' => true, 'Cookie' => true, 'User-Agent' => false, 'Accept' => false] as $name => $is) {
            $this->assertSame($is, Names::isForAllNew(['headers' => ['vary' => ["Accept-Encoding, $name"]]]), $name);
        }
        $this->assertTrue(Names::isForAllNew(['headers' => []]));
    }

    /**
     * A version whose page people without cookies got, on computers and phones, with and without an ad
     *
     * @param string[] $asked
     */
    private function versionForNew(array $asked = [], string $name = 'aaaaaaaaaaaaaaaaaaaa'): KnownVersion
    {
        $known = new KnownVersion([], 'salt');
        $known->seen->ask($asked);
        foreach ([Traits::COMPUTER, Traits::PHONE, Traits::COMPUTER, Traits::PHONE] as $i => $device) {
            $link = $i < 2 ? '' : 'utm_source=mail';
            $traits = new Traits(['sec-fetch-dest' => 'document'], [], $link, isMobile: $device);
            $visitor = new Visitor($traits->values, ["person $i"], "network $i", $traits->answers, new: $traits->new);
            $place = $known->seen->learn(new Fingerprint('page'), $visitor, self::NOW - 300 + 60 * $i);
            if ($place !== null) {
                $known->seen->keepUntil($place, self::NOW + 1800, self::NOW, $name);
            }
        }

        return $known;
    }

    public function testACopyIsOfAPageForAsLongAsItsThere(): void
    {
        $page = $this->version('page');
        $versions = ['control' => $page, 'variant' => $this->version('other')];
        $name = (string) $this->nameFor($versions, 'control');
        $isOf = static fn(KnownVersion $known, string $copy, string $label = 'control') =>
            Names::isOf($known, $copy, self::HALF, $label, 'ann');

        $this->assertTrue($isOf($page, $name));
        $this->assertFalse($isOf($page, (string) $this->nameFor($versions, 'variant')));
        $this->assertFalse($isOf($page, ''));
        $this->assertFalse($isOf($page, $name, 'variant 2'), 'A version that’s gone');

        // It asks something new since it was made
        $page->seen->ask(['cookie popup']);
        $this->assertFalse($isOf($page, $name));

        $page = $this->version('page');
        $this->assertTrue($isOf($page, $name), 'The same page, made anew');
        $page->forget(isNewCode: false);
        $this->assertFalse($isOf($page, $name));
        $this->assertFalse($isOf($this->version('page, edited'), $name));
    }

    public function testWhatACopyIsNamedAfter(): void
    {
        $page = ['html' => 'page', 'headers' => ['content-type' => ['text/html']], 'values' => [], 'mark' => 7, 'join' => 3];
        $name = static fn(array $of = [], string $address = 'a', int $test = 1, string $label = 'control', string $salt = 's') =>
            Names::ofPage($address, $test, $label, $of + $page, $salt);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{20}$/D', $name());
        $this->assertSame($name(), $name());
        $names = [
            $name(), $name(['html' => 'page!']), $name(['headers' => ['content-type' => ['text/html'], 'link' => ['x']]]),
            $name([], 'b'), $name([], 'a', 2), $name([], 'a', 1, 'variant'), $name([], 'a', 1, 'control', 't'),
        ];
        $this->assertCount(7, array_unique($names));

        $own = static fn(string ...$kinds) => $name(['values' => array_map(static fn($kind) => [5, $kind, []], $kinds)]);
        $this->assertSame(Names::TOKEN, $own('token', 'token'));
        $this->assertSame(Names::NONCE, $own('nonce', 'token'));
        $this->assertSame(Names::FREEFORM, $own('token', 'formie', 'freeform'), 'The form plugin’s: nothing else would help');
        $this->assertSame(Names::TOKEN, $own('a kind that’s new'), 'Never a name');
        $this->assertSame(Names::NO_SCRIPT, $name(['mark' => null]));
        $this->assertSame(Names::NO_SCRIPT, $name(['join' => null]));
        $this->assertSame([Names::POLICY, $name()], [$name(['isBlocked' => true]), $name(['isBlocked' => false])]);
        $varies = static fn(string ...$vary) => $name(['headers' => ['vary' => $vary]]);
        $this->assertSame(Names::VARIES, $varies('Accept-Encoding', 'Cookie'));
        $this->assertSame(Names::VARIES, $varies('Accept-Encoding, User-Agent'));
        $this->assertSame(Names::VARIES, $varies('*'));
        $this->assertSame(20, strlen($varies('Accept-Encoding, Accept')));
    }
}
