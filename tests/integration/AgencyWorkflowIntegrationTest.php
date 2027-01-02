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
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\ConsentService;
use livehand\abtestcraft\services\TrackingService;
use livehand\abtestcraft\tests\Support\SlowResults;
use livehand\abtestcraft\tests\Support\StoredResults;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * 1.3.0: the safety guardrail, "When a winner is found", the winner email,
 * scheduling, serving the winner, consent mode and the weekly summary
 */
class AgencyWorkflowIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    private array $originalSettings = [];
    private array $originalCookies = [];

    /** @var array{callback: callable|null, testTo: mixed}|null The mailer before emails were captured */
    private ?array $mailerBefore = null;

    /** @var array<int, string> The bodies of the emails captured */
    private array $sentBodies = [];

    protected function _before(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        foreach ([
            'minimumTestDays', 'significanceThreshold', 'minimumDetectableEffect', 'notificationEmails',
            'sendSignificanceEmail', 'requireConsent', 'consentModeSignal', 'consentCookie',
            'consentCookieName', 'consentCookieValue', 'consentOneTrustGroup',
        ] as $name) {
            $this->originalSettings[$name] = $settings->$name;
        }
        $settings->minimumTestDays = 7;
        $settings->significanceThreshold = 0.95;
        $settings->minimumDetectableEffect = 0.25;
        $settings->notificationEmails = '';
        $this->originalCookies = $_COOKIE;
    }

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            DailyStatsRecord::deleteAll(['testId' => $id]);
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        $this->testIds = [];
        $_COOKIE = $this->originalCookies;
        if ($this->mailerBefore !== null) {
            Craft::$app->getMailer()->callback = $this->mailerBefore['callback'];
            Craft::$app->getConfig()->getGeneral()->testToEmailAddress = $this->mailerBefore['testTo'];
            $this->mailerBefore = null;
        }

        $settings = ABTestCraft::getInstance()->getSettings();
        foreach ($this->originalSettings as $name => $value) {
            $settings->$name = $value;
        }
    }

    // ========================================
    // Safety guardrail
    // ========================================

    public function testGuardrailPausesATestWithAClearLargeDrop(): void
    {
        $test = $this->createTest(['guardrail' => ['enabled' => true]]);
        $this->addStats($test, 2000, 200, 2000, 120); // 10% vs 6%

        $result = ABTestCraft::getInstance()->rules->checkTest($test);

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertStringContainsString('paused by its safety guardrail', (string) $result);
        $this->assertSame(Test::STATUS_PAUSED, $test->status);
        $this->assertNotNull($test->guardrailTriggeredAt);
        $this->assertStringContainsString('40% worse', (string) $test->guardrailMessage);
        $this->assertSame('triggered', ABTestCraft::getInstance()->stats->getSummaryStats($test)['guardrail']['status']);

        // Starting again watches afresh
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($test));
        $this->assertNull($test->guardrailTriggeredAt);
    }

    public function testGuardrailCanEndTheTestInstead(): void
    {
        $test = $this->createTest(['guardrail' => ['enabled' => true, 'action' => Test::GUARDRAIL_END]]);
        $this->addStats($test, 2000, 200, 2000, 120);

        ABTestCraft::getInstance()->rules->checkTest($test);

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_COMPLETED, $test->status);
        $this->assertSame(Test::VARIANT_CONTROL, $test->winnerVariant);
        $this->assertFalse($test->isServingWinner());
    }

    public function testGuardrailWaitsForEnoughData(): void
    {
        $test = $this->createTest(['guardrail' => ['enabled' => true]]);
        $this->addStats($test, 200, 30, 200, 10); // A huge drop, but only 200 visitors

        $this->assertNull(ABTestCraft::getInstance()->rules->checkTest($test));
        $this->assertSame(Test::STATUS_RUNNING, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    public function testGuardrailOffByDefault(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 2000, 200, 2000, 120);

        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertSame(Test::STATUS_RUNNING, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    public function testGuardrailValidation(): void
    {
        $test = new Test(['guardrail' => ['enabled' => true, 'drop' => 2, 'confidence' => 0.8, 'minVisitors' => 10]]);
        $test->validate(['guardrail']);
        $this->assertCount(3, $test->getErrors('guardrail'));

        $test = new Test(['guardrail' => ['enabled' => false, 'drop' => 2]]);
        $this->assertTrue($test->validate(['guardrail']), 'Not validated when off');
    }

    // ========================================
    // When a winner is found
    // ========================================

    public function testWinnerFoundEndsAndServesTheVariant(): void
    {
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE]);
        $this->addStats($test, 3000, 300, 3000, 390); // 10% vs 13%, ready

        ABTestCraft::getInstance()->rules->checkTest($test);

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_COMPLETED, $test->status);
        $this->assertSame(Test::VARIANT_VARIANT, $test->winnerVariant);
        $this->assertTrue($test->isServingWinner());
        $this->assertSame($test->id, ABTestCraft::getInstance()->tests
            ->getServingTestByControlEntryId($test->controlEntryId, $test->siteId)?->id);
    }

    public function testWinnerFoundEndsWithoutServingAWinningControl(): void
    {
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE]);
        $this->addStats($test, 3000, 390, 3000, 300);

        ABTestCraft::getInstance()->rules->checkTest($test);

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::VARIANT_CONTROL, $test->winnerVariant);
        $this->assertFalse($test->isServingWinner(), 'The control already is the page');
    }

    public function testNotifyKeepsTheTestRunningAndEmailsOnce(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'qa@example.com';
        ABTestCraft::getInstance()->getSettings()->sendSignificanceEmail = true;
        $test = $this->createTest();
        $this->addStats($test, 3000, 300, 3000, 390);

        ABTestCraft::getInstance()->rules->checkTest($test);
        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_RUNNING, $test->status);
        $firstSent = $test->significanceNotifiedAt;
        $this->assertNotNull($firstSent, 'Winner email sent');

        // Never again for this test (it used to repeat every hour)
        TestRecord::updateAll(
            ['significanceNotifiedAt' => Db::prepareDateForDb(new DateTime('-2 days'))],
            ['id' => $test->id]
        );
        ABTestCraft::getInstance()->rules->checkTest($test);
        $after = ABTestCraft::getInstance()->tests->getTestById($test->id)->significanceNotifiedAt;
        $this->assertLessThan(new DateTime('-1 day'), $after);
    }

    /**
     * While the email settings are broken (Sendmail with no mail server, an
     * unreachable SMTP host), the winner email is tried once and recorded, not
     * tried again on every check and conversion (the failure is logged)
     */
    public function testAWinnerEmailThatCantBeDeliveredIsntRetried(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'qa@example.com';
        ABTestCraft::getInstance()->getSettings()->sendSignificanceEmail = true;
        $mailer = Craft::$app->getMailer();
        $this->assertInstanceOf(\craft\test\TestMailer::class, $mailer);
        $callbackBefore = $mailer->callback;
        $attempts = 0;
        $mailer->callback = function() use (&$attempts): void {
            $attempts++;
            throw new \Symfony\Component\Mailer\Exception\TransportException('Unable to connect');
        };
        try {
            $test = $this->createTest();
            $this->addStats($test, 3000, 300, 3000, 390);

            ABTestCraft::getInstance()->rules->checkTest($test);
            ABTestCraft::getInstance()->rules->checkTest(ABTestCraft::getInstance()->tests->getTestById($test->id));
            $this->assertNotNull(ABTestCraft::getInstance()->tests->getTestById($test->id)->significanceNotifiedAt);
            $this->assertSame(1, $attempts, 'Tried once');
        } finally {
            $mailer->callback = $callbackBefore;
        }
    }

    /**
     * The winner email is recorded before it's sent: a request stopped while
     * the mail server doesn't answer (a host's time limit) doesn't leave it to
     * be tried again, and stopped again, at every check
     */
    public function testAWinnerEmailIsRecordedBeforeItsSent(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'qa@example.com';
        ABTestCraft::getInstance()->getSettings()->sendSignificanceEmail = true;
        $mailer = Craft::$app->getMailer();
        $this->assertInstanceOf(\craft\test\TestMailer::class, $mailer);
        $callbackBefore = $mailer->callback;
        $test = $this->createTest();
        $this->addStats($test, 3000, 300, 3000, 390);
        $recordedWhenSent = null;
        $mailer->callback = function() use ($test, &$recordedWhenSent): void {
            $recordedWhenSent = (new Query())->select(['significanceNotifiedAt'])
                ->from('{{%abtestcraft_tests}}')->where(['id' => $test->id])->scalar();
        };
        try {
            ABTestCraft::getInstance()->rules->checkTest($test);
        } finally {
            $mailer->callback = $callbackBefore;
        }
        $this->assertNotEmpty($recordedWhenSent, 'Recorded before the mail server was asked');
    }

    /**
     * With no one to email, the winner email waits: someone added to the list
     * later still gets it
     */
    public function testAWinnerEmailWaitsForSomeoneToSendItTo(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = '';
        ABTestCraft::getInstance()->getSettings()->sendSignificanceEmail = true;
        $this->assertFalse(ABTestCraft::getInstance()->notifications->hasRecipients(), 'The email list is empty here');
        $test = $this->createTest();
        $this->addStats($test, 3000, 300, 3000, 390);

        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertNull(ABTestCraft::getInstance()->tests->getTestById($test->id)->significanceNotifiedAt);

        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'qa@example.com';
        ABTestCraft::getInstance()->rules->checkTest(ABTestCraft::getInstance()->tests->getTestById($test->id));
        $this->assertNotNull(ABTestCraft::getInstance()->tests->getTestById($test->id)->significanceNotifiedAt);
    }

    public function testNoAutoStopBeforeTheResultCanBeCalled(): void
    {
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE, 'startedAt' => '-2 days']);
        $this->addStats($test, 3000, 300, 3000, 390);

        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertSame(Test::STATUS_RUNNING, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    // ========================================
    // Scheduling
    // ========================================

    public function testScheduledStart(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-1 minute']);

        $log = ABTestCraft::getInstance()->rules->runSchedules();

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_RUNNING, $test->status);
        $this->assertNull($test->scheduledStartAt);
        $this->assertContains("'{$test->name}' started on schedule.", $log);
    }

    public function testFutureScheduleWaits(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '+1 day']);
        ABTestCraft::getInstance()->rules->runSchedules();
        $this->assertSame(Test::STATUS_DRAFT, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    public function testScheduledStartThatCantHappenIsCleared(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-1 minute', 'goals' => false]);

        ABTestCraft::getInstance()->rules->runSchedules();

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_DRAFT, $test->status);
        $this->assertNull($test->scheduledStartAt, "Cleared, so it isn't retried every minute");
    }

    /**
     * R22-F-9: a draft started after its end time had passed ended a minute later, and an ended test can't start again
     */
    public function testATestWhoseEndHasPassedIsntStarted(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledEndAt' => '-1 hour']);
        $this->assertStringContainsString('end time has already passed', (string) ABTestCraft::getInstance()->tests->startTest($test));
        $this->assertSame(Test::STATUS_DRAFT, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    /**
     * A test planned to start the moment another one on its page ends: starts were made before ends, so its page was
     * still in a running test. It lost its start time, the other one ended, and nothing ran.
     */
    public function testATestCanStartTheMomentAnotherOnItsPageEnds(): void
    {
        $next = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-1 minute']);
        $ending = $this->createTest(['scheduledEndAt' => '-1 minute']);

        ABTestCraft::getInstance()->rules->runSchedules();

        $tests = ABTestCraft::getInstance()->tests;
        $this->assertSame(Test::STATUS_COMPLETED, $tests->getTestById($ending->id)->status);
        $this->assertSame(Test::STATUS_RUNNING, $tests->getTestById($next->id)->status);
    }

    /**
     * The test that has to end first is being changed by someone at that moment: the start waits for it, and isn't
     * given up as it is for a page in a test that goes on
     */
    public function testAStartWaitsForAnEndOnItsPageThatCouldntBeMadeYet(): void
    {
        $next = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-1 minute']);
        $ending = $this->createTest(['scheduledEndAt' => '-1 minute']);
        $rules = ABTestCraft::getInstance()->rules;
        $tests = ABTestCraft::getInstance()->tests;

        $lock = "abtestcraft-test-{$ending->id}";
        $this->assertTrue(Craft::$app->getMutex()->acquire($lock));
        try {
            $rules->runSchedules();
        } finally {
            Craft::$app->getMutex()->release($lock);
        }
        $this->assertSame(Test::STATUS_RUNNING, $tests->getTestById($ending->id)->status);
        $this->assertNotNull($tests->getTestById($next->id)->scheduledStartAt, 'Still to start');

        $rules->runSchedules();
        $this->assertSame(Test::STATUS_COMPLETED, $tests->getTestById($ending->id)->status);
        $this->assertSame(Test::STATUS_RUNNING, $tests->getTestById($next->id)->status);
    }

    /**
     * A paused test whose planned resume and end have both passed (the checks had stopped for a while) just ends,
     * without an email first that it couldn't start
     */
    public function testAPausedTestWhoseResumeAndEndHavePassedJustEnds(): void
    {
        $this->captureEmails();
        $test = $this->createTest([
            'status' => Test::STATUS_PAUSED,
            'scheduledStartAt' => '-2 hours',
            'scheduledEndAt' => '-1 hour',
        ]);

        $log = ABTestCraft::getInstance()->rules->runSchedules();

        $this->assertSame(Test::STATUS_COMPLETED, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
        $this->assertSame(["'{$test->name}' ended on schedule."], $log);
        $this->assertCount(1, $this->sentBodies);
        $this->assertStringContainsString('ended on schedule', $this->sentBodies[0]);
    }

    /**
     * Someone gives a test a later end time just as it's due: the check had read the old one and ended it for good
     */
    public function testATestGivenALaterEndTimeMeanwhileIsntEnded(): void
    {
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['scheduledEndAt' => '-1 minute']);

        $log = SlowResults::during(fn() => $plugin->rules->runSchedules(), function () use ($test, $plugin): void {
            $edited = $plugin->tests->getTestById($test->id);
            $edited->scheduledEndAt = new DateTime('+7 days');
            $this->assertTrue($plugin->tests->saveSettings($edited));
        });

        $this->assertSame([], $log);
        $stored = $plugin->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_RUNNING, $stored->status);
        $this->assertGreaterThan(new DateTime('+6 days'), $stored->scheduledEndAt);
    }

    /**
     * Likewise "When a winner is found", changed (or the test paused) while its results are worked out
     */
    public function testAWinnerRuleChangedMeanwhileDoesntEndTheTest(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach ([
            Test::STATUS_RUNNING => function (Test $edited) use ($plugin): bool {
                $edited->whenWinnerFound = Test::WINNER_NOTIFY;
                return $plugin->tests->saveSettings($edited);
            },
            Test::STATUS_PAUSED => fn(Test $edited) => $plugin->tests->pauseTest($edited),
        ] as $status => $change) {
            $test = $this->createTest(['whenWinnerFound' => Test::WINNER_END]);
            $this->addStats($test, 3000, 300, 3000, 390);

            $result = SlowResults::during(
                fn() => $plugin->rules->checkTest($test),
                fn() => $this->assertTrue($change($plugin->tests->getTestById($test->id))),
            );

            $this->assertNull($result);
            $this->assertSame($status, $plugin->tests->getTestById($test->id)->status);
        }
    }

    /**
     * Or as the test is due to end: it was ended by the old rule, its winner shown to everyone after someone had just
     * chosen that it shouldn't be. The next check ends it, by the new one.
     */
    public function testAScheduledEndGoesByARuleChangedMeanwhile(): void
    {
        $this->captureEmails();
        $plugin = ABTestCraft::getInstance();
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE, 'scheduledEndAt' => '-1 minute']);
        $this->addStats($test, 3000, 300, 3000, 390);
        $stored = fn(): Test => $plugin->tests->getTestById($test->id);

        $log = SlowResults::during(fn() => $plugin->rules->runSchedules(), function () use ($stored, $plugin): void {
            $edited = $stored();
            $edited->whenWinnerFound = Test::WINNER_NOTIFY;
            $this->assertTrue($plugin->tests->saveSettings($edited));
        });
        $this->assertSame([], $log);
        $this->assertSame(Test::STATUS_RUNNING, $stored()->status);
        $this->assertCount(0, $this->sentBodies);

        $plugin->rules->runSchedules();
        $this->assertSame(
            [Test::STATUS_COMPLETED, Test::VARIANT_VARIANT, false],
            [$stored()->status, $stored()->winnerVariant, $stored()->serveWinner]
        );
        $this->assertCount(1, $this->sentBodies);
    }

    /**
     * Someone saving a later start time, or starting the test by hand, as its start is due: the check waits for them,
     * then has nothing left to do (it started the test now, or emailed that it couldn't start)
     */
    public function testATestGivenALaterStartTimeMeanwhileIsntStarted(): void
    {
        $this->captureEmails();
        $plugin = ABTestCraft::getInstance();
        $mutexBefore = Craft::$app->getMutex();
        $draft = ['status' => Test::STATUS_DRAFT, 'startedAt' => null, 'scheduledStartAt' => '-1 minute'];
        foreach ([
            Test::STATUS_DRAFT => fn(int $id) => TestRecord::updateAll(
                ['scheduledStartAt' => Db::prepareDateForDb(new DateTime('+1 day'))],
                ['id' => $id],
            ),
            Test::STATUS_RUNNING => fn(int $id) => TestRecord::updateAll(
                ['status' => Test::STATUS_RUNNING, 'scheduledStartAt' => null],
                ['id' => $id],
            ),
        ] as $status => $change) {
            $test = $this->createTest($draft);
            // (what the request that held the lock did, seen once it's let go)
            $mutex = new class extends \yii\mutex\Mutex {
                public ?\Closure $holder = null;

                protected function acquireLock($name, $timeout = 0): bool
                {
                    $holder = $this->holder;
                    $this->holder = null;
                    $holder && $holder();

                    return true;
                }

                protected function releaseLock($name): bool
                {
                    return true;
                }
            };
            $mutex->holder = fn() => $change((int) $test->id);
            Craft::$app->set('mutex', $mutex);
            try {
                $log = $plugin->rules->runSchedules();
            } finally {
                Craft::$app->set('mutex', $mutexBefore);
            }

            $this->assertSame([], $log);
            $stored = $plugin->tests->getTestById($test->id);
            $this->assertSame($status, $stored->status);
            $this->assertSame($status === Test::STATUS_DRAFT, $stored->scheduledStartAt !== null);
        }
        $this->assertSame([], $this->sentBodies);
    }

    public function testScheduledEndRecordsAWinnerAndServesIt(): void
    {
        $test = $this->createTest(['scheduledEndAt' => '-1 minute', 'whenWinnerFound' => Test::WINNER_SERVE]);
        $this->addStats($test, 3000, 300, 3000, 390);
        $this->captureEmails();

        ABTestCraft::getInstance()->rules->runSchedules();

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_COMPLETED, $test->status);
        $this->assertSame(Test::VARIANT_VARIANT, $test->winnerVariant);
        $this->assertTrue($test->isServingWinner());
        $this->assertStringContainsString('Judged on: ', $this->sentBodies[0]);
        $this->assertStringContainsString('(Variant: +30% against the original)', $this->sentBodies[0]);
    }

    public function testScheduledEndWithoutACallableResult(): void
    {
        $test = $this->createTest(['scheduledEndAt' => '-1 minute', 'startedAt' => '-2 days']);
        $this->addStats($test, 300, 30, 300, 39);

        ABTestCraft::getInstance()->rules->runSchedules();

        $test = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_COMPLETED, $test->status);
        $this->assertNull($test->winnerVariant);
    }

    public function testScheduleValidation(): void
    {
        $test = new Test(['scheduledStartAt' => new DateTime('+2 days'), 'scheduledEndAt' => new DateTime('+1 day')]);
        $test->validate(['scheduledEndAt']);
        $this->assertNotEmpty($test->getErrors('scheduledEndAt'));
    }

    // ========================================
    // Serving the winner
    // ========================================

    public function testServingAWinnerBlocksAnotherTestOnThePage(): void
    {
        $serving = $this->createTest(['status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT, 'serveWinner' => true]);
        $next = $this->createTest(['status' => Test::STATUS_DRAFT, 'controlEntryId' => $serving->controlEntryId]);

        $this->assertStringContainsString('showing the winner', (string) ABTestCraft::getInstance()->tests->startTest($next));

        $this->assertTrue(ABTestCraft::getInstance()->tests->setServeWinner($serving, false));
        $this->assertNull(ABTestCraft::getInstance()->tests->getServingTestByControlEntryId($serving->controlEntryId, $serving->siteId));
        $this->assertTrue(ABTestCraft::getInstance()->tests->startTest($next));
    }

    /**
     * A paused test ended with "show it to everyone" while another test runs on its page: it was said to be shown, and
     * visitors got the other test. Refused like showing it later, and nothing changes.
     */
    public function testAWinnerIsntShownOnAPageInAnotherRunningTest(): void
    {
        $tests = ABTestCraft::getInstance()->tests;
        $paused = $this->createTest(['name' => 'Paused one', 'status' => Test::STATUS_PAUSED]);
        $running = $this->createTest(['name' => 'Running one']);

        $this->assertFalse($tests->completeTest($paused, Test::VARIANT_VARIANT, true));
        $this->assertStringContainsString('the running test "Running one"', (string) $paused->getFirstError('status'));
        $this->assertStringContainsString('without showing its winner', (string) $paused->getFirstError('status'));
        $this->assertSame(Test::STATUS_PAUSED, $tests->getTestById($paused->id)->status);

        // Without showing it, or once the page is free
        $other = $this->createTest(['status' => Test::STATUS_PAUSED]);
        $this->assertTrue($tests->completeTest($other, Test::VARIANT_VARIANT));
        $this->assertTrue($tests->pauseTest($running));
        $paused = $tests->getTestById($paused->id);
        $this->assertTrue($tests->completeTest($paused, Test::VARIANT_VARIANT, true));
        $this->assertTrue($tests->getTestById($paused->id)->isServingWinner());
    }

    /**
     * A test that ends by itself ends all the same, and its email says why its winner isn't shown
     */
    public function testATestEndsByItselfWhenItsWinnerCantBeShown(): void
    {
        $this->captureEmails();
        $plugin = ABTestCraft::getInstance();
        $this->createTest(['name' => 'Running one']);
        $why = "The test is set to show its winner to everyone, but that wasn't possible. This page or a page above or "
            . 'below it is already part of the running test "Running one".';

        // On schedule, while paused
        $scheduled = $this->createTest([
            'status' => Test::STATUS_PAUSED,
            'scheduledEndAt' => '-1 minute',
            'whenWinnerFound' => Test::WINNER_SERVE,
        ]);
        $this->addStats($scheduled, 3000, 300, 3000, 390);
        $plugin->rules->runSchedules();

        // By "When a winner is found" (its page was moved below the other test's since it started, say)
        $found = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE]);
        $this->addStats($found, 3000, 300, 3000, 390);
        $plugin->rules->checkTest($found);

        $this->assertCount(2, $this->sentBodies);
        foreach ([$scheduled, $found] as $i => $test) {
            $stored = $plugin->tests->getTestById($test->id);
            $this->assertSame(Test::STATUS_COMPLETED, $stored->status);
            $this->assertSame(Test::VARIANT_VARIANT, $stored->winnerVariant);
            $this->assertFalse($stored->isServingWinner());
            $this->assertStringContainsString($why, $this->sentBodies[$i]);
        }
    }

    public function testOnlyAWinningVariantCanBeServed(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_CONTROL]);
        $this->assertIsString(ABTestCraft::getInstance()->tests->setServeWinner($test, true));
    }

    // ========================================
    // Consent
    // ========================================

    public function testConsentSources(): void
    {
        $consent = ABTestCraft::getInstance()->consent;
        $settings = ABTestCraft::getInstance()->getSettings();
        $_COOKIE = [];

        $settings->requireConsent = false;
        $this->assertTrue($consent->hasConsent(), 'Not required');

        $settings->requireConsent = true;
        $settings->consentCookie = 'auto';
        $this->assertFalse($consent->hasConsent(), 'No signal yet');

        $_COOKIE = [ConsentService::CONSENT_COOKIE => '1'];
        $this->assertTrue($consent->hasConsent(), 'Google Consent Mode / setConsent(true)');

        $_COOKIE = ['CookieConsent' => "{stamp:'x',necessary:true,preferences:false,statistics:true,marketing:false}"];
        $this->assertTrue($consent->hasConsent(), 'Cookiebot');
        $_COOKIE = ['CookieConsent' => "{stamp:'x',necessary:true,statistics:false}"];
        $this->assertFalse($consent->hasConsent(), 'Cookiebot, declined');

        $_COOKIE = ['cookieyes-consent' => 'consentid:abc,consent:yes,action:yes,necessary:yes,analytics:yes'];
        $this->assertTrue($consent->hasConsent(), 'CookieYes');
        $_COOKIE = ['cmplz_statistics' => 'allow'];
        $this->assertTrue($consent->hasConsent(), 'Complianz');
        $_COOKIE = ['OptanonConsent' => 'isGpcEnabled=0&groups=C0001%3A1%2CC0002%3A1%2CC0004%3A0'];
        $this->assertTrue($consent->hasConsent(), 'OneTrust');
        $_COOKIE = ['OptanonConsent' => 'isGpcEnabled=0&groups=C0001%3A1%2CC0002%3A0%2CC00021%3A1'];
        $this->assertFalse($consent->hasConsent(), 'OneTrust, performance declined (and C00021 is a different group)');
        $settings->consentOneTrustGroup = 'C0005';
        $_COOKIE = ['OptanonConsent' => 'groups=C0001:1,C0005:1'];
        $this->assertTrue($consent->hasConsent(), 'OneTrust, custom group ID');
        $settings->consentOneTrustGroup = 'C0002';

        $_COOKIE = ['CookieConsent' => '-1'];
        $this->assertTrue($consent->hasConsent(), 'Cookiebot: consent not required in this region');
        $_COOKIE = ['cmplz_rt_statistics' => 'allow'];
        $this->assertTrue($consent->hasConsent(), 'Complianz on a multisite root');
        $_COOKIE = ['cmplz_statistics' => 'deny'];
        $this->assertFalse($consent->hasConsent(), 'Complianz, declined');
        $_COOKIE = ['cookieyes-consent' => 'consentid:abc,consent:yes,analytics:no,advertisement:yes'];
        $this->assertFalse($consent->hasConsent(), 'CookieYes, analytics declined');
        $_COOKIE = ['cc_cookie' => rawurlencode('{"categories":["necessary","analytics"],"revision":0}')];
        $this->assertTrue($consent->hasConsent(), 'CookieConsent (orestbida)');
        $_COOKIE = ['cc_cookie' => '{"categories":["necessary"]}'];
        $this->assertFalse($consent->hasConsent(), 'CookieConsent, analytics declined');

        // An explicit no wins over a stale banner cookie
        $_COOKIE = ['cmplz_statistics' => 'allow', ConsentService::CONSENT_COOKIE => '0'];
        $this->assertFalse($consent->hasConsent(), 'Withdrawn');

        $settings->consentCookie = 'custom';
        $settings->consentCookieName = 'my_consent';
        $settings->consentCookieValue = 'stats=1';
        $_COOKIE = ['my_consent' => 'ads=0;stats=1'];
        $this->assertTrue($consent->hasConsent(), 'Custom');

        $settings->consentCookie = 'none';
        $_COOKIE = ['cmplz_statistics' => 'allow'];
        $this->assertFalse($consent->hasConsent(), 'Banner cookies not used');
    }

    /**
     * R13-C1: only a "no" withdraws. No record of a choice (Safari deletes cookies set by JavaScript after 7
     * days, a banner's defaults stored before the visitor chooses) isn't one: their cookies stay, and they
     * still aren't counted until a choice arrives.
     */
    public function testOnlyANoWithdrawsConsent(): void
    {
        $consent = ABTestCraft::getInstance()->consent;
        $settings = ABTestCraft::getInstance()->getSettings();
        $settings->requireConsent = true;
        $settings->consentCookie = 'auto';

        $cases = [
            'No record at all' => [[], false],
            'CookieYes defaults, no choice yet' => [['cookieyes-consent' => 'consentid:abc,consent:no,action:,analytics:no'], false],
            'OneTrust, no interaction yet' => [['OptanonConsent' => 'isGpcEnabled=0&interactionCount=0&groups=C0001:1,C0002:0'], false],
            'Own cookie: no' => [[ConsentService::CONSENT_COOKIE => '0'], true],
            'Cookiebot, declined' => [['CookieConsent' => "{stamp:'x',necessary:true,statistics:false}"], true],
            'Complianz, declined' => [['cmplz_statistics' => 'deny'], true],
            'CookieYes, chose without analytics' => [['cookieyes-consent' => 'consentid:abc,consent:yes,action:yes,analytics:no'], true],
            'OneTrust, chose without performance' => [['OptanonConsent' => 'interactionCount=1&groups=C0001:1,C0002:0'], true],
            'CookieConsent, declined' => [['cc_cookie' => '{"categories":["necessary"]}'], true],
            'Granted' => [['cmplz_statistics' => 'allow'], false],
        ];
        foreach ($cases as $label => [$cookies, $withdrawn]) {
            $_COOKIE = $cookies;
            $this->assertSame($withdrawn, $consent->hasWithdrawnConsent(), $label);
        }

        $settings->consentCookie = 'custom';
        $settings->consentCookieName = 'my_consent';
        $settings->consentCookieValue = 'stats=1';
        $_COOKIE = ['my_consent' => 'stats=0'];
        $this->assertTrue($consent->hasWithdrawnConsent(), 'Custom, without the value');
        $_COOKIE = [];
        $this->assertFalse($consent->hasWithdrawnConsent(), 'Custom, no cookie');

        // Their cookies stay without a record, and go with a no
        $settings->consentCookie = 'none';
        $_COOKIE = ['_abtestcraft_vid' => '6f1c0a3e-1111-4222-8333-944455556666'];
        $consent->removeCookiesWithoutConsent();
        $this->assertArrayHasKey('_abtestcraft_vid', $_COOKIE, 'Kept');
        $_COOKIE[ConsentService::CONSENT_COOKIE] = '0';
        $consent->removeCookiesWithoutConsent();
        $this->assertArrayNotHasKey('_abtestcraft_vid', $_COOKIE, 'Removed after a no');
    }

    /**
     * R15-C1: PHP stores a cookie whose name has a dot in it under an underscore, so a custom consent cookie named
     * site.consent never granted consent on the server (the page script read it). R15-C2: a "yes" recorded from
     * Consent Mode or setConsent() won over a banner cookie that later recorded a "no".
     */
    public function testACustomCookieWithADotAndABannersLaterNo(): void
    {
        $consent = ABTestCraft::getInstance()->consent;
        $settings = ABTestCraft::getInstance()->getSettings();
        $settings->requireConsent = true;

        $settings->consentCookie = 'custom';
        $settings->consentCookieName = 'site.consent';
        $settings->consentCookieValue = 'stats';
        $_COOKIE = ['site_consent' => 'stats'];
        $this->assertTrue($consent->hasConsent(), 'A dotted name, as PHP stores it');
        $_COOKIE = ['site_consent' => 'none'];
        $this->assertTrue($consent->hasWithdrawnConsent(), 'A dotted name, without the value');

        $settings->consentCookie = 'auto';
        $_COOKIE = [ConsentService::CONSENT_COOKIE => '1'];
        $this->assertTrue($consent->hasConsent(), 'A yes, no banner cookie');
        $_COOKIE = [ConsentService::CONSENT_COOKIE => '1', 'cmplz_statistics' => 'allow'];
        $this->assertTrue($consent->hasConsent(), 'A yes, and the banner agrees');
        $_COOKIE = [ConsentService::CONSENT_COOKIE => '1', 'cmplz_statistics' => 'deny', '_abtestcraft_vid' => 'x'];
        $this->assertFalse($consent->hasConsent(), 'The banner now says no');
        $this->assertTrue($consent->hasWithdrawnConsent());
        $consent->removeCookiesWithoutConsent();
        $this->assertSame(['cmplz_statistics' => 'deny'], $_COOKIE, 'The overruled yes goes with the tracking cookies');

        $settings->consentCookie = 'none';
        $_COOKIE = [ConsentService::CONSENT_COOKIE => '1', 'cmplz_statistics' => 'deny'];
        $this->assertTrue($consent->hasConsent(), 'Banner cookies not used');
    }

    public function testConsentScript(): void
    {
        $consent = ABTestCraft::getInstance()->consent;
        $settings = ABTestCraft::getInstance()->getSettings();

        $settings->requireConsent = false;
        $this->assertSame('', $consent->getConsentScript());

        $settings->requireConsent = true;
        $settings->consentModeSignal = 'analytics_storage';
        $script = $consent->getConsentScript();
        $this->assertStringContainsString('"analytics_storage"', $script);
        $this->assertStringContainsString('_abtestcraft_consent', $script);
        $this->assertStringContainsString('setConsent', $script);
    }

    public function testVisitorsWithoutConsentAreExcluded(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $settings->requireConsent = true;
        $settings->consentCookie = 'none';
        $_COOKIE = [];

        $filter = new \livehand\abtestcraft\services\VisitorFilterService();
        $this->assertTrue($filter->shouldExcludeRequest());
    }

    // ========================================
    // Weekly summary
    // ========================================

    public function testWeeklySummaryListsTests(): void
    {
        $running = $this->createTest(['name' => 'Summary running test']);
        $this->addStats($running, 500, 50, 500, 60);
        $this->createTest(['name' => 'Summary ended test', 'status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT, 'endedAt' => '-1 day']);
        $won = $this->createTest(['name' => 'Summary won test', 'status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT, 'endedAt' => '-1 day']);
        $this->addStats($won, 30000, 3000, 30000, 3900);
        $stopped = $this->createTest(['name' => 'Summary stopped test', 'status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_CONTROL, 'endedAt' => '-1 day']);
        Db::update('{{%abtestcraft_tests}}', [
            'guardrailTriggeredAt' => Db::prepareDateForDb(new DateTime('-1 day')),
            'guardrail' => ['enabled' => true, 'action' => Test::GUARDRAIL_END],
        ], ['id' => $stopped->id]);

        $summary = (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary();

        $this->assertStringContainsString('Summary running test (running, day 10)', $summary);
        $this->assertStringContainsString('Original 10% of 500 visitors', $summary);
        // Chosen by hand, with nobody in it (R23-JW: "Variant won" at 14% of the planned sample)
        $this->assertStringContainsString("Summary ended test: Variant was chosen as the winner, ended before a result could be called\n", $summary);
        $this->assertStringContainsString("Summary won test: Variant won\n", $summary);
        $this->assertStringContainsString("Summary stopped test: ended by the safety guardrail, Original kept\n", $summary);
    }

    /**
     * Monday mornings (site time), once that day, only when switched on and
     * an address is set
     */
    public function testWeeklySummaryTiming(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $notifications = ABTestCraft::getInstance()->notifications;
        $state = ABTestCraft::getInstance()->state;
        $zone = new \DateTimeZone(Craft::$app->getTimeZone());
        $originalWeekly = $settings->sendWeeklySummary;
        $originalState = $state->get('weeklySummarySentOn');
        // The Emails page's switch wins over the setting: leave it unset here
        // (it may be set on this database), so the setting decides
        $originalSwitch = $state->get('emailWeeklySummary');
        Db::delete('{{%abtestcraft_state}}', ['key' => 'emailWeeklySummary']);

        $this->createTest(['name' => 'Weekly timing test']);
        $monday9 = new DateTime('2030-01-07 09:00', $zone); // a Monday
        $monday7 = new DateTime('2030-01-07 07:59', $zone);
        $tuesday = new DateTime('2030-01-08 09:00', $zone);

        try {
            $settings->sendWeeklySummary = false;
            $settings->notificationEmails = 'qa@example.com';
            $state->set('weeklySummarySentOn', '2000-01-01');
            $this->assertFalse($notifications->sendWeeklySummaryIfDue($monday9), 'Off by default');

            $settings->sendWeeklySummary = true;
            $settings->notificationEmails = '';
            $this->assertFalse($notifications->sendWeeklySummaryIfDue($monday9), 'No address');

            $settings->notificationEmails = 'qa@example.com';
            $this->assertFalse($notifications->sendWeeklySummaryIfDue($monday7), 'Before 8am');
            $this->assertFalse($notifications->sendWeeklySummaryIfDue($tuesday), 'Not Monday');
            $this->assertTrue($notifications->sendWeeklySummaryIfDue($monday9), 'Monday 9am');
            $this->assertSame('2030-01-07', $state->get('weeklySummarySentOn'));
            $this->assertFalse($notifications->sendWeeklySummaryIfDue($monday9), 'Once that day');
        } finally {
            $settings->sendWeeklySummary = $originalWeekly;
            $state->set('weeklySummarySentOn', $originalState ?? '');
            if ($originalSwitch !== null) {
                $state->set('emailWeeklySummary', $originalSwitch);
            }
        }
    }

    /**
     * Someone whose account is set to a far-away time zone (Craft uses it for
     * their control panel requests): the weekly summary's Monday, the stats
     * days and diagnostics still follow the site's clock
     */
    public function testTheSitesClockWhateverThePersonsTimeZone(): void
    {
        $siteZone = SiteTime::zone();
        $own = $siteZone->getOffset(new DateTime()) >= 0 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati'; // -11 or +14
        $settings = ABTestCraft::getInstance()->getSettings();
        $notifications = ABTestCraft::getInstance()->notifications;
        $state = ABTestCraft::getInstance()->state;
        $originalWeekly = $settings->sendWeeklySummary;
        $originalEmails = $settings->notificationEmails;
        $originalState = $state->get('weeklySummarySentOn');
        $originalSwitch = $state->get('emailWeeklySummary');
        Db::delete('{{%abtestcraft_state}}', ['key' => 'emailWeeklySummary']);
        $this->createTest(['name' => 'Time zone test']);
        $originalZone = Craft::$app->getTimeZone();

        try {
            Craft::$app->setTimeZone($own);
            $this->assertSame($siteZone->getName(), SiteTime::zone()->getName());

            // Late on the site's Sunday is already Monday (or still Sunday) elsewhere: the site's date counts
            $lateSunday = new DateTime('2030-01-06 23:30', $siteZone);
            $this->assertSame('2030-01-06', TrackingService::statsDate($lateSunday));

            $settings->sendWeeklySummary = true;
            $settings->notificationEmails = 'qa@example.com';
            $state->set('weeklySummarySentOn', '2000-01-01');
            $this->assertFalse($notifications->sendWeeklySummaryIfDue($lateSunday), 'Sunday on the site');
            $this->assertTrue($notifications->sendWeeklySummaryIfDue(new DateTime('2030-01-07 09:00', $siteZone)), 'Monday 9am on the site');
            $this->assertSame('2030-01-07', $state->get('weeklySummarySentOn'));

            $this->assertStringContainsString("- Time zone: {$siteZone->getName()} (yours: {$own})", ABTestCraft::getInstance()->diagnostics->build());

            // The dates beside the day count ("Ran 8 days, Dec 1 to Dec 9") are the site's days too
            $this->assertSame($siteZone->getName(), (new \livehand\abtestcraft\variables\ABTestCraftVariable())->getSiteTimeZone());
            $lateStart = new DateTime('2030-01-06 23:30', $siteZone);
            $this->assertSame('Jan 6', trim(Craft::$app->getView()->renderString(
                "{{ d|date('M j', craft.abtestcraft.siteTimeZone) }}",
                ['d' => $lateStart],
            )));
            // As is the day the breakdown's groups are counted from
            $since = $state->get(\livehand\abtestcraft\services\SegmentsService::SINCE_STATE_KEY);
            try {
                $state->set(\livehand\abtestcraft\services\SegmentsService::SINCE_STATE_KEY, '2030-01-07');
                $test = $this->createTest(['name' => 'Breakdown since']);
                $test->startedAt = $lateStart;
                $breakdownSince = ABTestCraft::getInstance()->segments->getBreakdownSince($test);
                $this->assertNotNull($breakdownSince);
                $this->assertSame('2030-01-07 00:00', SiteTime::at($breakdownSince)->format('Y-m-d H:i'));
            } finally {
                if ($since !== null) {
                    $state->set(\livehand\abtestcraft\services\SegmentsService::SINCE_STATE_KEY, $since);
                } else {
                    Db::delete('{{%abtestcraft_state}}', ['key' => \livehand\abtestcraft\services\SegmentsService::SINCE_STATE_KEY]);
                }
            }
        } finally {
            Craft::$app->setTimeZone($originalZone);
            $settings->sendWeeklySummary = $originalWeekly;
            $settings->notificationEmails = $originalEmails;
            $state->set('weeklySummarySentOn', $originalState ?? '');
            if ($originalSwitch !== null) {
                $state->set('emailWeeklySummary', $originalSwitch);
            }
        }
    }

    /**
     * Child pages of a page showing a winner find that test
     */
    public function testChildPagesOfAServedWinner(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT, 'serveWinner' => true]);
        $childId = (int) (new Query())->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->offset(2)->limit(1)->scalar();
        Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_test_descendants}}', [
            'testId' => $test->id,
            'controlEntryId' => $test->controlEntryId,
            'descendantEntryId' => $childId,
            'variantAncestorId' => $test->getFirstVariant()->entryId,
            'depth' => 1,
            'siteId' => $test->siteId,
            'dateCreated' => Db::prepareDateForDb(new DateTime()),
            'dateUpdated' => Db::prepareDateForDb(new DateTime()),
            'uid' => StringHelper::UUID(),
        ])->execute();

        $cascade = ABTestCraft::getInstance()->cascade;
        try {
            $this->assertNull($cascade->getCascadeInfo($childId, $test->siteId), 'Not a running test');
            $info = $cascade->getCascadeInfo($childId, $test->siteId, true);
            $this->assertSame($test->id, $info['testId'] ?? null);
            $this->assertSame($test->getFirstVariant()->entryId, $info['variantAncestorId'] ?? null);

            ABTestCraft::getInstance()->tests->setServeWinner($test, false);
            $this->assertNull($cascade->getCascadeInfo($childId, $test->siteId, true), 'Stopped showing it');
        } finally {
            Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_test_descendants}}', ['testId' => $test->id])->execute();
        }
    }

    // ========================================
    // Edge cases
    // ========================================

    /**
     * Restoring a test that was showing its winner doesn't show it again
     * silently (another test may run on the page now)
     */
    public function testRestoringAServedWinnerDoesNotServeIt(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT, 'serveWinner' => true]);
        $tests = ABTestCraft::getInstance()->tests;

        $this->assertTrue($tests->deleteTest($test));
        $this->assertNull($tests->getServingTestByControlEntryId($test->controlEntryId, $test->siteId), 'Not served from the trash');

        $trashed = $tests->getTestById($test->id);
        $this->assertTrue($tests->restoreTest($trashed));
        $restored = $tests->getTestById($test->id);
        $this->assertFalse($restored->isServingWinner());
        $this->assertSame(Test::VARIANT_VARIANT, $restored->winnerVariant, 'The result is kept');
        $this->assertTrue($tests->setServeWinner($restored, true));
    }

    public function testPausingClearsAPastStartTimeButKeepsAFutureOne(): void
    {
        $tests = ABTestCraft::getInstance()->tests;

        $past = $this->createTest(['scheduledStartAt' => '-1 hour']);
        $this->assertTrue($tests->pauseTest($past));
        $this->assertNull($tests->getTestById($past->id)->scheduledStartAt, "Would restart at the next check");
        ABTestCraft::getInstance()->rules->runSchedules();
        $this->assertSame(Test::STATUS_PAUSED, $tests->getTestById($past->id)->status);

        $future = $this->createTest(['scheduledStartAt' => '+1 day']);
        $this->assertTrue($tests->pauseTest($future));
        $this->assertNotNull($tests->getTestById($future->id)->scheduledStartAt, 'A planned resume');
    }

    public function testASecondPauseSaysWhy(): void
    {
        // R13 J4: pausing a paused test (a double click, or two people at once) said only "Could not pause test."
        $tests = ABTestCraft::getInstance()->tests;
        $test = $this->createTest();
        $this->assertTrue($tests->pauseTest($test));
        $again = $tests->getTestById($test->id);
        $this->assertFalse($tests->pauseTest($again));
        $this->assertSame('This test is already paused.', $again->getFirstError('status'));
    }

    public function testGuardrailSwitchedOnMidTestActsAtTheNextCheck(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 2000, 200, 2000, 120);
        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertSame(Test::STATUS_RUNNING, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);

        $test->guardrail = ['enabled' => true];
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertSame(Test::STATUS_PAUSED, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    public function testWinnerRuleChangedMidTestAppliesAtTheNextCheck(): void
    {
        $test = $this->createTest();
        $this->addStats($test, 3000, 300, 3000, 390);
        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertSame(Test::STATUS_RUNNING, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);

        $test->whenWinnerFound = Test::WINNER_SERVE;
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test));
        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertTrue(ABTestCraft::getInstance()->tests->getTestById($test->id)->isServingWinner());
    }

    // ========================================
    // What emails say
    // ========================================

    /**
     * Visitor counts in the guardrail's message have thousands separators
     */
    public function testGuardrailMessageSeparatesThousands(): void
    {
        $test = $this->createTest(['guardrail' => ['enabled' => true]]);
        $this->addStats($test, 20000, 2000, 20000, 1200);

        ABTestCraft::getInstance()->rules->checkTest($test);

        $message = (string) ABTestCraft::getInstance()->tests->getTestById($test->id)->guardrailMessage;
        $this->assertStringContainsString('of 20,000 visitors, against 10% of 20,000)', $message);
    }

    /**
     * R23-H7: "applied automatically" for a test that was only ended, with everyone back on the original
     */
    public function testTheEmailSaysWhatWasDoneWithTheWinner(): void
    {
        foreach ([Test::WINNER_END => 'ended automatically', Test::WINNER_SERVE => 'applied automatically'] as $rule => $says) {
            $this->captureEmails();
            $this->sentBodies = [];
            $test = $this->createTest(['whenWinnerFound' => $rule]);
            $this->addStats($test, 3000, 300, 3000, 390);
            ABTestCraft::getInstance()->rules->checkTest($test);
            $this->assertCount(1, $this->sentBodies);
            $this->assertStringContainsString("has a winner, " . ($rule === Test::WINNER_END ? 'so' : 'and') . " it was {$says}", $this->sentBodies[0]);
        }
    }

    /**
     * A test ended on schedule before its planned sample says how big that
     * sample was, with thousands separators
     */
    public function testScheduledEndEmailSeparatesThousands(): void
    {
        $this->captureEmails();
        $test = $this->createTest(['scheduledEndAt' => '-1 minute', 'startedAt' => '-2 days']);
        $this->addStats($test, 300, 30, 300, 39);

        ABTestCraft::getInstance()->rules->runSchedules();

        $this->assertNotEmpty($this->sentBodies);
        $this->assertMatchesRegularExpression(
            '/its planned sample \(\d{1,3}(,\d{3})+ visitors per version\)/',
            $this->sentBodies[0]
        );
    }

    /**
     * R21-S1: visitors not split as the test is set to, and a version that couldn't convert: a winner by the numbers
     * isn't applied, and its owner is told why, once
     *
     * @dataProvider doubtfulResults
     */
    public function testAWinnerThatCantBeTrustedIsntApplied(array $numbers, ?string $goal, string $why): void
    {
        $this->captureEmails();
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE]);
        $this->addStats($test, ...$numbers);
        $this->addGoalStats($test, $goal ?? Goal::TYPE_FORM, $numbers[1], $numbers[3]);
        $rules = ABTestCraft::getInstance()->rules;

        $rules->checkTest($test);
        $rules->checkTest($test);

        $after = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(Test::STATUS_RUNNING, $after->status);
        $this->assertCount(1, $this->sentBodies, 'Told once');
        $this->assertStringContainsString("has a winner, but don't act on it yet", $this->sentBodies[0]);
        $this->assertStringContainsString($why, $this->sentBodies[0]);
        $this->assertStringContainsString("That hasn't been done, because of this", $this->sentBodies[0]);
        $this->assertStringNotContainsString('a result you can act on', $this->sentBodies[0]);
        $summary = (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary();
        $this->assertStringContainsString($why, $summary);

        // Its scheduled end still ends it, without a winner
        Db::update('{{%abtestcraft_tests}}', ['scheduledEndAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $test->id]);
        $rules->runSchedules();
        $after = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame([Test::STATUS_COMPLETED, null, false], [$after->status, $after->winnerVariant, $after->isServingWinner()]);
        $this->assertStringContainsString('No winner was recorded', $this->sentBodies[1] ?? '');
        $this->assertStringContainsString($why, $this->sentBodies[1] ?? '');
    }

    public static function doubtfulResults(): array
    {
        return [
            'split' => [[6000, 600, 4000, 520], null, "Visitors aren't split as the test is set to: the split is Original 60%, Variant 40%"],
            'visitors nobody counted' => [[6000, 600, 5880, 660, 80], null, 'The variant may be missing visitors: 80 of its 5,880 were only counted when they came back or reached a goal'],
            'no conversions' => [[3000, 300, 3000, 0], null, 'The variant has no form submissions, though about 300 were expected'],
        ];
    }

    /**
     * R22-R-5: judged on any goal, a phone link against an email link: each version has no conversions on the other's
     * goal. That was never trusted, though nothing is wrong. One version without conversions still isn't.
     */
    public function testVersionsMadeForDifferentGoalsCanBeTrusted(): void
    {
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE]);
        Db::insert('{{%abtestcraft_goals}}', [
            'testId' => $test->id, 'goalType' => Goal::TYPE_EMAIL, 'isEnabled' => true,
            'dateCreated' => Db::prepareDateForDb(new DateTime()), 'dateUpdated' => Db::prepareDateForDb(new DateTime()),
            'uid' => \craft\helpers\StringHelper::UUID(),
        ]);
        $this->addStats($test, 6000, 600, 6000, 780);
        $this->addGoalStats($test, Goal::TYPE_PHONE, 600, 0);
        $this->assertSame('missingGoal', ABTestCraft::getInstance()->stats->getSummaryStats($test)['doubt']['reason'] ?? null);

        $this->addGoalStats($test, Goal::TYPE_EMAIL, 0, 780);
        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);
        $this->assertCount(2, $stats['missingGoals'], 'Still said on the results page');
        $this->assertNull($stats['doubt']);

        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertTrue(ABTestCraft::getInstance()->tests->getTestById($test->id)->isServingWinner());
    }

    /**
     * R22-R-6: the email about a result that can't be trusted counted as the winner's email, which never came once
     * there was nothing left to doubt
     */
    public function testTheWinnersEmailFollowsWhenTheDoubtIsGone(): void
    {
        $this->captureEmails();
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_NOTIFY]);
        $this->addStats($test, 6000, 600, 5450, 720);
        $rules = ABTestCraft::getInstance()->rules;
        $rules->checkTest($test);
        $rules->checkTest($test);
        $this->assertCount(1, $this->sentBodies);
        $this->assertStringContainsString("don't act on it yet", $this->sentBodies[0]);

        Db::update('{{%abtestcraft_daily_stats}}', ['date' => (new DateTime('-5 days'))->format('Y-m-d')], ['testId' => $test->id]);
        $this->addStats($test, 6000, 600, 6150, 850);
        $this->assertNull(ABTestCraft::getInstance()->stats->getSummaryStats($test)['doubt']);
        $rules->checkTest($test);
        $rules->checkTest($test);
        $this->assertCount(2, $this->sentBodies);
        $this->assertStringContainsString('a result you can act on', $this->sentBodies[1]);
    }

    /**
     * R21-S1: the traffic split changed while the test ran, as when a careful start goes to 50/50. That alone doesn't
     * keep a winner back: it's applied if it wins by each of the splits, too. A variant whose visitors are only older
     * than the original's, and had more time to convert, doesn't.
     */
    public function testAWinnerIsAppliedAfterAChangedSplitIfItWinsByEachOfThem(): void
    {
        $this->captureEmails();
        $plugin = ABTestCraft::getInstance();
        $cases = [
            [10, 50, ['-8 days' => [[9000, 900], [1000, 130]], 'now' => [[3000, 300], [3000, 390]]], null],
            [50, 10, ['-8 days' => [[4000, 480], [4000, 480]], 'now' => [[9000, 720], [1000, 80]]], 'splitChanged'],
        ];
        foreach ($cases as [$before, $since, $days, $doubt]) {
            $test = $this->createTest(['whenWinnerFound' => Test::WINNER_SERVE]);
            $test->getFirstVariant()->trafficShare = $before;
            StoredResults::changeSplit($test, $since, '-5 days');
            foreach ($days as $at => [$original, $variant]) {
                StoredResults::add($test, Test::VARIANT_CONTROL, $original, $at);
                StoredResults::add($test, Test::VARIANT_VARIANT, $variant, $at);
            }
            $test = $plugin->tests->getTestById((int) $test->id);
            $stats = $plugin->stats->getSummaryStats($test);
            $this->assertSame([Test::VARIANT_VARIANT, false, $doubt], [
                $stats['winner'], $stats['srm']['detected'], $stats['doubt']['reason'] ?? null,
            ]);

            $plugin->rules->checkTest($test);
            $after = $plugin->tests->getTestById((int) $test->id);
            $this->assertSame([$doubt === null, $doubt !== null], [$after->isServingWinner(), $after->isRunning()]);
            if ($doubt === null) {
                $plugin->tests->deleteTest($after);
            }
        }

        // Its owner is told once, and that there's nothing to do but wait
        $plugin->rules->checkTest($after);
        $this->assertCount(2, $this->sentBodies);
        $this->assertStringContainsString("doesn't confirm the result. Let the test run on until it does, or start a new one.", $this->sentBodies[1]);
        $this->assertStringContainsString("That hasn't been done, because of this: it will be once the result is clear.", $this->sentBodies[1]);
        $this->assertStringNotContainsString('says what to check', $this->sentBodies[1]);
        $summary = (string) $plugin->notifications->buildWeeklySummary();
        $this->assertStringContainsString("doesn't confirm the result. Let the test run on until it does, or start a new one.", $summary);

        // Nothing changes any more once it has ended
        Db::update('{{%abtestcraft_tests}}', ['scheduledEndAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $after->id]);
        $plugin->rules->runSchedules();
        $ended = $plugin->tests->getTestById((int) $after->id);
        $this->assertSame([Test::STATUS_COMPLETED, null], [$ended->status, $ended->winnerVariant]);
        $this->assertStringContainsString("No winner was recorded, as the result can't be trusted", $this->sentBodies[2] ?? '');
        $this->assertStringContainsString("the change separately doesn't confirm the result.\n", $this->sentBodies[2]);
    }

    /**
     * R21-S1: the missing form was added to the test's goals after a week: the warning went with its first conversion,
     * and the original "won" on the visitors from before
     */
    public function testAVersionThatCouldntConvertAtFirstCantBeTrustedLater(): void
    {
        $test = $this->createTest(['whenWinnerFound' => Test::WINNER_END]);
        $this->addStats($test, 3000, 300, 3000, 0);
        $this->addGoalStats($test, Goal::TYPE_FORM, 300, 0);
        Db::update('{{%abtestcraft_daily_stats}}', ['date' => (new DateTime('-5 days'))->format('Y-m-d')], ['testId' => $test->id]);
        $this->addStats($test, 1000, 100, 1000, 100);
        $this->addGoalStats($test, Goal::TYPE_FORM, 100, 100);

        $stats = ABTestCraft::getInstance()->stats->getSummaryStats($test);
        $this->assertSame([], $stats['missingGoals']);
        $this->assertTrue($stats['isSignificant']);
        $this->assertSame('lateGoal', $stats['doubt']['reason'] ?? null);
        $this->assertStringContainsString('The variant had no form submissions until ' . (new DateTime())->format('M j'), $stats['doubt']['text']);

        ABTestCraft::getInstance()->rules->checkTest($test);
        $this->assertSame(Test::STATUS_RUNNING, ABTestCraft::getInstance()->tests->getTestById($test->id)->status);
    }

    /**
     * R21-S5: a near miss says which version was ahead
     */
    public function testANearMissSaysWhichVersionWasAhead(): void
    {
        $this->captureEmails();
        $test = $this->createTest(['scheduledEndAt' => '-1 minute', 'startedAt' => '-30 days']);
        $this->addStats($test, 16090, 1716, 16090, 1607);

        ABTestCraft::getInstance()->rules->runSchedules();

        $this->assertStringContainsString('There was no clear winner. The original came close to beating the variant, at 95.', $this->sentBodies[0] ?? '');
        $this->assertStringContainsString('but a winner needed 96%', $this->sentBodies[0]);
        // ...and what it needed stays what it was at that one look (R21-S8)
        $ended = ABTestCraft::getInstance()->tests->getTestById($test->id);
        $this->assertSame(96.0, (float) ABTestCraft::getInstance()->stats->getTestStats($ended)['neededPercent']);
    }

    /**
     * The weekly summary gives a scheduled start's time zone, as people read
     * it wherever they are
     */
    public function testWeeklySummaryGivesTheScheduledStartsTimeZone(): void
    {
        $test = $this->createTest([
            'name' => 'Summary scheduled test',
            'status' => Test::STATUS_DRAFT,
            'startedAt' => null,
            'scheduledStartAt' => '+3 days',
        ]);

        $summary = (string) ABTestCraft::getInstance()->notifications->buildWeeklySummary();

        $start = (clone $test->scheduledStartAt)->setTimezone(new \DateTimeZone(Craft::$app->getTimeZone()));
        $this->assertStringContainsString(
            'Summary scheduled test: scheduled to start ' . $start->format('M j, g:i a T'),
            $summary
        );
        $this->assertMatchesRegularExpression('/scheduled to start \w{3} \d{1,2}, \d{1,2}:\d\d [ap]m [A-Z+\-0-9]+/', $summary);
    }

    // ========================================
    // Helpers
    // ========================================

    private function createTest(array $attributes = []): Test
    {
        [$controlId, $variantId] = array_map('intval', (new Query())
            ->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(2)->column());

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = $attributes['name'] ?? 'Agency workflow test';
        $record->handle = 'agency' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = $attributes['controlEntryId'] ?? $controlId;
        $record->goalType = Goal::TYPE_FORM;
        $record->whenWinnerFound = $attributes['whenWinnerFound'] ?? Test::WINNER_NOTIFY;
        $record->winnerVariant = $attributes['winnerVariant'] ?? null;
        $record->serveWinner = $attributes['serveWinner'] ?? false;
        $record->guardrail = $attributes['guardrail'] ?? null;
        foreach (['startedAt' => '-10 days', 'scheduledStartAt' => null, 'scheduledEndAt' => null, 'endedAt' => null] as $field => $default) {
            $value = array_key_exists($field, $attributes) ? $attributes[$field] : $default;
            $record->$field = $value !== null ? Db::prepareDateForDb(new DateTime($value)) : null;
        }
        $record->save(false);
        TestVariants::add($record->id, $variantId);
        $this->testIds[] = (int) $record->id;

        if ($attributes['goals'] ?? true) {
            $goal = new GoalRecord();
            $goal->testId = $record->id;
            $goal->goalType = Goal::TYPE_PHONE;
            $goal->isEnabled = true;
            $goal->save(false);
        }

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    /**
     * Send ABTestCraft's emails to one address and keep their bodies
     */
    private function captureEmails(): void
    {
        $mailer = Craft::$app->getMailer();
        $this->assertInstanceOf(\craft\test\TestMailer::class, $mailer);
        $general = Craft::$app->getConfig()->getGeneral();
        $this->mailerBefore = ['callback' => $mailer->callback, 'testTo' => $general->testToEmailAddress];
        $general->testToEmailAddress = null;
        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'qa@example.com';
        $mailer->callback = function($message): void {
            $this->sentBodies[] = (string) $message->getSymfonyEmail()->getTextBody();
        };
    }

    private function addGoalStats(Test $test, string $goal, int $controlConverted, int $variantConverted): void
    {
        foreach ([Test::VARIANT_CONTROL => $controlConverted, Test::VARIANT_VARIANT => $variantConverted] as $variant => $converted) {
            $record = new DailyStatsRecord();
            $record->testId = $test->id;
            $record->date = (new DateTime())->format('Y-m-d');
            $record->variant = $variant;
            $record->goalType = $goal;
            $record->conversions = $converted;
            $record->convertedVisitors = $converted;
            $record->save(false);
        }
    }

    /** @param int $missed How many of the variant's visitors were missed when they came */
    private function addStats(
        Test $test,
        int $controlVisitors,
        int $controlConverted,
        int $variantVisitors,
        int $variantConverted,
        int $missed = 0,
    ): void {
        for ($i = 0; $i < $missed; $i++) {
            ABTestCraft::getInstance()->tracking->recordMissedVisitor($test, Test::VARIANT_VARIANT, StringHelper::UUID());
        }
        foreach ([
            Test::VARIANT_CONTROL => [$controlVisitors, $controlConverted],
            Test::VARIANT_VARIANT => [$variantVisitors, $variantConverted],
        ] as $variant => [$visitors, $converted]) {
            $record = new DailyStatsRecord();
            $record->testId = $test->id;
            $record->date = (new DateTime())->format('Y-m-d');
            $record->variant = $variant;
            $record->goalType = null;
            $record->impressions = $visitors;
            $record->conversions = $converted;
            $record->visitors = $visitors;
            $record->convertedVisitors = $converted;
            $record->save(false);
        }
    }
}
