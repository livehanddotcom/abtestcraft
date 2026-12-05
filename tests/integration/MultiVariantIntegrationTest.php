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
use livehand\abtestcraft\services\VariantDraftsService;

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
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        foreach (array_reverse($this->pageIds) as $id) {
            foreach (Entry::find()->draftOf($id)->site('*')->status(null)->unique()->all() as $draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
            $page = Entry::find()->id($id)->site('*')->status(null)->one();
            if ($page) {
                Craft::$app->getElements()->deleteElement($page, true);
            }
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
        $this->assertSame($draftIds[0], $test->variantDraftId, 'The first is also in the tests table');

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
            $stats = $build->invoke(ABTestCraft::getInstance()->stats, $test, $totals);
            if ($stats['winner'] !== null) {
                $falseWinners++;
            }
        }

        $this->assertLessThan(0.085, $falseWinners / $runs, "{$falseWinners} false winners in {$runs} runs");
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

    // ========================================
    // Ending
    // ========================================

    public function testPublishingOneVariantKeepsTheOthersAsRegularDrafts(): void
    {
        $page = $this->makePage();
        $test = $this->createDraftTest($page, 3, null, Test::STATUS_RUNNING);
        $draftIds = $test->getVariantDraftIds();

        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest($test, 'variant2'));
        sleep(1);
        $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish($test, null, 'variant2'));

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
            'variantEntryId' => (int) $variantPage->id,
            'goalType' => Goal::TYPE_PHONE,
        ]);
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));
        $this->testIds[] = (int) $test->id;

        Craft::$app->getElements()->deleteElement($variantPage, true);

        $record = TestRecord::findOne($test->id);
        $this->assertNotNull($record, 'The test and its results are still there');
        $this->assertNull($record->variantEntryId);
        ABTestCraft::getInstance()->variants->forget();
        $this->assertNull(ABTestCraft::getInstance()->tests->getTestById((int) $test->id)->getVariantEntry());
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

    private function makePage(): Entry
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
        if (!Craft::$app->getElements()->saveElement($page)) {
            $this->fail('Couldn\'t save a page: ' . json_encode($page->getErrors()));
        }
        $this->pageIds[] = (int) $page->id;

        return $page;
    }
}
