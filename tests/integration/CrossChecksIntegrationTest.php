<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\StateService;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\tests\Support\Statements;
use livehand\abtestcraft\tests\Support\StoredResults;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * When visitors were missed, or the traffic split was changed, a result also has to hold in comparisons that stay right
 * then (helpers\ConvertedVisitors). Each version's numbers here: its visitors, those who converted, those who were
 * missed when they came, and how many of these converted.
 */
class CrossChecksIntegrationTest extends Unit
{
    private const CONTROL = Test::VARIANT_CONTROL;
    private const VARIANT = Test::VARIANT_VARIANT;

    /** @var int[] */
    private array $testIds = [];

    /** @var array<string, mixed> */
    private array $settingsBefore = [];

    protected function _before(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $ours = ['minimumTestDays' => 7, 'significanceThreshold' => 0.95, 'minimumDetectableEffect' => 0.25];
        foreach ($ours as $name => $value) {
            $this->settingsBefore[$name] = $settings->$name;
            $settings->$name = $value;
        }
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach ($this->testIds as $id) {
            StoredResults::remove(new Test(['id' => $id]));
            foreach ([StatsService::LOOKS_KEY, StatsService::CROSS_CHECKS_KEY] as $key) {
                $plugin->state->delete($key . $id);
            }
            TestRecord::deleteAll(['id' => $id]);
            $plugin->stats->invalidateStatsCache($id);
        }
        $this->testIds = [];
        foreach ($this->settingsBefore as $name => $value) {
            $plugin->getSettings()->$name = $value;
        }
    }

    // ========================================
    // Visitors who were missed when they came
    // ========================================

    /**
     * R57-O3-1: with pages from Cloudflare, a visitor is counted when their browser reports the page. Something stopped
     * the reports of one version for a minute. Those who reached the goal were found there, and nobody knew of the
     * others: so that version won.
     *
     * @dataProvider visitorsWhoWereMissed
     * @param array<string, int[]> $versions
     * @param string|null $lacks The version whose results can't be relied on, for the visitors it lacks
     */
    public function testAWinnerHasToBeOneWithoutThoseWhoWereMissed(
        array $versions,
        ?string $winner,
        ?string $lacks,
        bool $isSplitOff = false,
    ): void {
        $test = $this->createTest(count($versions) - 1);
        $this->setResults($test, $versions);

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);

