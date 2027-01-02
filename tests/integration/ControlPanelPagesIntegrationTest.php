<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\controllers\PluginsController;
use craft\db\Query;
use craft\elements\User;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\web\View;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\PageList;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\controllers\ReportController;
use livehand\abtestcraft\controllers\TestsController;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\ActivityRecord;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\CommerceService;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\widgets\TestsWidget;
use yii\web\Response;
use livehand\abtestcraft\tests\Support\Statements;
use livehand\abtestcraft\tests\Support\StoredResults;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Smoke test for the control panel pages: renders each page through its
 * controller action (so the PHP and the Twig both run) and checks the page
 * says what it should for each kind of test. Catches Twig errors and missing
 * variables before a release.
 */
class ControlPanelPagesIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    private ?User $previousIdentity = null;

    private mixed $previousController = null;

    private ?string $previousCookieKey = null;

    protected function _before(): void
    {
        $user = Craft::$app->getUser();
        $this->previousIdentity = $user->getIdentity();

        $admin = User::find()->admin()->status(null)->one();
        if (!$admin) {
            $this->markTestSkipped('Needs an admin user');
        }
        $user->setIdentity($admin);

        // Forms in the pages output CSRF tokens, which need a cookie key
        $request = Craft::$app->getRequest();
        $this->previousCookieKey = $request->cookieValidationKey;
        $request->cookieValidationKey = 'abtestcraft-test-cookie-key';
        $this->previousController = Craft::$app->controller;
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            DailyStatsRecord::deleteAll(['testId' => $id]);
            VisitorRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        Craft::$app->getCache()->flush();
        Craft::$app->getUser()->setIdentity($this->previousIdentity);
        Craft::$app->getRequest()->cookieValidationKey = $this->previousCookieKey;
        Craft::$app->controller = $this->previousController;
    }

    // ========================================
    // Results page, one test per state
    // ========================================

    public function testResultsForADraftWithNoVisitors(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);

        $html = $this->results($test);
        $this->assertSame('No visitors yet', $this->headline($html));
        $this->assertStringContainsString('Start the test, or schedule it', $html);
        $this->assertStringNotContainsString('abtc-end-menu', $html, 'No End test menu on a draft');
    }

    public function testResultsForAScheduledDraft(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '+3 days']);

        $html = $this->results($test);
        $this->assertSame('No visitors yet', $this->headline($html));
        $this->assertStringContainsString('The test starts', $html);
    }

    /** R19-N1: what a winner needs once the test has been judged, and when one was called */
    public function testResultsSayWhatAWinnerNeedsAndWhenItWasCalled(): void
    {
        $text = fn(Test $test) => trim((string) preg_replace('/\s+/', ' ', strip_tags($this->results($test))));
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, 1200, 120, 1200, 140);
        $this->assertStringContainsString('A winner needs 96% ', $text($test));
        // (the bar was always full: its width was the percentage times 100)
        $percent = ABTestCraft::getInstance()->stats->getTestStats($test)['confidencePercent'];
        $this->assertStringContainsString('<div class="abtc-meter-fill" style="width: ' . $percent . '%;', $this->results($test));

        // At its planned sample with no winner; then at 99.1%, more than 95% isn't enough any more
        DailyStatsRecord::deleteAll(['testId' => $test->id]);
        $this->addStats($test, 20000, 2000, 20000, 2100);
        $this->assertSame('No significant difference', $this->headline($this->results($test)));
        $this->assertStringNotContainsString('came close', $text($test));
        DailyStatsRecord::deleteAll(['testId' => $test->id]);
        $this->addStats($test, 20000, 2000, 20000, 2160);
        $this->assertSame('No clear winner', $this->headline($this->results($test)));
        $html = $text($test);
        $this->assertStringNotContainsString('reasonable choice', $html);
        $this->assertStringContainsString('The variant came close to beating the original, at 99.1% confidence, but a winner needs 99.9% now.', $html);
        $this->assertStringContainsString('a winner needs 96% the first time the test is judged, at its planned sample, and 99.9% after that', $html);

        // Called, then a little less sure
        DailyStatsRecord::deleteAll(['testId' => $test->id]);
        $this->addStats($test, 20000, 2000, 20000, 2210);
        $html = $text($test);
        $this->assertStringContainsString('this result is safe to act on', $html);
        $this->assertStringContainsString('at 99.9%', $html);
        $this->assertStringContainsString('Called on ', $html);
        DailyStatsRecord::deleteAll(['testId' => $test->id]);
        $this->addStats($test, 20000, 2000, 20000, 2110);
        $html = $text($test);
        $this->assertStringContainsString('converts 5.5% better', $html);
        $this->assertStringContainsString('the difference has become less clear since', $html);
        $this->assertStringNotContainsString('safe to act on', $html);
    }

    /** R20-W3, W6, W8, W9: the texts for a winner that faded, one that came close, and thresholds with a decimal */
    public function testResultsAfterAWinnerFades(): void
    {
        $text = fn(Test $test) => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($this->results($test)))), ENT_QUOTES);
        $numbers = function (Test $test, int ...$numbers): void {
            DailyStatsRecord::deleteAll(['testId' => $test->id]);
            $this->addStats($test, ...$numbers);
        };
        $name = '000 Faded ' . StringHelper::randomString(4);
        $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days']);
        $numbers($test, 20000, 2000, 20000, 2140);
        $this->assertStringContainsString('converts 7% better', $text($test));
        $line = function () use ($name): string {
            preg_match('/^- ' . $name . ' .*/m', (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary(), $line);
            return $line[0] ?? '';
        };
        $list = fn() => preg_replace('/\s+/', ' ', strip_tags($this->page('tests/index', ['status' => 'all'])));
        $this->assertStringContainsString('is winning, and the result can be called.', $line());
        $this->assertStringNotContainsString('less clear now', $list());

        // Less sure than any winner needs, but still one
        $numbers($test, 20000, 2000, 20000, 2100);
        $this->assertMatchesRegularExpression('/was called the winner, but the difference has become less clear: 9\d\.\d% confidence \(it was 9\d\.\d% when/', $line());
        $this->assertStringContainsString('Winner found, but less clear now', $list());

        // Gone
        $numbers($test, 20000, 2000, 20000, 2010);
        $today = SiteTime::at(new DateTime())->format('M j');
        $this->assertStringContainsString("The variant was called the winner on {$today}, at 9", $text($test));
        $this->assertStringContainsString('was called the winner on', $line());
        $this->assertStringContainsString('but the difference has faded too much since.', $line());

        // Ended with nobody chosen: still told
        TestRecord::updateAll(['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime())], ['id' => $test->id]);
        $this->assertStringContainsString('was called the winner on', $text($this->lastTest()));

        // A variant well ahead that came after the winner was called
        $several = $this->createTest(['startedAt' => '-20 days']);
        TestVariants::add($several->id, $several->getVariants()[0]->entryId, share: 25, key: 'variant2');
        $several = $this->lastTest();
        $date = $several->startedAt->format('Y-m-d');
        $numbers($several, 20000, 2000, 20000, 2180);
        $this->insertStats($several, $date, 'variant2', null, 20000, 2000);
        $this->assertStringContainsString('Variant A', $this->headline($this->results($several)));
        $numbers($several, 20000, 2000, 20000, 2150);
        $this->insertStats($several, $date, 'variant2', null, 20000, 2190);
        $html = $text($several);
        $this->assertStringContainsString('Variant B is ahead of it now, at 99.', $html);
        $this->assertStringContainsString('but a winner needs 99.9% at this point', $html);
        $this->assertMatchesRegularExpression('/Close: 99\.\d% confidence, but a winner needs 99\.9%/', $html);
    }

    public function testResultsTooEarlyToCall(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, 120, 12, 118, 13);

        $html = $this->results($test);
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString('abtc-end-menu', $html, 'End test menu');
        $this->assertStringContainsString('End with no winner', $html);
        // Ending now: said where the test is ended
        $this->assertStringContainsString('<p class="abtc-menu-warning"', $html);
        $this->assertStringContainsString('a winner chosen now may not hold', $html);
        // How to read these results, with this test's planned sample
        $this->assertStringContainsString('How to read these results', $html);
        $this->assertStringContainsString('Why it needs so many visitors', $html);
        // Get help, with this test's diagnostics
        $this->assertStringContainsString('Something not working as expected?', $html);
        $this->assertStringContainsString('Copy diagnostics', $html);
    }

    /**
     * R10: "Get help"'s diagnostics read whole tables (about a second with a
     * million orders), so they're loaded when the dialog opens, not with
     * every results and settings page
     */
    public function testDiagnosticsAreLoadedWhenGetHelpOpens(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);

        $html = $this->results($test);
        $this->assertStringContainsString('data-test-id="' . $test->id . '"', $html);
        $this->assertStringNotContainsString('## Environment', $html, 'Not built with the page');

        $request = Craft::$app->getRequest();
        $request->setQueryParams(['testId' => $test->id]);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setAcceptableContentTypes(null);
        try {
            $response = (new TestsController('tests', ABTestCraft::getInstance()))->runAction('diagnostics');
        } finally {
            $request->getHeaders()->remove('Accept');
            $request->setAcceptableContentTypes(null);
        }
        $this->assertInstanceOf(Response::class, $response);
        $data = (array) $response->data;
        $this->assertStringContainsString('## Environment', (string) $data['full']);
        $this->assertStringContainsString($test->name, (string) $data['full']);
        $this->assertStringNotContainsString($test->name, (string) $data['hidden'], 'Names hidden');
    }

    /**
     * A canvas chart has nothing for a screen reader: each chart is hidden from it and told in words instead
     */
    public function testResultsChartsAreToldInWords(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, 120, 12, 118, 13);

        $html = $this->results($test);
        $this->assertStringContainsString('<canvas id="conversionRateChart" aria-hidden="true">', $html);
        $this->assertStringContainsString('<canvas id="trafficChart" aria-hidden="true">', $html);
        $text = preg_replace('/\s+/', ' ', strip_tags($html));
        $this->assertMatchesRegularExpression('/the cumulative conversion rate went from [\d.]+% to [\d.]+% for the original, and from [\d.]+% to [\d.]+% for the variant\./', $text);
        $this->assertStringContainsString('new visitors: 120 to the original, 118 to the variant.', $text);
        $this->assertStringContainsString("Every day's figures are in Daily figures, further down.", html_entity_decode($text, ENT_QUOTES));
    }

    public function testResultsWhenTheVariantIsWinning(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($test, 16000, 1600, 16000, 1920);

        $html = $this->results($test);
        $this->assertStringStartsWith('The variant converts 20', $this->headline($html));
        $this->assertStringContainsString('Show the variant to everyone', $html);
        $this->assertStringNotContainsString('<p class="abtc-menu-warning"', $html, 'Ready: no early-end warning');
    }

    /**
     * R16-J1-F4: a result on the test's first day said "after 1 day", while the email and the console said 0 days
     */
    public function testAResultOnTheFirstDaySaysLessThanADay(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $minimumDays = $settings->minimumTestDays;
        $settings->minimumTestDays = 0;
        try {
            $test = $this->createTest(['startedAt' => '-1 hour']);
            $this->addStats($test, 16000, 1600, 16000, 1920);
            $html = $this->results($test);
        } finally {
            $settings->minimumTestDays = $minimumDays;
        }
        $this->assertStringContainsString('after less than a day', $html);
        $this->assertStringNotContainsString('after 1 day', $html);
    }

    public function testResultsWhenTheOriginalIsWinning(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($test, 16000, 1920, 16000, 1600);

        $html = $this->results($test);
        // The variant's change (1,600 against 1,920 is 16.67% worse), not the original's lead (20%)
        $this->assertSame('The original converts better: the variant converts 16.67% worse', $this->headline($html));
        $this->assertStringContainsString('End test, original wins', $html);
    }

    public function testResultsWhenTheOriginalHasNoConversions(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($test, 3000, 0, 3000, 25);

        $html = $this->results($test);
        // There's no "0% better" to give: the two rates instead
        $this->assertSame('The variant converts better: 0.83% against 0%', $this->headline($html));
        $this->assertStringContainsString('it has no conversions yet', $html);
        $this->assertStringContainsString('the test waits for at least 1,000 visitors per version', $html);
        $this->assertStringNotContainsString('enough to reliably catch a change', $html);
    }

    public function testResultsTooEarlyWithNoConversionsInTheOriginal(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, 300, 0, 300, 4);

        $html = $this->results($test);
        $days = ABTestCraft::getInstance()->getSettings()->minimumTestDays;
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString("so far: 1.33% against the original's 0%.", $html);
        $this->assertStringNotContainsString('converting about the same', $html);
        $this->assertStringContainsString('its planned sample (worked out once the original has conversions)', $html);
        $this->assertStringContainsString("at least {$days} days.", $html);
        $this->assertStringContainsString('Not known yet', $html);

        // Nobody at all, past any number of visitors and days (R20-W1)
        $nobody = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($nobody, 3000, 0, 3000, 0);
        $html = preg_replace('/\s+/', ' ', $this->results($nobody));
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString('Nobody has converted on', $html);
        $this->assertStringContainsString(
            'reached its planned sample (the original has no conversions) yet. Early',
            html_entity_decode($html, ENT_QUOTES)
        );
        $this->assertStringContainsString('Waiting for conversions', $this->page('tests/index', ['status' => 'all']));
    }

    public function testResultsTooEarlyWithTheOriginalAhead(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, 1000, 100, 1000, 80);

        $html = $this->results($test);
        // The variant is 20% behind; the original is 25% ahead
        $this->assertStringContainsString('The variant is 20% behind the original on', $html);
        $this->assertStringNotContainsString('The original is ahead', $html);
    }

    /**
     * p = 0.05004: not significant, so not "95.0%" either
     */
    public function testResultsJustShortOfTheThreshold(): void
    {
        $test = $this->createTest(['startedAt' => '-30 days']);
        $this->addStats($test, 16090, 1609, 16090, 1716);

        $html = $this->results($test);
        $this->assertSame('No significant difference', $this->headline($html));
        $this->assertStringContainsString('<strong>94.9%</strong>', $html);
        $this->assertStringNotContainsString('95.0%', $html);
    }

    /**
     * Judged on revenue with no buyers yet: the visitors are there, the buyers
     * aren't, and that's what it says it's waiting for
     */
    public function testWaitingForBuyers(): void
    {
        $test = $this->createTest([
            'name' => 'No buyers ' . StringHelper::randomString(4),
            'startedAt' => '-10 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
        ]);
        $this->addStats($test, 3000, 0, 3000, 0, Goal::TYPE_PURCHASE);

        $html = $this->results($test);
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString('wait until the test reaches at least 50 buyers in each version.', $html);
        $this->assertStringNotContainsString('planned sample of 1,000', $html);
        $this->assertStringContainsString('it has no revenue yet', $html);

        $list = $this->page('tests/index', ['status' => 'all']);
        foreach (explode('<tr>', $list) as $row) {
            if (str_contains($row, '>' . htmlspecialchars($test->name, ENT_QUOTES) . '</a>')) {
                $this->assertStringContainsString('Waiting for buyers', $row);
                $this->assertStringNotContainsString('% of sample', $row);
                return;
            }
        }
        $this->fail('No row for the test');
    }

    /**
     * R21-JQ-1: "Ends in 25 days" stood beside "about 29 more days", and nobody put the two together before the email
     * that said it had ended without a result
     */
    public function testAnEndBeforeTheResultIsSaid(): void
    {
        $test = $this->createTest(['name' => 'Smoke early end', 'startedAt' => '-10 days', 'goals' => [Goal::TYPE_FORM], 'primaryGoalType' => Goal::TYPE_FORM]);
        $this->addStats($test, 1000, 50, 1000, 52);
        $end = function (string $when) use ($test): string {
            Db::update('{{%abtestcraft_tests}}', ['scheduledEndAt' => Db::prepareDateForDb(new DateTime($when))], ['id' => $test->id]);
            $fresh = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
            preg_match('/- Smoke early end .*/', (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary(), $line);
            return html_entity_decode(preg_replace('/\s+/', ' ', $this->results($fresh)), ENT_QUOTES) . ($line[0] ?? 'no line');
        };
        $early = $end('+5 days');
        $this->assertStringContainsString('The test is set to end before that, on ', $early);
        $this->assertStringContainsString('It ends before that, on ', $early);
        $late = $end('+900 days');
        $this->assertStringContainsString('more days', $late);
        $this->assertStringNotContainsString('before that', $late);
    }

    /** R21-JQ-3: every difference on every goal was in green or red */
    public function testOnlyTheResultIsInColourAmongTheGoals(): void
    {
        $cells = fn(string $html): int => preg_match_all('/<td class="abtc-lift-(up|down)">/', $html);
        $test = $this->createTest(['startedAt' => '-20 days', 'goals' => [Goal::TYPE_FORM, Goal::TYPE_PHONE], 'primaryGoalType' => Goal::TYPE_FORM]);
        $this->addStats($test, 50000, 5000, 50000, 5030);
        $this->addGoalStats($test, Goal::TYPE_PHONE, 400, 412);
        $this->assertSame(0, $cells($this->results($test)), 'Nothing decided');

        $won = $this->createTest(['startedAt' => '-20 days', 'goals' => [Goal::TYPE_FORM, Goal::TYPE_PHONE], 'primaryGoalType' => Goal::TYPE_FORM]);
        $this->addStats($won, 50000, 5000, 50000, 6000);
        $this->addGoalStats($won, Goal::TYPE_PHONE, 400, 412);
        $this->assertSame(1, $cells($this->results($won)), 'Only the goal the test is judged on');
    }

    /**
     * Paused: no estimate in the weekly summary, as nothing is being collected
     */
    public function testTheWeeklySummaryForAPausedTest(): void
    {
        $paused = $this->createTest(['name' => 'Paused summary ' . StringHelper::randomString(4), 'status' => Test::STATUS_PAUSED, 'startedAt' => '-3 days']);
        $this->addStats($paused, 1, 0, 1500, 15);

        $summary = (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary();
        preg_match('/^- ' . preg_quote($paused->name, '/') . ' .*(?:\n  .*)*/m', $summary, $match);
        $this->assertNotEmpty($match, 'The paused test is in the summary');
        $this->assertStringContainsString('(paused, day', $match[0]);
        $this->assertStringContainsString('too early to call.', $match[0]);
        $this->assertStringNotContainsString('more day', $match[0]);
        $this->assertStringContainsString('of 1 visitor,', $match[0], 'Singular');
        $this->assertStringContainsString('of 1,500', $match[0], 'With a thousands separator');
    }

    public function testResultsWithNoSignificantDifference(): void
    {
        $test = $this->createTest(['startedAt' => '-30 days']);
        $this->addStats($test, 20000, 2000, 20000, 2010);

        $html = $this->results($test);
        $this->assertSame('No significant difference', $this->headline($html));
    }

    public function testResultsWithAPrimaryGoalAndSeveralGoals(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'primaryGoalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM, Goal::TYPE_PHONE]]);
        $this->addStats($test, 16000, 1600, 16000, 1920, Goal::TYPE_FORM);
        $this->addGoalStats($test, Goal::TYPE_PHONE, 40, 45);

        $html = $this->results($test);
        $this->assertStringStartsWith('The variant converts 20', $this->headline($html));
        $this->assertStringContainsString('Results by goal', $html);
    }

    public function testResultsForAPausedTest(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_PAUSED, 'startedAt' => '-5 days']);
        $this->addStats($test, 300, 30, 290, 31);

        $html = $this->results($test);
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString('Paused', $html);
    }

    public function testResultsPausedByTheGuardrail(): void
    {
        $test = $this->createTest([
            'status' => Test::STATUS_PAUSED,
            'startedAt' => '-10 days',
            'guardrail' => ['enabled' => true],
            'guardrailTriggeredAt' => '-1 day',
            'guardrailMessage' => 'The variant converted 40% worse than the control.',
        ]);
        $this->addStats($test, 1300, 110, 1300, 66);

        $html = $this->results($test);
        $this->assertSame('Paused by the safety guardrail', $this->headline($html));
        $this->assertStringContainsString('The safety guardrail paused this test', $html);
        $this->assertStringContainsString('The variant converted 40% worse than the control.', $html);
        // The guardrail's own drop (on its goal), not the change on the primary goal
        $this->assertStringContainsString('The variant converted 40% worse on any goal', $html);
    }

    /**
     * On its first day a test says it started today, not "Day 0"; a test ended before its sample shows its
     * confidence as provisional on the Tests list, as on its results page
     */
    public function testFirstDayAndProvisionalWording(): void
    {
        // (not a moment ago: run just after midnight, that's yesterday)
        $test = $this->createTest(['startedAt' => 'now']);
        $this->addStats($test, 50, 5, 50, 6);
        $html = $this->results($test);
        $this->assertStringContainsString('Started today (runs at least', $html);
        $this->assertStringNotContainsString('Day 0', $html);

        $ended = $this->createTest(['name' => 'Ended early test', 'status' => Test::STATUS_COMPLETED, 'startedAt' => '-3 days', 'endedAt' => '-1 day']);
        $this->addStats($ended, 300, 30, 300, 33);
        $list = $this->page('tests/index', ['status' => 'completed']);
        $this->assertMatchesRegularExpression('/\d% confidence \(provisional\)/', $list);
    }

    public function testResultsWhileTheGuardrailIsWaitingForData(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days', 'guardrail' => ['enabled' => true]]);
        $this->addStats($test, 80, 8, 80, 7);

        $html = $this->results($test);
        $this->assertStringContainsString('Safety guardrail is waiting for data.', $html);
    }

    public function testResultsWhileTheGuardrailIsWatching(): void
    {
        $test = $this->createTest(['startedAt' => '-3 days', 'guardrail' => ['enabled' => true, 'minVisitors' => 100, 'minConversions' => 10]]);
        $this->addStats($test, 400, 40, 400, 42);

        $html = $this->results($test);
        $this->assertStringContainsString('Safety guardrail is watching.', $html);
        $this->assertStringContainsString('It pauses the test if the variant converts', $html);

        // Set to end the test: the note says so
        $ending = $this->createTest(['startedAt' => '-3 days', 'guardrail' => ['enabled' => true, 'minVisitors' => 100, 'minConversions' => 10, 'action' => Test::GUARDRAIL_END]]);
        $this->addStats($ending, 400, 40, 400, 42);
        $this->assertStringContainsString('It ends the test if the variant converts', $this->results($ending));
    }

    public function testResultsWithASampleRatioMismatch(): void
    {
        $test = $this->createTest(['startedAt' => '-10 days']);
        $this->addStats($test, 3000, 300, 2000, 200);

        $html = $this->results($test);
        $this->assertStringContainsString('% of visitors are seeing the variant, but the test sends', $html);

        // R57-O3-1: the variant has others, who were never counted
        $this->addMissedVisitors($test, 500);
        $html = (string) preg_replace('/\s+/', ' ', html_entity_decode($this->results($test), ENT_QUOTES));
        $this->assertStringContainsString("Some visitors may be missing. 500 of the 2,000 visitors of the variant were only", strip_tags($html));
        $this->assertStringNotContainsString('% of visitors are seeing the variant', $html);
        $this->assertStringContainsString('known of later: Original 0 / Variant 500', ABTestCraft::getInstance()->diagnostics->build($test));
    }

    /** Each day is compared with the split it had, and the numbers are those of all of them together */
    public function testResultsWithASampleRatioMismatchFromBeforeTheSplitWasChanged(): void
    {
        $changes = [
            1 => ['50% original, 50% variant', '25% original, 75% variant',
                '57.9% of visitors saw the variant, but by the traffic split of each day it should be 60.5%.'],
            2 => ['50% original, 25% variant A, 25% variant B', '25% original, 50% variant A, 25% variant B',
                'The split is Original 42.1%, Variant A 31.6%, Variant B 26.3%, but by the traffic split of each day it '
                . 'should be Original 39.5%, Variant A 35.5%, Variant B 25%.'],
        ];
        $days = ['-9 days' => [3000, 2500], '-2 days' => [1000, 3000]];
        $ofSeveral = ['-9 days' => [3000, 1000, 1500], '-2 days' => [1000, 2000, 1000]];
        foreach ($changes as $variants => [$from, $to, $text]) {
            $test = $this->createTest(['startedAt' => '-10 days']);
            if ($variants === 2) {
                TestVariants::add($test->id, $test->getVariants()[0]->entryId, share: 25, key: 'variant2');
            }
            $share = ['trafficShare' => $variants === 2 ? 50 : 75];
            Db::update('{{%abtestcraft_variants}}', $share, ['testId' => $test->id, 'key' => 'variant']);
            ABTestCraft::getInstance()->variants->forget((int) $test->id);
            $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
            $change = ['label' => 'Traffic split', 'from' => $from, 'to' => $to];
            $item = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [$change]]);
            $at = Db::prepareDateForDb(new DateTime('-5 days'));
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => $at], ['id' => $item->id]);
            foreach ($variants === 2 ? $ofSeveral : $days as $day => $visitors) {
                foreach ($visitors as $i => $count) {
                    $version = array_keys($test->getTrafficShares())[$i];
                    $this->insertStats($test, SiteTime::date(new DateTime($day)), $version, null, $count, intdiv($count, 10));
                }
            }

            $html = preg_replace('/\s+/', ' ', html_entity_decode($this->results($test), ENT_QUOTES));
            $this->assertStringContainsString($text, (string) $html);
        }
    }

    /**
     * R21-S1: "safe to act on" stood beside the red warning about the split, or about a version without conversions,
     * and the list, the widget and the link for clients said nothing
     */
    public function testAResultWithAWarningIsNeverSafeToActOn(): void
    {
        $cases = [
            'split' => [[24000, 2400, 16000, 1920], "Visitors aren't split as the test is set to: the split is Original 60%, Variant 40%, but it should be Original 50%, Variant 50%."],
            'none' => [[16000, 1600, 16000, 0], "The variant has no form submissions, though about 1,600 were expected at the other versions' rate."],
            'uncounted' => [[16000, 1600, 15600, 1716], "The variant may be missing visitors: 1,000 of its 15,600 were only counted when they came back or reached a goal, as their browser's report of the first page didn't arrive. Any who did neither were never counted, so its results can look better than they are, or worse if its clicks weren't reported either.", 1000],
        ];
        foreach ($cases as $case => $of) {
            [$numbers, $why, $missed] = $of + [2 => 0];
            $name = "000 Doubt {$case} " . StringHelper::randomString(4);
            $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days', 'primaryGoalType' => Goal::TYPE_FORM]);
            $this->addStats($test, ...$numbers);
            $this->addMissedVisitors($test, $missed);

            $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
            $pages = ['results' => $this->results($test), 'link' => $this->report($link->token)['html']];
            foreach ($pages as $page => $html) {
                $html = (string) preg_replace('/\s+/', ' ', html_entity_decode($html, ENT_QUOTES));
                $this->assertStringNotContainsString('safe to act on', $html, "{$case} {$page}");
                $this->assertStringContainsString("don't act on this result yet", $html, "{$case} {$page}");
                $this->assertStringContainsString($why, $html, "{$case} {$page}");
            }
            // Ending it warns too, and no button suggests it
            $this->assertStringContainsString('a winner chosen now may be the wrong one', html_entity_decode($pages['results'], ENT_QUOTES));
            $this->assertDoesNotMatchRegularExpression('/class="btn submit"[^>]*>\s*(Show|End test)/', $pages['results']);
            // The shared page has the rule its hidden texts need (R21-S2)
            $this->assertStringContainsString('.visually-hidden {', $pages['link']);

            $list = $this->page('tests/index', ['status' => 'all']);
            $this->assertMatchesRegularExpression("/{$name}[\s\S]{0,5000}Check it first/", $list);
            Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
            $this->assertMatchesRegularExpression("/{$name}[\s\S]{0,1500}Check it first/", (string) (new TestsWidget())->getBodyHtml());
        }
    }

    /**
     * R59: after a changed split there's nothing to check and only to wait, and once the test has ended not even that
     */
    public function testAfterAChangedSplitTheResultsSayToWait(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'primaryGoalType' => Goal::TYPE_FORM]);
        foreach ([
            '-8 days' => [Test::VARIANT_CONTROL => [16000, 1920], Test::VARIANT_VARIANT => [16000, 1920]],
            '-1 day' => [Test::VARIANT_CONTROL => [36000, 2880], Test::VARIANT_VARIANT => [4000, 320]],
        ] as $at => $versions) {
            foreach ($versions as $version => $numbers) {
                StoredResults::add($test, $version, $numbers, $at, Goal::TYPE_FORM);
            }
        }
        StoredResults::changeSplit($test, 10, '-5 days');
        StoredResults::addGroup($test, 'device', 'mobile', [
            Test::VARIANT_CONTROL => [20000, 2000], Test::VARIANT_VARIANT => [20000, 2500],
        ]);
        $text = function () use ($test): string {
            $html = html_entity_decode(strip_tags($this->results($test)), ENT_QUOTES);

            return (string) preg_replace('/\s+/', ' ', $html);
        };

        $now = $text();
        $this->assertStringContainsString("don't act on this result yet. The traffic split was changed on ", $now);
        $this->assertStringContainsString("doesn't confirm the result. Let the test run on until it does, or start a new one.", $now);
        $this->assertStringContainsString("doesn't confirm the result. Until it does, a winner chosen now may be the wrong one.", $now);
        $this->assertStringNotContainsString('safe to act on', $now);
        $this->assertStringContainsString("This test's groups aren't compared. The traffic split was changed, so", $now);
        $this->assertStringContainsString('Mobile 20,000 / 20,000 10% 12.5% +25% Not compared', $now);
        $this->assertStringNotContainsString('likely better', $now);

        $ended = ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime())];
        Db::update('{{%abtestcraft_tests}}', $ended, ['id' => $test->id]);
        $now = $text();
        $this->assertStringContainsString("Don't rely on this result. The traffic split was changed on ", $now);
        $this->assertStringNotContainsString('Let the test run on', $now);
    }

    /**
     * The variant does 20% better, and looks the same as the original, as most of its visitors are from after the change:
     * "Either version is a reasonable choice"
     */
    public function testAfterAChangedSplitNoDifferenceCanBeWrongToo(): void
    {
        $name = '000 Changed split ' . StringHelper::randomString(4);
        $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days', 'primaryGoalType' => Goal::TYPE_FORM]);
        $test->getFirstVariant()->trafficShare = 10;
        StoredResults::changeSplit($test, 50, '-5 days');
        $add = function (string $at, array $original, array $variant) use ($test): void {
            StoredResults::add($test, Test::VARIANT_CONTROL, $original, $at, Goal::TYPE_FORM);
            StoredResults::add($test, Test::VARIANT_VARIANT, $variant, $at, Goal::TYPE_FORM);
        };
        $text = fn(string $html): string => (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
        $add('-8 days', [36000, 4320], [4000, 576]);
        $add('-1 day', [16000, 1280], [16000, 1536]);

        $now = $text($this->results($test));
        $this->assertStringContainsString('No significant difference', $now);
        $this->assertStringContainsString("Don't rely on this result yet. The traffic split was changed on ", $now);
        $this->assertStringContainsString("doesn't confirm the result. Let the test run on until it does, or start a new one.", $now);
        $this->assertStringNotContainsString('reasonable choice', $now);
        $list = $this->page('tests/index', ['status' => 'all']);
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        foreach ([$list, (string) (new TestsWidget())->getBodyHtml()] as $html) {
            $this->assertMatchesRegularExpression("/{$name}.{0,1500}The traffic split was changed\. Check the results before acting\./", $text($html));
        }

        $ended = ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime())];
        Db::update('{{%abtestcraft_tests}}', $ended, ['id' => $test->id]);
        $now = $text($this->results($test));
        $this->assertStringContainsString("There was no significant difference on form submissions. ", $now);
        $this->assertStringContainsString("Don't rely on this result. The traffic split was changed on ", $now);
    }

    public function testTheListAndWidgetExplainAnUnreliableResultBeforeThePlannedSample(): void
    {
        foreach ([
            'split' => [[600, 60, 400, 40], "Visitors aren't split as configured."],
            'missing' => [[500, 50, 500, 0], 'One version has no conversions for a goal.'],
            'uncounted' => [[600, 60, 500, 60], 'Some visitors may be missing.', 100],
        ] as $case => $of) {
            [$numbers, $warning, $missed] = $of + [2 => 0];
            $name = "000 Early {$case} " . StringHelper::randomString(4);
            $test = $this->createTest(['name' => $name, 'primaryGoalType' => Goal::TYPE_FORM]);
            $this->addStats($test, ...$numbers);
            $this->addMissedVisitors($test, $missed);
            $this->assertFalse(ABTestCraft::getInstance()->stats->getTestStats($test)['verdictReady']);
            $list = $this->page('tests/index', ['status' => 'all']);
            Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
            $widget = (string) (new TestsWidget())->getBodyHtml();
            foreach ([$list, $widget] as $html) {
                $this->assertStringContainsString($warning, html_entity_decode($html, ENT_QUOTES));
            }
        }
    }

    /**
     * R21-S4: ended, a test whose goal was added later with another split only said so on the list
     */
    public function testAnEndedTestThatCantBeTrustedSaysSo(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'endedAt' => '-1 hour', 'status' => Test::STATUS_COMPLETED, 'goals' => [Goal::TYPE_PHONE, Goal::TYPE_FORM], 'primaryGoalType' => Goal::TYPE_FORM]);
        foreach ([[-19, 32000, 8000, 0], [-5, 24000, 24000, 2880]] as [$day, $original, $variant, $converted]) {
            $date = (new DateTime("{$day} days"))->format('Y-m-d');
            foreach ([Test::VARIANT_CONTROL => $original, Test::VARIANT_VARIANT => $variant] as $version => $visitors) {
                $this->insertStats($test, $date, $version, null, $visitors, $converted);
                $this->insertStats($test, $date, $version, Goal::TYPE_FORM, 0, $converted);
            }
        }
        foreach ([['Goals', 'Phone Clicks', 'Phone Clicks, Form Submissions'], ['Traffic split', '20%', '50%']] as [$label, $from, $to]) {
            $item = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [['label' => $label, 'from' => $from, 'to' => $to]]]);
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-10 days'))], ['id' => $item->id]);
        }

        $this->assertStringContainsString("This result can't be trusted.", html_entity_decode($this->results($this->lastTest()), ENT_QUOTES));
    }

    /**
     * R21-JR-F1: an emptied Minimum Test Duration was saved as 0, which means no minimum
     */
    public function testAnEmptiedMinimumTestDurationIsAskedFor(): void
    {
        $settings = new \livehand\abtestcraft\models\Settings();
        $settings->setAttributes(['minimumTestDays' => ''], false);
        $settings->validate(['minimumTestDays']);
        $this->assertNotEmpty($settings->getErrors('minimumTestDays'));

        $settings->setAttributes(['minimumTestDays' => '0'], false);
        $settings->validate(['minimumTestDays']);
        $this->assertSame([], $settings->getErrors('minimumTestDays'), 'No minimum, if asked for');
        $this->assertSame(0, $settings->minimumTestDays);
    }

    /**
     * R21-JR-F9: a kind of goal switched off in the settings counted nothing, and neither the form nor the results said
     */
    public function testAGoalSwitchedOffInTheSettingsIsSaid(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PHONE]]);
        $this->addStats($test, 300, 0, 300, 0, Goal::TYPE_PHONE);
        $settings = ABTestCraft::getInstance()->getSettings();
        $pages = fn() => html_entity_decode($this->page('tests/edit', [], ['testId' => $test->id]) . $this->results($test), ENT_QUOTES);
        $this->assertStringNotContainsString('switched off in ABTestCraft', $pages());
        $settings->trackPhoneClicks = false;
        try {
            $html = $pages();
        } finally {
            $settings->trackPhoneClicks = true;
        }
        $this->assertSame(1, substr_count($html, "This goal is switched off in ABTestCraft's settings"));
        $this->assertStringContainsString("Phone clicks aren't being counted</strong>: they're switched off", $html);
    }

    /** R21-JP-2: the list had the variant's +13% in green beside "No significant difference" */
    public function testAWinnerRecordedByHandDoesntColourTheResult(): void
    {
        $test = $this->createTest(['name' => 'Smoke by hand', 'status' => Test::STATUS_COMPLETED, 'startedAt' => '-30 days', 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_CONTROL]);
        $this->addStats($test, 1000, 100, 1000, 113);
        $this->assertMatchesRegularExpression('/<span class="abtc-muted">\s*\+13%/', $this->page('tests/index', ['status' => 'completed']));
    }

    /** R23-JY-4: Start test on a scheduled test started it days early, without asking */
    public function testStartingAScheduledTestByHandAsksFirst(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $edit = fn(): string => $this->page('tests/edit', [], ['testId' => $test->id]);
        $this->assertStringNotContainsString('data-scheduled="', $edit());
        Db::update('{{%abtestcraft_tests}}', ['scheduledStartAt' => Db::prepareDateForDb(new DateTime('+5 days'))], ['id' => $test->id]);
        $this->assertMatchesRegularExpression('/start-test-btn"[^>]*data-scheduled="[^"]+"/', $edit());
    }

    /** R23-JY-5: the list said "won" for a winner picked by hand, where the results page says it was chosen */
    public function testTheListSaysWhoPickedTheWinner(): void
    {
        $ended = ['status' => Test::STATUS_COMPLETED, 'startedAt' => '-30 days', 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_VARIANT];
        $this->addStats($this->createTest(['name' => '000 Picked'] + $ended), 100, 10, 100, 14);
        $this->addStats($this->createTest(['name' => '000 Really'] + $ended), 50000, 5000, 50000, 6000);
        $html = $this->page('tests/index', ['status' => 'all']);
        $this->assertMatchesRegularExpression('/000 Picked[\s\S]{0,4000}?Variant chosen as the winner/', $html);
        $this->assertMatchesRegularExpression('/000 Really[\s\S]{0,4000}?Variant won/', $html);
    }

    /** R21-JN-4: "The variant won, converting 5.59% better", in green, over "no significant difference" */
    public function testAVariantChosenWithoutAResultIsntSaidToHaveWon(): void
    {
        $ended = ['status' => Test::STATUS_COMPLETED, 'startedAt' => '-30 days', 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_VARIANT];
        $chosen = $this->createTest($ended);
        $this->addStats($chosen, 1000, 100, 1000, 106);
        $html = $this->results($chosen);
        $this->assertStringContainsString('The variant was chosen as the winner</h2>', $html);
        $this->assertStringContainsString('<div class="abtc-verdict" data-tone="neutral">', $html);

        // Nor the original (R22-JU-3)
        $kept = $this->createTest(['winnerVariant' => Test::VARIANT_CONTROL] + $ended);
        $this->addStats($kept, 1000, 100, 1000, 101);
        $html = $this->results($kept);
        $this->assertStringContainsString('The original was chosen as the winner</h2>', $html);
        $this->assertStringContainsString('<div class="abtc-verdict" data-tone="neutral">', $html);

        $won = $this->createTest($ended);
        $this->addStats($won, 50000, 5000, 50000, 6000);
        $html = $this->results($won);
        $this->assertStringContainsString('The variant won, converting 20% better</h2>', $html);
        $this->assertStringContainsString('<div class="abtc-verdict" data-tone="win">', $html);
    }

    /** R21-JN-2 and JN-3: what to do about a very long test, and about one that's done without a winner */
    public function testTheResultsSayWhatToDoNext(): void
    {
        $slow = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($slow, 100, 5, 100, 5);
        $html = $this->results($slow);
        $this->assertStringContainsString('An admin can then raise <strong>Smallest change worth detecting</strong>', $html);
        // Raised on a day that gives a winner, one test in five has a false one (R23-JW-3)
        $this->assertStringContainsString("Don't raise it while a test runs", html_entity_decode($html, ENT_QUOTES));

        $settings = ABTestCraft::getInstance()->getSettings();
        $before = $settings->minimumDetectableEffect;
        try {
            $settings->minimumDetectableEffect = 0.5;
            $this->assertTrue($settings->validate(['minimumDetectableEffect']), 'For quiet sites (R23-JW-5)');
            $slower = $this->createTest(['startedAt' => '-20 days']);
            $this->addStats($slower, 20, 1, 20, 1);
            $html = preg_replace('/\s+/', ' ', $this->results($slower));
            $this->assertStringContainsString('find a change of 50%. Test a goal more visitors reach', $html, 'It can\'t be raised further');
        } finally {
            $settings->minimumDetectableEffect = $before;
        }

        $done = $this->createTest(['startedAt' => '-30 days']);
        $this->addStats($done, 50000, 5000, 50000, 5030);
        $html = $this->results($done);
        $this->assertStringContainsString("It's usually best to end the test", html_entity_decode($html, ENT_QUOTES));
        $this->assertStringNotContainsString('Smallest change worth detecting</strong> in', $html);
    }

    /** R21-JN-1: Formie 4 leaves out forms the user may not open; saving the test then dropped them, so any form counted */
    public function testATickedFormThatIsntListedStaysTicked(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_FORM]]);
        Db::update('{{%abtestcraft_goals}}', ['config' => json_encode(['mode' => Goal::MODE_SMART, 'forms' => ['formie:goneForm']])], ['testId' => $test->id]);
        $html = $this->page('tests/edit', [], ['testId' => $test->id]);
        $this->assertMatchesRegularExpression('/<input[^>]*value="formie:goneForm"[^>]*checked/', $html);
        $this->assertStringContainsString('goneForm (not among the forms you can see', $html);
        $this->assertStringNotContainsString('No forms found', $html);
    }

    /** R22-R-8: saving a test while its form plugin was switched off made its form goal count any form */
    public function testAnEasyModeGoalStaysWithoutItsFormPlugin(): void
    {
        $test = $this->createTest(['name' => 'Smoke easy mode', 'goals' => [Goal::TYPE_FORM]]);
        $config = ['mode' => Goal::MODE_SMART, 'forms' => ['formie:contact']];
        Db::update('{{%abtestcraft_goals}}', ['config' => json_encode($config)], ['testId' => $test->id]);

        $html = $this->page('tests/edit', [], ['testId' => $test->id]);
        $this->assertSame(1, preg_match('/<option value="smart"[^>]*>/', $html, $option));
        $this->assertStringContainsString('selected', $option[0]);
        $this->assertStringNotContainsString('disabled', $option[0], 'A disabled option isn\'t posted');
    }

    /** R21-U1: a form goal whose thank-you page nobody reaches looked like a form nobody sends */
    public function testAThankYouPageNobodyReachesIsSaidOnEveryPage(): void
    {
        $test = $this->createTest(['name' => 'Smoke wrong thank-you', 'goals' => [Goal::TYPE_FORM]]);
        $config = ['mode' => Goal::MODE_ADVANCED, 'successMethod' => Goal::SUCCESS_REDIRECT, 'successSelector' => '/thank-you'];
        Db::update('{{%abtestcraft_goals}}', ['config' => json_encode($config)], ['testId' => $test->id]);
        $pages = fn(): string => html_entity_decode(preg_replace('/\s+/', ' ', $this->page('tests/index')
            . $this->results($test) . $this->page('tests/edit', [], ['testId' => $test->id])), ENT_QUOTES);
        $this->assertStringNotContainsString("so they weren't counted", $pages());

        ABTestCraft::getInstance()->state->set(
            \livehand\abtestcraft\services\PageVisitService::LANDINGS_KEY . $test->id,
            json_encode(['address' => '/thank-you', 'count' => 7, 'page' => '/message-sent'])
        );
        $html = $pages();
        $this->assertStringContainsString("The last visitors who sent the form didn't reach the goal's thank-you page, so they weren't counted.", $html);
        $this->assertStringContainsString("The last 7 visitors who sent the form weren't counted</strong>", $html);
        $this->assertStringContainsString('The last one arrived at <code>/message-sent</code>. If', str_replace(['</p> <p style="margin: 0;">'], ' ', $html));
        $this->assertStringContainsString("The last 7 visitors who sent the form didn't reach <code>/thank-you</code>", $html);

        // R25-LA-1: the weekly summary and the dashboard widget said nothing
        $this->assertStringContainsString(
            "Warning: The last visitors who sent the form didn't reach the goal's thank-you page, so they weren't counted.",
            (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary()
        );
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $this->assertStringContainsString("The form isn't being counted: see its results", html_entity_decode((string) (new TestsWidget())->getBodyHtml(), ENT_QUOTES));
    }

    /**
     * R21-S3: nothing in the entry editor said that visitors see an ended test's winner instead of the page
     */
    public function testTheEditorSaysWhenAWinnerIsShownInsteadOfThePage(): void
    {
        $control = Craft::$app->getEntries()->getEntryById((int) (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->scalar());
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_VARIANT, 'serveWinner' => true, 'controlEntryId' => $control->id]);

        $context = ABTestCraft::getInstance()->variantDrafts->getEditorContext($control);
        $this->assertSame(['servedOriginal', $test->id], [$context['kind'] ?? null, $context['test']->id ?? null]);
        $html = Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', $context + ['canView' => true, 'canManage' => true], View::TEMPLATE_MODE_CP);
        $this->assertStringContainsString("Everyone sees another entry at this page's address", html_entity_decode($html, ENT_QUOTES));

        Db::update('{{%abtestcraft_tests}}', ['serveWinner' => false], ['id' => $test->id]);
        $this->assertNull(ABTestCraft::getInstance()->variantDrafts->getEditorContext($control));
    }

    /**
     * R23-H1, H5, H8: the original switched off, or the winner's own page gone: what was said wasn't what visitors saw
     */
    public function testAWinnerWithoutALiveOriginalIsntSaidToBeShown(): void
    {
        $ids = (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(2)->column();
        [$control, $variant] = array_map(fn($id) => Entry::find()->id($id)->status(null)->one(), $ids);
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_VARIANT, 'serveWinner' => true]);
        $this->addStats($test, 16000, 1600, 16000, 1920);
        $elements = Craft::$app->getElements();
        $this->assertStringContainsString('kept out of search engines', $this->results($test));
        $this->assertStringContainsString('shown to everyone', $this->page('tests/index', ['status' => 'completed']));

        $control->enabled = false;
        $this->assertTrue($elements->saveElement($control));
        try {
            $html = html_entity_decode($this->results($this->lastTest()), ENT_QUOTES);
            $this->assertStringContainsString("The original page isn't live", $html);
            $this->assertStringContainsString('stop showing it here', $html);
            $this->assertStringNotContainsString('The variant is shown to everyone', $html);
            $this->assertStringNotContainsString('shown to everyone', $this->page('tests/index', ['status' => 'completed']));
        } finally {
            $control->enabled = true;
            $elements->saveElement($control);
        }

        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->setServeWinner($this->lastTest(), false));
        $this->assertTrue($elements->deleteElement($variant));
        try {
            $this->assertStringContainsString('in the trash', (string) $tests->setServeWinner($this->lastTest(), true));
            $this->assertFalse($this->lastTest()->isServingWinner());
        } finally {
            $elements->restoreElement($variant);
        }
        $this->assertTrue($tests->setServeWinner($this->lastTest(), true));
    }

    /**
     * R24-JZ-4, JZ-5: a running test whose page had expired looked healthy, and "didn't make a measurable difference to
     * any goal" read as "to none of the goals"
     */
    public function testARunningTestSaysItsPageIsntLiveAndWhatAnyGoalMeans(): void
    {
        $test = $this->createTest(['startedAt' => '-30 days', 'endedAt' => null]);
        $this->addStats($test, 40000, 4800, 40000, 4810);
        $results = fn(): string => html_entity_decode((string) preg_replace('/\s+/', ' ', $this->results($this->lastTest())), ENT_QUOTES);
        $this->assertStringContainsString("make a measurable difference to the share of visitors who converted on any goal.", $results());

        $control = $this->lastTest()->getControlEntry();
        $wasEnabled = $control->enabled;
        $elements = Craft::$app->getElements();
        try {
            $control->enabled = true;
            $this->assertTrue($elements->saveElement($control, false));
            $this->assertStringNotContainsString("The original page isn't live", $results());
            $control->enabled = false;
            $this->assertTrue($elements->saveElement($control, false));
            $this->assertStringContainsString("The original page isn't live, so nobody sees it or joins the test.", strip_tags($results()));
        } finally {
            $control->enabled = $wasEnabled;
            $elements->saveElement($control, false);
        }
    }

    /** R24-KC, R23-JX: a variant published on one language's page changed blocks on the others', and nothing said so */
    public function testPublishingSaysItReachesThePagesOtherSites(): void
    {
        $primary = Craft::$app->getSites()->getPrimarySite();
        [$second, $deleteSecond] = $this->secondSite();
        // A shared fixture entry may already have a row on the second site.
        $section = Craft::$app->getEntries()->getSectionByHandle('pages');
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => $primary->id,
            'title' => 'Publishing ' . StringHelper::randomString(8),
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry, false, false));
        $draft = Craft::$app->getDrafts()->createDraft($entry);
        // (which can put them on the other sites, where the section has those)
        Db::delete('{{%elements_sites}}', ['and', ['elementId' => [$entry->id, $draft->id]], ['not', ['siteId' => $primary->id]]]);
        $row = ['elementId' => $entry->id, 'siteId' => $second->id];
        $html = fn(): string => html_entity_decode($this->results($this->lastTest()), ENT_QUOTES);
        try {
            $test = $this->createTest(['controlEntryId' => $entry->id, 'variantType' => Test::VARIANT_TYPE_DRAFT,
                'variantEntryId' => null, 'variantDraftId' => (int) $draft->draftId]);
            $this->addStats($test, 16000, 1600, 16000, 1920);
            $this->assertStringContainsString('Publish the variant', $html());
            $this->assertStringNotContainsString('This page is on other sites too', $html());
            Db::insert('{{%elements_sites}}', $row + ['enabled' => false]);
            $this->assertSame(2, substr_count($html(), 'This page is on other sites too'), 'The button and the End menu');
            $draftRow = ['elementId' => $draft->id, 'siteId' => $row['siteId']];
            Db::insert('{{%elements_sites}}', $draftRow + ['enabled' => false]);
            try {
                $this->assertStringNotContainsString('disabled on another site', $html());
                Db::update('{{%elements_sites}}', ['enabled' => true], $row);
                $this->assertStringContainsString('disabled on another site', $html());
                Db::update('{{%elements_sites}}', ['slug' => 'before', 'uri' => 'before'], $row);
                Db::update('{{%elements_sites}}', ['slug' => 'after', 'enabled' => true], $draftRow);
                $this->assertStringContainsString('page address', $html());
            } finally {
                Db::delete('{{%elements_sites}}', $draftRow);
            }
            // R25-R: a deleted site doesn't count (its rows stay until Craft empties its trash)
            Db::update('{{%sites}}', ['dateDeleted' => Db::prepareDateForDb(new DateTime())], ['id' => $row['siteId']]);
            try {
                $this->assertStringNotContainsString('This page is on other sites too', $html());
            } finally {
                Db::update('{{%sites}}', ['dateDeleted' => null], ['id' => $row['siteId']]);
            }
        } finally {
            Db::delete('{{%elements_sites}}', $row);
            // (the draft of a test that still exists can't be deleted)
            TestRecord::deleteAll(['id' => $this->testIds]);
            Craft::$app->getElements()->deleteElement($draft, true);
            Craft::$app->getElements()->deleteElement($entry, true);
            $deleteSecond();
        }
    }

    /** @return array{Site, \Closure(): void} The install's second site, and what to do with it in the end */
    private function secondSite(): array
    {
        $sites = Craft::$app->getSites();
        $primary = $sites->getPrimarySite();
        foreach ($sites->getAllSites() as $site) {
            if ($site->id !== $primary->id) {
                return [$site, static fn() => null];
            }
        }
        // A single-site install (CI's, say): a temporary one
        $made = new Site([
            'groupId' => $primary->groupId,
            'name' => 'Second site',
            'handle' => 'abtcSecond' . StringHelper::randomString(6),
            'language' => $primary->language,
            'hasUrls' => true,
            'baseUrl' => 'https://second-site.example.test/',
            'primary' => false,
        ]);
        $this->assertTrue($sites->saveSite($made), 'Second site: ' . json_encode($made->getErrors()));
        // Craft remembers that the install had one site, and then leaves the site out of its entry queries: a draft
        // could come back from the second site
        Craft::$app->getIsMultiSite(true, true);

        return [$made, static fn() => $sites->deleteSite($made)];
    }

    public function testPublishingAnExpiredVariantWarnsAboutTakingThePageOffline(): void
    {
        $id = (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->scalar();
        $draft = Craft::$app->getDrafts()->createDraft(Entry::find()->id($id)->status(null)->one());
        $warning = 'This draft has expired';
        $other = null;
        try {
            $test = $this->createTest(['variantType' => Test::VARIANT_TYPE_DRAFT, 'variantEntryId' => null, 'variantDraftId' => (int) $draft->draftId]);
            $this->addStats($test, 16000, 1600, 16000, 1920);
            $this->assertStringNotContainsString($warning, $this->results($this->lastTest()));
            Db::update('{{%entries}}', ['expiryDate' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $draft->id]);
            $html = $this->results($this->lastTest());
            $this->assertSame(2, preg_match_all('~onclick="return confirm\([^"]*This draft has expired~', $html), 'End menu and winner button');
            $this->assertStringContainsString('name="draftWarning[' . $draft->id . ']" value="This draft has expired', $html);
            $other = Craft::$app->getDrafts()->createDraft(Entry::find()->id($id)->status(null)->one());
            TestVariants::add($test->id, null, (int) $other->draftId, share: 25, key: 'variant2');
            $html = $this->results($this->lastTest());
            preg_match_all('~type="radio" name="winner" value="variant[2]?".*?</label>~s', $html, $choices);
            $this->assertCount(2, $choices[0]);
            $this->assertStringContainsString($warning, $choices[0][0]);
            $this->assertStringContainsString('name="draftWarning[' . $draft->id . ']" value="This draft has expired', $choices[0][0]);
            $this->assertStringNotContainsString($warning, $choices[0][1]);
            TestRecord::updateAll(['status' => Test::STATUS_COMPLETED], ['id' => $test->id]);
            $this->assertStringContainsString($warning, $this->results($this->lastTest()));
            // A post date still to come takes the page offline until then (R27 review)
            Db::update('{{%entries}}', ['expiryDate' => null, 'postDate' => Db::prepareDateForDb(new DateTime('+1 day'))], ['id' => $draft->id]);
            $html = $this->results($this->lastTest());
            $this->assertStringNotContainsString($warning, $html);
            $this->assertStringContainsString('The post date of this draft is in the future', $html);
            $this->assertStringContainsString('name="draftWarning[' . $draft->id . ']" value="The post date', $html);
        } finally {
            TestRecord::deleteAll(['id' => $this->testIds]);
            if ($other !== null) {
                Craft::$app->getElements()->deleteElement($other, true);
            }
            Craft::$app->getElements()->deleteElement($draft, true);
        }
    }

    public function testResultsForACompletedTestServingTheVariant(): void
    {
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'startedAt' => '-30 days',
            'endedAt' => '-2 days',
            'winnerVariant' => Test::VARIANT_VARIANT,
            'serveWinner' => true,
            'learnings' => 'Large images won.',
        ]);
        $this->addStats($test, 16000, 1600, 16000, 1920);

        $html = $this->results($test);
        $this->assertStringStartsWith('The variant won', $this->headline($html));
        $this->assertStringContainsString('The variant is shown to everyone', $html);
        $this->assertStringContainsString('Large images won.', $html);
        $this->assertStringNotContainsString('abtc-end-menu', $html, 'No End test menu once ended');
    }

    public function testResultsForACompletedTestTheOriginalWon(): void
    {
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED,
            'startedAt' => '-30 days',
            'endedAt' => '-2 days',
            'winnerVariant' => Test::VARIANT_CONTROL,
        ]);
        $this->addStats($test, 16000, 1920, 16000, 1600);

        $html = $this->results($test);
        $this->assertStringStartsWith('The original won', $this->headline($html));
    }

    public function testResultsForACompletedTestWithNoWinner(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'startedAt' => '-30 days', 'endedAt' => '-2 days']);
        $this->addStats($test, 5000, 500, 5000, 505);

        $html = $this->results($test);
        $this->assertSame('Ended with no winner', $this->headline($html));
    }

    /**
     * R19-N2: one variant clearly worse and the other level was "Any version is a reasonable choice" on the results
     * page, "no significant difference" in the emails and the list, and "No clear difference" in the widget
     */
    public function testAVariantThatDidClearlyWorseIsNeverAReasonableChoice(): void
    {
        $name = '000 Worse ' . StringHelper::randomString(4);
        $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days']);
        TestVariants::add($test->id, $test->getVariants()[0]->entryId, share: 25, key: 'variant2');
        $this->addStats($test, 20000, 2400, 20000, 2000);
        $this->insertStats($test, (new DateTime())->format('Y-m-d'), 'variant2', null, 20000, 2390);
        $test = $this->lastTest();

        $html = preg_replace('/\s+/', ' ', $this->results($test));
        $this->assertSame('No variant beat the original', $this->headline($html));
        $this->assertStringContainsString('Variant A converted worse than the original on any goal.', $html);
        $this->assertStringContainsString('no measurable difference between the others', $html);
        $this->assertStringNotContainsString('reasonable choice', $html);

        $this->assertStringContainsString('No winner; Variant A clearly worse', $this->page('tests/index', ['status' => 'all']));
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $this->assertMatchesRegularExpression(
            '/' . $name . '[\s\S]{0,1500}No winner; Variant A clearly worse/',
            (string) (new TestsWidget())->getBodyHtml()
        );
        preg_match('/^- ' . $name . ' .*/m', (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary(), $line);
        $this->assertStringContainsString('no variant beat the original, and Variant A converted worse than it.', $line[0] ?? '');

        Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime())], ['id' => $test->id]);
        $html = preg_replace('/\s+/', ' ', $this->results($this->lastTest()));
        $this->assertStringContainsString('No variant beat the original on any goal, and Variant A converted worse than it.', $html);
        $this->assertStringNotContainsString('reasonable choice', $html);
    }

    /**
     * R19-N4: ended by hand with another winner than the numbers give: "The variant won. 99.9% confidence" for one
     * that did 20% worse
     */
    public function testAnEndedTestSaysWhenItsRecordedWinnerIsntTheNumbers(): void
    {
        $ended = ['status' => Test::STATUS_COMPLETED, 'startedAt' => '-30 days', 'endedAt' => '-2 days'];
        $test = $this->createTest($ended + ['winnerVariant' => Test::VARIANT_VARIANT]);
        $this->addStats($test, 16000, 2000, 16000, 1600);
        $html = preg_replace('/\s+/', ' ', $this->results($test));
        $this->assertSame('The variant was chosen as the winner', $this->headline($html));
        $this->assertStringContainsString('By the numbers, the original won on any goal, at 99.9% confidence from 32,000 visitors; the variant was chosen when the test ended.', $html);
        $this->assertStringContainsString('The variant converted 20% worse than the original (99.9% confidence).', $html);

        // The recorded winner is level with the original, another variant is clearly better: the confidence is the winner's
        $test = $this->createTest($ended + ['winnerVariant' => Test::VARIANT_VARIANT]);
        TestVariants::add($test->id, $test->getVariants()[0]->entryId, share: 25, key: 'variant2');
        $this->addStats($test, 20000, 2000, 20000, 2010);
        $this->insertStats($test, $test->startedAt->format('Y-m-d'), 'variant2', null, 20000, 2400);
        $test = $this->lastTest();
        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $this->assertSame(['variant2', 'variant'], [$stats['winner'], $stats['reportedVariant']]);
        $this->assertLessThan(50, $stats['confidencePercent']);
        $this->assertSame(99.9, $stats['headlineConfidencePercent']);
        $html = preg_replace('/\s+/', ' ', $this->results($test));
        $this->assertStringContainsString('By the numbers, Variant B won', $html);
        $this->assertStringContainsString('Confidence (Variant A)', $html);
    }

    /**
     * R19-N6, N7, N10: amounts in the millions, an original without visitors, and rates below 0.01%
     */
    public function testResultsAtTheExtremes(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PURCHASE], 'primaryGoalType' => Goal::TYPE_PURCHASE]);
        $this->addStats($test, 100, 60, 100, 60, Goal::TYPE_PURCHASE);
        foreach ([Test::VARIANT_CONTROL, Test::VARIANT_VARIANT] as $version) {
            $this->addOrders($test, $version, 60);
        }
        Db::update('{{%abtestcraft_orders}}', ['currency' => 'VND', 'amountNet' => 2500000], ['testId' => $test->id]);
        preg_match('/<div class="abtc-axis-scale">([\s\S]*?)<\/div>/', $this->results($test), $axis);
        $this->assertLessThanOrEqual(6, substr_count($axis[1] ?? '', '<span'), 'At most five steps');
        $this->assertStringContainsString('500,000', $axis[1]);

        $test = $this->createTest();
        $this->addStats($test, 0, 0, 40, 4);
        $this->assertStringContainsString('The original has no visitors yet, so there\'s nothing to compare.', $this->results($test));

        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, 30000, 0, 30000, 1);
        $this->assertStringContainsString('so far: 0.0033% against the original\'s 0%.', preg_replace('/\s+/', ' ', $this->results($test)));
    }

    /**
     * R19-JH-1: a goal added to a running test and a changed traffic split: one version had most of the visitors from
     * before the goal, who count as not converted, so the other "won" at 99.9%
     */
    public function testAGoalAddedLaterWithAnotherSplitCantBeTrusted(): void
    {
        $name = '000 Uneven ' . StringHelper::randomString(4);
        $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days', 'goals' => [Goal::TYPE_PHONE, Goal::TYPE_FORM], 'primaryGoalType' => Goal::TYPE_FORM]);
        // Five days at 80/20 before the form goal, then 50/50: both versions convert 12% of the visitors since
        foreach ([[-19, 32000, 8000, 0, 0], [-5, 24000, 24000, 2880, 2880]] as [$day, $original, $variant, $a, $b]) {
            $date = (new DateTime("{$day} days"))->format('Y-m-d');
            foreach ([[Test::VARIANT_CONTROL, $original, $a], [Test::VARIANT_VARIANT, $variant, $b]] as [$version, $visitors, $converted]) {
                $this->insertStats($test, $date, $version, null, $visitors, $converted);
                $this->insertStats($test, $date, $version, Goal::TYPE_FORM, 0, $converted);
            }
        }
        $test = $this->lastTest();
        $stats = fn() => ABTestCraft::getInstance()->stats->getTestStats($this->lastTest());
        $this->assertSame([true, true, null], [$stats()['verdictReady'], $stats()['isSignificant'], $stats()['unevenGoalSince'] ?? null], 'A goal there from the start');

        $goalsChanged = function(string $from, string $to, string $when) use ($test): void {
            $item = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [['label' => 'Goals', 'from' => $from, 'to' => $to]]]);
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime($when))], ['id' => $item->id]);
        };
        // Another goal than the one judged: no matter
        $goalsChanged('Form Submissions', 'Phone Clicks, Form Submissions', '-12 days');
        $this->assertNull($stats()['unevenGoalSince']);
        $goalsChanged('Phone Clicks', 'Phone Clicks, Form Submissions', '-10 days');
        // Uneven by chance alone, as looking often enough always finds: the split never changed (R20-R4)
        $before = function(int $original, int $variant) use ($test): void {
            foreach ([Test::VARIANT_CONTROL => $original, Test::VARIANT_VARIANT => $variant] as $version => $visitors) {
                Db::update('{{%abtestcraft_daily_stats}}', ['visitors' => $visitors], ['and', ['testId' => $test->id, 'variant' => $version, 'goalType' => null], ['<', 'date', (new DateTime('-10 days'))->format('Y-m-d')]]);
            }
        };
        $before(20000, 19000);
        $this->assertNull($stats()['unevenGoalSince']);
        // Far more than chance: the split was changed, whatever the history says (R21-R-B)
        $before(32000, 8000);
        $this->assertNotNull($stats()['unevenGoalSince']);
        $split = [['label' => 'Traffic split', 'from' => '20%', 'to' => '50%']];
        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => $split]);
        $this->assertNotNull($stats()['unevenGoalSince']);
        $this->assertFalse($stats()['verdictReady'], 'No winner, so nothing ends the test or emails about one');

        $html = preg_replace('/\s+/', ' ', $this->results($test));
        $this->assertSame("This result can't be trusted", $this->headline($html));
        $this->assertStringContainsString('s judged on (form submissions) was added or changed on ' . (new DateTime('-10 days'))->format('M j'), $html);
        $this->assertStringContainsString("Can't be trusted: see its results", html_entity_decode($this->page('tests/index', ['status' => 'all']), ENT_QUOTES));
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $this->assertMatchesRegularExpression("/{$name}[\s\S]{0,1500}Can't be trusted/", html_entity_decode((string) (new TestsWidget())->getBodyHtml(), ENT_QUOTES));
        preg_match('/^- ' . $name . ' .*/m', (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary(), $line);
        $this->assertStringContainsString("can't be trusted", $line[0] ?? '');
        $this->assertStringContainsString('A goal you add now counts only from now on', $this->page('tests/edit', [], ['testId' => $test->id]));

        // The split stayed the same: every version has as many of those visitors, so the comparison is fair
        Db::update('{{%abtestcraft_daily_stats}}', ['visitors' => 20000], ['and', ['testId' => $test->id, 'goalType' => null], ['<', 'date', (new DateTime('-10 days'))->format('Y-m-d')]]);
        $this->assertNull($stats()['unevenGoalSince']);
        $this->assertTrue($stats()['verdictReady']);
    }

    /**
     * R24-M-1, M-2: with every variant switched off by the guardrail, 46% worse was "no significant difference, so any
     * version is a reasonable choice" on the results page, in the list and in the emails
     */
    public function testAVariantTheGuardrailSwitchedOffIsNeverAReasonableChoice(): void
    {
        $name = '000 Off ' . StringHelper::randomString(4);
        $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days']);
        TestVariants::add($test->id, $test->getVariants()[0]->entryId, share: 25, key: 'variant2');
        $this->addStats($test, 40000, 4800, 4000, 260);
        $this->insertStats($test, (new DateTime())->format('Y-m-d'), 'variant2', null, 4000, 250);
        $off = fn(array $where) => Db::update('{{%abtestcraft_variants}}', ['disabledAt' => Db::prepareDateForDb(new DateTime('-1 day')), 'disabledReason' => 'Much worse.'], ['testId' => $test->id] + $where);
        $results = fn(): string => html_entity_decode((string) preg_replace('/\s+/', ' ', $this->results($this->lastTest())), ENT_QUOTES);
        $stats = fn(): array => ABTestCraft::getInstance()->stats->getTestStats($this->lastTest());

        $off([]);
        $this->assertSame([true, false, ['variant', 'variant2'], ['variant', 'variant2']], [$stats()['verdictReady'], $stats()['isSignificant'], $stats()['clearlyWorse'], $stats()['switchedOff']]);
        $this->assertStringContainsString('Variant A and Variant B converted worse than the original on any goal.', $results());
        $this->assertStringContainsString('No winner; Variant A and Variant B clearly worse', $this->page('tests/index', ['status' => 'all']));

        Db::update('{{%abtestcraft_tests}}', [
            'status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_CONTROL,
            'endedAt' => Db::prepareDateForDb(new DateTime()), 'guardrailTriggeredAt' => Db::prepareDateForDb(new DateTime()),
            'guardrail' => ['enabled' => true, 'action' => Test::GUARDRAIL_END],
        ], ['id' => $test->id]);
        $html = $results();
        $this->assertSame('Ended by the safety guardrail, and the original is kept', $this->headline($html));
        $this->assertStringContainsString('Variant A and Variant B converted worse than it.', $html);
        $this->assertStringNotContainsString('reasonable choice', $html);
        $this->assertStringNotContainsString('may be chance', $html);

        // One left, as good as the original: that one is, the other isn't
        Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_RUNNING, 'winnerVariant' => null, 'endedAt' => null, 'guardrailTriggeredAt' => null], ['id' => $test->id]);
        Db::update('{{%abtestcraft_variants}}', ['disabledAt' => null], ['testId' => $test->id, 'key' => 'variant2']);
        Db::update('{{%abtestcraft_daily_stats}}', ['visitors' => 40000, 'convertedVisitors' => 4790], ['testId' => $test->id, 'variant' => 'variant2', 'goalType' => null]);
        $html = $results();
        $this->assertStringContainsString('Variant A converted worse than the original on any goal.', $html);
        $this->assertStringContainsString('no measurable difference between the others', $html);

        // Switched off for another goal than the one the test is judged on, where it's no worse
        Db::update('{{%abtestcraft_daily_stats}}', ['convertedVisitors' => 24], ['testId' => $test->id, 'variant' => 'variant', 'goalType' => null]);
        $html = $results();
        $this->assertSame([], $stats()['clearlyWorse']);
        $this->assertStringContainsString('The safety guardrail switched off Variant A for converting much worse', $html);
        preg_match('/^- ' . $name . ' .*/m', (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary(), $line);
        $this->assertStringContainsString('no significant difference between the versions still in the test. The safety guardrail switched off Variant A', $line[0] ?? '');

        // (Nothing is, as long as the result is in doubt: Variant B has no form submissions)
        $end = fn(array $how) => Db::update('{{%abtestcraft_tests}}', $how, ['id' => $test->id]);
        $running = ['status' => Test::STATUS_RUNNING, 'endedAt' => null];
        $ended = ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime())];
        foreach ([false, true] as $isFine) {
            if ($isFine) {
                $this->insertStats($test, (new DateTime())->format('Y-m-d'), 'variant2', Goal::TYPE_FORM, 0, 4790);
            }
            $this->assertSame($isFine, $stats()['doubt'] === null);
            $this->assertSame($isFine, str_contains($results(), 'Any of the others is a reasonable choice'));
            $end($ended);
            $html = $results();
            $this->assertStringContainsString('There was no significant difference on any goal between the others', $html);
            $this->assertSame($isFine, str_contains($html, 'between the others, so any of those is a reasonable choice.'));
            $end($running);
        }
    }

    /** R24-M-2: ended by the guardrail on its third day, "this difference may be chance" stood above "very unlikely to be" */
    public function testATestTheGuardrailEndedEarlySaysSo(): void
    {
        $test = $this->createTest([
            'status' => Test::STATUS_COMPLETED, 'startedAt' => '-4 days', 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_CONTROL,
        ]);
        $this->addStats($test, 800, 160, 800, 40);
        Db::update('{{%abtestcraft_tests}}', [
            'guardrailTriggeredAt' => Db::prepareDateForDb(new DateTime('-1 day')),
            'guardrail' => ['enabled' => true, 'action' => Test::GUARDRAIL_END],
        ], ['id' => $test->id]);
        $html = $this->results($this->lastTest());
        $this->assertSame('Ended by the safety guardrail, and the original is kept', $this->headline($html));
        // (the guardrail can watch another goal than the one shown: R25-R)
        $this->assertStringContainsString('as the drop it found on the goal it watches is very unlikely to be chance', $html);
        $this->assertStringNotContainsString('may be chance', $html);
        // R25-R: the Tests list said "Original chosen as the winner"
        $list = $this->page('tests/index', ['status' => 'completed']);
        $this->assertStringContainsString('Ended by its safety guardrail', $list);
    }

    /**
     * R23-JW-2: said only at the planned sample, weeks after the change: all of those visitors were for nothing
     */
    public function testAResultThatCantBeTrustedIsSaidBeforeThePlannedSample(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'goals' => [Goal::TYPE_FORM], 'primaryGoalType' => Goal::TYPE_FORM]);
        foreach ([[-19, 800, 200, 0], [-5, 500, 500, 50]] as [$day, $original, $variant, $converted]) {
            $date = (new DateTime("{$day} days"))->format('Y-m-d');
            foreach ([Test::VARIANT_CONTROL => $original, Test::VARIANT_VARIANT => $variant] as $version => $visitors) {
                $this->insertStats($test, $date, $version, null, $visitors, $converted);
                $this->insertStats($test, $date, $version, Goal::TYPE_FORM, 0, $converted);
            }
        }
        $html = fn() => html_entity_decode($this->results($this->lastTest()), ENT_QUOTES);
        $this->assertSame('Too early to call', $this->headline($html()));
        $item = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [
            ['label' => 'Goals', 'from' => 'Phone Clicks', 'to' => 'Form Submissions'],
            ['label' => 'Traffic split', 'from' => '20%', 'to' => '50%'],
        ]]);
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-10 days'))], ['id' => $item->id]);
        $this->assertSame("This result can't be trusted", $this->headline($html()));
        $this->assertFalse(ABTestCraft::getInstance()->stats->getTestStats($this->lastTest())['sampleReached']);
    }

    /**
     * R22-F-3: the same when the goal was there but its settings, or where it counts, were changed
     */
    public function testAGoalChangedLaterWithAnotherSplitCantBeTrusted(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'goals' => [Goal::TYPE_PHONE, Goal::TYPE_FORM], 'primaryGoalType' => Goal::TYPE_FORM]);
        foreach ([[-19, 32000, 8000, 0], [-5, 24000, 24000, 2880]] as [$day, $original, $variant, $converted]) {
            $date = (new DateTime("{$day} days"))->format('Y-m-d');
            foreach ([Test::VARIANT_CONTROL => $original, Test::VARIANT_VARIANT => $variant] as $version => $visitors) {
                $this->insertStats($test, $date, $version, null, $visitors, $converted);
                $this->insertStats($test, $date, $version, Goal::TYPE_FORM, 0, $converted);
            }
        }
        $uneven = fn() => ABTestCraft::getInstance()->stats->getTestStats($this->lastTest())['unevenGoalSince'];
        // As saving the form records it
        $activity = ABTestCraft::getInstance()->activity;
        $changed = function(callable $change) use ($activity): Activity {
            $test = $this->lastTest();
            $before = $activity->describeSettings($test);
            $change($test);
            $item = $activity->recordSettingsChanges($test, $before);
            $this->assertNotNull($item);
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-10 days'))], ['id' => $item->id]);

            return $item;
        };
        $setting = fn(string $type, array $config) => fn(Test $test) => $test->setPostedGoals(array_map(
            fn(Goal $goal) => new Goal(['goalType' => $goal->goalType, 'isEnabled' => true, 'config' => $goal->goalType === $type ? $config : $goal->config]),
            $test->getGoals()
        ));
        $changed($setting(Goal::TYPE_PHONE, ['somethingElse' => '1']));
        $this->assertNull($uneven(), 'Another goal than the one judged');
        $item = $changed($setting(Goal::TYPE_FORM, ['mode' => 'advanced', 'successMethod' => 'any']));
        $this->assertNotNull($uneven());
        Db::delete('{{%abtestcraft_activity}}', ['id' => $item->id]);
        $this->assertNull($uneven());
        $changed(fn(Test $test) => $test->goalScope = $test->goalScope === Test::GOAL_SCOPE_ANY ? Test::GOAL_SCOPE_TESTED : Test::GOAL_SCOPE_ANY);
        $this->assertNotNull($uneven());
    }

    /**
     * R22-F-2: judged on any goal, a goal switched off while the test ran still decided the winner
     */
    public function testAGoalSwitchedOffStillInAnyGoalIsSaid(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'goals' => [Goal::TYPE_FORM]]);
        $this->addStats($test, 10000, 1000, 10000, 1300, Goal::TYPE_PHONE);
        $this->addGoalStats($test, Goal::TYPE_FORM, 300, 300);
        $doubt = fn() => ABTestCraft::getInstance()->stats->getTestStats($this->lastTest())['doubt'] ?? null;
        $this->assertSame('goalOff', $doubt()['reason'] ?? null);
        $this->assertStringContainsString('Phone Clicks is switched off', html_entity_decode($this->results($this->lastTest()), ENT_QUOTES));

        // Judged on one goal, it isn't in the result
        Db::update('{{%abtestcraft_tests}}', ['primaryGoalType' => Goal::TYPE_FORM], ['id' => $test->id]);
        $this->assertNotSame('goalOff', $doubt()['reason'] ?? null);
        Db::update('{{%abtestcraft_tests}}', ['primaryGoalType' => null], ['id' => $test->id]);
        // Switched off after the test ended: its result was right
        Db::update('{{%abtestcraft_tests}}', ['status' => Test::STATUS_COMPLETED, 'endedAt' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $test->id]);
        ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [['label' => 'Goals', 'from' => 'Phone Clicks, Form Submissions', 'to' => 'Form Submissions']]]);
        $this->assertNull($doubt());
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-5 days'))], ['testId' => $test->id]);
        ABTestCraft::getInstance()->stats->invalidateStatsCache((int) $test->id);
        $this->assertSame('goalOff', $doubt()['reason'] ?? null);
    }

    /**
     * R23-JY-3: the weekly email said so, and the results page, the list and the widget only at the planned sample
     */
    public function testAGoalSwitchedOffIsSaidBeforeThePlannedSample(): void
    {
        $name = '000 Goal off ' . StringHelper::randomString(4);
        $test = $this->createTest(['name' => $name, 'startedAt' => '-20 days', 'goals' => [Goal::TYPE_FORM]]);
        $this->addStats($test, 1000, 100, 1000, 110, Goal::TYPE_PHONE);
        $this->addGoalStats($test, Goal::TYPE_FORM, 30, 30);
        $html = html_entity_decode($this->results($this->lastTest()), ENT_QUOTES);
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString('Check its goals.</strong> Phone Clicks is switched off', $html);
        $said = "/{$name}[\s\S]{0,3000}Too early to call\. Check its goals: see its results/";
        $this->assertMatchesRegularExpression($said, $this->page('tests/index', ['status' => 'all']));
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $this->assertMatchesRegularExpression($said, (string) (new TestsWidget())->getBodyHtml());
    }

    /**
     * R22-F-5: given another page or variant, the test added up visitors who saw two different things
     */
    public function testAnotherPageOrVariantMidTestIsSaid(): void
    {
        // (At noon, all of it: just before midnight, a minute later is the next day)
        $test = $this->createTest(['startedAt' => '-20 days noon']);
        $this->addStats($test, 30000, 3000, 30000, 3900);
        $doubt = fn() => ABTestCraft::getInstance()->stats->getTestStats($this->lastTest())['doubt'] ?? null;
        $this->assertNull($doubt());
        $item = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [['label' => 'Variant', 'from' => 'One page', 'to' => 'Another']]]);
        $at = fn(string $when) => Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime($when))], ['id' => $item->id]);
        $at('-8 days noon');
        $this->assertSame('pageChanged', $doubt()['reason'] ?? null);
        // On its first day: nearly everyone saw the new one
        $at('-20 days noon +1 minute');
        $this->assertNull($doubt());

        // R23-R-F2: the wrong variant, put right the same day: everyone saw what it has now
        $change = fn(int $from, int $to) => ['changes' => [['label' => 'Variant', 'from' => "Page {$from}", 'to' => "Page {$to}",
            'fromEntries' => [['id' => $from, 'name' => "Page {$from}"]], 'toEntries' => [['id' => $to, 'name' => "Page {$to}"]]]]];
        Db::update('{{%abtestcraft_activity}}', ['data' => $change(1, 2)], ['id' => $item->id]);
        $at('-8 days noon');
        $this->assertSame('pageChanged', $doubt()['reason'] ?? null);
        $back = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, $change(2, 1));
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-8 days noon +1 second'))], ['id' => $back->id]);
        $this->assertNull($doubt());
        // Put right days later: those days' visitors saw another
        $at('-15 days noon');
        $this->assertSame('pageChanged', $doubt()['reason'] ?? null);

        // R25-R-1: hours of one day, with many of the visitors in them (5% of the 60,000 is 3,000)
        $noon = (new DateTime('-8 days'))->setTime(12, 0);
        $during = fn(DateTime $when, DateTime $until) => [
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb($when)], ['id' => $item->id]),
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb($until)], ['id' => $back->id]),
        ];
        $join = fn(int $count, DateTime $when) => Db::batchInsert(
            '{{%abtestcraft_visitors}}',
            ['testId', 'visitorId', 'variant', 'converted', 'dateCreated', 'dateUpdated'],
            array_map(fn(int $i) => [$test->id, StringHelper::UUID(), $i % 2 ? 'control' : 'variant', false, Db::prepareDateForDb($when), Db::prepareDateForDb($when)], range(1, $count))
        );
        $during((clone $noon)->modify('-1 hour'), (clone $noon)->modify('+1 hour'));
        $join(2900, $noon);
        $join(200, (clone $noon)->modify('+2 hours'));
        ABTestCraft::getInstance()->stats->invalidateStatsCache((int) $test->id);
        $this->assertNull($doubt());
        $join(100, $noon);
        ABTestCraft::getInstance()->stats->invalidateStatsCache((int) $test->id);
        $this->assertSame('pageChanged', $doubt()['reason'] ?? null);
    }

    /**
     * R22-F-11, F-7: what happens to the winner visitors see, before it's lost
     */
    public function testTheFormOfATestWhoseWinnerIsShown(): void
    {
        $says = 'Its winner is being shown to visitors: they go back to the original page';
        $new = 'Create a new draft of the original page when saving</option>';
        $attributes = ['status' => Test::STATUS_COMPLETED, 'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_VARIANT];
        $served = $this->createTest($attributes + ['serveWinner' => true]);
        $shown = $this->page('tests/edit', [], ['testId' => $served->id]);
        // R22-JS-4: what a template does differently for the variant isn't published with it
        $note = 'asks which version is shown';
        $this->assertStringNotContainsString($note, $this->results($served));
        ABTestCraft::getInstance()->state->set('templateUse.' . $served->id, '1');
        $this->assertStringContainsString($note, $this->results($served));
        $this->assertStringContainsString($says, $shown);
        $this->assertStringNotContainsString($new, $shown);
        $this->assertStringNotContainsString($says, $this->page('tests/edit', [], ['testId' => $this->createTest($attributes)->id]));
        $this->assertStringContainsString($new, $this->page('tests/edit', [], ['testId' => $this->createTest(['status' => Test::STATUS_DRAFT])->id]));
    }

    /**
     * R20-R1: the same with the variant having most of the earlier visitors: the guardrail stopped a variant that
     * converts as well as the original
     */
    public function testTheGuardrailDoesntStopAVariantForVisitorsFromBeforeTheGoal(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days', 'goals' => [Goal::TYPE_PHONE, Goal::TYPE_FORM], 'primaryGoalType' => Goal::TYPE_FORM, 'guardrail' => ['enabled' => true]]);
        foreach ([[-19, 8000, 32000, 0], [-5, 24000, 24000, 2880]] as [$day, $original, $variant, $converted]) {
            $date = (new DateTime("{$day} days"))->format('Y-m-d');
            foreach ([Test::VARIANT_CONTROL => $original, Test::VARIANT_VARIANT => $variant] as $version => $visitors) {
                $this->insertStats($test, $date, $version, null, $visitors, $converted);
                $this->insertStats($test, $date, $version, Goal::TYPE_FORM, 0, $converted);
            }
        }
        $triggers = fn(): bool => ABTestCraft::getInstance()->stats->getTestStats($this->lastTest())['guardrail']['shouldTrigger'];
        $changed = function(string $label, string $from, string $to) use ($test): void {
            $item = ABTestCraft::getInstance()->activity->record($test, Activity::TYPE_SETTINGS, ['changes' => [['label' => $label, 'from' => $from, 'to' => $to]]]);
            Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-10 days'))], ['id' => $item->id]);
        };
        $this->assertTrue($triggers(), 'A real drop of 46%');
        $changed('Goals', 'Phone Clicks', 'Phone Clicks, Form Submissions');
        $this->assertFalse($triggers(), 'Far too uneven for chance, though the history has no change of the split (R21-R-B)');
        $changed('Traffic split', '80%', '50%');
        $this->assertFalse($triggers());
    }

    /**
     * R19-JG-1: a deleted site's tests stay until Craft removes the site, and their results with a link shared were a 500
     */
    public function testResultsOfADeletedSitesTestWithALink(): void
    {
        $test = $this->createTest();
        $links = ABTestCraft::getInstance()->shareLinks;
        $link = $links->create($test, ShareLink::TYPE_REPORT, 7);
        $this->assertNotNull($links->getUrl($link, $test));
        // An ID no site has, as a deleted site's is
        $test->siteId = 999999;
        $this->assertNull($links->getUrl($link, $test));
    }

    /**
     * R19-JG-2, JG-3: the winner's page, or a running test's, deleted or in the trash: the list said "shown" and nothing,
     * and a new test on the page was refused with no word of why the winner isn't there
     */
    public function testPagesInTheTrashAreSaidSo(): void
    {
        $gone = $this->missingElementId();
        $name = '000 Gone ' . StringHelper::randomString(4);
        $running = $this->createTest(['name' => $name, 'variantEntryId' => $gone]);
        $ended = $this->createTest(['name' => $name . ' ended', 'variantEntryId' => $gone, 'status' => Test::STATUS_COMPLETED,
            'endedAt' => '-1 day', 'winnerVariant' => Test::VARIANT_VARIANT, 'serveWinner' => true]);
        $notShown = $this->createTest(['variantEntryId' => $gone, 'status' => Test::STATUS_COMPLETED, 'endedAt' => '-1 day']);
        $fine = $this->createTest();
        $this->assertSame(
            [$running->id => ['variant'], $ended->id => ['variant']],
            ABTestCraft::getInstance()->tests->getMissingPages([$running, $ended, $notShown, $fine])
        );

        $html = html_entity_decode(preg_replace('/\s+/', ' ', $this->page('tests/index', ['status' => 'all'])), ENT_QUOTES);
        $this->assertStringContainsString("The variant's page is deleted or in the trash, so nobody is being assigned.", $html);
        $this->assertStringContainsString("The variant's page is deleted or in the trash, so the winner isn't shown.", $html);

        $html = html_entity_decode(preg_replace('/\s+/', ' ', $this->results($ended)), ENT_QUOTES);
        $this->assertStringContainsString("The variant's page was deleted or is in the trash, so everyone sees the original page.", $html);
        $this->assertStringContainsString('Stop showing the variant', $html);

        // R22-JT-9: an ended test's original page: the test and its results go with it, and nothing said so
        $like = Entry::find()->uri(':notempty:')->status(null)->one();
        $page = new Entry(['sectionId' => $like->sectionId, 'typeId' => $like->typeId, 'title' => 'R22 campaign']);
        $this->assertTrue(Craft::$app->getElements()->saveElement($page, false));
        try {
            $over = $this->createTest(['controlEntryId' => $page->id, 'status' => Test::STATUS_COMPLETED, 'endedAt' => '-1 day']);
            $goes = 'deleted with it when Craft empties its trash';
            $this->assertSame([], ABTestCraft::getInstance()->tests->getMissingPages([$over]));
            $this->assertStringNotContainsString('abtc-page-gone', $this->results($over));
            Craft::$app->getElements()->deleteElement($page);
            $over = $this->lastTest();
            $this->assertSame([$over->id => ['control']], ABTestCraft::getInstance()->tests->getMissingPages([$over]));
            $this->assertStringContainsString($goes, preg_replace('/\s+/', ' ', $this->page('tests/index', ['status' => 'completed'])));
            $this->assertStringContainsString('abtc-page-gone', $this->results($over));
        } finally {
            Craft::$app->getElements()->deleteElement($page, true);
        }
    }

    public function testResultsWhenTheVariantEntryIsGone(): void
    {
        $test = $this->createTest(['startedAt' => '-5 days', 'variantEntryId' => $this->missingElementId()]);
        $this->addStats($test, 100, 10, 100, 11);

        $html = $this->results($test);
        $this->assertStringContainsString("This test's variant entry is missing", $html);
    }

    // ========================================
    // Tests list, edit form, settings
    // ========================================

    public function testTestsListTabs(): void
    {
        $this->createTest(['name' => 'Smoke running test', 'startedAt' => '-20 days']);
        $this->addStats($this->lastTest(), 5000, 500, 5000, 700);
        $this->createTest(['name' => 'Smoke completed test', 'status' => Test::STATUS_COMPLETED, 'startedAt' => '-30 days', 'endedAt' => '-1 day']);
        $this->createTest(['name' => 'Smoke draft test', 'status' => Test::STATUS_DRAFT, 'startedAt' => null]);

        $this->assertStringContainsString('Smoke running test', $this->page('tests/index'));
        $this->assertStringContainsString('Smoke draft test', $this->page('tests/index', ['status' => 'active']));
        $this->assertStringContainsString('Smoke completed test', $this->page('tests/index', ['status' => 'completed']));
        $this->assertStringContainsString('Smoke completed test', $this->page('tests/index', ['status' => 'all']));
        $this->page('tests/index', ['status' => 'trashed']);
    }

    /**
     * R16-D3: on production (admin changes off) Craft shows plugin settings read-only, disabling every button: Get
     * help and the Help dialogs couldn't be opened, and Copy diagnostics, on the environment where they're needed
     */
    public function testTheReadOnlySettingsPageKeepsGetHelpWorking(): void
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $allow = $config->allowAdminChanges;
        $config->allowAdminChanges = false;
        // (Cloudflare can only be connected for a host of the site's own)
        $site = Craft::$app->getSites()->getPrimarySite();
        $base = $site->getBaseUrl(false);
        $site->setBaseUrl('https://www.example.com/');
        if (!method_exists(\craft\base\Plugin::class, 'getReadOnlySettingsResponse')) {
            // Craft before read-only settings pages refuses the page itself
            $this->expectException(\yii\web\ForbiddenHttpException::class);
        }
        try {
            $html = $this->page('plugins/edit-plugin-settings', [], ['handle' => 'abtestcraft']);
        } finally {
            $config->allowAdminChanges = $allow;
            $site->setBaseUrl($base);
        }
        $this->assertMatchesRegularExpression('/<input[^>]*name="settings\[cookieDuration\]"[^>]*disabled/', $html, 'Settings stay read-only');
        $this->assertMatchesRegularExpression('/<button[^>]*data-abtc-usable[^>]*>\s*Get help/', $html);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*data-abtc-usable[^>]*\sdisabled/', $html, 'Get help and Help can be used');
        $this->assertMatchesRegularExpression('/<button[^>]*abtc-help-copy[^>]*disabled/', $html, 'Copy waits for the diagnostics');
        $this->assertStringContainsString("$('#settings-mde-help-btn')", $html, 'The Help dialogs\' script is kept');

        // Craft fades a setting's box and stops its text being selected: what can be used can't be in one
        $page = new \DOMDocument();
        @$page->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        $xpath = new \DOMXPath($page);
        $faded = [];
        foreach ($xpath->query('//*[contains(concat(" ", @class, " "), " disabled ")]//*[@data-abtc-usable]') as $one) {
            $faded[] = trim($one->textContent) ?: $one->getAttribute('aria-label');
        }
        $this->assertSame([], $faded);
        $this->assertGreaterThan(5, $xpath->query('//*[@data-abtc-cloudflare]//*[@data-abtc-usable]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-abtc-cloudflare]//*[@name]')->length, 'Saved with the settings');
    }

    /**
     * R16-D4: a deployed value that isn't valid said "until you save the settings", which can't be done on an
     * environment without admin changes
     */
    public function testAnInvalidDeployedValueSaysWhereToSaveIt(): void
    {
        $settings = new \livehand\abtestcraft\models\Settings();
        $settings->conversionRateLimit = 101;
        $settings->useDefaultsForInvalidValues();
        $config = Craft::$app->getConfig()->getGeneral();
        $allow = $config->allowAdminChanges;
        try {
            $config->allowAdminChanges = false;
            $this->assertStringContainsString('where admin changes are allowed and deployed', (string) $settings->settingWarning('conversionRateLimit'));
            $config->allowAdminChanges = true;
            $this->assertStringContainsString('until you save the settings', (string) $settings->settingWarning('conversionRateLimit'));
        } finally {
            $config->allowAdminChanges = $allow;
        }
    }

    public function testNewTestForm(): void
    {
        $html = $this->page('tests/new');
        $this->assertStringContainsString('name="name"', $html);
        $this->assertStringContainsString('How long will this take?', $html);
        $this->assertStringContainsString('data-z-alpha=', $html);
        // In camel case whatever the site's `handleCasing`: others aren't accepted (R20-JM-2)
        $this->assertStringContainsString("new Craft.HandleGenerator('#name', '#handle')", $html);
        $this->assertStringContainsString("Craft.handleCasing = 'camel'", $html);
        $this->assertStringNotContainsString('<div class="abtc-split-started"', $html, 'No mid-test warning on a new test');
        // R16-J1-F3: the forms list described how forms counted before 1.7.0 (unticked: only on the tested page)
        $this->assertStringContainsString('Either way, they count where <strong>Count goals on</strong> says', $html);
        $this->assertStringNotContainsString('only when it\'s submitted on the tested page', $html);

        // The Commerce goals, and what Purchases is judged on, only with Commerce
        $hasCommerce = ABTestCraft::getInstance()->commerce->isCommerceInstalled();
        // The input itself (the form's script names it too)
        $this->assertSame($hasCommerce, (bool) preg_match('/<input[^>]*name="goals\\[purchase\\]\\[config\\]\\[judgeOn\\]"/', $html));
        $this->assertSame($hasCommerce, str_contains($html, 'id="goals-addToCart-enabled"'));
        $this->assertSame($hasCommerce, str_contains($html, '<option value="purchase"'), 'Purchases can be the primary goal');
        $this->assertSame($hasCommerce, str_contains($html, 'id="abtc-est-revenue-note"'), 'The revenue estimate');
        $this->assertStringNotContainsString('class="abtc-commerce-missing"', $html);

        // The guardrail's email goes to everyone on the Emails page (1.9.0), not only the old setting's addresses
        $this->assertMatchesRegularExpression('#When it triggers, an email goes to everyone who gets ABTestCraft emails \(see the <a href="[^"]*abtestcraft/emails"#', $html);
        $this->assertStringNotContainsString('Notification Emails in the settings', $html);
    }

    /**
     * Without an enabled goal, the Start link says it can't be used, to screen readers and the keyboard too
     */
    public function testTheStartLinkWithoutGoals(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        Db::update('{{%abtestcraft_goals}}', ['isEnabled' => false], ['testId' => $test->id]);

        $html = $this->page('tests/edit', [], ['testId' => $test->id]);
        $this->assertMatchesRegularExpression('/<a [^>]*role="button"[^>]*class="[^"]*start-test-btn[^>]*aria-disabled="true"[^>]*aria-describedby="abtc-start-needs-goal"/', $html);
        $this->assertStringContainsString('id="abtc-start-needs-goal"', $html, 'The reason it points to is on the page');
        // Before it starts, a preview link can be made for a client
        $this->assertStringContainsString('" class="btn">Share a preview</a>', $html);
        $this->assertMatchesRegularExpression('/results\?(?:[^"]*&amp;|[^"]*&)?panel=share|results&amp;panel=share/', $html, 'Craft drops a #hash (R18-A8)');
        // Space presses it, as it would a button, and a disabled one does nothing
        $this->assertMatchesRegularExpression("/\\.start-test-btn[^;]*\\.on\\('keydown'[\\s\\S]{0,200}e\\.key === ' '/", $html);
        $this->assertMatchesRegularExpression("/\\\$startBtn\\.on\\('click'[\\s\\S]{0,150}aria-disabled'\\) === 'true'\\) \\{\\s*return;/", $html);

        Db::update('{{%abtestcraft_goals}}', ['isEnabled' => true], ['testId' => $test->id]);
        $html = $this->page('tests/edit', [], ['testId' => $test->id]);
        $this->assertDoesNotMatchRegularExpression('/<a [^>]*start-test-btn[^>]*aria-disabled/', $html);
    }

    /**
     * Licensing is left to Craft's own notices: whatever the license status,
     * tests can be created (Pixel & Tonic asked plugins not to restrict features)
     */
    public function testLicenseProblemsDontStopCreatingTests(): void
    {
        $cache = Craft::$app->getCache();
        try {
            foreach (['trial', 'invalid', 'mismatched', 'astray'] as $status) {
                $cache->set('licenseInfo', ['plugin-abtestcraft' => [
                    'id' => 1, 'edition' => 'standard', 'status' => $status, 'timestamp' => time(),
                ]]);
                $this->assertSame($status, ABTestCraft::getInstance()->license->getStatus()->value);

                $index = $this->page('tests/index');
                $this->assertStringContainsString('abtestcraft/tests/new', $index, "{$status}: New Test button");
                $this->assertStringNotContainsString('to create tests', $index, $status);
                $this->assertStringContainsString('name="name"', $this->page('tests/new'), "{$status}: New Test form");
            }
        } finally {
            $cache->delete('licenseInfo');
        }
    }

    public function testTheLicenseStatusShowsOnceCraftKnowsIt(): void
    {
        $cache = Craft::$app->getCache();
        try {
            $cache->set('licenseInfo', ['plugin-abtestcraft' => [
                'id' => 1, 'edition' => 'standard', 'status' => 'trial', 'timestamp' => time(),
            ]]);
            $html = $this->page('plugins/edit-plugin-settings', [], ['handle' => 'abtestcraft']);
            $this->assertStringContainsString('License Status', $html);
            $this->assertStringContainsString('in trial mode', $html);

            // Before Craft has asked craftcms.com (or when it couldn't), as on a new Craft Cloud environment
            $cache->delete('licenseInfo');
            $this->assertSame('unknown', ABTestCraft::getInstance()->license->getStatus()->value);
            $html = $this->page('plugins/edit-plugin-settings', [], ['handle' => 'abtestcraft']);
            $this->assertStringNotContainsString('License Status', $html, '"Unknown" tells nobody anything');
            $this->assertStringContainsString('name="settings[cookieDuration]"', $html, 'The settings are all there');
        } finally {
            $cache->delete('licenseInfo');
        }
    }

    public function testEditFormForEachStatus(): void
    {
        foreach ([Test::STATUS_DRAFT, Test::STATUS_RUNNING, Test::STATUS_PAUSED, Test::STATUS_COMPLETED] as $status) {
            $test = $this->createTest(['name' => "Smoke {$status} form", 'status' => $status]);
            $html = $this->page('tests/edit', [], ['testId' => $test->id]);
            $this->assertStringContainsString("Smoke {$status} form", $html, $status);
            // Changing the split once started: warned
            $started = in_array($status, [Test::STATUS_RUNNING, Test::STATUS_PAUSED], true);
            $this->assertSame($started, str_contains($html, '<div class="abtc-split-started"'), $status);
            // Its handle followed the name, and was replaced each time the form was saved (R20-JM-1)
            $this->assertStringNotContainsString('HandleGenerator', $html, $status);
        }
    }

    // ========================================
    // Revenue (1.9.0): Purchases goals
    // ========================================

    /**
     * A range whose two ends are the same ("-100% to -100%": a variant with visitors but no buyers) isn't
     * shown, in the summary or in the revenue table
     */
    public function testNoRangeWhoseEndsAreTheSame(): void
    {
        $test = $this->createTest([
            'startedAt' => '-14 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
        ]);
        $this->addStats($test, 3000, 60, 3000, 0, Goal::TYPE_PURCHASE);
        $this->addOrders($test, Test::VARIANT_CONTROL, 60);

        $html = $this->results($test);
        $this->assertStringContainsString('id="abtc-revenue-title"', $html, 'The revenue table');
        $this->assertStringContainsString('-100%', $html, 'The variant earned nothing');
        $this->assertDoesNotMatchRegularExpression('/(?:likely (?:between )?)?([+-]?\d+)% (?:to|and) \1%/', $html);
    }

    public function testRevenueLimitKeepsCentsEvenWhenManyBuyersTie(): void
    {
        $test = $this->createTest([
            'startedAt' => '-20 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
        ]);
        $this->addStats($test, 3000, 40, 3000, 40, Goal::TYPE_PURCHASE);
        foreach ([Test::VARIANT_CONTROL, Test::VARIANT_VARIANT] as $version) {
            $this->addOrders($test, $version, 40);
        }
        Db::update('{{%abtestcraft_orders}}', ['amountNet' => 35.80], ['testId' => $test->id, 'amountNet' => 70]);
        $html = $this->results($test);
        $this->assertSame(3, substr_count($html, 'up to $35.80'));
        $this->assertStringNotContainsString('top 1% of buyers', $html);
    }

    public function testResultsJudgedOnRevenue(): void
    {
        $test = $this->createTest([
            'startedAt' => '-20 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
        ]);
        // 2,000 against 2,400 buyers of 80,000 visitors each, spending $30 or $70: $1.25 against $1.50 a visitor
        $this->addStats($test, 80000, 2000, 80000, 2400, Goal::TYPE_PURCHASE);
        $this->addOrders($test, Test::VARIANT_CONTROL, 2000);
        $this->addOrders($test, Test::VARIANT_VARIANT, 2400);

        $html = $this->results($test);
        $daily = explode('<summary>Daily figures</summary>', $html)[1] ?? '';
        $this->assertStringContainsString('Variant revenue per visitor (cumulative)', $daily);
        $this->assertStringContainsString('$1.50', explode('</table>', $daily)[0]);
        $this->assertSame('The variant earns 20% more per visitor', $this->headline($html));
        $this->assertStringContainsString('per visitor against the original', $html);
        $this->assertStringContainsString('Revenue per visitor: what each version', $html, 'The bars show revenue');
        $this->assertStringContainsString('id="abtc-revenue-title"', $html, 'The revenue table');
        $this->assertStringContainsString('The result above is judged on revenue per visitor.', $html);
        $this->assertStringContainsString('2,400', $html, 'Buyers');
        $this->assertStringNotContainsString('top 1% of buyers', $html);
        $this->assertStringContainsString('99th percentile', $html);
        $this->assertStringContainsString('<h3>Revenue per visitor</h3>', $html, 'How to read these results');
        $this->assertStringContainsString('Better than the original', $html);
        $this->assertStringNotContainsString('No orders from visitors in the test yet', $html);
    }

    public function testResultsJudgedOnThePurchaseRateStillShowRevenue(): void
    {
        $test = $this->createTest([
            'startedAt' => '-20 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
            'goalConfig' => [Goal::TYPE_PURCHASE => ['judgeOn' => Goal::JUDGE_RATE]],
        ]);
        $this->addStats($test, 16000, 1600, 16000, 1920, Goal::TYPE_PURCHASE);
        $this->addOrders($test, Test::VARIANT_CONTROL, 100);
        $this->addOrders($test, Test::VARIANT_VARIANT, 120);

        $html = $this->results($test);
        $this->assertStringStartsWith('The variant converts 20', $this->headline($html));
        $this->assertStringContainsString('judged on the purchase rate; revenue is shown to explain it', $html);
        $this->assertStringNotContainsString('<h3>Revenue per visitor</h3>', $html);
    }

    public function testTheRevenuePanelNamesTheGoalTheResultIsJudgedOn(): void
    {
        $test = $this->createTest([
            'startedAt' => '-20 days',
            'goals' => [Goal::TYPE_PURCHASE, Goal::TYPE_ADD_TO_CART],
            'primaryGoalType' => null,
        ]);
        $this->addStats($test, 1600, 160, 1600, 170, Goal::TYPE_PURCHASE);

        $html = $this->results($test);
        $this->assertStringContainsString('id="abtc-revenue-title"', $html, 'The revenue table');
        $this->assertStringContainsString('The result above is judged on any goal; revenue is shown', $html);
        $this->assertStringNotContainsString('judged on the purchase rate', $html);
    }

    public function testResultsBeforeAnyOrder(): void
    {
        $test = $this->createTest([
            'startedAt' => '-3 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
        ]);
        $this->addStats($test, 300, 0, 300, 0, Goal::TYPE_PURCHASE);

        $html = $this->results($test);
        $this->assertSame('Too early to call', $this->headline($html));
        $this->assertStringContainsString('No orders from visitors in the test yet', $html);
        $this->assertStringContainsString('with at least 50 buyers in each', $html);
    }

    /**
     * Commerce removed: the results stay, with a notice. Commerce taking
     * orders that never reach the test: an alert about the cookie.
     */
    public function testResultsCommerceNotices(): void
    {
        $test = $this->createTest([
            'startedAt' => '-3 days',
            'goals' => [Goal::TYPE_PURCHASE],
            'primaryGoalType' => Goal::TYPE_PURCHASE,
        ]);
        $this->addStats($test, 300, 0, 300, 0, Goal::TYPE_PURCHASE);
        $plugin = ABTestCraft::getInstance();
        $real = $plugin->commerce;
        try {
            $plugin->set('commerce', new class extends CommerceService {
                public function isCommerceInstalled(): bool
                {
                    return false;
                }
            });
            $html = $this->results($test);
            $this->assertStringContainsString('so purchases aren', $html);
            $this->assertStringContainsString('id="abtc-revenue-title"', $html, 'Results stay readable');

            $plugin->set('commerce', new class extends CommerceService {
                public function isCommerceInstalled(): bool
                {
                    return true;
                }

                public function countStoreOrdersSince(int $siteId, DateTime $since): int
                {
                    return 12;
                }
            });
            $html = $this->results($test);
            $this->assertStringContainsString('The store has completed 12 orders since the test started', $html);
        } finally {
            $plugin->set('commerce', $real);
        }
    }

    /**
     * A test with Commerce goals keeps them in its form after Commerce goes
     * away (saving the form would otherwise delete them), with a notice
     */
    public function testCommerceGoalsStayWhenCommerceIsGone(): void
    {
        $test = $this->createTest(['goals' => [Goal::TYPE_PURCHASE], 'primaryGoalType' => Goal::TYPE_PURCHASE]);
        $plugin = ABTestCraft::getInstance();
        $real = $plugin->commerce;
        $plugin->set('commerce', new class extends CommerceService {
            public function isCommerceInstalled(): bool
            {
                return false;
            }
        });
        try {
            $html = $this->page('tests/edit', [], ['testId' => $test->id]);
        } finally {
            $plugin->set('commerce', $real);
        }
        $this->assertStringContainsString('class="abtc-commerce-missing"', $html);
        $this->assertStringContainsString('so purchases and carts', $html);
        $this->assertStringContainsString('name="goals[purchase][config][judgeOn]"', $html);
        $this->assertMatchesRegularExpression('/<option value="purchase"\s+selected/', $html, 'Still the primary goal');
        $this->assertStringNotContainsString('id="abtc-est-revenue-note"', $html, 'No store to estimate from');
    }

    /**
     * Commerce removed: the Tests list and the weekly summary say so for each
     * test still collecting data with a Purchases or Added to cart goal, and a
     * test judged on purchases gets no time estimate (it would never arrive)
     */
    public function testTheListAndWeeklySummaryNoteCommerceIsGone(): void
    {
        $purchases = $this->createTest(['name' => 'Gone purchases ' . StringHelper::randomString(4), 'startedAt' => '-3 days',
            'goals' => [Goal::TYPE_PURCHASE], 'primaryGoalType' => Goal::TYPE_PURCHASE]);
        $this->addStats($purchases, 300, 30, 300, 33, Goal::TYPE_PURCHASE);
        $carts = $this->createTest(['name' => 'Gone carts ' . StringHelper::randomString(4), 'startedAt' => '-3 days',
            'goals' => [Goal::TYPE_FORM, Goal::TYPE_ADD_TO_CART], 'primaryGoalType' => Goal::TYPE_FORM]);
        $this->addStats($carts, 300, 30, 300, 33);
        $plain = $this->createTest(['name' => 'Plain form ' . StringHelper::randomString(4), 'startedAt' => '-3 days']);
        $this->addStats($plain, 300, 30, 300, 33);
        $ended = $this->createTest(['name' => 'Ended purchases ' . StringHelper::randomString(4), 'status' => Test::STATUS_COMPLETED,
            'endedAt' => '-1 day', 'goals' => [Goal::TYPE_PURCHASE], 'primaryGoalType' => Goal::TYPE_PURCHASE]);
        $switchedOff = $this->createTest(['name' => 'Purchases off ' . StringHelper::randomString(4), 'startedAt' => '-3 days',
            'goals' => [Goal::TYPE_FORM, Goal::TYPE_PURCHASE]]);
        Db::update('{{%abtestcraft_goals}}', ['isEnabled' => false], ['testId' => $switchedOff->id, 'goalType' => Goal::TYPE_PURCHASE]);

        $note = "Craft Commerce isn't installed, so purchases and carts aren't being counted.";
        $row = function (string $html, Test $test): string {
            foreach (explode('<tr>', $html) as $row) {
                if (str_contains($row, '>' . htmlspecialchars($test->name, ENT_QUOTES) . '</a>')) {
                    // As read in a browser (the note's apostrophes are escaped)
                    return html_entity_decode($row, ENT_QUOTES | ENT_HTML5);
                }
            }
            $this->fail("No row for {$test->name}");
        };
        $summaryLine = function (string $summary, Test $test): string {
            $this->assertMatchesRegularExpression('/^- ' . preg_quote($test->name, '/') . ' .*(?:\n  .*)*/m', $summary);
            preg_match('/^- ' . preg_quote($test->name, '/') . ' .*(?:\n  .*)*/m', $summary, $m);

            return $m[0];
        };

        $plugin = ABTestCraft::getInstance();
        $real = $plugin->commerce;
        try {
            $plugin->set('commerce', new class extends CommerceService {
                public function isCommerceInstalled(): bool
                {
                    return false;
                }
            });
            $html = $this->page('tests/index', ['status' => 'all']);
            $this->assertStringContainsString($note, $row($html, $purchases));
            $this->assertStringNotContainsString('days to reach the planned sample', $row($html, $purchases), 'No estimate: purchases are what it is judged on');
            $this->assertStringContainsString($note, $row($html, $carts));
            $this->assertStringContainsString('days to reach the planned sample', $row($html, $carts), 'Judged on forms, so its estimate stands');
            $this->assertStringNotContainsString('abtc-no-commerce', $row($html, $plain));
            $this->assertStringNotContainsString('abtc-no-commerce', $row($html, $ended), 'Ended tests count nothing anyway');
            $this->assertStringNotContainsString('abtc-no-commerce', $row($html, $switchedOff), 'Its Purchases goal is off');

            $summary = (string) $plugin->notifications->buildWeeklySummary();
            $this->assertStringContainsString($note, $summaryLine($summary, $purchases));
            $this->assertStringNotContainsString('more days', $summaryLine($summary, $purchases));
            $this->assertStringContainsString($note, $summaryLine($summary, $carts));
            $this->assertStringNotContainsString($note, $summaryLine($summary, $plain));

            // The results page's notice follows the same goals: not for a Purchases goal that's off
            $this->assertStringContainsString('so purchases aren', $this->results($carts));
            $this->assertStringNotContainsString('so purchases aren', $this->results($switchedOff));

            // Installed but switched off: says so, rather than "isn't installed"
            $plugin->set('commerce', new class extends CommerceService {
                public function isCommerceInstalled(): bool
                {
                    return false;
                }

                protected function isSwitchedOff(): bool
                {
                    return true;
                }
            });
            $off = 'Craft Commerce is switched off, so purchases and carts aren\'t being counted.';
            $this->assertStringContainsString($off, $row($this->page('tests/index', ['status' => 'all']), $purchases));
            $this->assertStringContainsString($off, $summaryLine((string) $plugin->notifications->buildWeeklySummary(), $purchases));
            $this->assertStringContainsString('Craft Commerce is switched off, so purchases aren', $this->results($carts));

            // With Commerce: no notes
            $plugin->set('commerce', new class extends CommerceService {
                public function isCommerceInstalled(): bool
                {
                    return true;
                }
            });
            $html = $this->page('tests/index', ['status' => 'all']);
            $this->assertStringNotContainsString($note, html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
            $this->assertStringNotContainsString('class="abtc-sub abtc-no-commerce"', $html);
            $this->assertStringNotContainsString($note, (string) $plugin->notifications->buildWeeklySummary());
        } finally {
            $plugin->set('commerce', $real);
        }
    }

    /**
     * "1 page per visitor", not "1 pages"
     */
    public function testPagesPerVisitorIsSingularForOne(): void
    {
        $test = $this->createTest(['startedAt' => '-3 days']);
        $this->addStats($test, 300, 30, 300, 33);
        $this->assertStringContainsString('1.3 pages per visitor', $this->results($test));

        Db::update('{{%abtestcraft_daily_stats}}', ['impressions' => new \yii\db\Expression('[[visitors]]')], ['testId' => $test->id, 'goalType' => null]);
        ABTestCraft::getInstance()->stats->invalidateStatsCache((int) $test->id);
        $html = $this->results($test);
        $this->assertStringContainsString('1 page per visitor', $html);
        $this->assertStringNotContainsString('1 pages per visitor', $html);
    }

    public function testSettingsPage(): void
    {
        $html = $this->page('plugins/edit-plugin-settings', [], ['handle' => 'abtestcraft']);
        $this->assertStringContainsString('ABTestCraft', $html);
        $this->assertStringContainsString('Smallest change worth detecting', $html);
        $this->assertStringContainsString('abtestcraft_variant_label', $html, 'The GA4 help names the real events');
        $this->assertStringContainsString('Copy diagnostics', $html, 'Get help in the settings');
        $this->assertStringNotContainsString('split_test_', $html);

        // The Commerce section only with Commerce
        $hasCommerce = ABTestCraft::getInstance()->commerce->isCommerceInstalled();
        $this->assertSame($hasCommerce, str_contains($html, 'name="settings[revenueCounts]"'));
        $this->assertSame($hasCommerce, str_contains($html, 'name="settings[excludedOrderStatuses][]"'));
    }

    public function testSettingsSetInTheConfigFileCantBeChangedHere(): void
    {
        $config = Craft::$app->getConfig();
        $settings = ABTestCraft::getInstance()->getSettings();
        $before = $settings->toArray();
        $dirBefore = $config->configDir;
        // A new folder, so opcache can't serve an earlier file
        $dir = Craft::$app->getPath()->getTempPath() . '/abtc-config-' . StringHelper::randomString(8);
        mkdir($dir);
        $file = [
            'cookieDuration' => 60,
            'enableDataLayer' => true,
            'minimumDetectableEffect' => 0.2,
            'significanceThreshold' => 95, // meant 95%: invalid (0.5 to 0.99)
            'minimumTestDays' => null, // App::env() of a variable that isn't set
            'consentOneTrustGroup' => 'C0002 C0004', // fails a newer check, but works: kept
        ];
        file_put_contents("{$dir}/abtestcraft.php", '<?php return ' . var_export($file, true) . ';');
        try {
            // As Craft loads it: the file over the saved settings, then the plugin's check
            $config->configDir = $dir;
            $settings->setAttributes($file, false);
            $settings->conversionRateLimit = 500; // saved in project.yaml by hand: out of range
            $settings->useDefaultsForInvalidValues();
            $this->assertSame(60, $settings->cookieDuration);
            $this->assertSame(0.95, $settings->significanceThreshold, 'An invalid value: the default');
            $this->assertSame(7, $settings->minimumTestDays, 'Not set: the default, not 0');
            $this->assertSame(10, $settings->conversionRateLimit, 'An invalid saved value: the default');
            $this->assertSame('C0002 C0004', $settings->consentOneTrustGroup, 'Kept: only values that can\'t work fall back');
            $this->assertSame(
                ['significanceThreshold', 'minimumTestDays', 'conversionRateLimit', 'consentOneTrustGroup'],
                array_keys($settings->getInvalidSettings()),
                'A kept one is reported too (R18-A10)'
            );

            $html = $this->page('plugins/edit-plugin-settings', [], ['handle' => 'abtestcraft']);
            $tag = function(string $name) use ($html): string {
                $this->assertSame(1, preg_match('/<(?:input|select)\b[^>]*name="settings\[' . $name . '\]"[^>]*>/', $html, $m), $name);

                return $m[0];
            };
            // Set in the file: disabled (so saving the page doesn't copy the file's values into project config), and why
            foreach (['cookieDuration', 'enableDataLayer', 'minimumDetectableEffect', 'significanceThreshold', 'minimumTestDays'] as $name) {
                $this->assertStringContainsString('disabled', $tag($name), "{$name} can't be changed here");
            }
            foreach (['trackPhoneClicks', 'conversionRateLimit', 'conversionCountingMode'] as $name) {
                // (conversionRateLimit's saved value was replaced: it can be saved again here)
                $this->assertStringNotContainsString('disabled', $tag($name), "{$name} isn't in the file");
            }
            $this->assertSame(3, substr_count($html, 'on this environment, so it can’t be changed here.'));
            $this->assertStringContainsString('The saved value isn’t valid (Conversion Rate Limit must be no greater than 100), so the default is used until you save the settings.', $html);
            $this->assertStringContainsString('to a value that isn’t valid (Significance Threshold must be no greater than 0.99), so the default is used.', $html);
            $this->assertStringContainsString('<code>config/abtestcraft.php</code>', $html);
            $this->assertStringContainsString('to a value that isn’t valid (Use the group ID exactly as OneTrust shows it, such as C0002).', $html);

            $this->assertStringContainsString('without a value (is its environment variable set?), so the default is used.', $html);

            $text = ABTestCraft::getInstance()->diagnostics->build();
            $this->assertStringContainsString('- cookieDuration: 60 (from config/abtestcraft.php)', $text);
            $this->assertStringContainsString('- significanceThreshold: 0.95 (config/abtestcraft.php gives an invalid value: Significance Threshold must be no greater than 0.99; the default is used)', $text);
            $this->assertStringContainsString('- minimumTestDays: 7 (config/abtestcraft.php gives no value, so the default is used: is its environment variable set?)', $text);
            $this->assertStringContainsString("- conversionRateLimit: 10 (the saved value isn't valid: Conversion Rate Limit must be no greater than 100; the default is used)", $text);
            $this->assertStringContainsString("- trackPhoneClicks: " . ($settings->trackPhoneClicks ? 'yes' : 'no') . "\n", $text);
        } finally {
            $config->configDir = $dirBefore;
            $settings->setAttributes($before, false);
            $settings->useDefaultsForInvalidValues();
            unlink("{$dir}/abtestcraft.php");
            rmdir($dir);
        }
    }

    public function testSavingTheSettingsPageKeepsSavedValuesOfSettingsSetInTheConfigFile(): void
    {
        $config = Craft::$app->getConfig();
        $projectConfig = Craft::$app->getProjectConfig();
        $plugin = ABTestCraft::getInstance();
        $settings = $plugin->getSettings();
        $before = $settings->toArray();
        $savedBefore = $projectConfig->get('plugins.abtestcraft.settings');
        $dirBefore = $config->configDir;
        $dir = Craft::$app->getPath()->getTempPath() . '/abtc-config-' . StringHelper::randomString(8);
        mkdir($dir);
        file_put_contents("{$dir}/abtestcraft.php", '<?php return ' . var_export(['cookieDuration' => 60], true) . ';');
        try {
            // Saved for every environment: 45 days. This environment's file says 60.
            $projectConfig->set('plugins.abtestcraft.settings', array_merge(is_array($savedBefore) ? $savedBefore : [], ['cookieDuration' => 45, 'trackPhoneClicks' => true]));
            $config->configDir = $dir;
            $settings->setAttributes(['cookieDuration' => 60], false);

            // The page doesn't send a setting set in the file (its field is disabled)
            $posted = $settings->toArray();
            unset($posted['cookieDuration'], $posted['productionSite'], $posted['sendWeeklySummary']);
            $posted['trackPhoneClicks'] = false;
            $this->assertTrue(Craft::$app->getPlugins()->savePluginSettings($plugin, $posted));

            $saved = $projectConfig->get('plugins.abtestcraft.settings');
            $this->assertSame(45, (int) ($saved['cookieDuration'] ?? 0), 'Other environments keep their 45 days');
            $this->assertFalse((bool) $saved['trackPhoneClicks'], 'What was changed is saved');
            $this->assertSame(60, $settings->cookieDuration, 'Here, the file still wins');

            // Never saved: the file's value isn't saved for every environment either (older Craft 5 saves
            // every setting, not just the ones the page sent)
            $savedNow = $projectConfig->get('plugins.abtestcraft.settings');
            unset($savedNow['cookieDuration']);
            $projectConfig->set('plugins.abtestcraft.settings', $savedNow);
            $this->assertTrue(Craft::$app->getPlugins()->savePluginSettings($plugin, $posted));
            $this->assertArrayNotHasKey('cookieDuration', $projectConfig->get('plugins.abtestcraft.settings'));
            // (what older Craft 5 sends to the project config: every setting, the file's value included)
            $this->assertTrue(Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->toArray()));
            $this->assertArrayNotHasKey('cookieDuration', $projectConfig->get('plugins.abtestcraft.settings'), "The file's 60 days stay out of the project config");
        } finally {
            $config->configDir = $dirBefore;
            $projectConfig->set('plugins.abtestcraft.settings', $savedBefore);
            $settings->setAttributes($before, false);
            $settings->useDefaultsForInvalidValues();
            unlink("{$dir}/abtestcraft.php");
            rmdir($dir);
        }
    }

    public function testPausedTestsCanBeResumedFromTheResults(): void
    {
        $paused = $this->createTest(['status' => Test::STATUS_PAUSED, 'startedAt' => '-5 days']);
        $html = $this->results($paused);
        $this->assertStringContainsString('>Resume</button>', $html);
        $this->assertStringContainsString('value="abtestcraft/tests/start"', $html, 'Resume starts the test again');

        $running = $this->createTest(['startedAt' => '-5 days']);
        $html = $this->results($running);
        $this->assertStringContainsString('>Pause</button>', $html);
        $this->assertStringNotContainsString('>Resume</button>', $html);
    }

    public function testSharePanelListsTheTestsLinks(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest();

        $html = $this->results($test);
        $this->assertStringContainsString('Share with clients', $html);
        $this->assertStringContainsString('value="abtestcraft/tests/create-share-link"', $html);
        $this->assertStringNotContainsString('class="data fullwidth abtc-share-links"', $html, 'No list before any link exists');

        $preview = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7, 'Acme marketing');
        $report = $shareLinks->create($test, ShareLink::TYPE_REPORT, null);
        $expired = $shareLinks->create($test, ShareLink::TYPE_REPORT, 1);
        Db::update('{{%abtestcraft_share_links}}', ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $expired->id]);

        $html = $this->results($test);
        $this->assertStringContainsString(htmlspecialchars((string) $shareLinks->getUrl($preview, $test)), $html, 'Preview link to copy');
        $this->assertStringContainsString(htmlspecialchars((string) $shareLinks->getUrl($report, $test)), $html, 'Results link to copy');
        $this->assertStringNotContainsString($expired->token, $html, "An expired link isn't offered to copy");
        $this->assertStringContainsString('Acme marketing', $html);
        $this->assertStringContainsString('Expired', $html);
        $this->assertSame(3, substr_count($html, 'value="abtestcraft/tests/revoke-share-link"'), 'Each link can be revoked or removed');
        $this->assertMatchesRegularExpression('/>\s*Remove\s*<\/button>/', $html, 'The expired one is removed, not revoked');
    }

    public function testChangingPagesIsVisibleBeforeThePlannedSample(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($test, 500, 50, 500, 56);
        $plugin = ABTestCraft::getInstance();
        $item = $plugin->activity->record($test, Activity::TYPE_SETTINGS, [
            'changes' => [['label' => 'Original page', 'from' => 'Old page', 'to' => 'New page']],
        ]);
        Db::update('{{%abtestcraft_activity}}', ['eventAt' => Db::prepareDateForDb(new DateTime('-8 days'))], ['id' => $item->id]);
        $link = $plugin->shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
        foreach ([$this->results($test), $this->report($link->token)['html']] as $html) {
            $this->assertSame('Too early to call', $this->headline($html));
            $this->assertStringContainsString('many visitors saw a previous', $html);
            $this->assertStringNotContainsString('Early differences often disappear', $html);
        }
    }

    /** The list there is from when the site was connected, so whoever adds a test on another page has to know */
    public function testATestWhosePageCloudflareDoesntKnowYet(): void
    {
        $host = 'www.example.com';
        $site = Craft::$app->getSites()->getPrimarySite();
        $general = Craft::$app->getConfig()->getGeneral();
        [$base, $isOmitted] = [$site->getBaseUrl(false), $general->omitScriptNameInUrls];
        $site->setBaseUrl("https://$host/");
        $general->omitScriptNameInUrls = true;
        $page = Entry::find()->siteId($site->id)->uri(':notempty:')->one();
        $test = $this->createTest(['controlEntryId' => $page->id]);
        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
        $says = function (string $text) use ($test): array {
            $edit = $this->page('tests/edit', [], ['testId' => $test->id]);

            return [str_contains($this->results($test), $text), str_contains($edit, $text)];
        };
        $note = 'This page isn’t on Cloudflare’s list of tested pages, so';
        try {
            $this->assertSame([false, false], $says($note), 'Not connected');
            Connection::begin($host);
            Connection::setPages($host, []);
            $this->assertSame([true, true], $says($note));
            $this->assertSame([true, true], $says('settings/plugins/abtestcraft">Connect again</a>'));
            $this->assertStringNotContainsString('Cloudflare', $this->report($link->token)['html']);
            // Whoever can't open the settings knows who to ask
            $forOthers = Craft::$app->getView()->renderTemplate(
                'abtestcraft/tests/_new-to-cloudflare',
                ['currentUser' => new User()],
            );
            $this->assertStringContainsString('An administrator can change that', $forOthers);
            $this->assertStringNotContainsString('<a ', $forOthers);

            // With a token in the environment it's put in by itself
            $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = 'a-token-with-the-three-permissions';
            $this->assertSame([false, false], $says($note));
            unset($_ENV[Setup::TOKEN], $_SERVER[Setup::TOKEN]);

            Connection::setPages($host, PageList::of($host));
            $this->assertSame([false, false], $says($note), 'Connected again');
        } finally {
            unset($_ENV[Setup::TOKEN], $_SERVER[Setup::TOKEN]);
            Connection::end($host);
            $site->setBaseUrl($base);
            $general->omitScriptNameInUrls = $isOmitted;
        }
    }

    public function testResultsPageSharedWithClients(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $states = [
            'too early' => [['startedAt' => '-2 days'], [120, 12, 118, 13]],
            'variant winning' => [['startedAt' => '-20 days'], [16000, 1600, 16000, 1920]],
            'paused' => [['status' => Test::STATUS_PAUSED, 'startedAt' => '-5 days'], [300, 30, 290, 31]],
            'served winner' => [[
                'status' => Test::STATUS_COMPLETED,
                'startedAt' => '-30 days',
                'endedAt' => '-2 days',
                'winnerVariant' => Test::VARIANT_VARIANT,
                'serveWinner' => true,
                'learnings' => 'Large images won.',
            ], [16000, 1600, 16000, 1920]],
            'draft' => [['status' => Test::STATUS_DRAFT, 'startedAt' => null], null],
        ];
        foreach ($states as $state => [$attributes, $stats]) {
            $test = $this->createTest($attributes);
            if ($stats) {
                $this->addStats($test, ...$stats);
            }
            $cpHeadline = $this->headline($this->results($test));
            $link = $shareLinks->create($test, ShareLink::TYPE_REPORT, 7);

            $report = $this->report($link->token);
            $this->assertSame(200, $report['status'], $state);
            $this->assertSame($cpHeadline, $this->headline($report['html']), "{$state}: same verdict as the control panel");
            $this->assertStringContainsString('<h1>' . htmlspecialchars($test->name) . '</h1>', $report['html'], $state);
            $this->assertStringContainsString('Save as PDF', $report['html'], $state);
            $this->assertStringContainsString('noindex', (string) $report['headers']->get('X-Robots-Tag'), $state);
            $this->assertStringContainsString('no-store', (string) $report['headers']->get('Cache-Control'), $state);
            // The link's token mustn't leave in the Referer header, whatever meta an SEO plugin adds
            $this->assertSame(1, substr_count($report['html'], 'name="referrer"'), "{$state}: one referrer policy");
            $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $report['html'], $state);
            if ($attributes['learnings'] ?? null) {
                $this->assertStringContainsString($attributes['learnings'], $report['html'], "{$state}: learnings, read-only");
            }
            foreach (['End test', 'Edit test', '>Pause<', '>Resume<', 'Save learnings', 'Share with clients', 'CRAFT_CSRF_TOKEN', 'abtestcraft/tests/', 'copy the variant'] as $admin) {
                $this->assertStringNotContainsString($admin, $report['html'], "{$state}: no admin controls ({$admin})");
            }
        }
    }

    public function testResultsLinkOnAFrenchSiteIsInEnglishThroughout(): void
    {
        $test = $this->createTest(['startedAt' => '-20 days']);
        $this->addStats($test, 16000, 1600, 16000, 1920);
        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_REPORT, 7);

        $app = Craft::$app;
        $language = $app->language;
        $components = ['locale' => $app->getLocale(), 'formattingLocale' => $app->getFormattingLocale(), 'formatter' => $app->getFormatter()];
        try {
            // As on a French site: the page's words are English, so its numbers and lang are too
            $french = $app->getI18n()->getLocaleById('fr-FR');
            $app->language = 'fr-FR';
            $app->set('locale', $french);
            $app->set('formattingLocale', $french);
            $app->set('formatter', $french->getFormatter());

            $html = $this->report($link->token)['html'];
            $this->assertStringContainsString('<html lang="' . $app->sourceLanguage . '">', $html);
            $this->assertStringContainsString('16,000', $html, 'Thousands with a comma, as in English');
            $this->assertStringNotContainsString("16\u{202F}000", $html);
            $this->assertStringNotContainsString("16\u{00A0}000", $html);

            // A British site's dates are its own (R22-JU-2)
            $british = $app->getI18n()->getLocaleById('en-GB');
            $app->language = 'en-GB';
            $app->set('locale', $british);
            $app->set('formattingLocale', $british);
            $app->set('formatter', $british->getFormatter());
            $html = $this->report($link->token)['html'];
            $this->assertStringContainsString('<html lang="en-GB">', $html);
            $this->assertStringContainsString((new DateTime())->format('d/m/Y'), $html);
        } finally {
            $app->language = $language;
            foreach ($components as $id => $component) {
                $app->set($id, $component);
            }
        }
    }

    public function testResultsLinksThatDontWork(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest(['name' => 'Secret test name']);
        $revoked = $shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
        $shareLinks->revoke($revoked);
        $preview = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);

        foreach (['revoked' => $revoked->token, 'a preview link' => $preview->token, 'junk' => 'nope'] as $case => $token) {
            $report = $this->report($token);
            $this->assertSame(404, $report['status'], $case);
            $this->assertStringContainsString('no longer available', $report['html'], $case);
            $this->assertStringNotContainsString('Secret test name', $report['html'], $case);
        }
    }

    public function testResultsPageShowsTheHistoryButTheSharedPageDoesNot(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_RUNNING]);
        $activity = ABTestCraft::getInstance()->activity;
        $before = $activity->describeSettings($test);
        $test->getFirstVariant()->trafficShare = 70;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        $activity->recordSettingsChanges($test, $before);
        $this->assertTrue(ABTestCraft::getInstance()->tests->pauseTest($test));
        $activity->addNote($test, 'Newsletter went out today', new DateTime('-2 days'));

        $html = $this->results($test);
        $this->assertStringContainsString('id="abtc-history"', $html);
        $this->assertStringContainsString('Settings changed', $html);
        $this->assertStringContainsString('50% original, 50% variant', $html);
        $this->assertStringContainsString('30% original, 70% variant', $html);
        $this->assertStringContainsString('Newsletter went out today', $html);
        $this->assertStringContainsString('abtestcraft/tests/add-note', $html, 'Managers can add notes');
        $this->assertStringContainsString('Delete note', $html);

        $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
        $report = $this->report($link->token)['html'];
        $this->assertStringNotContainsString('abtc-history', $report, 'History stays in the control panel');
        $this->assertStringNotContainsString('Newsletter went out today', $report);
    }

    public function testSamePageTestPages(): void
    {
        // A page of its own: a draft copies the page's relations, which some sites' entries have plenty of
        $sample = null;
        foreach (\craft\elements\Entry::find()->uri(':notempty:')->status(null)->limit(50)->all() as $entry) {
            if ($entry->getSection()?->type !== \craft\models\Section::TYPE_SINGLE && $entry->getType()->hasTitleField) {
                $sample = $entry;
                break;
            }
        }
        if (!$sample) {
            $this->markTestSkipped('Needs a channel or structure entry type with a title field and URLs');
        }
        $control = new \craft\elements\Entry([
            'sectionId' => $sample->sectionId,
            'typeId' => $sample->typeId,
            'siteId' => $sample->siteId,
            'title' => 'Same page test page',
            'slug' => 'same-page-' . strtolower(StringHelper::randomString(8)),
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($control));
        $controlId = (int) $control->id;
        $draft = Craft::$app->getDrafts()->createDraft($control, null, 'A/B test variant: Same page', 'Notes');
        try {
            $test = $this->createTest([
                'name' => 'Same page',
                'controlEntryId' => $controlId,
                'variantType' => Test::VARIANT_TYPE_DRAFT,
                'variantEntryId' => null,
                'variantDraftId' => (int) $draft->draftId,
            ]);

            // Running: the End test menu can publish the variant
            $html = $this->results($test);
            $this->assertStringContainsString('Variant wins, publish it', $html);
            $this->assertStringContainsString('A draft of the original page', $html);
            $this->assertStringContainsString('A/B test variant: Same page', $html);
            $this->assertStringNotContainsString('variant draft is missing', $html);

            // The tests list, the dashboard widget and a client's results link work for it too
            $this->assertStringContainsString('Same page', $this->page('tests/index'));
            Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
            $this->assertStringContainsString('Same page', (string) (new TestsWidget())->getBodyHtml());
            $link = ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_REPORT, null);
            $report = $this->report($link->token);
            $this->assertSame(200, $report['status']);
            $this->assertStringContainsString('Same page', $report['html']);
            $this->assertStringNotContainsString('publish-variant', $report['html'], 'No admin actions for clients');
            $this->assertStringNotContainsString('Copy diagnostics', $report['html'], 'No diagnostics for clients');
            $this->assertStringNotContainsString('cpEditUrl', $report['html']);

            // Settings: the draft, with a link to edit it
            $html = $this->page('tests/edit', [], ['testId' => $test->id]);
            $this->assertMatchesRegularExpression('/name="variantType" value="draft"\s+checked/', $html);
            $this->assertStringContainsString('Edit the draft', $html);
            $this->assertStringContainsString('Keep this draft', $html);

            // New test from the entry editor's "Create A/B test": this page, changed in a draft
            $html = $this->page('tests/new', ['controlEntryId' => $controlId]);
            $this->assertMatchesRegularExpression('/name="variantType" value="draft"\s+checked/', $html);
            $this->assertStringContainsString('Create a new draft of the original page when saving', $html);
            $this->assertDoesNotMatchRegularExpression(
                '/<option value="' . $draft->draftId . '">Use an existing draft/',
                $html,
                'Not another test\'s draft'
            );

            // Ended: publish or delete the draft that's left
            $record = TestRecord::findOne($test->id);
            $record->status = Test::STATUS_COMPLETED;
            $record->winnerVariant = Test::VARIANT_VARIANT;
            $record->endedAt = Db::prepareDateForDb(new DateTime());
            $record->save(false);
            $html = $this->results(ABTestCraft::getInstance()->tests->getTestById((int) $test->id));
            $this->assertStringContainsString('The variant is kept as a regular draft', $html);
            $this->assertStringContainsString('abtestcraft/tests/publish-variant', $html);
            // R23-JY-1: only the buttons that also end the test said what a template's own design does
            $this->assertStringNotContainsString('The template of the page asks', $html);
            $state = ABTestCraft::getInstance()->state;
            $use = \livehand\abtestcraft\services\RoutingService::TEMPLATE_USE_KEY . $test->id;
            $state->add($use, '1');
            try {
                $this->assertMatchesRegularExpression('/Apply this draft to the page\?[^"]+The template of the page asks/', $this->results($test));
            } finally {
                $state->delete($use);
            }
            $this->assertStringContainsString('Delete the variant draft', $html);
            $this->assertStringContainsString('Show the variant to everyone', $html);

            // Another test uses the draft now: the ended test can't show it (the button only gave an error)
            $other = $this->createTest([
                'name' => 'Same page again',
                'controlEntryId' => $controlId,
                'variantType' => Test::VARIANT_TYPE_DRAFT,
                'variantEntryId' => null,
                'variantDraftId' => (int) $draft->draftId,
            ]);
            $html = $this->results(ABTestCraft::getInstance()->tests->getTestById((int) $test->id));
            $this->assertStringContainsString('Another test uses the variant draft now', $html);
            $this->assertStringContainsString('is used by another test now', $html);
            $this->assertStringNotContainsString('Show the variant to everyone', $html);
            $this->assertStringNotContainsString('abtestcraft/tests/serve-winner', $html);
            TestRecord::deleteAll(['id' => $other->id]);
            ABTestCraft::getInstance()->variantDrafts->forgetDraftTests();

            // Published: the page has it now, so it isn't offered to everyone as a draft any more
            sleep(1);
            $this->assertTrue(ABTestCraft::getInstance()->variantDrafts->publish(
                ABTestCraft::getInstance()->tests->getTestById((int) $test->id),
                null
            ));
            $html = $this->results(ABTestCraft::getInstance()->tests->getTestById((int) $test->id));
            $this->assertStringContainsString('The variant was published to the page', $html);
            $this->assertStringNotContainsString('Show the variant to everyone', $html);
            $this->assertStringNotContainsString('Everyone sees the original page', $html);

            // Gone: said plainly
            TestRecord::updateAll(['status' => Test::STATUS_RUNNING], ['id' => $test->id]);
            Db::update('{{%abtestcraft_variants}}', ['draftId' => null], ['testId' => $test->id]);
            ABTestCraft::getInstance()->variants->forget((int) $test->id);
            $html = $this->results(ABTestCraft::getInstance()->tests->getTestById((int) $test->id));
            $this->assertStringContainsString('variant draft is missing', $html);
        } finally {
            TestRecord::deleteAll(['id' => $this->testIds]);
            Craft::$app->getElements()->deleteElement($draft, true);
            Craft::$app->getElements()->deleteElement($control, true);
        }
    }

    public function testDashboardWidget(): void
    {
        $this->assertTrue(TestsWidget::isSelectable(), 'Admins can add it');

        $tooEarly = $this->createTest(['name' => '000 Widget too early', 'startedAt' => '-2 days']);
        $this->addStats($tooEarly, 120, 12, 118, 13);
        $lowercase = $this->createTest(['name' => '000 widget apple', 'startedAt' => '-2 days']);
        $this->addStats($lowercase, 120, 12, 118, 13);
        $winner = $this->createTest(['name' => '000 Widget winner', 'startedAt' => '-20 days']);
        $this->addStats($winner, 16000, 1600, 16000, 1920);
        $guardrail = $this->createTest([
            'name' => '000 Widget guardrail',
            'status' => Test::STATUS_PAUSED,
            'guardrailTriggeredAt' => '-1 hour',
        ]);
        $draft = $this->createTest(['name' => '000 Widget draft', 'status' => Test::STATUS_DRAFT]);

        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $html = (string) (new TestsWidget())->getBodyHtml();

        $this->assertStringContainsString('Winner found:</strong> the variant', $html);
        $this->assertMatchesRegularExpression('/abtc-w-lift is-up"[^>]*>\s*<span class="visually-hidden">[^<]*<\/span>\s*\+20%/', $html, 'Lift shown in green once it is a real result');
        $this->assertStringContainsString('planned sample reached', $html);
        $this->assertStringContainsString('data-tone="win"', $html, 'Winners stand out');
        $this->assertStringContainsString('Too early to call', $html);
        $this->assertStringContainsString('% of planned sample', $html);
        $this->assertStringContainsString('Paused by the safety guardrail', $html);
        $this->assertStringContainsString('data-tone="alert"', $html);
        $this->assertStringNotContainsString('000 Widget draft', $html, 'Drafts left out');
        $this->assertLessThan(strpos($html, '000 Widget too early'), strpos($html, '000 Widget winner'), 'Winners first');
        $this->assertLessThan(strpos($html, '000 Widget too early'), strpos($html, '000 widget apple'), 'Then by name, ignoring case');
        $this->assertStringContainsString('abtestcraft/tests/' . $winner->id . '/results', $html, 'Links to the results');
        $this->assertNotNull($guardrail->id);
        $this->assertNotNull($draft->id);

        // A test started today: the widget counts its days as the results page does
        $today = $this->createTest(['name' => '000 Widget today', 'startedAt' => 'now']);
        $widget = (string) (new TestsWidget())->getBodyHtml();
        $this->assertMatchesRegularExpression('/000 Widget today[\s\S]*?Started today/', $widget);
        $this->assertStringContainsString('<span>Started today', $this->results($today), 'As the results page says');
        // Started yesterday, less than 24 hours ago (R19-N9)
        $now = new DateTime('now', new \DateTimeZone(Craft::$app->getTimeZone()));
        if ((int) $now->format('G') < 22) {
            $this->createTest(['name' => '000 Widget late', 'startedAt' => '-' . ((int) $now->format('G') + 1) . ' hours']);
            $this->assertMatchesRegularExpression(
                '/000 Widget late[\s\S]*?Started ' . (clone $now)->modify('-1 day')->format('M j') . '/',
                (string) (new TestsWidget())->getBodyHtml()
            );
        }
    }

    /** R54-M1-3: "See all tests (6 more)" led to one site's tests, and those 6 could be another's */
    public function testTheDashboardWidgetLinksTheTestsItHasNoRoomForBySite(): void
    {
        [$second, $deleteSecond] = $this->secondSite();
        $more = static function (): string {
            preg_match('~<p class="abtc-w-all">(.*?)</p>~s', (string) (new TestsWidget())->getBodyHtml(), $found);

            return trim((string) preg_replace('/\s+/', ' ', $found[1] ?? ''));
        };
        $linkTo = static fn(Site $site, int $count): string => sprintf(
            '~<a href="[^"]*abtestcraft/tests(?:\?|&amp;)site=%s">%s \(%d\)</a>~',
            $site->handle,
            preg_quote(htmlspecialchars((string) $site->getName(), ENT_QUOTES), '~'),
            $count,
        );
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        try {
            foreach (range(1, 8) as $i) {
                $this->createTest(['name' => "000 Widget $i"]);
            }
            $this->assertMatchesRegularExpression('~^<a href="[^"]*abtestcraft/tests">See all tests</a>$~', $more());

            foreach (['zzz Widget 9', 'zzz Widget 10', 'zzz Widget 11'] as $name) {
                $test = $this->createTest(['name' => $name]);
                if ($name !== 'zzz Widget 9') {
                    TestRecord::updateAll(['siteId' => $second->id], ['id' => $test->id]);
                }
            }
            $this->assertStringStartsWith('3 more: ', $more());
            $this->assertMatchesRegularExpression($linkTo(Craft::$app->getSites()->getPrimarySite(), 1), $more());
            $this->assertMatchesRegularExpression($linkTo($second, 2), $more());
            $this->assertSame(1, substr_count($more(), '</a>, <a '), $more());

            // (Whose tests the page doesn't show them: it would be another site's)
            $sites = Craft::$app->getSites();
            $editable = new \ReflectionProperty($sites, '_editableSiteIds');
            $before = $editable->getValue($sites);
            $editable->setValue($sites, [(int) $sites->getPrimarySite()->id]);
            try {
                $this->assertStringNotContainsString($second->handle, $more());
                $this->assertStringContainsString($second->getName() . ' (2)', html_entity_decode($more(), ENT_QUOTES));
            } finally {
                $editable->setValue($sites, $before);
            }
        } finally {
            TestRecord::deleteAll(['id' => $this->testIds]);
            $deleteSecond();
        }
    }

    public function testTestsListUpdateNote(): void
    {
        $cache = Craft::$app->getCache();
        $updates = Craft::$app->getUpdates();
        $craftUpdateInfo = fn(string $status) => $updates->cacheUpdates([
            'cms' => ['packageName' => 'craftcms/cms'],
            'plugins' => ['abtestcraft' => [
                'packageName' => 'livehand/abtestcraft',
                'status' => $status,
                'renewalPrice' => 99.0,
                'renewalCurrency' => 'USD',
                'renewalUrl' => 'https://console.craftcms.com/renew/abtestcraft',
                'releases' => [['version' => '9.2.0'], ['version' => '9.1.0', 'critical' => true]],
            ]],
        ]);
        try {
            $cache->set('licenseInfo', ['plugin-abtestcraft' => ['id' => 1, 'edition' => 'standard', 'status' => 'valid', 'timestamp' => time()]]);

            // Covered by the license: update
            $craftUpdateInfo('eligible');
            $html = $this->page('tests/index');
            $this->assertStringContainsString('ABTestCraft 9.2.0 is out.', $html);
            $this->assertStringContainsString('2 updates since your version', $html);
            $this->assertStringContainsString('It includes a critical fix.', $html);
            $this->assertStringNotContainsString('Your year of updates has ended', $html);
            $config = Craft::$app->getConfig()->getGeneral();
            if ($config->allowUpdates && $config->allowAdminChanges) {
                // Posts Craft's own update form
                $this->assertStringContainsString('Update to 9.2.0', $html);
                $this->assertStringContainsString('value="updater"', $html);
                $this->assertStringContainsString('name="install[abtestcraft]" value="^9.2.0"', $html);
                $this->assertStringContainsString('name="packageNames[abtestcraft]" value="livehand/abtestcraft"', $html);
            } else {
                $this->assertStringContainsString('installed by your developer', $html);
                $this->assertStringNotContainsString('Update to 9.2.0', $html);
            }
            $this->assertStringContainsString("See what's new", $html);

            // A site where updates are deployed by a developer: no button that would fail
            $allowUpdates = $config->allowUpdates;
            $config->allowUpdates = false;
            try {
                $html = $this->page('tests/index');
                $this->assertStringContainsString('installed by your developer', $html);
                $this->assertStringNotContainsString('Update to 9.2.0', $html);
                $this->assertStringContainsString("See what's new", $html);
            } finally {
                $config->allowUpdates = $allowUpdates;
            }
            $this->assertStringContainsString('abtestcraft/update-note/hide', $html);

            // The year of updates has ended: renew
            $craftUpdateInfo('expired');
            $html = $this->page('tests/index');
            $this->assertStringContainsString('Your year of updates has ended', $html);
            $this->assertMatchesRegularExpression('/Renew for \$99/', $html);
            $this->assertStringContainsString('https://console.craftcms.com/renew/abtestcraft', $html);
        } finally {
            $cache->delete('licenseInfo');
            $updates->cacheUpdates([]);
            $cache->delete($updates->cacheKey);
        }

        $this->assertStringNotContainsString('abtc-renewal"', $this->page('tests/index'), 'Not without a newer version');
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * Opens a results link as someone who isn't logged in
     *
     * @return array{status: int, html: string, headers: \yii\web\HeaderCollection}
     */
    private function report(string $token): array
    {
        $user = Craft::$app->getUser();
        $identity = $user->getIdentity();
        $user->setIdentity(null);
        $response = Craft::$app->getResponse();
        $response->setStatusCode(200);
        $response->getHeaders()->removeAll();

        try {
            Craft::$app->getRequest()->setQueryParams(['link' => $token]);
            $controller = new ReportController('report', ABTestCraft::getInstance());
            Craft::$app->controller = $controller;
            $result = $controller->runAction('index');
            $this->assertInstanceOf(Response::class, $result);
            (fn() => $this->prepare())->call($result);

            return ['status' => $result->getStatusCode(), 'html' => (string) $result->content, 'headers' => $result->getHeaders()];
        } finally {
            $user->setIdentity($identity);
        }
    }

    private function results(Test $test): string
    {
        $html = $this->page('tests/results', [], ['testId' => $test->id]);
        $this->assertStringContainsString(htmlspecialchars($test->name), $html);

        return $html;
    }

    /**
     * The results page's verdict headline, as plain text
     */
    private function headline(string $html): string
    {
        $this->assertMatchesRegularExpression('/<h2 id="abtc-verdict-title">(.*?)<\/h2>/s', $html, 'Verdict headline');
        preg_match('/<h2 id="abtc-verdict-title">(.*?)<\/h2>/s', $html, $match);

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($match[1]))));
    }

    /**
     * Runs a control panel action and returns the page HTML
     *
     * @param array<string, mixed> $query Query string parameters
     * @param array<string, mixed> $params Route parameters
     */
    private function page(string $route, array $query = [], array $params = []): string
    {
        Craft::$app->getRequest()->setQueryParams($query);
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

        // The test app is a console request, so controller routes resolve to
        // console controllers: run the web controller directly
        [$controllerId, $actionId] = explode('/', $route, 2);
        $controller = $controllerId === 'plugins'
            ? new PluginsController($controllerId, Craft::$app)
            : new TestsController($controllerId, ABTestCraft::getInstance());
        // Some pages render through Craft::$app->controller (plugin settings)
        Craft::$app->controller = $controller;
        $response = $controller->runAction($actionId, $params);
        $this->assertInstanceOf(Response::class, $response, $route);
        $this->assertSame(200, $response->getStatusCode(), $route);

        // Render the template the way sending the response would
        (fn() => $this->prepare())->call($response);
        $html = (string) $response->content;
        $this->assertStringContainsString('</html>', $html, "{$route} rendered a whole page");

        return $html;
    }

    /**
     * R18-A4: the results page gave the days left for a test judged on purchases that can't be counted any more (the
     * Tests page already left them out)
     */
    public function testNoTimeLeftForATestWhosePurchasesArentCounted(): void
    {
        $plugin = ABTestCraft::getInstance();
        $purchases = $this->createTest(['goals' => [Goal::TYPE_PURCHASE], 'primaryGoalType' => Goal::TYPE_PURCHASE]);
        $forms = $this->createTest(['goals' => [Goal::TYPE_FORM, Goal::TYPE_PURCHASE], 'primaryGoalType' => Goal::TYPE_FORM]);
        $before = $plugin->commerce;
        try {
            foreach ([false => true, true => false] as $installed => $cantReach) {
                $plugin->set('commerce', new class((bool) $installed) extends \livehand\abtestcraft\services\CommerceService {
                    public function __construct(private bool $installed)
                    {
                        parent::__construct();
                    }

                    public function isCommerceInstalled(): bool
                    {
                        return $this->installed;
                    }
                });
                $this->assertSame($cantReach, $plugin->commerce->cantReachResult($purchases));
                $this->assertFalse($plugin->commerce->cantReachResult($forms), 'Its forms are still counted');
            }
        } finally {
            $plugin->set('commerce', $before);
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createTest(array $attributes = []): Test
    {
        [$controlId, $variantId] = array_map('intval', (new Query())
            ->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(2)->column());

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = $attributes['name'] ?? 'Smoke test ' . StringHelper::randomString(6);
        $record->handle = 'smoke' . StringHelper::randomString(8);
        $record->hypothesis = 'A bigger button gets more clicks.';
        $record->variantDescription = 'Bigger button.';
        $record->learnings = $attributes['learnings'] ?? null;
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $attributes['controlEntryId'] ?? $controlId;
        $record->variantType = $attributes['variantType'] ?? Test::VARIANT_TYPE_ENTRY;
        $goals = $attributes['goals'] ?? [Goal::TYPE_FORM];
        $record->goalType = $goals[0];
        $record->primaryGoalType = $attributes['primaryGoalType'] ?? null;
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        $record->winnerVariant = $attributes['winnerVariant'] ?? null;
        $record->serveWinner = $attributes['serveWinner'] ?? false;
        $record->guardrail = isset($attributes['guardrail']) ? array_merge(Test::GUARDRAIL_DEFAULTS, $attributes['guardrail']) : null;
        $record->guardrailMessage = $attributes['guardrailMessage'] ?? null;
        $dates = ['startedAt' => '-10 days', 'endedAt' => null, 'scheduledStartAt' => null, 'scheduledEndAt' => null, 'guardrailTriggeredAt' => null];
        foreach ($dates as $field => $default) {
            $value = array_key_exists($field, $attributes) ? $attributes[$field] : $default;
            $record->$field = $value !== null ? Db::prepareDateForDb(new DateTime($value)) : null;
        }
        $record->save(false);
        $this->testIds[] = (int) $record->id;
        TestVariants::add(
            $record->id,
            array_key_exists('variantEntryId', $attributes) ? $attributes['variantEntryId'] : $variantId,
            $attributes['variantDraftId'] ?? null,
        );

        foreach ($goals as $i => $goalType) {
            $goal = new GoalRecord();
            $goal->testId = $record->id;
            $goal->goalType = $goalType;
            $goal->isEnabled = true;
            $goal->config = $attributes['goalConfig'][$goalType] ?? ($goalType === Goal::TYPE_FORM ? ['mode' => 'smart'] : []);
            $goal->sortOrder = $i;
            $goal->save(false);
        }

        return $this->lastTest();
    }

    private function lastTest(): Test
    {
        $test = ABTestCraft::getInstance()->tests->getTestById(end($this->testIds));
        $this->assertNotNull($test);

        return $test;
    }

    public function testTheListNamesTheMinimumDurationWhenTheSampleIsReached(): void
    {
        $test = $this->createTest(['startedAt' => '-2 days']);
        $this->addStats($test, 25000, 2500, 25000, 3200);
        $list = $this->page('tests/index', ['status' => 'all']);
        $this->assertStringContainsString('100% of the planned sample', $list);
        $this->assertStringContainsString('5 days to reach the minimum duration', $list);
    }

    /**
     * The history of each test in the list was read up to eight times, and its results were worked out again on every
     * view once it had ended: 318 statements with 52 tests
     */
    public function testTheListCostsNoMoreWithMoreTests(): void
    {
        $addOneOfEach = function (): void {
            $ended = ['status' => Test::STATUS_COMPLETED, 'startedAt' => '-40 days', 'endedAt' => '-2 days'];
            foreach ([
                [],
                ['startedAt' => '-30 days'],
                ['status' => Test::STATUS_PAUSED],
                ['status' => Test::STATUS_DRAFT, 'startedAt' => null],
                $ended + ['winnerVariant' => 'variant', 'serveWinner' => true],
                $ended,
            ] as $i => $attributes) {
                $test = $this->createTest($attributes);
                if ($i !== 3) {
                    $i === 0 ? $this->addStats($test, 60, 6, 60, 7) : $this->addStats($test, 25000, 2500, 25000, 3200);
                    $this->addSettingsChange($test, 'Traffic split', '50% variant', '60% variant');
                }
            }
        };
        $request = Craft::$app->getRequest();
        $console = $request->getIsConsoleRequest();
        $list = function () use ($request, $console): array {
            $html = '';
            ABTestCraft::getInstance()->set('stats', StatsService::class);
            ABTestCraft::getInstance()->variants->forget();
            // As on a page view: variants aren't remembered in the console
            $request->setIsConsoleRequest(false);
            try {
                $sent = Statements::ofThePlugin(function () use (&$html): void {
                    $html = $this->page('tests/index', ['status' => 'all']);
                });
            } finally {
                $request->setIsConsoleRequest($console);
                ABTestCraft::getInstance()->variants->forget();
            }

            return [$sent, $html];
        };

        // How each day went is only looked up for a test that has a result and isn't over, and so is who converted by
        // which split if that was changed
        $isPerTest = fn(string $sql): bool => str_contains($sql, 'visitor_goals')
            || (str_contains($sql, 'daily_stats') && !str_contains($sql, 'SUM('));
        $count = function () use ($list, $isPerTest): array {
            $list();
            [$sent, $html] = $list();
            $this->assertStringContainsString('shown to everyone', $html);
            $perTest = array_filter($sent, $isPerTest);

            return [count($perTest), count($sent) - count($perTest), substr_count($html, 'abtc-name')];
        };

        $addOneOfEach();
        [$perTest, $others, $tests] = $count();
        $this->assertSame(4, $perTest);
        $addOneOfEach();
        $addOneOfEach();
        $this->assertSame([12, $others, $tests + 12], $count());
        $this->assertLessThan(15, $others);
    }

    /** So many of the variant's visitors weren't known of when they came */
    private function addMissedVisitors(Test $test, int $visitors): void
    {
        if ($visitors > 0) {
            $this->insertStats($test, (new DateTime())->format('Y-m-d'), 'variant', TrackingService::MISSED, $visitors, 0);
        }
    }

    /**
     * Visitors and converted visitors for each version, spread over the test's
     * days, plus the same conversions under the goal type
     */
    private function addStats(Test $test, int $controlVisitors, int $controlConverted, int $variantVisitors, int $variantConverted, string $goalType = Goal::TYPE_FORM): void
    {
        $days = max(1, (int) ($test->startedAt?->diff(new DateTime())->days ?? 1));
        $totals = [
            Test::VARIANT_CONTROL => [$controlVisitors, $controlConverted],
            Test::VARIANT_VARIANT => [$variantVisitors, $variantConverted],
        ];
        foreach ($totals as $variant => [$visitors, $converted]) {
            for ($day = 0; $day < $days; $day++) {
                $share = fn(int $total) => intdiv($total, $days) + ($day < $total % $days ? 1 : 0);
                $date = (clone $test->startedAt)->modify("+{$day} days")->format('Y-m-d');
                $this->insertStats($test, $date, $variant, null, $share($visitors), $share($converted));
                $this->insertStats($test, $date, $variant, $goalType, 0, $share($converted));
            }
        }
    }

    /**
     * A change to one of its settings in a test's history, a day after it started
     */
    private function addSettingsChange(Test $test, string $label, string $from, string $to): void
    {
        $record = new ActivityRecord();
        $record->testId = (int) $test->id;
        $record->type = Activity::TYPE_SETTINGS;
        $record->data = ['changes' => [['label' => $label, 'from' => $from, 'to' => $to]]];
        $record->eventAt = Db::prepareDateForDb((clone $test->startedAt)->modify('+1 day'));
        $record->save(false);
    }

    /**
     * Counted orders from different buyers of a version, $30 and $70 in turn
     */
    private function addOrders(Test $test, string $variant, int $buyers): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        $rows = [];
        for ($i = 0; $i < $buyers; $i++) {
            $amount = $i % 2 === 0 ? 30.0 : 70.0;
            $rows[] = [$test->id, StringHelper::UUID(), $variant, 'USD', $now, $amount, $amount * 1.2, true, $now, $now, StringHelper::UUID()];
        }
        Db::batchInsert('{{%abtestcraft_orders}}', [
            'testId', 'visitorId', 'variant', 'currency', 'dateOrdered', 'amountNet', 'amountTotal', 'countsAsPurchase',
            'dateCreated', 'dateUpdated', 'uid',
        ], $rows);
    }

    private function addGoalStats(Test $test, string $goalType, int $controlConverted, int $variantConverted): void
    {
        $date = (new DateTime())->format('Y-m-d');
        $this->insertStats($test, $date, Test::VARIANT_CONTROL, $goalType, 0, $controlConverted);
        $this->insertStats($test, $date, Test::VARIANT_VARIANT, $goalType, 0, $variantConverted);
    }

    private function insertStats(Test $test, string $date, string $variant, ?string $goalType, int $visitors, int $converted): void
    {
        $record = new DailyStatsRecord();
        $record->testId = $test->id;
        $record->date = $date;
        $record->variant = $variant;
        $record->goalType = $goalType;
        $record->impressions = $goalType === null ? (int) round($visitors * 1.3) : 0;
        $record->conversions = $converted;
        $record->visitors = $visitors;
        $record->convertedVisitors = $converted;
        $record->save(false);
    }

    /**
     * An element ID that exists (for the foreign key) but isn't an entry
     */
    private function missingElementId(): int
    {
        $id = (new Query())->select(['id'])->from('{{%elements}}')
            ->where(['not', ['type' => Entry::class]])
            ->scalar();
        if (!$id) {
            $this->markTestSkipped('Needs an element that is not an entry');
        }

        return (int) $id;
    }
}
