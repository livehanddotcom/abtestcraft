<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\services\VariantDraftsService;
use livehand\abtestcraft\services\VariantsService;
use livehand\abtestcraft\tests\Support\SlowResults;

/**
 * Several variants in one test (1.8.0): drafts per variant, the traffic
 * split, the corrected statistics and winner rule, the guardrail switching
 * off one variant, publishing one variant, and variant entries going away.
 */
class MultiVariantIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] */
    private array $pageIds = [];

    private ?User $admin = null;

    protected function _before(): void
    {
        $this->admin = User::find()->admin()->status(null)->one();
        if (!$this->admin) {
            $this->markTestSkipped('Needs an admin user');
        }
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_visitor_goals}}', ['testId' => $id])->execute();
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_daily_stats}}', ['testId' => $id])->execute();
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_segment_stats}}', ['testId' => $id])->execute();
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        foreach (array_reverse($this->pageIds) as $id) {
            foreach (Entry::find()->draftOf($id)->site('*')->status(null)->unique()->all() as $draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
            $page = Entry::find()->id($id)->site('*')->status(null)->trashed(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
            ABTestCraft::getInstance()->state->delete(TestsService::ONCE_TESTED_KEY . $id);
        }
        unset($_COOKIE['_abtestcraft_vid']);
        ABTestCraft::getInstance()->variants->forget();
    }

    // ========================================
    // Making the test
    // ========================================

    public function testEachDraftVariantGetsItsOwnNamedDraft(): void
    {
        $page = $this->makePage();
        $test = $this->createDraftTest($page, 3);

        $variants = $test->getVariants();
        $this->assertSame(['variant', 'variant2', 'variant3'], $test->getVariantKeys());
        $this->assertSame(['control' => 'Original', 'variant' => 'Variant A', 'variant2' => 'Variant B', 'variant3' => 'Variant C'], $test->getVersionLabels());
        $draftIds = array_map(fn(Variant $variant) => $variant->draftId, $variants);
        $this->assertCount(3, array_unique(array_filter($draftIds)), 'Three different drafts');

        $names = array_map(
            fn(int $draftId) => VariantDraftsService::draftBehavior(Entry::find()->draftId($draftId)->status(null)->one())->draftName,
            $draftIds
        );
        $this->assertSame([
            'A/B test variant A: ' . $test->name,
            'A/B test variant B: ' . $test->name,
            'A/B test variant C: ' . $test->name,
        ], $names);

        // Stored and read back
        $loaded = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame(['control' => 25, 'variant' => 25, 'variant2' => 25, 'variant3' => 25], $loaded->getTrafficShares());
        $this->assertSame($test->getVariantDraftIds(), $loaded->getVariantDraftIds());
    }

    public function testChangingTheOriginalPageGivesEachVariantANewDraft(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2);
        $oldDraftIds = $test->getVariantDraftIds();
        $newPage = $this->makePage();

        // What the settings form does when the original page changes
        $test->controlEntryId = (int) $newPage->id;
        foreach ($test->getVariants() as $variant) {
            $variant->draftId = null;
            $variant->createDraft = true;
        }
        $test->setVariants($test->getVariants());
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));

        ABTestCraft::getInstance()->variants->forget();
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertCount(2, $test->getVariantDraftIds());
        foreach (['variant', 'variant2'] as $key) {
            $this->assertSame((int) $newPage->id, (int) $test->getVariantEntry($key)?->getCanonicalId(), "{$key} is a draft of the new page");
        }
        foreach ($oldDraftIds as $i => $draftId) {
            $draft = Entry::find()->draftId($draftId)->status(null)->one();
            $this->assertSame(
                'Variant ' . ['A', 'B'][$i] . ' from A/B test “' . $test->name . '” (replaced)',
                VariantDraftsService::draftBehavior($draft)->draftName,
                'The old drafts stay, as regular drafts of the old page'
            );
        }
    }

    public function testChangingOnlyTheParentWarnsAboutThePageAddress(): void
    {
        $page = $this->makeStructurePage();
        $parent = $this->makeStructurePage();
        $test = new Test();
        $test->controlEntryId = (int) $page->id;
        $test->siteId = (int) $page->siteId;
        $draft = Craft::$app->getDrafts()->createDraft($page);
        $this->assertSame('', $test->getDraftPublishWarning($draft));
        $draft->setParentId((int) $parent->id);
        $this->assertTrue(Craft::$app->getElements()->saveElement($draft));
        $this->assertStringContainsString('address', $test->getDraftPublishWarning($draft));
    }

    public function testTheSplitIsFollowed(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, [40, 20, 40]);
        $this->assertSame(['control' => 40, 'variant' => 20, 'variant2' => 40], $test->getTrafficShares());

        $counts = ['control' => 0, 'variant' => 0, 'variant2' => 0];
        for ($i = 0; $i < 6000; $i++) {
            $counts[ABTestCraft::getInstance()->assignment->pickVersion($test)]++;
        }
        $this->assertEqualsWithDelta(2400, $counts['control'], 200);
        $this->assertEqualsWithDelta(1200, $counts['variant'], 160);
        $this->assertEqualsWithDelta(2400, $counts['variant2'], 200);

        // A variant switched off gets nobody new; the others share its traffic
        $test->getVariant('variant2')->disabledAt = new DateTime();
        $test->setVariants($test->getVariants());
        for ($i = 0; $i < 500; $i++) {
            $this->assertNotSame('variant2', ABTestCraft::getInstance()->assignment->pickVersion($test));
        }
    }

    public function testEachEntryVariantIsCheckedOnItsOwn(): void
    {
        $page = $this->makePage();
        $variantA = $this->makePage();
        $test = $this->newEntryTest($page, [$variantA, null, $variantA]);

        $this->assertFalse($test->validate());
        $this->assertSame(['Choose an entry for Variant B.'], $test->getErrors('variantEntries_variant2'));
        $this->assertSame(['Each variant needs a different entry, other than the original.'], $test->getErrors('variantEntries_variant3'));
        $this->assertSame([], $test->getErrors('variantEntries_variant'), 'Variant A is fine');

        // The original page itself, and (in a structure) a child page of it
        $isStructure = $page->getSection()?->type === \craft\models\Section::TYPE_STRUCTURE;
        $test = $this->newEntryTest($page, [$variantA, $page, $isStructure ? $this->makePage($page) : $this->makePage()]);
        $this->assertFalse($test->validate());
        $this->assertSame(['Each variant needs a different entry, other than the original.'], $test->getErrors('variantEntries_variant2'));
        if ($isStructure) {
            $this->assertSame(["Variant C can't be a child page of the original."], $test->getErrors('variantEntries_variant3'));
        }

        // Shares over 100%
        $test = $this->newEntryTest($page, [$variantA, $this->makePage(), $this->makePage()], [10, 40, 30, 40]);
        $this->assertFalse($test->validate());
        $this->assertContains('The versions\' shares of the traffic add up to more than 100%.', $test->getErrors('trafficShares'));

        $test = $this->newEntryTest($page, [$variantA, $this->makePage(), $this->makePage()]);
        $this->assertTrue($test->validate(), json_encode($test->getErrors()));
    }

    public function testATestWithAMissingVariantEntryCantStart(): void
    {
        $page = $this->makePage();
        $variantB = $this->makePage();
        $test = $this->newEntryTest($page, [$this->makePage(), $variantB]);
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;
        (new GoalRecord(['testId' => $test->id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => [], 'sortOrder' => 0]))->save(false);

        Craft::$app->getElements()->deleteElement($variantB, true);
        ABTestCraft::getInstance()->variants->forget();
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);

        $this->assertNull($test->getVariant('variant2')->entryId, 'Set to null, the test stays');
        $this->assertSame("Variant B's entry is missing. Choose one on the test's settings page.", ABTestCraft::getInstance()->tests->startTest($test));
        // It can still be saved (to choose another entry) while it isn't a draft
        $test->status = Test::STATUS_PAUSED;
        $this->assertTrue($test->validate(['trafficShares']), json_encode($test->getErrors()));
    }

    public function testARunningTestWhoseVariantPageIsTrashedCanStillBePausedAndEnded(): void
    {
        foreach ([1, 2] as $count) {
            $page = $this->makePage();
            $variants = array_map(fn() => $this->makePage(), range(1, $count));
            $test = $this->newEntryTest($page, $variants);
            $test->status = Test::STATUS_RUNNING;
            $test->startedAt = new \DateTime('-2 days');
            $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
            $this->testIds[] = (int) $test->id;

            // Moved to the trash (it keeps its ID, so the variant still points at it)
            Craft::$app->getElements()->deleteElement(end($variants));
            ABTestCraft::getInstance()->variants->forget();

            $tests = ABTestCraft::getInstance()->tests;
            $test = $tests->getTestById((int) $test->id);
            $this->assertTrue($tests->pauseTest($test), "{$count} variant(s): " . json_encode($test->getErrors()));
            $test = $tests->getTestById((int) $test->id);
            $this->assertTrue($tests->completeTest($test), "{$count} variant(s): " . json_encode($test->getErrors()));
        }
    }

    public function testARunningTestWhoseVariantPageMovesUnderTheOriginalCanStillBePausedAndEnded(): void
    {
        $page = $this->makeStructurePage();
        $structureId = (int) $page->getSection()->structureId;
        $variant = $this->makeStructurePage();
        $test = $this->newEntryTest($page, [$variant]);
        $test->status = Test::STATUS_RUNNING;
        $test->startedAt = new \DateTime('-2 days');
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;

        // Moved under the original after the test started
        Craft::$app->getStructures()->append($structureId, $variant, $page, 'auto');

        $tests = ABTestCraft::getInstance()->tests;
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->pauseTest($test), json_encode($test->getErrors()));
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->completeTest($test), json_encode($test->getErrors()));

        // Still refused before a test starts
        $draft = $this->newEntryTest($page, [$variant]);
        $this->assertFalse($draft->validate());
        $this->assertSame(["Variant can't be a child page of the original."], $draft->getErrors('variantEntries_variant'));
    }

    // ========================================
    // Statistics
    // ========================================

    public function testOneVariantBeatsTheOriginal(): void
    {
        $test = $this->createDraftTest($this->makePage(), 3, null, Test::STATUS_RUNNING);
        $stats = $this->stats($test, [
            'control' => [20000, 2000],
            'variant' => [20000, 2040],
            'variant2' => [20000, 2400],
            'variant3' => [20000, 1980],
        ]);

        $this->assertSame('variant2', $stats['winner']);
        $this->assertTrue($stats['isSignificant']);
        $this->assertTrue($stats['comparisons']['variant2']['significant']);
        $this->assertFalse($stats['comparisons']['variant']['significant']);
        $this->assertSame(20.0, $stats['improvement'], 'The winner\'s lift');
        $this->assertNull($stats['runnerUp']);
        $this->assertSame('variant2', $stats['bestVariant']);
    }

    public function testThePlannedSampleGrowsWithMoreVariants(): void
    {
        $page = $this->makePage();
        $one = $this->stats($this->createDraftTest($page, 1, null, Test::STATUS_RUNNING), ['control' => [1000, 100], 'variant' => [1000, 100]]);
        $three = $this->stats(
            $this->createDraftTest($this->makePage(), 3, null, Test::STATUS_RUNNING),
            ['control' => [1000, 100], 'variant' => [1000, 100], 'variant2' => [1000, 100], 'variant3' => [1000, 100]]
        );

        $ratio = $three['sampleSizeNeeded'] / $one['sampleSizeNeeded'];
        $this->assertEqualsWithDelta(1.33, $ratio, 0.05, 'About 1.3 times as many per version with 3 variants');
    }

    public function testTheOriginalWinsWhenEveryVariantIsWorse(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $stats = $this->stats($test, ['control' => [20000, 2400], 'variant' => [20000, 2000], 'variant2' => [20000, 1950]]);
        $this->assertSame('control', $stats['winner']);

        // One variant no different: nobody wins
        $stats = $this->stats($test, ['control' => [20000, 2400], 'variant' => [20000, 2000], 'variant2' => [20000, 2390]]);
        $this->assertNull($stats['winner']);
    }

    /**
     * A version that never reaches a goal the others reach often (a variant
     * without the tracked form, say) is flagged; a quiet goal isn't
     */
    public function testAVersionThatNeverReachesAGoalIsFlagged(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $build = new \ReflectionMethod(StatsService::class, 'buildStats');
        $totals = function(array $formConverted) {
            $totals = [];
            foreach ($formConverted as $version => $converted) {
                $totals[$version] = [
                    '*' => ['impressions' => 0, 'conversions' => $converted, 'visitors' => 2000, 'convertedVisitors' => $converted],
                    'form' => ['impressions' => 0, 'conversions' => $converted, 'visitors' => 0, 'convertedVisitors' => $converted],
                ];
            }
            return $totals;
        };

        $stats = $build->invoke(ABTestCraft::getInstance()->stats, $test, $totals(['control' => 60, 'variant' => 55, 'variant2' => 0]));
        $this->assertSame([['goal' => 'form', 'version' => 'variant2', 'expected' => 58]], $stats['missingGoals']);

        // Too few expected to tell: about 3
        $stats = $build->invoke(ABTestCraft::getInstance()->stats, $test, $totals(['control' => 3, 'variant' => 3, 'variant2' => 0]));
        $this->assertSame([], $stats['missingGoals']);

    }

    public function testACloseRunnerUpIsNoted(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $stats = $this->stats($test, ['control' => [20000, 2000], 'variant' => [20000, 2380], 'variant2' => [20000, 2400]]);

        $this->assertSame('variant2', $stats['winner']);
        $this->assertSame('variant', $stats['runnerUp']);
    }

    /**
     * With three variants and no real difference, the chance of any false
     * winner stays near the significance setting (5%), not the ~14% three
     * uncorrected comparisons would give
     */
    public function testFalseWinnersStayRare(): void
    {
        $test = $this->createDraftTest($this->makePage(), 3, null, Test::STATUS_RUNNING);
        $build = new \ReflectionMethod(StatsService::class, 'buildStats');
        mt_srand(42);

        $runs = 400;
        $falseWinners = 0;
        for ($run = 0; $run < $runs; $run++) {
            $totals = [];
            foreach ($test->getVersionKeys() as $version) {
                $visitors = 25000;
                $converted = self::binomial($visitors, 0.10);
                $totals[$version] = ['*' => ['impressions' => 0, 'conversions' => 0, 'visitors' => $visitors, 'convertedVisitors' => $converted]];
            }
            // ('' for what was seen before: each run is another test, judged for the first time)
            $stats = $build->invoke(ABTestCraft::getInstance()->stats, $test, $totals, null, '');
            if ($stats['winner'] !== null) {
                $falseWinners++;
            }
        }

        $this->assertLessThan(0.085, $falseWinners / $runs, "{$falseWinners} false winners in {$runs} runs");
    }

    /**
     * The new-test form's estimate (and the settings page's examples) give the
     * planned sample the results page will use
     */
    public function testTheRunTimeEstimateMatchesThePlannedSample(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $variable = new \livehand\abtestcraft\variables\ABTestCraftVariable();
        $test = $this->createDraftTest($this->makePage(), 3, null, Test::STATUS_RUNNING);
        $planned = $this->stats($test, [
            'control' => [20000, 1000], 'variant' => [20000, 1000], 'variant2' => [20000, 1000], 'variant3' => [20000, 1000],
        ])['sampleSizeNeeded'];

        // The form's formula, with the z-values it's given
        $est = $variable->getEstimatorSettings();
        $p1 = 0.05;
        $p2 = $p1 * (1 + $est['mde']);
        $pooled = ($p1 + $p2) / 2;
        $num = $est['zAlpha'][3] * sqrt(2 * $pooled * (1 - $pooled)) + $est['zBeta'] * sqrt($p1 * (1 - $p1) + $p2 * (1 - $p2));
        $this->assertSame($planned, (int) ceil(($num / ($p2 - $p1)) ** 2));

        // The settings page's examples
        foreach ($variable->getSampleSizeExamples(0.05, 1000) as $row) {
            if (abs($row['mde'] - $settings->minimumDetectableEffect) < 0.0001) {
                $this->assertSame($planned, $row['perVersion'][3]);
                $this->assertSame(max($settings->minimumTestDays, (int) ceil($planned * 4 / 1000)), $row['days'][3]);
            }
        }
    }

    public function testTheSettingsPageExamplesSurviveARefusedConfidence(): void
    {
        // A refused save shows the page again with what was typed: the examples use the default confidence
        $settings = ABTestCraft::getInstance()->getSettings();
        $saved = $settings->significanceThreshold;
        $variable = new \livehand\abtestcraft\variables\ABTestCraftVariable();
        $atDefault = null;
        try {
            $settings->significanceThreshold = 0.95;
            $atDefault = $variable->getSampleSizeExamples(0.05, 1000);
            foreach ([-1e9, 5.0, 0.5] as $typed) {
                $settings->significanceThreshold = $typed;
                $this->assertSame($atDefault, $variable->getSampleSizeExamples(0.05, 1000), "Confidence {$typed}");
            }
        } finally {
            $settings->significanceThreshold = $saved;
        }
    }

    public function testAVariantEntryShowsANoticeInTheEntryEditor(): void
    {
        $page = $this->makePage();
        $variantB = $this->makePage();
        $test = $this->newEntryTest($page, [$this->makePage(), $variantB]);
        $test->status = Test::STATUS_RUNNING;
        $test->startedAt = new DateTime();
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;

        $context = ABTestCraft::getInstance()->variantDrafts->getEditorContext($variantB);
        $this->assertSame('variantEntry', $context['kind'] ?? null);
        $this->assertSame('Variant B', $context['variantLabel']);
        $render = fn(bool $canManage) => Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', [
            'kind' => $context['kind'],
            'test' => $context['test'],
            'variantLabel' => $context['variantLabel'],
            'canManage' => $canManage,
        ], \craft\web\View::TEMPLATE_MODE_CP);
        $html = $render(true);
        $this->assertStringContainsString('This entry is Variant B in the A/B test', $html);
        $this->assertStringContainsString('pause the test first', $html);
        // Someone who can't pause it is told who can (R17-P4)
        $this->assertStringContainsString('ask someone who manages A/B tests to pause it first', $render(false));

        // Not once the test has ended (and isn't showing it)
        $test->status = Test::STATUS_COMPLETED;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->assertNull(ABTestCraft::getInstance()->variantDrafts->getEditorContext($variantB));
    }

    /**
     * A real improvement of the "smallest change worth detecting" is caught
     * about 80% of the time at the planned sample, with several variants too
     * (the planned sample is sized for that power)
     */
    public function testARealImprovementIsUsuallyCaught(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $test = $this->createDraftTest($this->makePage(), 3, null, Test::STATUS_RUNNING);
        $build = new \ReflectionMethod(StatsService::class, 'buildStats');
        mt_srand(11);

        // A little over the planned sample: it's recalculated from the original's observed rate, which varies
        $n = (int) ceil(1.10 * \livehand\abtestcraft\helpers\Statistics::sampleSizePerGroup(
            0.10,
            $settings->minimumDetectableEffect,
            1 - (1 - $settings->significanceThreshold) / 3
        ));
        $runs = 300;
        $caught = 0;
        for ($run = 0; $run < $runs; $run++) {
            $totals = [];
            foreach ($test->getVersionKeys() as $version) {
                $rate = $version === 'variant2' ? 0.10 * (1 + $settings->minimumDetectableEffect) : 0.10;
                $converted = self::binomial($n, $rate);
                $totals[$version] = ['*' => ['impressions' => 0, 'conversions' => $converted, 'visitors' => $n, 'convertedVisitors' => $converted]];
            }
            if ($build->invoke(ABTestCraft::getInstance()->stats, $test, $totals, null, '')['winner'] === 'variant2') {
                $caught++;
            }
        }

        $this->assertGreaterThan(0.72, $caught / $runs, "Caught {$caught} of {$runs}");
    }

    // ========================================
    // The guardrail
    // ========================================

    public function testTheGuardrailSwitchesOffOnlyTheLosingVariant(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $test->guardrail = ['enabled' => true, 'drop' => 25, 'confidence' => 0.99, 'minVisitors' => 100, 'minConversions' => 10, 'action' => Test::GUARDRAIL_PAUSE];
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->addDailyStats($test, ['control' => [3000, 300], 'variant' => [3000, 310], 'variant2' => [3000, 120]]);

        $result = ABTestCraft::getInstance()->rules->checkTest($test);

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame(Test::STATUS_RUNNING, $test->status, 'The test carries on');
        $this->assertTrue($test->getVariant('variant2')->isDisabled());
        $this->assertFalse($test->getVariant('variant')->isDisabled());
        $this->assertStringContainsString('Variant B', (string) $result);
        $this->assertStringContainsString('Variant B converted 60% worse', (string) $test->getVariant('variant2')->disabledReason);
        $this->assertSame(['control', 'variant'], $test->getActiveVersionKeys());

        // Its visitors aren't counted any more
        $visitorId = StringHelper::UUID();
        (new VisitorRecord(['testId' => $test->id, 'visitorId' => $visitorId, 'variant' => 'variant2', 'converted' => false]))->save(false);
        $_COOKIE['_abtestcraft_vid'] = $visitorId;
        $this->assertFalse(ABTestCraft::getInstance()->tracking->recordConversion($test, Goal::TYPE_PHONE));

        $history = ABTestCraft::getInstance()->activity->getForTest((int) $test->id);
        $this->assertContains('Variant B switched off', array_map(fn($item) => $item->getSummary(), $history));
    }

    /**
     * Someone saves a test's settings, or ends it, while the guardrail's check is working out its results: the check
     * put the old settings and split back, and switched a variant off in an ended test
     */
    public function testTheGuardrailActsOnTheTestAsItIsByThen(): void
    {
        $guardrail = ['enabled' => true, 'drop' => 25, 'confidence' => 0.99, 'minVisitors' => 100, 'minConversions' => 10, 'action' => Test::GUARDRAIL_PAUSE];
        $plugin = ABTestCraft::getInstance();
        $make = function (string $losing = 'variant2') use ($guardrail, $plugin): Test {
            $variants = $losing === 'variant2' ? 2 : 1;
            $test = $this->createDraftTest($this->makePage(), $variants, null, Test::STATUS_RUNNING);
            $test->guardrail = $guardrail;
            $this->assertTrue($plugin->tests->saveTest($test));
            $this->addDailyStats($test, [$losing => [3000, 120]] + ['control' => [3000, 300], 'variant' => [3000, 310]]);

            return $test;
        };
        $stored = fn(Test $test) => $plugin->tests->getTestById((int) $test->id);

        $test = $make();
        SlowResults::during(fn() => $plugin->rules->checkTest($test), function () use ($test, $plugin, $stored): void {
            $edited = $stored($test);
            $edited->name = 'Renamed meanwhile';
            $edited->getVariant('variant')->trafficShare = 50;
            $edited->getVariant('variant2')->trafficShare = 10;
            $this->assertTrue($plugin->tests->saveSettings($edited));
        });
        $this->assertSame('Renamed meanwhile', $stored($test)->name);
        $this->assertSame(['control' => 40, 'variant' => 50, 'variant2' => 10], $stored($test)->getTrafficShares());
        $this->assertTrue($stored($test)->getVariant('variant2')->isDisabled());
        $this->assertFalse($stored($test)->getVariant('variant')->isDisabled());

        // Ended, or its guardrail switched off
        foreach ([
            fn(Test $other) => $plugin->tests->completeTest($other),
            function (Test $other) use ($plugin): bool {
                $other->guardrail = ['enabled' => false];
                return $plugin->tests->saveSettings($other);
            },
        ] as $change) {
            foreach (['variant', 'variant2'] as $losing) {
                $test = $make($losing);
                $result = SlowResults::during(
                    fn() => $plugin->rules->checkTest($test),
                    fn() => $this->assertTrue($change($stored($test))),
                );
                $this->assertNull($result);
                $this->assertFalse($stored($test)->getVariant($losing)->isDisabled());
                $this->assertNull($stored($test)->guardrailTriggeredAt);
                $history = array_map(fn($item) => $item->type, $plugin->activity->getForTest((int) $test->id));
                $this->assertNotContains(\livehand\abtestcraft\models\Activity::TYPE_VARIANT_SWITCHED_OFF, $history);
            }
        }
    }

    /**
     * And by what the guardrail is set to by then: "Pause the test", chosen just before, still ended it for good, and
     * a variant within a wider limit was still switched off. The next check goes by the new settings.
     */
    public function testTheGuardrailGoesByItsSettingsChangedMeanwhile(): void
    {
        $guardrail = ['enabled' => true, 'drop' => 25, 'confidence' => 0.99, 'minVisitors' => 100, 'minConversions' => 10, 'action' => Test::GUARDRAIL_END];
        $plugin = ABTestCraft::getInstance();
        $stored = fn(Test $test): Test => $plugin->tests->getTestById((int) $test->id);
        $checkWhileChanging = function (Test $test, array $to) use ($guardrail, $plugin, $stored): void {
            $test->guardrail = $guardrail;
            $this->assertTrue($plugin->tests->saveTest($test));
            $result = SlowResults::during(fn() => $plugin->rules->checkTest($test), function () use ($test, $to, $guardrail, $plugin, $stored): void {
                $edited = $stored($test);
                $edited->guardrail = array_merge($guardrail, $to);
                $this->assertTrue($plugin->tests->saveSettings($edited));
            });
            $this->assertNull($result);
            $this->assertSame(Test::STATUS_RUNNING, $stored($test)->status);
        };

        $one = $this->createDraftTest($this->makePage(), 1, null, Test::STATUS_RUNNING);
        $this->addDailyStats($one, ['control' => [3000, 300], 'variant' => [3000, 120]]);
        $checkWhileChanging($one, ['action' => Test::GUARDRAIL_PAUSE]);
        $plugin->rules->checkTest($one);
        $this->assertSame(Test::STATUS_PAUSED, $stored($one)->status);

        $two = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $this->addDailyStats($two, ['control' => [3000, 300], 'variant' => [3000, 310], 'variant2' => [3000, 120]]);
        $checkWhileChanging($two, ['drop' => 80]);
        $plugin->rules->checkTest($two);
        $this->assertFalse($stored($two)->getVariant('variant2')->isDisabled());

        // Once it has switched off the last variant there's nothing left to test, whatever is changed then: the test
        // ran on with the original only, and nobody was told
        $both = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $both->guardrail = $guardrail;
        $this->assertTrue($plugin->tests->saveTest($both));
        $this->addDailyStats($both, ['control' => [3000, 300], 'variant' => [3000, 120], 'variant2' => [3000, 110]]);
        SlowResults::during(fn() => $plugin->rules->checkTest($both), function () use ($both, $guardrail, $plugin, $stored): void {
            $edited = $stored($both);
            $this->assertSame([Test::VARIANT_CONTROL], $edited->getActiveVersionKeys());
            $edited->guardrail = ['drop' => 80, 'action' => Test::GUARDRAIL_PAUSE] + $guardrail;
            $this->assertTrue($plugin->tests->saveSettings($edited));
        }, 2);
        $this->assertSame(Test::STATUS_PAUSED, $stored($both)->status, 'As it was set to by then');
        $this->assertNotNull($stored($both)->guardrailTriggeredAt);
    }

    /**
     * Another running test on the same page (a page moved into another test's
     * pages, say) used to stop the guardrail saving the switch-off, every
     * minute. Starting or moving a test still checks; switching off doesn't.
     */
    public function testTheGuardrailSwitchesOffAVariantDespiteAnOverlappingTest(): void
    {
        $page = $this->makePage();
        $test = $this->createDraftTest($page, 2, null, Test::STATUS_RUNNING);
        $test->guardrail = ['enabled' => true, 'drop' => 25, 'confidence' => 0.99, 'minVisitors' => 100, 'minConversions' => 10, 'action' => Test::GUARDRAIL_PAUSE];
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->addDailyStats($test, ['control' => [3000, 300], 'variant' => [3000, 310], 'variant2' => [3000, 120]]);

        // A second running test on the same page, saved without the check
        $other = new TestRecord();
        $other->siteId = (int) $page->siteId;
        $other->name = 'Overlapping ' . StringHelper::randomString(6);
        $other->handle = 'overlapping' . StringHelper::randomString(8);
        $other->status = Test::STATUS_RUNNING;
        $other->controlEntryId = (int) $page->id;
        $other->goalType = Goal::TYPE_PHONE;
        $other->startedAt = Db::prepareDateForDb(new DateTime('-1 day'));
        $other->save(false);
        $this->testIds[] = (int) $other->id;
        $this->assertNotNull(ABTestCraft::getInstance()->tests->getOverlappingRunningTest($test), 'The tests overlap');

        $result = ABTestCraft::getInstance()->rules->checkTest($test);

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertTrue($test->getVariant('variant2')->isDisabled(), (string) $result);
        $this->assertStringNotContainsString("couldn't switch off", (string) $result);

        // Starting it again on that page is still refused
        $test->status = Test::STATUS_PAUSED;
        $test->pausedAt = new DateTime();
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), 'Pausing is allowed');
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $test->status = Test::STATUS_RUNNING;
        $this->assertFalse(ABTestCraft::getInstance()->tests->saveTest($test), 'Resuming onto a page another test runs on');
        $this->assertNotEmpty($test->getErrors('controlEntryId'));
    }

    /**
     * After the guardrail switches off one of two variants: the breakdown,
     * the explainer and the weekly summary treat the one left as a
     * one-variant test, and the switched-off one keeps its numbers
     */
    public function testASwitchedOffVariantIsLeftOutOfTheComparisons(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $test->getVariant('variant2')->disabledAt = new DateTime('-1 day');
        $test->getVariant('variant2')->disabledReason = 'Variant B converted 40% worse than the original.';
        $test->setVariants($test->getVariants());
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);

        // Mobile: 10% against 10.65% on 20,000 each (p about 0.03): better on its own,
        // not after correcting for two comparisons
        foreach (['control' => 2000, 'variant' => 2130, 'variant2' => 2000] as $version => $converted) {
            foreach (['*' => [20000, $converted], Goal::TYPE_PHONE => [0, $converted]] as $goalType => [$visitors, $c]) {
                Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_segment_stats}}', [
                    'testId' => $test->id, 'date' => (new DateTime())->format('Y-m-d'), 'variant' => $version,
                    'dimension' => 'device', 'value' => 'mobile', 'goalType' => $goalType,
                    'visitors' => $visitors, 'convertedVisitors' => $c,
                ])->execute();
            }
        }
        $this->addDailyStats($test, ['control' => [20000, 2000], 'variant' => [20000, 2130], 'variant2' => [20000, 2000]]);

        $rows = array_column(ABTestCraft::getInstance()->segments->getBreakdown($test)['device']['rows'], null, 'value');
        $mobile = $rows['mobile'];
        $this->assertSame(20000, $mobile['visitors']['variant2'], 'Its numbers stay');
        $this->assertSame('better', $mobile['verdict']);
        $this->assertSame('variant', $mobile['verdictVariant']);
        $settings = ABTestCraft::getInstance()->getSettings();
        $this->assertSame(
            \livehand\abtestcraft\helpers\Statistics::sampleSizePerGroup(0.1, $settings->minimumDetectableEffect, $settings->significanceThreshold),
            $mobile['sampleNeeded'],
            'Planned at the uncorrected level'
        );

        $summarise = new \ReflectionMethod(ABTestCraft::getInstance()->notifications, 'summariseTest');
        $line = (string) $summarise->invoke(ABTestCraft::getInstance()->notifications, $test, ABTestCraft::getInstance()->stats->getTestStats($test));
        $this->assertSame(1, substr_count($line, '(switched off by the guardrail)'), $line);
        $this->assertMatchesRegularExpression('/variant B \S+ of [\d,]+ \(switched off by the guardrail\)/', $line);
        $this->assertStringContainsString('20,000 visitors', $line);
    }

    /**
     * R4: once every variant is switched off, the headline confidence is the switched-off variants' own (it
     * showed 0.0% beside a variant converting 50% worse, while diagnostics said 100%)
     */
    public function testTheHeadlineConfidenceOnceEveryVariantIsSwitchedOff(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_PAUSED);
        foreach ($test->getVariants() as $variant) {
            $variant->disabledAt = new DateTime('-1 day');
        }

        $stats = $this->stats($test, ['control' => [6000, 360], 'variant' => [6000, 180], 'variant2' => [6000, 200]]);

        $this->assertSame('variant2', $stats['headlineVariant'], 'The better of the two');
        $this->assertSame(99.9, $stats['confidencePercent']);
        $this->assertSame($stats['comparisons']['variant2']['confidence'], round(1 - $stats['pValue'], 4));
        $this->assertNull($stats['winner'], 'Still never a winner');
    }

    public function testTheLastVariantGoingPausesTheTestWithOneEmail(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $emails = $settings->notificationEmails;
        $settings->notificationEmails = 'qa@example.com';
        $subjects = [];
        $capture = function(\yii\mail\MailEvent $event) use (&$subjects) {
            $subjects[] = $event->message->getSubject();
            $event->isValid = false;
        };
        \yii\base\Event::on(\yii\mail\BaseMailer::class, \yii\mail\BaseMailer::EVENT_BEFORE_SEND, $capture);

        try {
            $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
            $test->guardrail = ['enabled' => true, 'drop' => 25, 'confidence' => 0.99, 'minVisitors' => 100, 'minConversions' => 10, 'action' => Test::GUARDRAIL_PAUSE];
            $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
            // Variant B already switched off; now Variant A drops too
            $test->getVariant('variant2')->disabledAt = new DateTime('-1 day');
            $test->setVariants($test->getVariants());
            $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
            $this->addDailyStats($test, ['control' => [3000, 300], 'variant' => [3000, 120], 'variant2' => [1000, 40]]);

            ABTestCraft::getInstance()->rules->checkTest($test);

            $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
            $this->assertSame(Test::STATUS_PAUSED, $test->status);
            $this->assertSame(['control'], $test->getActiveVersionKeys());
            $this->assertSame(["A/B test '{$test->name}' was paused by its safety guardrail"], $subjects, 'Just the pause email');
            $history = array_map(fn($item) => $item->getSummary(), ABTestCraft::getInstance()->activity->getForTest((int) $test->id));
            $this->assertContains('Variant A switched off', $history);
        } finally {
            \yii\base\Event::off(\yii\mail\BaseMailer::class, \yii\mail\BaseMailer::EVENT_BEFORE_SEND, $capture);
            $settings->notificationEmails = $emails;
        }
    }

    public function testResumingAfterEveryVariantWasSwitchedOffTriesThemAgain(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        foreach ($test->getVariants() as $variant) {
            $variant->disabledAt = new DateTime();
            $variant->disabledReason = 'Converted worse';
        }
        $test->setVariants($test->getVariants());
        $test->status = Test::STATUS_PAUSED;
        $test->pausedAt = new DateTime();
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $this->assertSame(['control'], $test->getActiveVersionKeys());

        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));

        ABTestCraft::getInstance()->variants->forget();
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame(Test::STATUS_RUNNING, $test->status);
        $this->assertSame(['control', 'variant', 'variant2'], $test->getActiveVersionKeys());
        $this->assertNull($test->getVariant('variant2')->disabledReason);
    }

    public function testResumingWithOneVariantSwitchedOffKeepsItOff(): void
    {
        $test = $this->createDraftTest($this->makePage(), 2, null, Test::STATUS_RUNNING);
        $test->getVariant('variant')->disabledAt = new DateTime();
        $test->setVariants($test->getVariants());
        $test->status = Test::STATUS_PAUSED;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));

        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        ABTestCraft::getInstance()->variants->forget();
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertSame(['control', 'variant2'], $test->getActiveVersionKeys());
    }

    // ========================================
    // Ending
    // ========================================

    public function testPublishingOneVariantKeepsTheOthersAsRegularDrafts(): void
    {
        $page = $this->makePage();
        $test = $this->createDraftTest($page, 3, null, Test::STATUS_RUNNING);
        $draftIds = $test->getVariantDraftIds();

        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, 'variant2'));
        $history = array_map(fn($item) => $item->getSummary(), ABTestCraft::getInstance()->activity->getForTest((int) $test->id));
        $this->assertContains('Ended: Variant B won', $history);
        sleep(1);
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test, null, 'variant2'));
        $history = array_map(fn($item) => $item->getSummary(), ABTestCraft::getInstance()->activity->getForTest((int) $test->id));
        $this->assertContains('Variant B published to the page', $history);

        $remaining = Entry::find()->draftOf($page->id)->siteId($page->siteId)->status(null)->savedDraftsOnly()->all();
        $remainingIds = array_map(fn(Entry $draft) => (int) $draft->draftId, $remaining);
        $this->assertNotContains($draftIds[1], $remainingIds, 'The winner was applied');
        $this->assertContains($draftIds[0], $remainingIds);
        $this->assertContains($draftIds[2], $remainingIds);
        foreach ($remaining as $draft) {
            if (in_array((int) $draft->draftId, [$draftIds[0], $draftIds[2]], true)) {
                $this->assertStringEndsWith('(ended)', (string) VariantDraftsService::draftBehavior($draft)->draftName);
                $this->assertTrue(Craft::$app->getElements()->canDelete($draft, $this->admin), 'No longer locked');
            }
        }
    }

    /**
     * R13-E5: Variant B is shown to everyone, then Variant A is published to the page. Showing B stops, and
     * B's draft stops saying the test holds it.
     */
    public function testPublishingAnotherVariantReleasesTheWinnersDraft(): void
    {
        $page = $this->makePage();
        $test = $this->createDraftTest($page, 2, null, Test::STATUS_RUNNING);
        $draftIds = $test->getVariantDraftIds();
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->completeTest($test, 'variant2'));
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($tests->setServeWinner($test, true));
        $test = $tests->getTestById((int) $test->id);
        $this->assertTrue($test->locksDraft($draftIds[1]));

        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test, null, 'variant'));

        $winner = Entry::find()->draftId($draftIds[1])->siteId($page->siteId)->status(null)->one();
        $this->assertStringEndsWith('(ended)', (string) VariantDraftsService::draftBehavior($winner)->draftName);
        $this->assertTrue(Craft::$app->getElements()->canDelete($winner, $this->admin), 'No longer locked');
    }

    public function testDeletingAVariantEntryForGoodKeepsTheTest(): void
    {
        $page = $this->makePage();
        $variantPage = $this->makePage();
        $test = new Test([
            'siteId' => (int) $page->siteId,
            'name' => 'Entry variants ' . StringHelper::randomString(6),
            'handle' => 'entryVariants' . StringHelper::randomString(8),
            'controlEntryId' => (int) $page->id,
            'variantType' => Test::VARIANT_TYPE_ENTRY,
            'goalType' => Goal::TYPE_PHONE,
        ]);
        $test->getFirstVariant()->entryId = (int) $variantPage->id;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;

        Craft::$app->getElements()->deleteElement($variantPage, true);

        $record = TestRecord::findOne($test->id);
        $this->assertNotNull($record, 'The test and its results are still there');
        $stored = (new Query())->select(['entryId'])->from(VariantsService::TABLE)->where(['testId' => $test->id]);
        $this->assertNull($stored->scalar(), 'The variant has no entry now');
        ABTestCraft::getInstance()->variants->forget();
        $this->assertNull(ABTestCraft::getInstance()->tests->getTestById((int) $test->id)->getVariantEntry());
    }

    /**
     * 1.9.0 dropped the tests table's variantEntryId / variantDraftId / trafficSplit columns. Templates
     * reading them through the model still get the first variant's (with a deprecation warning), and
     * nothing can set them.
     */
    public function testTheOldVariantPropertiesStillReadTheFirstVariant(): void
    {
        foreach (['variantEntryId', 'variantDraftId', 'trafficSplit'] as $column) {
            $this->assertFalse(Craft::$app->getDb()->columnExists('{{%abtestcraft_tests}}', $column), "{$column} is gone");
        }

        $page = $this->makePage();
        $variantA = $this->makePage();
        $test = $this->newEntryTest($page, [$variantA, $this->makePage()], [50, 30, 20]);
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;
        ABTestCraft::getInstance()->variants->forget();
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);

        $deprecator = Craft::$app->getDeprecator();
        $keys = ['abtestcraft.Test.variantEntryId', 'abtestcraft.Test.variantDraftId', 'abtestcraft.Test.trafficSplit'];
        try {
            $this->assertSame((int) $variantA->id, $test->variantEntryId);
            $this->assertNull($test->variantDraftId, 'Not a draft test');
            $this->assertSame(30, $test->trafficSplit);
            $html = Craft::$app->getView()->renderString('{{ test.variantEntryId }}/{{ test.trafficSplit }}', ['test' => $test]);
            $this->assertSame($variantA->id . '/30', $html);

            $logged = array_map(fn($log) => $log->key, $deprecator->getRequestLogs());
            foreach ($keys as $key) {
                $this->assertContains($key, $logged);
            }

            try {
                $test->variantEntryId = 1;
                $this->fail('variantEntryId can be set');
            } catch (\yii\base\InvalidCallException) {
                $this->assertSame((int) $variantA->id, $test->getFirstVariant()->entryId);
            }
        } finally {
            Db::delete(\craft\db\Table::DEPRECATIONERRORS, ['key' => $keys]);
        }
    }

    public function testDeletingATestForGoodReleasesEveryDraft(): void
    {
        $page = $this->makePage();
        $test = $this->createDraftTest($page, 3);
        $draftIds = $test->getVariantDraftIds();
        $this->assertCount(3, $draftIds);

        $this->assertTrue(ABTestCraft::getInstance()->tests->hardDeleteTest($test));

        foreach ($draftIds as $i => $draftId) {
            $draft = Entry::find()->draftId($draftId)->status(null)->one();
            $this->assertNotNull($draft, 'The draft stays');
            $this->assertNull(ABTestCraft::getInstance()->variantDrafts->getTestUsingDraft($draftId));
            $this->assertTrue(Craft::$app->getElements()->canDelete($draft, $this->admin), 'No longer locked');
            $this->assertSame(
                'Variant ' . ['A', 'B', 'C'][$i] . ' from A/B test “' . $test->name . '” (ended)',
                VariantDraftsService::draftBehavior($draft)->draftName
            );
        }
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * A "Change this page" test with $count variants (drafts created on save)
     *
     * @param int[]|null $shares Original first, then each variant
     */
    private function createDraftTest(Entry $page, int $count, ?array $shares = null, string $status = Test::STATUS_DRAFT): Test
    {
        $shares ??= match ($count) {
            1 => [50, 50],
            2 => [34, 33, 33],
            3 => [25, 25, 25, 25],
        };
        $test = new Test([
            'siteId' => (int) $page->siteId,
            'name' => 'Several variants ' . StringHelper::randomString(6),
            'handle' => 'severalVariants' . StringHelper::randomString(8),
            'controlEntryId' => (int) $page->id,
            'variantType' => Test::VARIANT_TYPE_DRAFT,
            'goalType' => Goal::TYPE_PHONE,
            'status' => $status,
            'startedAt' => $status === Test::STATUS_RUNNING ? new DateTime('-30 days') : null,
        ]);
        $variants = [];
        for ($i = 0; $i < $count; $i++) {
            $variants[] = new Variant(['key' => Variant::KEYS[$i], 'trafficShare' => $shares[$i + 1], 'createDraft' => true]);
        }
        $test->setVariants($variants);
        if (!ABTestCraft::getInstance()->tests->saveTest($test)) {
            $this->fail('Couldn\'t save the test: ' . json_encode($test->getErrors()));
        }
        $this->testIds[] = (int) $test->id;
        (new GoalRecord(['testId' => $test->id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => [], 'sortOrder' => 0]))->save(false);

        return $test;
    }

    /**
     * Results from these totals, as if the test had run 30 days
     *
     * @param array<string, array{int, int}> $counts version => [visitors, converted]
     */
    private function stats(Test $test, array $counts): array
    {
        $totals = [];
        foreach ($counts as $version => [$visitors, $converted]) {
            $totals[$version] = ['*' => ['impressions' => 0, 'conversions' => $converted, 'visitors' => $visitors, 'convertedVisitors' => $converted]];
        }

        return (new \ReflectionMethod(StatsService::class, 'buildStats'))->invoke(ABTestCraft::getInstance()->stats, $test, $totals);
    }

    /**
     * @param array<string, array{int, int}> $counts version => [visitors, converted]
     */
    private function addDailyStats(Test $test, array $counts): void
    {
        foreach ($counts as $version => [$visitors, $converted]) {
            foreach ([null, Goal::TYPE_PHONE] as $goalType) {
                Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_daily_stats}}', [
                    'testId' => $test->id,
                    'date' => (new DateTime())->format('Y-m-d'),
                    'variant' => $version,
                    'goalType' => $goalType,
                    'impressions' => $visitors,
                    'conversions' => $converted,
                    'visitors' => $goalType === null ? $visitors : 0,
                    'convertedVisitors' => $converted,
                ])->execute();
            }
        }
    }

    private static function binomial(int $n, float $p): int
    {
        // Normal approximation, plenty for n = 25,000
        $u1 = max(1e-12, mt_rand() / mt_getrandmax());
        $u2 = mt_rand() / mt_getrandmax();
        $z = sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);

        return (int) round($n * $p + $z * sqrt($n * $p * (1 - $p)));
    }

    /**
     * An unsaved "Use another entry" test with these variant entries (null for none)
     *
     * @param array<Entry|null> $entries
     * @param int[]|null $shares Original first, then each variant
     */
    private function newEntryTest(Entry $page, array $entries, ?array $shares = null): Test
    {
        $shares ??= array_merge([100 - 25 * count($entries)], array_fill(0, count($entries), 25));
        $test = new Test([
            'siteId' => (int) $page->siteId,
            'name' => 'Entry variants ' . StringHelper::randomString(6),
            'handle' => 'entryVariants' . StringHelper::randomString(8),
            'controlEntryId' => (int) $page->id,
            'variantType' => Test::VARIANT_TYPE_ENTRY,
            'goalType' => Goal::TYPE_PHONE,
        ]);
        $variants = [];
        foreach (array_values($entries) as $i => $entry) {
            $variants[] = new Variant(['key' => Variant::KEYS[$i], 'entryId' => $entry?->id, 'trafficShare' => $shares[$i + 1]]);
        }
        $test->setVariants($variants);

        return $test;
    }

    /**
     * A new page in a structure section (on the CI site, the empty Guides structure from tests/ci/seed.php)
     */
    private function makeStructurePage(): Entry
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $siteSettings = $section->getSiteSettings()[$siteId] ?? null;
            if ($section->type !== \craft\models\Section::TYPE_STRUCTURE || !$siteSettings?->hasUrls) {
                continue;
            }
            foreach ($section->getEntryTypes() as $entryType) {
                if (!$entryType->hasTitleField) {
                    continue;
                }
                $page = new Entry();
                $page->sectionId = $section->id;
                $page->typeId = $entryType->id;
                $page->siteId = $siteId;
                $page->title = 'Structure page ' . StringHelper::randomString(6);
                $page->slug = 'structure-page-' . strtolower(StringHelper::randomString(8));
                $page->setAuthorIds([(int) $this->admin->id]);
                if (!Craft::$app->getElements()->saveElement($page)) {
                    $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
                }
                $this->pageIds[] = (int) $page->id;

                return $page;
            }
        }
        $this->markTestSkipped('Needs a structure section with URLs and a title field');
    }

    private function makePage(?Entry $parent = null): Entry
    {
        $sample = null;
        foreach (Entry::find()->uri(':notempty:')->status(null)->limit(50)->all() as $entry) {
            $section = $entry->getSection();
            if ($section && $section->type !== \craft\models\Section::TYPE_SINGLE && $entry->getType()->hasTitleField) {
                $sample = $entry;
                break;
            }
        }
        if (!$sample) {
            $this->markTestSkipped('Needs a channel or structure entry type with a title field and URLs');
        }

        $page = new Entry();
        $page->sectionId = $sample->sectionId;
        $page->typeId = $sample->typeId;
        $page->siteId = $sample->siteId;
        $page->title = 'Several variants page ' . StringHelper::randomString(6);
        $page->slug = 'several-variants-' . strtolower(StringHelper::randomString(8));
        $page->setAuthorIds([(int) $this->admin->id]);
        if ($parent !== null) {
            $page->setParentId((int) $parent->id);
        }
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return $page;
    }
}