        $this->assertSame([$winner, $lacks], [$stats['winner'], $stats['lacksVisitors']]);
        $this->assertSame($isSplitOff, $stats['srm']['detected']);
        $this->assertSame($lacks === null ? null : 'missingVisitors', $stats['doubt']['reason'] ?? null);
        // Those who were missed are no goal, and already among the visitors
        $numbers = fn(int $of): array => array_map(fn(array $version) => $version[$of] ?? 0, $versions);
        $this->assertSame($numbers(2), $stats['missedVisitors']);
        $this->assertSame([], $stats['goalStats']);
        $this->assertSame($numbers(0), $stats['visitors']);
        foreach ($versions as $version => [$visitors]) {
            $this->assertSame($visitors, $stats['dailyStats'][0][$version]['visitors']);
        }
    }

    /** @return array<string, array<mixed>> */
    public static function visitorsWhoWereMissed(): array
    {
        return [
            // 180 came to each after the first 150. Of the variant's, 126 reached the goal
            'the variant lacks 54' => [
                ['control' => [330, 201], 'variant' => [276, 201, 126, 126]], 'variant', 'variant', true,
            ],
            'the variant lacks 30, which alone could be chance' => [
                ['control' => [400, 200], 'variant' => [370, 215, 30, 30]], 'variant', 'variant',
            ],
            'the original lacks them' => [
                ['control' => [370, 215, 30, 30], 'variant' => [400, 200]], 'control', 'control',
            ],
            'one of two variants lacks them' => [
                ['control' => [400, 200], 'variant' => [400, 208], 'variant2' => [350, 215, 50, 50]],
                'variant2', 'variant2', true,
            ],
            'nobody was missed' => [['control' => [400, 200], 'variant' => [370, 215]], 'variant', null],
            'as many in each version, as with a blocker' => [
                ['control' => [400, 200, 14, 14], 'variant' => [370, 215, 16, 16]], 'variant', null,
            ],
            'as uneven as chance can make them' => [
                ['control' => [400, 200, 5, 5], 'variant' => [370, 215, 12, 12]], 'variant', null,
            ],
            'just more uneven than that' => [
                ['control' => [400, 200, 4, 4], 'variant' => [370, 215, 12, 12]], 'variant', 'variant',
            ],
            'it wins without them, too' => [
                ['control' => [3000, 300], 'variant' => [2970, 390, 20, 20]], 'variant', null,
            ],
            'it does, though half of all convert' => [
                ['control' => [400, 200], 'variant' => [370, 262, 30, 30]], 'variant', null,
            ],
            'none of its visitors was counted when they came' => [
                ['control' => [3000, 300], 'variant' => [3000, 600, 3000, 600]], 'variant', 'variant', true,
            ],
            // Each of the two comparisons alone. First 300 conversions against 340 (p = 0.11), then 9.3% against 10%
            'it seems to win without them, but hasn\'t enough more conversions' => [
                ['control' => [3000, 300], 'variant' => [2770, 340, 4]], 'variant', 'variant',
            ],
            'it has far more conversions, but does worse without them' => [
                ['control' => [3000, 300], 'variant' => [3100, 380, 100, 100]], 'variant', 'variant',
            ],
            '... and clearly does worse without them' => [
                ['control' => [3000, 300], 'variant' => [3100, 460, 250, 250]], 'variant', 'variant',
            ],
            // Only some of its clicks were reported: it seems to do worse
            'the one that loses lacks those who converted' => [
                ['control' => [370, 298, 30], 'variant' => [400, 346]], 'variant', 'control',
            ],
            'the one that loses lacks some' => [
                ['control' => [400, 200], 'variant' => [370, 150, 30, 30]], 'control', null,
            ],
            'there\'s no winner' => [
                ['control' => [3000, 300], 'variant' => [2946, 312, 126, 60]], null, null,
            ],
            'too few visitors for a winner, and the split is off' => [
                ['control' => [60, 30], 'variant' => [50, 40, 40, 40]], null, 'variant', true,
            ],
            // R59-C4-D4: of the original's visitors only those who converted were found, so a variant seemed to do worse
            'a variant that isn\'t the winner does worse' => [
                ['control' => [2900, 330, 40, 40], 'variant' => [3000, 270], 'variant2' => [3000, 310]], null, 'control',
            ],
            'it does, without them, too' => [
                ['control' => [2900, 330, 40, 40], 'variant' => [3000, 210], 'variant2' => [3000, 310]], null, null,
            ],
            // Both lack some, and the other one more. What matters is that the winner does
            'the winner lacks fewer than the other variant' => [
                ['control' => [400, 200], 'variant' => [375, 238, 25, 25], 'variant2' => [370, 205, 30, 30]],
                'variant', 'variant',
            ],
            'the winner hardly lacks any' => [
                ['control' => [400, 200], 'variant' => [398, 238, 2, 2], 'variant2' => [370, 205, 30, 30]],
                'variant', 'variant2',
            ],
            'another variant is ahead of the winner without them' => [
                ['control' => [3300, 330], 'variant' => [3250, 428, 33, 33], 'variant2' => [3300, 422]],
                'variant', null,
            ],
            'another variant does clearly better without them' => [
                ['control' => [3300, 330], 'variant' => [3200, 590, 120, 120], 'variant2' => [3300, 570]],
                'variant', 'variant',
            ],
        ];
    }

    /**
     * R58-C3-2: results are looked at again and again, and this check asked for 95% each time. Identical versions got a
     * winner without any doubt in up to 22% of tests, instead of 5%.
     *
     * @dataProvider looksWithVisitorsWhoWereMissed
     * @param array<array{int[], int[], string|null, string|null}> $looks What there was of the original and the
     *     variant, the winner then, and the version that lacks visitors
     */
    public function testItHasToBeOneAtEachLook(array $looks): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        foreach ($looks as $number => [$control, $variant, $winner, $lacks]) {
            $this->setResults($test, [self::CONTROL => $control, self::VARIANT => $variant]);
            $results = [$plugin->stats->getSummaryStats($test), $plugin->stats->getBatchTestStats([$test])[$test->id]];
            foreach ($results as $result) {
                $this->assertSame([$winner, $lacks], [$result['winner'], $result['lacksVisitors']], "Look $number");
            }
        }
        // Once ended it stays as it was
        $plugin->tests->completeTest($test, $result['winner'], false);
        $ended = $plugin->stats->getSummaryStats($plugin->tests->getTestById($test->id));
        $this->assertSame([$winner, $lacks], [$ended['winner'], $ended['lacksVisitors']]);
    }

    /** @return array<string, array<mixed>> */
    public static function looksWithVisitorsWhoWereMissed(): array
    {
        return [
            // 98.4% at the first look, but 90.7% and 93.5% in the others. Later 99.2% and 99.8%: a first look would
            // take that, a later one doesn't
            'not sure enough at the first look' => [[
                [[3000, 300], [2900, 347, 20, 20], 'variant', 'variant'],
                [[6000, 600], [5900, 715, 40, 40], 'variant', 'variant'],
                // Over 99.9% in both. That stays, as a winner does
                [[6000, 600], [5900, 780, 40, 40], 'variant', null],
                [[6000, 600], [5900, 690, 40, 40], 'variant', null],
                // Until it has faded too far
                [[6000, 600], [5900, 640, 40, 40], 'variant', 'variant'],
            ]],
            'called before anybody was missed' => [[
                [[3000, 300], [3000, 357], 'variant', null],
                // 89.8%, but it was called already
                [[6000, 600], [5900, 680, 40, 40], 'variant', null],
                [[6000, 600], [5900, 645, 40, 40], 'variant', 'variant'],
            ]],
            'looked at before anybody was missed' => [[
                [[3000, 300], [3000, 320], null, null],
                // 97.3% and 99.8%. The first look is over, so that's too little
                [[6000, 600], [5880, 715, 60, 60], 'variant', 'variant'],
            ]],
            'seen before the planned sample, which is no look' => [[
                [[300, 30], [290, 40, 10, 10], null, null],
                [[3000, 300], [2950, 370, 20, 20], 'variant', null],
            ]],
            // It was only called because it lacked visitors, and a winner stays one while it's 80% sure. Here it's 89.9%
            'the other version came to lack as many' => [[
                [[3000, 300], [2900, 347, 20, 20], 'variant', 'variant'],
                [[5900, 600, 20, 20], [5900, 655, 20, 20], 'variant', 'variant'],
                [[8900, 900, 30, 30], [8900, 975, 22, 22], 'variant', 'variant'],
                [[8900, 900, 30, 30], [8900, 1060, 30, 30], 'variant', null],
            ]],
            // (That the split is off isn't put down to them)
            'the other version came to lack as many, and lost some in another way' => [[
                [[3000, 300], [2900, 347, 20, 20], 'variant', 'variant'],
                [[6000, 600, 20, 20], [5500, 560, 20, 20], null, null],
            ]],
            // It's the winner that seems too good, though the other one was missed more often
            'the other version came to lack more' => [[
                [[3000, 300], [2900, 347, 20, 20], 'variant', 'variant'],
                [[5900, 600, 26, 26], [5900, 655, 20, 20], 'variant', 'variant'],
            ]],
            // Each one's report was only late
            'nobody is missed any more' => [[
                [[3000, 300], [2900, 347, 20, 20], 'variant', 'variant'],
                [[5900, 600], [5900, 655], 'variant', null],
            ]],
            'it was called before, and both lack some by now' => [[
                [[3000, 300], [3000, 357], 'variant', null],
                [[6000, 600], [5900, 680, 40, 40], 'variant', null],
                [[11900, 1200, 40, 40], [11900, 1290, 40, 40], 'variant', null],
            ]],
            // What the first look saw counts, also if nothing could be said then
            'the split was off at the first look' => [[
                [[6000, 600], [5500, 669, 80, 80], 'variant', 'variant'],
                [[15000, 1500], [14750, 1640, 120, 120], 'variant', 'variant'],
            ]],
        ];
    }

    /** It's judged once then, at the threshold itself, in the other comparisons as well */
    public function testATestThatEndedUnseenIsJudgedOnceWithoutThoseWhoWereMissed(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(attributes: ['status' => Test::STATUS_COMPLETED]);
        // 95.7% among those who were counted, and 94.8%
        foreach ([[361, null], [359, self::VARIANT]] as [$converted, $lacks]) {
            $results = [self::CONTROL => [3000, 300], self::VARIANT => [2950, $converted, 20, 20]];
            $this->setResults($test, $results);
            $result = $plugin->stats->getSummaryStats($test);
            $this->assertSame([self::VARIANT, $lacks], [$result['winner'], $result['lacksVisitors']]);
        }
        $this->assertNull($plugin->state->get(StatsService::LOOKS_KEY . $test->id), 'Nothing to remember');
    }

    /** A variant that the guardrail switched off is out of it, and so are those of its visitors who were missed */
    public function testWhoeverWasMissedInASwitchedOffVariantDoesntMatter(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(2);
        $this->setResults($test, [
            self::CONTROL => [2000, 1000], self::VARIANT => [2000, 1200], 'variant2' => [1500, 750, 300, 300],
        ], '-6 days');
        $result = function (Test $test) use ($plugin): array {
            $stats = $plugin->stats->getSummaryStats($test);

            return [$stats['winner'], $stats['lacksVisitors'], $stats['srm']['detected'], $stats['crossChecks']];
        };
        $holds = ['counted' => true, 'split' => true];
        $this->assertSame([self::VARIANT, 'variant2', true, $holds], $result($test));

        $test = $this->switchOff($test, 'variant2');
        $plugin->state->delete(StatsService::LOOKS_KEY . $test->id);
        $this->assertSame([self::VARIANT, null, false, []], $result($test));

        // Nor once the others get another share
        StoredResults::changeSplit($test, 40, '-4 days');
        $this->assertSame([self::VARIANT, null, false, ['split' => true]], $result($test));
        $this->assertSame(50.7, $plugin->stats->getSummaryStats($test)['srm']['expected']['control']);

        // That it did worse is what it was switched off for. Nobody has to know that any better
        $this->setResults($test, [
            self::CONTROL => [2000, 1000], self::VARIANT => [2000, 1010], 'variant2' => [1500, 600],
        ], '-6 days');
        $this->assertSame([null, null, false, ['split' => true]], $result($test));
        $this->assertSame(['variant2'], $plugin->stats->getSummaryStats($test)['clearlyWorse']);
    }

    /** Who converted is only looked up if there's a reason to: that takes a while in a test with very many visitors */
    public function testNobodyIsLookedUpWithoutAReason(): void
    {
        foreach ([0 => 0, 15 => 0, 30 => 1] as $ofVariant => $expected) {
            $test = $this->createTest();
            $this->setResults($test, [self::CONTROL => [400, 200, 15, 15], self::VARIANT => [370, 215, $ofVariant]]);
            if ($ofVariant === 0) {
                Db::delete('{{%abtestcraft_daily_stats}}', ['testId' => $test->id, 'goalType' => TrackingService::MISSED]);
            }
            $sent = Statements::ofThePlugin(fn() => ABTestCraft::getInstance()->stats->getSummaryStats($test));
            $lookedUp = array_filter($sent, fn(string $sql): bool => str_contains($sql, 'visitor_goals'));
            $this->assertCount($expected, $lookedUp, "$ofVariant were missed");
        }
    }

    // ========================================
    // A traffic split that was changed
    // ========================================

    /**
     * People convert days after they came, too. Once the split was changed, one version has more of the latest visitors,
     * who haven't had that time: identical versions got a winner in up to 9 of 10 tests.
     *
     * @dataProvider testsWhoseSplitWasChanged
     * @param array<string, array{int[], int[]}> $days The original and the variant on some days. (The split was
     *     changed at noon six days ago.)
     * @param bool $holds Whether the result holds by each split separately
     */
    public function testAWinnerHasToBeOneByEachSplitThereWas(
        int $before,
        int $since,
        array $days,
        string $winner,
        bool $holds,
    ): void {
        $test = $this->createTest();
        $test->getFirstVariant()->trafficShare = $before;
        StoredResults::changeSplit($test, $since, '-6 days');
        $this->addResults($test, $days);

        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

        $this->assertSame([$winner, null], [$stats['winner'], $stats['lacksVisitors']]);
        $this->assertSame(['split' => $holds], $stats['crossChecks']);
        $this->assertSame([], $stats['unconfirmed']);
        $this->assertSame($holds ? null : 'splitChanged', $stats['doubt']['reason'] ?? null);
        if (!$holds) {
            $day = (new DateTime('-6 days'))->format('M j');
            $this->assertStringContainsString("The traffic split was changed on $day, so", $stats['doubt']['text']);
        }
    }

    /** @return array<string, array<mixed>> */
    public static function testsWhoseSplitWasChanged(): array
    {
        return [
            // 12% of those who came before have converted by now, 8% of the others. The same in both versions
            'the variant\'s visitors are newer' => [10, 50, [
                '-10 days' => [[9000, 1080], [1000, 120]],
                '-2 days' => [[4000, 320], [4000, 320]],
            ], 'control', false],
            'the original\'s are' => [50, 10, [
                '-10 days' => [[4000, 480], [4000, 480]],
                '-2 days' => [[9000, 720], [1000, 80]],
            ], 'variant', false],
            'it wins all the same' => [10, 50, [
                '-10 days' => [[9000, 1080], [1000, 160]],
                '-2 days' => [[4000, 320], [4000, 490]],
            ], 'variant', true],
            'a version that loses all the same' => [50, 10, [
                '-10 days' => [[4000, 480], [4000, 300]],
                '-2 days' => [[9000, 720], [1000, 50]],
            ], 'control', true],
            // By the split it's 95% sure, by the visitors 99.8%
            'a few came before' => [50, 20, [
                '-10 days' => [[300, 30], [300, 30]],
                '-2 days' => [[12000, 1200], [2800, 340]],
            ], 'variant', false],
            // 1% of the conversions are theirs. The same in both versions, but the variant seems to do 15% better
            'hardly any of the first ones converted, and most of them got the original' => [10, 50, [
                '-10 days' => [[1800, 18], [200, 2]],
                '-2 days' => [[9000, 900], [9000, 900]],
            ], 'variant', false],
            // It was changed at noon. By the day's average share, 62.5%, they'd be as many as expected
            'on the day it was changed, each came by the one there was' => [50, 75, [
                '-6 days 08:00' => [[3000, 300], [3000, 300]],
                '-6 days 16:00' => [[1000, 130], [3000, 490]],
            ], 'variant', false],
            // A blocker's are as uneven as the split was. (By the one of now they'd be 130 to 70)
            'some were missed in each version' => [25, 50, [
                '-10 days' => [[6000, 600, 90, 90], [2000, 200, 30, 30]],
                '-2 days' => [[3000, 300, 40, 40], [3000, 420, 40, 40]],
            ], 'variant', true],
        ];
    }

    /**
     * @dataProvider testsWithMissedVisitorsWhoseSplitWasChanged
     * @param array<string, array{int[], int[]}> $days
     */
    public function testWhoWasMissedBeforeTheSplitWasChangedStaysMissed(
        int $before,
        int $since,
        array $days,
        ?string $lacks,
    ): void {
        $test = $this->createTest();
        $test->getFirstVariant()->trafficShare = $before;
        StoredResults::changeSplit($test, $since, '-6 days');
        $this->addResults($test, $days);

        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

        $this->assertSame([self::VARIANT, $lacks], [$stats['winner'], $stats['lacksVisitors']]);
        $this->assertSame($lacks === null ? null : 'missingVisitors', $stats['doubt']['reason'] ?? null);
    }

    /** @return array<string, array<mixed>> */
    public static function testsWithMissedVisitorsWhoseSplitWasChanged(): array
    {
        return [
            // 400 of the variant's 2,000. (More of the original's were missed, but it has three times as many visitors)
            'some were before' => [25, 50, [
                '-10 days' => [[6000, 600, 90, 90], [1600, 200, 80, 80]],
                '-2 days' => [[3000, 300, 30, 30], [3000, 330, 30, 30]],
            ], self::VARIANT],
            'some were on the day it was changed' => [25, 75, [
                '-10 days' => [[4500, 450, 45, 45], [1500, 150, 15, 15]],
                '-6 days' => [[1000, 100, 10, 10], [600, 95, 74, 74]],
                '-2 days' => [[1000, 100, 10, 10], [3000, 330, 30, 30]],
            ], self::VARIANT],
            'some were, and it wins without them, too' => [25, 75, [
                '-10 days' => [[4500, 450, 45, 45], [1460, 180, 55, 55]],
                '-2 days' => [[1500, 150, 15, 15], [4500, 620, 40, 40]],
            ], null],
            'some were, and it wins with fewer visitors' => [50, 20, [
                '-10 days' => [[1000, 100, 10, 10], [960, 125, 50, 50]],
                '-2 days' => [[8000, 800, 80, 80], [2000, 270, 20, 20]],
            ], null],
            // R59-O5-1: each of the variant's first visitors was missed. Those who converted were found after the split
            // was changed: by that, as many seemed to be missing of the original
            'all were at first, and were found after the split was changed' => [50, 75, [
                '-10 days' => [[228, 100], [0]],
                '-2 days' => [[152, 66], [556, 300, 100, 100]],
            ], self::VARIANT],
        ];
    }

    /** It's judged by looks of its own: once the first one is over, a winner needs more there, too */
    public function testItHasToBeOneByEachSplitAtEachLook(): void
    {
        $test = $this->createTest();
        StoredResults::changeSplit($test, 20, '-6 days');
        $result = function () use ($test): array {
            $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

            return [$stats['winner'], $stats['doubt']['reason'] ?? null];
        };
        $this->addResults($test, [
            '-10 days' => [[450, 45], [450, 45]],
            '-2 days' => [[12000, 1200], [2800, 340]],
        ]);
        $this->assertSame([self::VARIANT, 'splitChanged'], $result());
        // 99.8% by the split, which a first look would take
        $this->addResults($test, ['-1 days' => [[28000, 2800], [7000, 775]]]);
        $this->assertSame([self::VARIANT, 'splitChanged'], $result());
        // Over 99.9%
        $this->addResults($test, ['now' => [[10000, 1000], [2500, 345]]]);
        $this->assertSame([self::VARIANT, null], $result());
    }

    /**
     * What was seen before the change counts: a winner called then stays one while it's sure enough, and the first look
     * is over. Not what was seen since: that can be what the change made.
     */
    public function testWhatWasSeenBeforeTheChangeCounts(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach ([['-7 days', 390, null], ['-5 days', 390, 'splitChanged'], ['-7 days', 320, 'splitChanged']] as $case) {
            [$seenAt, $converted, $doubt] = $case;
            $test = $this->createTest();
            $this->addResults($test, ['-10 days' => [[3000, 300], [3000, $converted]]]);
            $plugin->stats->getSummaryStats($test);
            $this->setTimeOfLooks($test, $seenAt);
            StoredResults::changeSplit($test, 25, '-6 days');
            // 94% by the split with the winner of then, 98.9% without
            $more = $converted === 390 ? 900 : 720;
            $this->addResults($test, ['-2 days' => [[9000, $more], [3000, 290]]]);

            $stats = $plugin->stats->getSummaryStats($test);
            $this->assertSame([self::VARIANT, $doubt], [$stats['winner'], $stats['doubt']['reason'] ?? null], $seenAt);
        }

        // Nor what was only called since, by a version of the plugin that didn't ask this
        $plugin->state->set(StatsService::LOOKS_KEY . $test->id, (string) json_encode(['*' => [
            'at' => (new DateTime('-7 days'))->format(DATE_ATOM),
            'first' => [self::VARIANT => ['p' => 0.4, 'better' => true]],
            'later' => [self::VARIANT => [
                'p' => 0.0001, 'better' => true, 'at' => (new DateTime('-5 days'))->format(DATE_ATOM),
            ]],
        ]]));
        $stats = $plugin->stats->getSummaryStats($test);
        $this->assertSame([self::VARIANT, 'splitChanged'], [$stats['winner'], $stats['doubt']['reason'] ?? null]);
    }

    /** As long as each visitor got the original, there was nothing to compare */
    public function testASplitThatLeftVersionsOutSaysNothingAboutThem(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(2);
        StoredResults::changeSplit($test, ['variant' => 0, 'variant2' => 0], '-13 days');
        StoredResults::changeSplit($test, ['variant' => 33, 'variant2' => 33], '-6 days');
        StoredResults::add($test, self::CONTROL, [3000, 360], '-10 days');
        foreach ([self::CONTROL => 300, self::VARIANT => 390, 'variant2' => 300] as $version => $converted) {
            StoredResults::add($test, $version, [3000, $converted], '-2 days');
        }

        $stats = $plugin->stats->getSummaryStats($plugin->tests->getTestById((int) $test->id));
        $this->assertSame([self::VARIANT, ['split' => true]], [$stats['winner'], $stats['crossChecks']]);
    }

    /**
     * What the results say of a variant beside the winner ("also beat the original") has to be clear there, too. So it
     * stays once the test has ended and its visitors were removed.
     *
     * @dataProvider variantsBesideTheWinner
     * @param int[] $before Each variant's share until noon six days ago
     * @param int[] $since
     * @param array<string, int[][]> $days
     */
    public function testWhatsSaidOfAnotherVariantHasToBeClearThereToo(
        array $before,
        array $since,
        array $days,
        bool $isClear,
        bool $alsoWon,
    ): void {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(2);
        foreach ($test->getVariants() as $i => $variant) {
            $variant->trafficShare = $before[$i];
        }
        StoredResults::changeSplit($test, array_combine([self::VARIANT, 'variant2'], $since), '-6 days');
        $this->addResults($test, $days);
        $says = function (Test $test) use ($plugin): array {
            $stats = $plugin->stats->getSummaryStats($test);

            return [
                $stats['winner'], $stats['crossChecks'], $stats['doubt'], $stats['nearMisses'],
                $stats['comparisons']['variant2']['significant'], $stats['runnerUp'],
            ];
        };
        $expected = [self::VARIANT, ['split' => true], null, [], $isClear, $alsoWon ? 'variant2' : null];

        $this->assertSame($expected, $says($test));

        TestRecord::updateAll(['status' => Test::STATUS_COMPLETED], ['id' => $test->id]);
        $test = $plugin->tests->getTestById((int) $test->id);
        $plugin->stats->rememberCrossChecks($test);
        foreach (['visitors', 'visitor_goals'] as $table) {
            Db::delete("{{%abtestcraft_$table}}", ['testId' => $test->id]);
        }
        $this->assertSame($expected, $says($test));
    }

    /** @return array<string, array<mixed>> */
    public static function variantsBesideTheWinner(): array
    {
        // Of the visitors from before 12% have converted by now, and 8% of the others. Of the first variant's, 18% and 12%
        $older = fn(int $before, int $since): array => [[20, 60], [33, 10], [
            '-10 days' => [[4000, 480], [4000, 720], [12000, $before]],
            '-2 days' => [[11400, 912], [6600, 792], [2000, $since]],
        ]];
        $newer = fn(int $before, int $since): array => [[33, 10], [20, 60], [
            '-10 days' => [[11400, 1368], [6600, 1188], [2000, $before]],
            '-2 days' => [[4000, 320], [4000, 480], [12000, $since]],
        ]];

        return [
            'hardly better than the original, and its visitors are older' => [...$older(1480, 170), false, false],
            '... and it does worse' => [...$older(1250, 140), false, false],
            'better, too' => [...$older(1760, 200), true, true],
            'hardly worse, and its visitors are newer' => [...$newer(235, 930), false, false],
            'worse' => [...$newer(160, 640), true, false],
        ];
    }

    /**
     * That none of them clearly differs has to be so there, too. A variant that does 20% better looks the same as the
     * original while its visitors are newer, and the results said that either one is a reasonable choice.
     *
     * @dataProvider testsWithoutAWinner
     * @param int[] $before Each variant's share until the split was changed, and since
     * @param int[] $since
     * @param array<string, array<int[]>> $days
     * @param string[] $worse
     */
    public function testThatNoneDiffersHasToBeSoByEachSplitToo(
        array $before,
        array $since,
        array $days,
        array $worse,
        bool $holds,
    ): void {
        $test = $this->createTest(count($before));
        foreach (array_values($test->getVariants()) as $i => $variant) {
            $variant->trafficShare = $before[$i];
        }
        $shares = array_combine(array_slice(Variant::KEYS, 0, count($since)), $since);
        StoredResults::changeSplit($test, $shares, '-6 days');
        $this->addResults($test, $days);

        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);

        $this->assertSame([true, null, $worse], [$stats['verdictReady'], $stats['winner'], $stats['clearlyWorse']]);
        $this->assertSame(['split' => $holds], $stats['crossChecks']);
        $this->assertSame($holds ? null : 'splitChanged', $stats['doubt']['reason'] ?? null);
    }

    /** @return array<string, array<mixed>> */
    public static function testsWithoutAWinner(): array
    {
        return [
            // 12% of those who came before have converted by now, 8% of the others. 20% more of the variant's
            'the variant does better, and its visitors are newer' => [[10], [50], [
                '-10 days' => [[9000, 1080], [1000, 144]],
                '-2 days' => [[4000, 320], [4000, 384]],
            ], [], false],
            '20% fewer, and they are older' => [[50], [10], [
                '-10 days' => [[4000, 480], [4000, 384]],
                '-2 days' => [[9000, 720], [1000, 64]],
            ], [], false],
            'they are the same' => [[10], [50], [
                '-10 days' => [[9000, 900], [1000, 100]],
                '-2 days' => [[4000, 392], [4000, 396]],
            ], [], true],
            'one variant does worse, and the other one better' => [[20, 20], [40, 40], [
                '-10 days' => [[12000, 1440], [4000, 320], [4000, 580]],
                '-2 days' => [[4000, 320], [8000, 430], [8000, 770]],
            ], [self::VARIANT], false],
            'one variant does worse, and the other one the same' => [[20, 20], [40, 40], [
                '-10 days' => [[12000, 1200], [4000, 300], [4000, 405]],
                '-2 days' => [[4000, 400], [8000, 600], [8000, 790]],
            ], [self::VARIANT], true],
        ];
    }

    /** A split that the history doesn't tell: those who came by it are left out */
    public function testWhoCameByASplitNobodyKnowsIsLeftOut(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        $change = ['label' => 'Traffic split', 'from' => 'something else', 'to' => '50% original, 50% variant'];
        $item = $plugin->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [$change]]);
        $at = Db::prepareDateForDb(new DateTime('-6 days'));
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => $at], ['id' => $item->id]);
        $this->addResults($test, [
            '-10 days' => [[5000, 500], [5000, 700]],
            '-2 days' => [[4000, 400], [4000, 410]],
        ]);

        $stats = $plugin->stats->getSummaryStats($test);
        $this->assertSame([self::VARIANT, ['split' => false]], [$stats['winner'], $stats['crossChecks']]);

        $this->addResults($test, ['-1 days' => [[4000, 400], [4000, 560]]]);
        $plugin->state->delete(StatsService::LOOKS_KEY . $test->id);
        $this->assertSame(['split' => true], $plugin->stats->getSummaryStats($test)['crossChecks']);
    }

    // ========================================
    // Tests that have ended
    // ========================================

    /**
     * An ended test's result is worked out again, by what's asked now: its winner can have been called by a version that
     * didn't ask this. Or it was never judged while it ran, as it ended with too few visitors for the Minimum Detectable
     * Effect there was then.
     *
     * @dataProvider endedTests
     * @param array<string, array<int[]>> $days
     */
    public function testTheResultOfAnEndedTestHasToHoldToo(string $judged, array $days, bool $holds): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        StoredResults::changeSplit($test, 10, '-6 days');
        $this->addResults($test, $days);
        $settings = $plugin->getSettings();
        $settings->minimumDetectableEffect = $judged === 'never' ? .02 : .25;
        $this->assertSame($judged !== 'never', $plugin->stats->getSummaryStats($test)['verdictReady']);
        $settings->minimumDetectableEffect = .25;
        if ($judged === 'by an earlier version') {
            $this->forgetLooks($test, '*|split');
        }
        $this->assertTrue($plugin->tests->completeTest($test, self::VARIANT));
        $test = $plugin->tests->getTestById((int) $test->id);

        foreach (['', 'after cleanup'] as $when) {
            if ($when !== '') {
                $plugin->stats->rememberCrossChecks($test);
                Db::delete('{{%abtestcraft_visitors}}', ['testId' => $test->id]);
                Db::delete('{{%abtestcraft_visitor_goals}}', ['testId' => $test->id]);
            }
            $stats = $plugin->stats->getTestStats($test);
            $this->assertSame(
                [self::VARIANT, ['split' => $holds], $holds ? null : 'splitChanged'],
                [$stats['winner'], $stats['crossChecks'], $stats['doubt']['reason'] ?? null],
                $when
            );
            $this->assertNotNull($stats['breakdownDoubt']);
        }
    }

    /** @return array<string, array{string, array<string, array<int[]>>, bool}> */
    public static function endedTests(): array
    {
        $days = [
            'a wrong winner' => [
                ['-10 days' => [[4000, 480], [4000, 480]], '-2 days' => [[9000, 720], [1000, 80]]], false,
            ],
            'a real one' => [
                ['-10 days' => [[4000, 400], [4000, 560]], '-2 days' => [[9000, 630], [1000, 100]]], true,
            ],
        ];
        $cases = [];
        foreach ($days as $what => $case) {
            foreach (['while it ran', 'by an earlier version', 'never'] as $judged) {
                $cases["$what, judged: $judged"] = [$judged, ...$case];
            }
        }

        return $cases;
    }

    /** Once it has ended it can still be judged on another goal: what cleanup kept doesn't tell of that one */
    public function testWhatCleanupKeepsIsAboutTheGoalOfThen(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        $test->getFirstVariant()->trafficShare = 10;
        StoredResults::changeSplit($test, 50, '-6 days');
        foreach ([['-10 days', [9000, 1080], [1000, 120], 40], ['-2 days', [4000, 320], [4000, 320], 170]] as $day) {
            [$at, $original, $variant, $more] = $day;
            StoredResults::add($test, self::CONTROL, $original, $at, Goal::TYPE_PHONE);
            StoredResults::add($test, self::VARIANT, $variant, $at, Goal::TYPE_PHONE);
            StoredResults::add($test, self::VARIANT, [0, $more], $at, Goal::TYPE_EMAIL);
        }
        $this->assertSame(['split' => true], $plugin->stats->getSummaryStats($test)['crossChecks']);
        TestRecord::updateAll(['status' => Test::STATUS_COMPLETED], ['id' => $test->id]);
        $test = $plugin->tests->getTestById((int) $test->id);

        foreach (['', 'after cleanup'] as $when) {
            if ($when !== '') {
                $plugin->stats->rememberCrossChecks($test);
                Db::delete('{{%abtestcraft_visitors}}', ['testId' => $test->id]);
                Db::delete('{{%abtestcraft_visitor_goals}}', ['testId' => $test->id]);
            }
            foreach ([null => [self::VARIANT, true], Goal::TYPE_PHONE => [self::CONTROL, false]] as $goal => [$winner, $holds]) {
                $test->primaryGoalType = $goal ?: null;
                $stats = $plugin->stats->getSummaryStats($test);
                $this->assertSame([$winner, ['split' => $holds]], [$stats['winner'], $stats['crossChecks']], "$goal $when");
            }
            $test->primaryGoalType = null;
        }
    }

    /** So can the threshold: at 95% it had no winner, so what cleanup kept says nothing of the one it has at 90% */
    public function testWhatCleanupKeepsIsAboutTheThresholdOfThen(): void
    {
        $plugin = ABTestCraft::getInstance();
        $settings = $plugin->getSettings();
        $test = $this->createTest();
        StoredResults::changeSplit($test, 10, '-6 days');
        $this->addResults($test, [
            '-10 days' => [[4000, 436], [4000, 436]], '-2 days' => [[9000, 810], [1000, 90]],
        ]);
        $this->assertNull($plugin->stats->getSummaryStats($test)['winner']);
        $this->assertTrue($plugin->tests->completeTest($test));
        $test = $plugin->tests->getTestById((int) $test->id);

        foreach (['', 'after cleanup'] as $when) {
            if ($when !== '') {
                $plugin->stats->rememberCrossChecks($test);
                Db::delete('{{%abtestcraft_visitors}}', ['testId' => $test->id]);
                Db::delete('{{%abtestcraft_visitor_goals}}', ['testId' => $test->id]);
            }
            foreach ([[.95, null, true], [.9, self::VARIANT, false]] as [$threshold, $winner, $holds]) {
                $settings->significanceThreshold = $threshold;
                $stats = $plugin->stats->getSummaryStats($test);
                $this->assertSame([$winner, ['split' => $holds]], [$stats['winner'], $stats['crossChecks']], "$threshold $when");
            }
            $settings->significanceThreshold = .95;
        }
    }

    // ========================================
    // The breakdown by group
    // ========================================

    /**
     * What makes the whole test's numbers misleading does the same in every group of visitors, and nothing there allows
     * for it. So a group has its numbers then, and doesn't say that a version is likely better.
     *
     * @dataProvider testsWithGroups
     * @param int[]|null $split The variant's share before noon six days ago, and since
     * @param array<string, array{int[], int[]}> $days
     * @param string|null $says Why groups aren't compared
     */
    public function testGroupsArentComparedThenEither(?array $split, array $days, ?string $says, int $minimumDays = 7): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->minimumTestDays = $minimumDays;
        $test = $this->createTest();
        if ($split !== null) {
            $test->getFirstVariant()->trafficShare = $split[0];
            StoredResults::changeSplit($test, $split[1], '-6 days');
        }
        $this->addResults($test, $days);
        $of = fn(int $visitors, int $original, int $variant): array => [
            self::CONTROL => [$visitors, $original], self::VARIANT => [$visitors, $variant],
        ];
        StoredResults::addGroup($test, 'device', 'mobile', $of(20000, 2000, 2500));
        StoredResults::addGroup($test, 'device', 'desktop', $of(20000, 2000, 2010));
        StoredResults::addGroup($test, 'campaign', 'spring', $of(20000, 2500, 2000));
        StoredResults::addGroup($test, 'campaign', 'summer', $of(300, 30, 60));

        $stats = $plugin->stats->getTestStats($test);

        $verdicts = fn(string $dimension): array => array_column($stats['breakdown'][$dimension]['rows'], 'verdict', 'value');
        $devices = ['mobile' => 'better', 'desktop' => 'noDifference'];
        $campaigns = ['spring' => 'worse', 'summer' => 'tooFew'];
        if ($says === null) {
            $this->assertNull($stats['breakdownDoubt']);
            $this->assertSame([$devices, $campaigns], [$verdicts('device'), $verdicts('campaign')]);

            return;
        }
        $this->assertStringStartsWith($says, (string) $stats['breakdownDoubt']);
        $not = fn(array $verdicts): array => array_fill_keys(array_keys($verdicts), 'notCompared');
        $this->assertSame([$not($devices), ['summer' => 'tooFew'] + $not($campaigns)], [
            $verdicts('device'), ['summer' => $verdicts('campaign')['summer']] + $verdicts('campaign'),
        ]);
        $mobile = $stats['breakdown']['device']['rows'][0];
        $this->assertSame([null, null, 25.0], [$mobile['verdictVariant'], $mobile['verdictLabel'], $mobile['difference']]);
    }

    /** @return array<string, array<mixed>> */
    public static function testsWithGroups(): array
    {
        $changed = [
            '-10 days' => [[9000, 1080], [1000, 160]],
            '-2 days' => [[4000, 320], [4000, 490]],
        ];
        $missed = ['now' => [[400, 200], [370, 215, 30, 30]]];

        return [
            'nothing was changed, and nobody missed' => [null, ['now' => [[4000, 400], [4000, 520]]], null],
            'the split was changed, and the variant wins all the same' => [[10, 50], $changed, 'The traffic split was changed'],
            'it was, and hardly anybody came before' => [[50, 20], [
                '-10 days' => [[300, 30], [300, 30]], '-2 days' => [[12000, 1200], [2800, 340]],
            ], 'The traffic split was changed'],
            'it was, and the test hasn\'t run for long enough' => [[10, 50], $changed, 'The traffic split was changed', 30],
            'some of the variant\'s visitors were missed' => [null, $missed, "Some of one version's visitors"],
            'some were, and the test hasn\'t run for long enough' => [null, $missed, "Some of one version's visitors", 30],
            'as many of each version were missed' => [null, ['now' => [[4000, 400, 40, 40], [4000, 520, 40, 40]]], null],
            'visitors aren\'t split as configured' => [null, ['now' => [[4000, 400], [3000, 420]]], 'First see why'],
        ];
    }

    /** Once visitors were missed unevenly, that's the reason from then on, though it shows less and less */
    public function testWhyGroupsArentComparedStaysTheSame(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        $this->setResults($test, [self::CONTROL => [400, 200], self::VARIANT => [370, 215, 30, 30]]);
        $plugin->stats->getSummaryStats($test);
        // By now as many of each were
        $this->addResults($test, ['now' => [[4000, 400, 300], [4000, 400, 300]]]);
        $says = $plugin->stats->getTestStats($test)['breakdownDoubt'];
        $this->assertStringStartsWith("Some of one version's visitors", (string) $says);

        $plugin->state->delete(StatsService::LOOKS_KEY . $test->id);
        $plugin->stats->invalidateStatsCache((int) $test->id);
        $this->assertNull($plugin->stats->getTestStats($test)['breakdownDoubt']);
    }

    // ========================================
    // The guardrail
    // ========================================

    /**
     * A variant seems to do worse than an original that lacks those who didn't convert
     *
     * @dataProvider variantsThatSeemToDoWorse
     * @param int[] $original
     * @param int[] $variant
     */
    public function testTheGuardrailWaitsIfTheOriginalLacksVisitors(array $original, array $variant, bool $isWorse): void
    {
        $test = $this->createTest();
        $test->guardrail = ['enabled' => true, 'drop' => 10] + Test::GUARDRAIL_DEFAULTS;
        $triggers = function (array $original, array $variant) use ($test): bool {
            $this->setResults($test, [self::CONTROL => $original, self::VARIANT => $variant]);

            return ABTestCraft::getInstance()->stats->getSummaryStats($test)['guardrail']['shouldTrigger'];
        };
        $this->assertTrue($triggers(array_slice($original, 0, 2), $variant), 'It does worse');
        $this->assertSame($isWorse, $triggers($original, $variant));
        // (It goes by what's so now, unlike a winner)
        $asMany = intdiv($original[2] * $variant[0], $original[0]);
        $this->assertTrue($triggers($original, [...$variant, $asMany, $asMany]), 'Both lack some');
    }

    /** @return array<string, array{int[], int[], bool}> */
    public static function variantsThatSeemToDoWorse(): array
    {
        return [
            'by the conversions alone it\'s no drop of 10%' => [[1600, 1000, 200, 200], [1800, 930], false],
            // (1,860 of 3,660 against 2,640 of 5,400)
            'it\'s none among those who were counted' => [[4800, 3000, 1140, 1140], [5400, 2640], false],
            'it does worse in both' => [[1600, 1000, 300, 300], [1800, 800], true],
        ];
    }

    /** ... but not for those of a variant that's switched off. (By the conversions alone this is no drop of 10%.) */
    public function testTheGuardrailDoesntWaitForASwitchedOffVariant(): void
    {
        $test = $this->switchOff($this->createTest(2), 'variant2');
        $test->guardrail = ['enabled' => true, 'drop' => 10] + Test::GUARDRAIL_DEFAULTS;
        $this->setResults($test, [
            self::CONTROL => [1600, 1000], self::VARIANT => [1800, 930], 'variant2' => [1500, 750, 300, 300],
        ]);
        $guardrail = ABTestCraft::getInstance()->stats->getSummaryStats($test)['guardrail'];
        $this->assertSame([self::VARIANT], $guardrail['triggered']);
    }

    /** A variant seems to do worse than an original whose visitors are older, as the split was changed in its favour */
    public function testTheGuardrailWaitsIfTheVariantsVisitorsAreNewer(): void
    {
        $plugin = ABTestCraft::getInstance();
        $cases = [
            'it only has the newer visitors' => [[[4500, 1800], [500, 200]], [[1000, 200], [1000, 200]], false],
            'it does worse, but by 7%' => [[[13500, 5400], [1500, 555]], [[15000, 3000], [15000, 2775]], false],
            'it may be chance' => [[[4500, 1800], [500, 185]], [[1000, 200], [1000, 160]], false],
            'it may be, as one of two' => [
                [[4000, 1600], [500, 170], [500, 200]], [[1340, 268], [1320, 200], [1320, 264]], false,
            ],
            'it does worse' => [[[4500, 1800], [500, 100]], [[1000, 200], [1000, 100]], true],
            // 2% of the conversions are theirs, but the variant seems to do 25% worse because of them
            'hardly any of the first ones converted, and it got most of them' => [
                [[200, 2], [1800, 18]], [[4000, 400], [4000, 400]], false, 90,
            ],
        ];
        foreach ($cases as $name => $case) {
            [$before, $since, $isWorse, $share] = $case + [3 => 10];
            $test = $this->createTest(count($before) - 1);
            $test->guardrail = ['enabled' => true, 'drop' => 10, 'confidence' => .95] + Test::GUARDRAIL_DEFAULTS;
            foreach ($test->getVariants() as $variant) {
                $variant->trafficShare = $share;
            }
            $shares = array_fill_keys(array_slice(Variant::KEYS, 0, count($before) - 1), intdiv(100, count($before)));
            StoredResults::changeSplit($test, $shares, '-6 days');
            $this->addResults($test, ['-10 days' => $before, '-2 days' => $since]);
            $guardrail = $plugin->stats->getSummaryStats($test)['guardrail'];
            $this->assertSame([$isWorse, $isWorse ? [self::VARIANT] : []], [
                $guardrail['shouldTrigger'], $guardrail['triggered'],
            ], $name);
            $this->assertGreaterThan(10, $guardrail['observedDrop'], $name);
        }
    }

    /** As many convert in each version, but on another goal than the one that's watched */
    public function testTheGuardrailComparesTheGoalItWatches(): void
    {
        $test = $this->createTest();
        $watch = ['enabled' => true, 'drop' => 10, 'goalType' => Goal::TYPE_PHONE];
        $test->guardrail = $watch + Test::GUARDRAIL_DEFAULTS;
        $test->getFirstVariant()->trafficShare = 10;
        StoredResults::changeSplit($test, 50, '-6 days');
        foreach ([[4500, 500, '-10 days'], [1000, 1000, '-2 days']] as [$control, $variant, $at]) {
            StoredResults::add($test, self::CONTROL, [$control, intdiv($control, 5)], $at, Goal::TYPE_PHONE);
            StoredResults::add($test, self::VARIANT, [$variant, intdiv($variant, 10)], $at, Goal::TYPE_PHONE);
            StoredResults::add($test, self::VARIANT, [0, intdiv($variant, 10)], $at, Goal::TYPE_EMAIL);
        }
        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);
        $this->assertSame([self::VARIANT], $stats['guardrail']['triggered']);
    }

    // ========================================
    // Several requests at once
    // ========================================

    /**
     * R59-C4-D5: what another request saw in the meantime isn't lost. (Two at once: a look at one question, and the
     * first one at another.)
     *
     * @dataProvider looksAtOnce
     */
    public function testWhatAnotherRequestSawIsKept(string $look): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest();
        $this->setResults($test, [self::CONTROL => [3000, 300], self::VARIANT => [3000, 320]], goal: Goal::TYPE_FORM);
        if ($look === 'later') {
            $plugin->stats->getSummaryStats($test);
        }
        $state = $plugin->state;
        $other = clone $test;
        $other->primaryGoalType = Goal::TYPE_FORM;
        try {
            // The other one gets in between reading and writing
            $plugin->set('state', new class ($state, fn() => $plugin->stats->getSummaryStats($other)) extends StateService {
                private bool $isIn = false;

                public function __construct(private StateService $inner, private \Closure $other)
                {
                    parent::__construct();
                }

                public function add(string $key, string $value): bool
                {
                    $this->letIn();

                    return $this->inner->add($key, $value);
                }

                public function replace(string $key, string $was, string $value): bool
                {
                    $this->letIn();

                    return $this->inner->replace($key, $was, $value);
                }

                private function letIn(): void
                {
                    if (!$this->isIn) {
                        $this->isIn = true;
                        ($this->other)();
                    }
                }
            });
            $this->setResults($test, [self::CONTROL => [6000, 600], self::VARIANT => [6000, 740]], goal: Goal::TYPE_FORM);
            $this->assertSame(self::VARIANT, $plugin->stats->getSummaryStats($test)['winner']);
        } finally {
            $plugin->set('state', $state);
        }
        $looks = json_decode((string) $state->get(StatsService::LOOKS_KEY . $test->id), true);
        $this->assertEqualsCanonicalizing(['*', Goal::TYPE_FORM], array_keys($looks));
        $this->assertSame([self::VARIANT], array_keys($looks['*'][$look]));
    }

    /** @return array<string, array{string}> */
    public static function looksAtOnce(): array
    {
        return ['the first look of all' => ['first'], 'a later one' => ['later']];
    }

    // ========================================

    /**
     * @param array<string, mixed> $attributes
     */
    private function createTest(int $variants = 1, array $attributes = []): Test
    {
        $entries = (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(2)->column();
        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Compared again';
        $record->handle = 'crossChecks' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = (int) $entries[0];
        $record->goalType = Goal::TYPE_FORM;
        $record->startedAt = Db::prepareDateForDb(new DateTime('-14 days'));
        $record->save(false);
        foreach (array_slice(Variant::KEYS, 0, $variants) as $key) {
            TestVariants::add($record->id, (int) $entries[1], share: $variants === 1 ? 50 : 33, key: $key);
        }
        $this->testIds[] = (int) $record->id;

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    private function switchOff(Test $test, string $key): Test
    {
        $plugin = ABTestCraft::getInstance();
        $off = ['disabledAt' => Db::prepareDateForDb(new DateTime())];
        Db::update('{{%abtestcraft_variants}}', $off, ['testId' => $test->id, 'key' => $key]);
        $plugin->variants->forget((int) $test->id);

        return $plugin->tests->getTestById((int) $test->id);
    }

    /**
     * The test's results, in place of those it had
     *
     * @param array<string, int[]> $versions
     */
    private function setResults(Test $test, array $versions, string $at = 'now', ?string $goal = null): void
    {
        StoredResults::remove($test);
        foreach ($versions as $version => $numbers) {
            StoredResults::add($test, $version, $numbers, $at, $goal);
        }
    }

    /**
     * @param array<string, array<int[]>> $days The original and each variant at some times
     */
    private function addResults(Test $test, array $days): void
    {
        foreach ($days as $at => $versions) {
            foreach ($versions as $i => $numbers) {
                StoredResults::add($test, [self::CONTROL, ...Variant::KEYS][$i], $numbers, $at);
            }
        }
    }

    private function setTimeOfLooks(Test $test, string $at): void
    {
        $state = ABTestCraft::getInstance()->state;
        $looks = (string) $state->get(StatsService::LOOKS_KEY . $test->id);
        $time = (new DateTime($at))->format(DATE_ATOM);
        $state->set(StatsService::LOOKS_KEY . $test->id, (string) preg_replace('/"at":"[^"]+"/', "\"at\":\"$time\"", $looks));
    }

    private function forgetLooks(Test $test, string $question): void
    {
        $state = ABTestCraft::getInstance()->state;
        $looks = json_decode((string) $state->get(StatsService::LOOKS_KEY . $test->id), true);
        $this->assertArrayHasKey($question, $looks);
        $state->set(StatsService::LOOKS_KEY . $test->id, (string) json_encode(array_diff_key($looks, [$question => 0])));
    }
}
