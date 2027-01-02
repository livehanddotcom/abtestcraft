<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\tests\Support\StoredResults;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * The `./craft abtestcraft/tests/...` commands, run as real console commands
 * on the site this suite's database belongs to.
 *
 * Some of them act on every test in the database (cleanup, run-scheduled), so
 * this only runs on a disposable test site: set ABTESTCRAFT_TEST_SITE_URL (in
 * tests/.env, as tests/ci/setup-site.sh does).
 */
class ConsoleCommandsIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    protected function _before(): void
    {
        if (!App::env('ABTESTCRAFT_TEST_SITE_URL')) {
            $this->markTestSkipped('Runs only on a disposable test site (ABTESTCRAFT_TEST_SITE_URL, see tests/ci/setup-site.sh)');
        }
        if (!is_file(CRAFT_ROOT_PATH . '/craft')) {
            $this->markTestSkipped('No craft executable in ' . CRAFT_ROOT_PATH);
        }
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_visitor_goals}}', ['testId' => $id])->execute();
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
    }

    public function testList(): void
    {
        $test = $this->createTest(['name' => 'Console list test']);

        [$code, $output] = $this->craft('abtestcraft/tests/list');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString($test->handle, $output);
        $this->assertStringContainsString('Console list test', $output);
    }

    public function testStats(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 'control', 200, 20);
        $this->addStats($test, 'variant', 180, 27);

        [$code, $output] = $this->craft('abtestcraft/tests/stats', $test->handle);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Visitors: 200', $output);
        $this->assertStringContainsString('Visitors: 180', $output);
        $this->assertStringContainsString('Conversion rate: 15', $output);

        [$code] = $this->craft('abtestcraft/tests/stats', 'noSuchTest');
        $this->assertNotSame(0, $code, 'Unknown test');
    }

    public function testExport(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 'control', 200, 20);
        $this->addStats($test, 'variant', 180, 27);

        [$code, $output] = $this->craft('abtestcraft/tests/export', (string) $test->id);
        $this->assertSame(0, $code, $output);
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim($output))));
        $this->assertSame(['Metric', 'Original', 'Variant'], $rows[0]);
        $this->assertSame(['Visitors', '200', '180'], $rows[1]);
        $this->assertSame(['Converted visitors', '20', '27'], $rows[2]);
        // Which test it is (R21-JP-5)
        $this->assertContains(['Test', $test->name], $rows);
        $this->assertContains(['Status', ucfirst($test->status)], $rows);
    }

    public function testTheRulesForCloudflare(): void
    {
        $path = '/' . $this->createTest()->getControlEntry()?->uri;

        [$code, $output] = $this->craft('abtestcraft/cloudflare/rules', '--json');
        $this->assertSame(0, $code, $output);
        $rules = json_decode($output, true);
        [$returning, $new] = $rules[Setup::REWRITE];
        $this->assertSame(
            [Rules::rewrite(), [Rules::cache()], [NewVisitorRules::query()]],
            [$returning, $rules[Setup::CACHE], $rules[Setup::HEADERS]],
        );
        $this->assertContains($path, NewVisitorRules::pathsIn($new['expression']));

        [$code, $output] = $this->craft('abtestcraft/cloudflare/rules');
        $this->assertSame(0, $code, $output);
        $texts = [
            Rules::rewriteWhen(), Rules::rewriteTo(), Rules::cacheWhen(),
            $new['expression'], NewVisitorRules::numberTo(), NewVisitorRules::queryWhen(),
        ];
        foreach ($texts as $text) {
            $this->assertStringContainsString("\n\n$text\n\n", $output);
        }
        $this->assertStringEndsWith(
            NewVisitorRules::QUERY_HEADER . ":\n\n" . NewVisitorRules::queryTo() . "\n",
            $output,
        );
    }

    /**
     * R4: an ended test's winner is the recorded one, as on the results page (a test the guardrail ended has
     * the original as its winner; the export and stats said "None")
     */
    public function testStatsAndExportShowAnEndedTestsRecordedWinner(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'endedAt' => '-1 day']);
        Db::update('{{%abtestcraft_tests}}', ['winnerVariant' => Test::VARIANT_CONTROL], ['id' => $test->id]);
        $this->addStats($test, 'control', 200, 20);
        $this->addStats($test, 'variant', 180, 19);

        [$code, $output] = $this->craft('abtestcraft/tests/export', (string) $test->id);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("Winner,Original\n", $output);

        [, $output] = $this->craft('abtestcraft/tests/stats', (string) $test->id);
        $this->assertStringContainsString('Winner: Original', $output);
    }

    public function testStatsAndExportWithRevenue(): void
    {
        $test = $this->createTest(['purchases' => true]);
        $this->addStats($test, 'control', 200, 4);
        $this->addStats($test, 'variant', 180, 6);
        $now = Db::prepareDateForDb(new DateTime());
        $spend = ['control' => [30.0, 70.0, 50.0, 50.0], 'variant' => [70.0, 30.0, 50.0, 50.0, 60.0, 40.0]];
        foreach ($spend as $variant => $amounts) {
            foreach ($amounts as $amount) {
                Db::insert('{{%abtestcraft_orders}}', [
                    'testId' => $test->id, 'visitorId' => StringHelper::UUID(), 'variant' => $variant,
                    'currency' => 'USD', 'dateOrdered' => $now, 'amountNet' => $amount, 'amountTotal' => $amount,
                    'countsAsPurchase' => true, 'dateCreated' => $now, 'dateUpdated' => $now,
                    'uid' => StringHelper::UUID(),
                ]);
            }
        }

        [$code, $output] = $this->craft('abtestcraft/tests/stats', $test->handle);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Buyers: 6 (3.33%), orders: 6', $output);
        $this->assertStringContainsString('Revenue per visitor: $1.67', $output);
        $this->assertStringContainsString('99th percentile', $output);
        $this->assertStringContainsString('Judged on: revenue per visitor', $output);

        [$code, $output] = $this->craft('abtestcraft/tests/export', (string) $test->id);
        $this->assertSame(0, $code, $output);
        $rows = array_column(array_map('str_getcsv', array_filter(explode("\n", trim($output)))), null, 0);
        $this->assertSame(['Buyers', '4', '6'], $rows['Buyers']);
        $this->assertSame(['Revenue (USD)', '200', '300'], $rows['Revenue (USD)']);
        $this->assertSame(['Revenue per visitor (USD, capped)', '1', '1.67'], $rows['Revenue per visitor (USD, capped)']);
        $this->assertSame(['Judged on', 'Revenue per visitor'], $rows['Judged on']);

        // A currency with three decimals keeps them (R19-N8)
        Db::update('{{%abtestcraft_orders}}', ['currency' => 'KWD', 'amountNet' => 1.125], ['testId' => $test->id]);
        ABTestCraft::getInstance()->stats->invalidateStatsCache((int) $test->id);
        [, $output] = $this->craft('abtestcraft/tests/export', (string) $test->id);
        $rows = array_column(array_map('str_getcsv', array_filter(explode("\n", trim($output)))), null, 0);
        $this->assertSame(['Revenue (KWD)', '4.5', '6.75'], $rows['Revenue (KWD)']);
        $this->assertSame(['Average order (KWD)', '1.125', '1.125'], $rows['Average order (KWD)']);
    }

    public function testRecalculateStats(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 'control', 50, 5);

        [$code, $output] = $this->craft('abtestcraft/tests/recalculate-stats', $test->handle, '--force');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Visitors: 50 (original) / 0 (variant)', $output);
    }

    /** R20-W1 */
    public function testStatsOfATestWhoseOriginalHasNoConversions(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 'control', 50, 0);
        $this->addStats($test, 'variant', 50, 1);
        [$code, $output] = $this->craft('abtestcraft/tests/stats', $test->handle);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Planned sample: not known until the original has conversions', $output);
    }

    public function testPageSwitchCountsOnlyJoinsDuringTheSwitch(): void
    {
        $this->checkPageSwitch(true);
    }

    public function testCleanupKeepsTheWarningForASameDaySwitch(): void
    {
        $this->checkPageSwitch(false);
    }

    /**
     * One visitor's record deleted by hand: it counts as one more who may have joined during the switch, not as
     * everyone who joined that day
     */
    public function testADeletedVisitorDoesntMakeThePageSwitchMatter(): void
    {
        [$test, $warning] = $this->switchedTest(true, 40);
        $this->assertFalse($warning(), 'Nobody joined during the switch');
        $id = (new Query())->select(['id'])->from('{{%abtestcraft_visitors}}')->where(['testId' => $test->id])->scalar();
        Db::delete('{{%abtestcraft_visitors}}', ['id' => $id]);
        $this->assertFalse($warning(), 'At most 1 of 40, under 5%');
        Db::delete('{{%abtestcraft_visitors}}', ['testId' => $test->id]);
        $this->assertTrue($warning(), 'With no records left, the whole day counts');
    }

    private function checkPageSwitch(bool $midnight): void
    {
        [$test, $warning] = $this->switchedTest($midnight, 20);
        $this->assertSame(!$midnight, $warning(), 'Zero at midnight or exactly 5% at noon');
        [$code, $output] = $this->craft('abtestcraft/tests/cleanup', '--days=30', '--force');
        $this->assertSame(0, $code, $output);
        $this->assertSame(0, $this->visitorCount($test));
        $this->assertSame(!$midnight, $warning(), 'Same result after cleanup');
    }

    /**
     * An ended test whose variant was switched for a minute, at midnight (nobody joined in it) or at noon (one did)
     *
     * @return array{0: Test, 1: \Closure(): bool} The test, and whether its results warn about the switch
     */
    private function switchedTest(bool $midnight, int $visitors): array
    {
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'startedAt' => '-60 days', 'endedAt' => '-1 day']);
        $plugin = ABTestCraft::getInstance();
        $day = (new DateTime('-40 days', \livehand\abtestcraft\helpers\SiteTime::zone()))->setTime(0, 0);
        $switch = (clone $day)->setTime($midnight ? 23 : 12, 59, 30);
        foreach ([[1, 2, 0], [2, 1, 60]] as [$from, $to, $seconds]) {
            $item = $plugin->activity->record($test, \livehand\abtestcraft\models\Activity::TYPE_SETTINGS, [
                'changes' => [[
                    'label' => 'Variant', 'from' => "Page $from", 'to' => "Page $to",
                    'fromEntries' => [['id' => $from]], 'toEntries' => [['id' => $to]],
                ]],
            ]);
            Db::update('{{%abtestcraft_activity}}', [
                'eventAt' => Db::prepareDateForDb((clone $switch)->modify("+$seconds seconds")),
            ], ['id' => $item->id]);
        }
        $this->addStats($test, Test::VARIANT_CONTROL, $visitors, 0);
        DailyStatsRecord::updateAll(['date' => $day->format('Y-m-d')], ['testId' => $test->id]);
        for ($i = 0; $i < $visitors; $i++) {
            $this->addVisitor($test, ($i === 0 && !$midnight ? $switch : $day)->format(DATE_ATOM));
        }

        $method = new \ReflectionMethod($plugin->stats, 'pagesChangedSince');
        $active = ['control' => $visitors, 'variant' => 0];

        return [$test, fn(): bool => $method->invoke($plugin->stats, $test, $active) !== null];
    }

    public function testCleanupBetweenReadingSavedPageChangesAndCountingVisitors(): void
    {
        [$test, $warning] = $this->switchedTest(false, 20);
        $plugin = ABTestCraft::getInstance();
        $state = $plugin->state;
        $during = new class extends \livehand\abtestcraft\services\StateService {
            public \Closure $afterRead;

            public function get(string $key): ?string
            {
                $value = parent::get($key);
                ($this->afterRead)($key);

                return $value;
            }
        };
        $ran = false;
        $during->afterRead = function (string $key) use ($test, &$ran): void {
            if (!$ran && $key === \livehand\abtestcraft\services\StatsService::PAGE_CHANGES_KEY . $test->id) {
                $ran = true;
                [$code, $output] = $this->craft('abtestcraft/tests/cleanup', '--days=30', '--force');
                $this->assertSame(0, $code, $output);
                $this->assertSame(0, $this->visitorCount($test));
            }
        };
        $plugin->set('state', $during);
        try {
            $this->assertTrue($warning(), 'Cleanup preserved the one join during the switch');
            $this->assertTrue($ran);
        } finally {
            $plugin->set('state', $state);
        }
    }

    /** The variant wins, but only as most of the visitors since the split was changed got the original */
    private function addResultsInDoubt(Test $test): void
    {
        StoredResults::changeSplit($test, 10, '-45 days');
        $days = [
            '-50 days' => [[16000, 1920], [16000, 1920]],
            '-40 days' => [[36000, 2880], [4000, 320]],
        ];
        foreach ($days as $at => [$original, $variant]) {
            StoredResults::add($test, Test::VARIANT_CONTROL, $original, $at);
            StoredResults::add($test, Test::VARIANT_VARIANT, $variant, $at);
        }
    }

    public function testStatsSayWhatToDoAboutAResultInDoubt(): void
    {
        $test = $this->createTest(['startedAt' => '-60 days']);
        $this->addResultsInDoubt($test);

        [, $output] = $this->craft('abtestcraft/tests/stats', (string) $test->id);
        $this->assertStringContainsString("Don't rely on these results yet. The traffic split was changed on", $output);
        $this->assertStringContainsString("doesn't confirm the result. Let the test run on until it does, or start a new one.", $output);

        $mobile = [Test::VARIANT_CONTROL => [20000, 2000], Test::VARIANT_VARIANT => [20000, 2500]];
        StoredResults::addGroup($test, 'device', 'mobile', $mobile);
        [, $output] = $this->craft('abtestcraft/tests/export', (string) $test->id);
        $this->assertStringContainsString('"Groups not compared","The traffic split was changed, so', $output);
        $this->assertMatchesRegularExpression('/^device,Mobile,.*,25,"Not compared"$/m', $output);

        $ended = ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime())];
        Db::update('{{%abtestcraft_tests}}', $ended, ['id' => $test->id]);
        [, $output] = $this->craft('abtestcraft/tests/stats', (string) $test->id);
        $this->assertStringContainsString("Don't rely on these results. The traffic split was changed on", $output);
        $this->assertStringNotContainsString('Let the test run on', $output);
    }

    /** That's worked out from the visitors it removes (StatsService::otherComparisons()) */
    public function testCleanupKeepsWhetherAResultIsInDoubt(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['startedAt' => '-60 days']);
        $this->addResultsInDoubt($test);
        $plugin->stats->getSummaryStats($test);
        $ended = ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime('-35 days'))];
        Db::update('{{%abtestcraft_tests}}', $ended, ['id' => $test->id]);
        $test = $plugin->tests->getTestById((int) $test->id);
        $doubt = static function () use ($plugin, $test): ?array {
            $plugin->stats->invalidateStatsCache((int) $test->id);

            return $plugin->stats->getSummaryStats($test)['doubt'];
        };
        $before = $doubt();
        $this->assertSame('splitChanged', $before['reason'] ?? null);

        [$code, $output] = $this->craft('abtestcraft/tests/cleanup', '--days=30', '--force');

        $this->assertSame(0, $code, $output);
        $this->assertSame(0, $this->visitorCount($test));
        $this->assertSame($before, $doubt());
    }

    public function testCleanupRemovesOnlyOldVisitorsOfCompletedTests(): void
    {
        $completed = $this->createTest(['status' => Test::STATUS_COMPLETED, 'endedAt' => '-100 days']);
        $running = $this->createTest();
        // In the plugin's trash, where nothing else deletes them (R22-JT-6)
        $trashed = $this->createTest(['status' => Test::STATUS_COMPLETED, 'endedAt' => '-100 days']);
        Db::update('{{%abtestcraft_tests}}', ['dateDeleted' => Db::prepareDateForDb(new DateTime('-50 days'))], ['id' => $trashed->id]);
        foreach ([$completed, $running, $trashed] as $test) {
            $this->addVisitor($test, '-200 days');
            $this->addVisitor($test, '-10 days');
        }

        [$code, $output] = $this->craft('abtestcraft/tests/cleanup', '--days=90', '--force');
        $this->assertSame(0, $code, $output);

        $this->assertSame(1, $this->visitorCount($completed), 'Old visitor of the completed test removed');
        $this->assertSame(1, $this->visitorCount($trashed), 'And of the one in the trash');
        $this->assertSame(2, $this->visitorCount($running), 'Running tests keep every visitor');

        // R20-P4: text or nothing became 0 days, which deleted every one of them, and so did a date in the future
        foreach (['--days=', '--days=ninety', '--days=0', '--days=-5'] as $days) {
            [$code, $output] = $this->craft('abtestcraft/tests/cleanup', $days, '--force');
            $this->assertNotSame(0, $code, $days);
            $this->assertStringContainsString('--days must be a whole number of days, 1 or more.', $output);
            $this->assertSame(1, $this->visitorCount($completed), $days);
        }
    }

    /** R20-P7: an ID no test can have was a database error on Postgres */
    public function testAnIdNoTestCanHaveIsNotFound(): void
    {
        [$code, $output] = $this->craft('abtestcraft/tests/stats', '99999999999');
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('not found', $output);
        $this->assertStringNotContainsString('SQLSTATE', $output);
    }

    public function testRunScheduledStartsAndEndsTests(): void
    {
        $toStart = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-5 minutes', 'page' => 3]);
        $toEnd = $this->createTest(['scheduledEndAt' => '-5 minutes', 'page' => 2]);
        $later = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '+1 day', 'page' => 2]);

        [$code, $output] = $this->craft('abtestcraft/tests/run-scheduled');
        $this->assertSame(0, $code, $output);

        $this->assertSame(Test::STATUS_RUNNING, $this->testStatus($toStart), $output);
        $this->assertSame(Test::STATUS_COMPLETED, $this->testStatus($toEnd), $output);
        $this->assertSame(Test::STATUS_DRAFT, $this->testStatus($later), 'Not due yet');
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * Runs a craft console command on the site, with this suite's database
     *
     * @return array{0: int, 1: string} Exit code and standard output
     */
    private function craft(string ...$args): array
    {
        $db = Craft::$app->getDb();
        $env = array_merge(getenv(), [
            'CRAFT_DB_DSN' => $db->dsn,
            'CRAFT_DB_USER' => (string) $db->username,
            'CRAFT_DB_PASSWORD' => (string) $db->password,
            'CRAFT_DB_TABLE_PREFIX' => (string) $db->tablePrefix,
        ]);
        $command = array_merge([PHP_BINARY, CRAFT_ROOT_PATH . '/craft'], $args, ['--interactive=0', '--color=0']);

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, CRAFT_ROOT_PATH, $env);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, $output . ($code !== 0 ? "\n" . $errors : '')];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createTest(array $attributes = []): Test
    {
        // Away from the first entries, which the front-end tests use; each
        // running test needs a page of its own
        $ids = array_map('intval', (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->column());
        $controlId = $ids[$attributes['page'] ?? 3] ?? null;
        $variantId = $ids[4] ?? null;
        if (!$controlId || !$variantId) {
            $this->markTestSkipped('Needs the Pages section from tests/ci/seed.php');
        }

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = $attributes['name'] ?? 'Console test';
        $record->handle = 'console' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $controlId;
        $record->goalType = Goal::TYPE_FORM;
        $record->primaryGoalType = !empty($attributes['purchases']) ? Goal::TYPE_PURCHASE : null;
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        $dates = ['startedAt' => '-10 days', 'endedAt' => null, 'scheduledStartAt' => null, 'scheduledEndAt' => null];
        foreach ($dates as $field => $default) {
            $value = array_key_exists($field, $attributes) ? $attributes[$field] : $default;
            $record->$field = $value !== null ? Db::prepareDateForDb(new DateTime($value)) : null;
        }
        $record->save(false);
        TestVariants::add($record->id, $variantId);
        $this->testIds[] = (int) $record->id;

        $goal = new GoalRecord();
        $goal->testId = $record->id;
        $goal->goalType = !empty($attributes['purchases']) ? Goal::TYPE_PURCHASE : Goal::TYPE_FORM;
        $goal->isEnabled = true;
        $goal->config = !empty($attributes['purchases']) ? [] : ['mode' => 'smart'];
        $goal->sortOrder = 0;
        $goal->save(false);

        $test = \livehand\abtestcraft\ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
        $this->assertNotNull($test);

        return $test;
    }

    private function addStats(Test $test, string $variant, int $visitors, int $converted): void
    {
        foreach ([null, Goal::TYPE_FORM, Goal::TYPE_PURCHASE] as $goalType) {
            $record = new DailyStatsRecord();
            $record->testId = $test->id;
            $record->date = (new DateTime('-1 day'))->format('Y-m-d');
            $record->variant = $variant;
            $record->goalType = $goalType;
            $record->impressions = $goalType === null ? $visitors : 0;
            $record->conversions = $converted;
            $record->visitors = $goalType === null ? $visitors : 0;
            $record->convertedVisitors = $converted;
            $record->save(false);
        }
    }

    private function addVisitor(Test $test, string $when): void
    {
        $date = Db::prepareDateForDb(new DateTime($when));
        Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_visitors}}', [
            'testId' => $test->id,
            'visitorId' => StringHelper::UUID(),
            'variant' => Test::VARIANT_CONTROL,
            'converted' => false,
            'dateCreated' => $date,
            'dateUpdated' => $date,
            'uid' => StringHelper::UUID(),
        ])->execute();
    }

    private function visitorCount(Test $test): int
    {
        return (int) VisitorRecord::find()->where(['testId' => $test->id])->count();
    }

    private function testStatus(Test $test): string
    {
        return (string) (new Query())->select(['status'])->from('{{%abtestcraft_tests}}')->where(['id' => $test->id])->scalar();
    }
}
