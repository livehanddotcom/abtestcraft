<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\cloudflare\Names;
use livehand\abtestcraft\readypages\Fingerprint;
use livehand\abtestcraft\readypages\KnownVersion;
use livehand\abtestcraft\readypages\Questions;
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

    /** @dataProvider versionsWithout */
    public function testNobodyGetsOneUntilEveryVersionHasOne(\Closure $other, ?string $why): void
    {
        $versions = array_filter(['control' => $this->version('one'), 'variant' => $other($this)]);

        $this->assertNull($this->nameFor($versions, 'control'));
        $this->assertNull($this->nameFor($versions, 'variant'));
        $this->assertNull(Names::obstacle($versions['control']));
        if ($why !== null) {
            $this->assertSame($why, Names::obstacle($versions['variant']));
        }
        // (Nobody gets a version whose share is 0)
        $this->assertNotNull($this->nameFor($versions, 'control', shares: ['control' => 100]));
    }

    public static function versionsWithout(): array
    {
        return [
            'nothing known' => [static fn() => null, null],
            'seen in two networks' => [static fn(self $test) => $test->version('other', networks: 2), Names::NETWORKS],
            'it asks for a cookie' => [static fn(self $test) => $test->version('other', ['cookie popup']), Names::ASKS],
            'a form token in it' => [
                static fn(self $test) => $test->version('other', name: Names::OWN_VALUES), Names::OWN_VALUES,
            ],
            'without the script' => [
                static fn(self $test) => $test->version('other', name: Names::NO_SCRIPT), Names::NO_SCRIPT,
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
            Questions::UNNOTICED, 'parameter color', 'parameter *', 'header accept', 'header Accept-Encoding',
            'header x-requested-with', 'header hx-request', 'header turbo-frame', 'header x-craft-token',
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
        $page = ['html' => 'page', 'headers' => ['content-type' => ['text/html']], 'values' => [], 'mark' => 7];
        $name = static fn(array $of = [], string $address = 'a', int $test = 1, string $label = 'control', string $salt = 's') =>
            Names::ofPage($address, $test, $label, $of + $page, $salt);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{20}$/D', $name());
        $this->assertSame($name(), $name());
        $names = [
            $name(), $name(['html' => 'page!']), $name(['headers' => ['content-type' => ['text/html'], 'link' => ['x']]]),
            $name([], 'b'), $name([], 'a', 2), $name([], 'a', 1, 'variant'), $name([], 'a', 1, 'control', 't'),
        ];
        $this->assertCount(7, array_unique($names));

        $this->assertSame(Names::OWN_VALUES, $name(['values' => ['token']]));
        $this->assertSame(Names::NO_SCRIPT, $name(['mark' => null]));
        $varies = static fn(string ...$vary) => $name(['headers' => ['vary' => $vary]]);
        $this->assertSame(Names::VARIES, $varies('Accept-Encoding', 'Cookie'));
        $this->assertSame(Names::VARIES, $varies('Accept-Encoding, User-Agent'));
        $this->assertSame(Names::VARIES, $varies('*'));
        $this->assertSame(20, strlen($varies('Accept-Encoding, Accept')));
    }
}
