<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use craft\i18n\Formatter;
use craft\i18n\Locale;
use DateTime;
use DateTimeZone;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\LockWait;
use livehand\abtestcraft\helpers\Percent;
use livehand\abtestcraft\helpers\QueuedJobs;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\jobs\SendEmailJob;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;

/**
 * Email notifications, sent to the Notification Emails in the settings and
 * everyone on the Emails page's list (see RecipientsService).
 *
 * - "Has a winner": once per test, when a result can be called (can be
 *   switched off with Send Significance Email)
 * - The safety guardrail pausing or ending a test
 * - A winner applied automatically ("When a winner is found")
 * - Scheduled starts and ends, and scheduled starts that couldn't happen
 * - The weekly summary (off until switched on)
 *
 * Nothing is sent when there's no one to send to; the control panel warns
 * about that. Each email ends with why its recipient gets it, and for people
 * on the list, a link to stop getting them.
 */
class NotificationService extends Component
{
    /** State key, with the test's ID: when the email about a result that can't be trusted was sent */
    public const DOUBT_SENT_KEY = 'doubtSent.';

    /** In the email about a test that ended by itself without showing its winner, before the reason */
    private const NOT_SHOWN = "The test is set to show its winner to everyone, but that wasn't possible. ";

    private const WEEKLY_SUMMARY_KEY = 'weeklySummarySentOn';
    private const WEEKLY_SUMMARY_OUTCOME_KEY = 'weeklySummaryOutcome';
    /** The moment the last one was made (a timestamp): the next one's tests ended after it */
    private const WEEKLY_SUMMARY_TIME_KEY = 'weeklySummaryTime';

    /** The weekly summary's context, so its delivery records the outcome */
    private const WEEKLY_SUMMARY_CONTEXT = 'weekly summary';

    /** Where the "Stop getting them" link goes (an action anyone can open, through the control panel's address) */
    public const UNSUBSCRIBE_ACTION = 'abtestcraft/emails/unsubscribe';

    /** The link's query parameter (not `token`, which Craft keeps for its own tokens) */
    public const UNSUBSCRIBE_PARAM = 'stop';

    /**
     * The site's address as last seen by an admin in the control panel (state key)
     */
    private const WEB_URL_KEY = 'controlPanelWebUrl';

    /**
     * The address last stored (cache key), so most control panel pages skip the database
     */
    private const WEB_URL_CACHE_KEY = 'abtestcraft_cp_web_url';

    /** The weekly summary goes out on Monday mornings (site time), from this hour */
    private const WEEKLY_SUMMARY_HOUR = 8;

    /** The last time no one could be emailed because Craft's email settings failed (state key, JSON or '') */
    private const DELIVERY_FAILURE_KEY = 'emailDeliveryFailure';

    /** For amounts in emails, which are in English whichever site's request sends them */
    private static ?Formatter $englishFormatter = null;

    /**
     * Whether any notification address is set
     */
    public function hasRecipients(): bool
    {
        return ABTestCraft::getInstance()->recipients->hasRecipients();
    }

    /**
     * Send a plain-text email to everyone who gets ABTestCraft emails, each
     * with a line saying why (and how to stop, for people on the list).
     *
     * During a web request it's queued instead (SendEmailJob): the check that
     * decides an email runs in a visitor's request, and a mail server that
     * doesn't answer holds a connection for a minute per address. It's run
     * once the response has been sent (see QueuedJobs), or by a queue
     * worker. From cron and queue workers it's sent at once.
     *
     * @return bool Whether it reached at least one of them (or was queued)
     */
    public function send(string $subject, string $body, string $context): bool
    {
        $recipients = ABTestCraft::getInstance()->recipients->getRecipients();
        if ($recipients !== [] && $this->sendsLater()) {
            try {
                // Room for a mail server that doesn't answer (a minute per address), so the
                // queue doesn't take the job for stuck and run it again, emailing people twice
                QueuedJobs::push(
                    new SendEmailJob(['subject' => $subject, 'body' => $body, 'context' => $context]),
                    max(300, 70 * count($recipients) + 60)
                );
                return true;
            } catch (\Throwable $e) {
                Craft::error("Couldn't queue the {$context} email, so it's sent now: " . $e->getMessage(), __METHOD__);
            }
        }

        return $this->deliver($subject, $body, $context, $recipients);
    }

    /**
     * Whether emails are queued rather than sent now (web requests)
     */
    protected function sendsLater(): bool
    {
        return !Craft::$app->getRequest()->getIsConsoleRequest();
    }

    /**
     * Send an email now (see send())
     *
     * @param array<int, array{email: string, source: string, token: string|null}>|null $recipients Who gets it
     *     (worked out now if not given)
     * @return bool Whether it reached at least one of them
     */
    public function deliver(string $subject, string $body, string $context, ?array $recipients = null): bool
    {
        $sent = 0;
        $recipients ??= ABTestCraft::getInstance()->recipients->getRecipients();
        foreach ($recipients as $recipient) {
            $email = $recipient['email'];
            try {
                // Craft's mailer logs a delivery failure (to Craft's own log) and
                // returns false rather than throwing
                $delivered = Craft::$app->getMailer()->compose()
                    ->setTo($email)
                    ->setSubject($subject)
                    ->setTextBody($this->bodyFor($body, $email) . "\n\n--\n" . $this->whyYouGetThis($recipient))
                    ->send();
                if ($delivered) {
                    $sent++;
                } else {
                    Craft::error(
                        "Couldn't send {$context} email to {$email}: the email settings (Settings → Email) "
                        . "couldn't deliver it. Craft's log has the reason.",
                        __METHOD__
                    );
                }
            } catch (\Throwable $e) {
                Craft::error("Failed to send {$context} email to {$email}: " . $e->getMessage(), __METHOD__);
            }
        }

        if ($sent > 0) {
            Craft::info("ABTestCraft {$context} email sent to {$sent} recipient(s)", 'abtestcraft');
        }
        if ($recipients !== []) {
            $this->recordDelivery($sent > 0, $context);
        }
        if ($context === self::WEEKLY_SUMMARY_CONTEXT) {
            ABTestCraft::getInstance()->state->set(
                self::WEEKLY_SUMMARY_OUTCOME_KEY,
                $sent > 0 ? 'sent' : "couldn't be sent"
            );
        }

        return $sent > 0;
    }

    /**
     * When Craft's email settings last failed to deliver an email to anyone,
     * and which email it was, or null if the last email went out. Shown in the
     * control panel: otherwise nobody notices that no one gets the emails (as
     * on Craft Cloud, whose default Sendmail adapter doesn't work).
     *
     * @return array{at: DateTime, email: string}|null
     */
    public function lastDeliveryFailure(): ?array
    {
        $stored = ABTestCraft::getInstance()->state->get(self::DELIVERY_FAILURE_KEY);
        $data = $stored ? json_decode($stored, true) : null;
        if (!is_array($data) || !is_string($data['at'] ?? null)) {
            return null;
        }

        try {
            return ['at' => new DateTime($data['at']), 'email' => (string) ($data['email'] ?? '')];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Remember a failed delivery, or forget it once an email gets through
     * (written only when that changes)
     */
    private function recordDelivery(bool $delivered, string $context): void
    {
        try {
            $state = ABTestCraft::getInstance()->state;
            $stored = (string) $state->get(self::DELIVERY_FAILURE_KEY);
            if ($delivered) {
                if ($stored !== '') {
                    $state->set(self::DELIVERY_FAILURE_KEY, '');
                }
                return;
            }
            $state->set(self::DELIVERY_FAILURE_KEY, (string) json_encode([
                'at' => (new DateTime('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
                'email' => $context,
            ]));
        } catch (\Throwable $e) {
            Craft::warning('Could not record how the last email went: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Send the "has a winner" email, once per test
     *
     * @param array|null $stats The test's stats, if already calculated
     */
    public function checkAndNotifySignificance(Test $test, ?array $stats = null): void
    {
        if (!$test->id || $test->significanceNotifiedAt !== null) {
            return;
        }

        $stats ??= ABTestCraft::getInstance()->stats->getSummaryStats($test);

        if ($stats['isSignificant']) {
            $this->sendSignificanceEmail($test, $stats);
        }
    }

    /**
     * Email that a test has a winner
     */
    public function sendSignificanceEmail(Test $test, array $stats): void
    {
        if (!ABTestCraft::getInstance()->getSettings()->sendSignificanceEmail) {
            return;
        }

        $winner = self::label($stats, $stats['winner'] ?? $stats['bestVariant'] ?? Test::VARIANT_VARIANT);
        $subject = empty($stats['doubt'])
            ? "A/B test '{$test->name}' has a winner: {$winner}"
            : "A/B test '{$test->name}' has a result to check";

        $body = $this->buildSignificanceEmailBody($test, $stats, $winner);
        $this->sendOnce($test, $subject, $body, 'significance', !empty($stats['doubt']));
    }

    /**
     * Email, once, that "When a winner is found" didn't act, as the result can't be trusted (R21-S1)
     */
    public function sendWinnerHeld(Test $test, array $stats): void
    {
        if ($test->significanceNotifiedAt !== null) {
            return;
        }
        $winner = self::label($stats, (string) $stats['winner']);
        $body = $this->buildSignificanceEmailBody(
            $test,
            $stats,
            $winner,
            "The test is set to end by itself when a winner is found. That hasn't been done, because of this"
                . ($stats['doubt']['reason'] === 'splitChanged' ? ': it will be once the result is clear' : '')
                . ". If you're sure of the result, end the test yourself on its results page."
        );

        $this->sendOnce($test, "A/B test '{$test->name}' has a result to check", $body, 'winner held', true);
    }

    /**
     * Email that a winner was applied automatically ("When a winner is found")
     *
     * @param string|null $notShown Why a winner that would be shown to everyone isn't
     */
    public function sendWinnerApplied(Test $test, array $stats, ?string $notShown = null): void
    {
        $winner = $stats['winner'] !== null ? self::label($stats, $stats['winner']) : 'None';

        if ($test->isServingWinner()) {
            $action = "The test has ended and {$winner} is now shown to everyone on the original page.";
        } else {
            $action = 'The test has ended. Every visitor now sees the original page'
                . ($stats['winner'] === Test::VARIANT_CONTROL ? ', the winner.' : '.')
                . ($notShown !== null ? "\n" . self::NOT_SHOWN . $notShown : '');
        }

        $body = str_replace(
            "has a result you can act on.\n\n",
            $test->isServingWinner()
                ? "has a winner, and it was applied automatically.\n{$action}\n\n"
                : "has a winner, so it was ended automatically.\n{$action}\n\n",
            $this->buildSignificanceEmailBody($test, $stats, $winner)
        );

        $this->sendOnce($test, "A/B test '{$test->name}' ended: {$winner} won", $body, 'winner applied');
    }

    /**
     * Send a test's winner email once. It's recorded before it's sent, as the
     * weekly summary is: if it couldn't be delivered (the failure is logged),
     * or the request sending it was stopped (a host's time limit, with a mail
     * server that doesn't answer), it isn't tried again at every check. With
     * no one to email it's left unrecorded, so people added later still get it.
     *
     * @param bool $isDoubtful A result that can't be trusted: also sent once, but not instead of the winner's email,
     *     which follows when there's nothing left to doubt (R22-R-6)
     */
    private function sendOnce(
        Test $test,
        string $subject,
        string $body,
        string $context,
        bool $isDoubtful = false,
    ): void {
        if (!$this->hasRecipients()) {
            return;
        }
        if ($isDoubtful) {
            $state = ABTestCraft::getInstance()->state;
            if ($state->get(self::DOUBT_SENT_KEY . $test->id) !== null) {
                return;
            }
            $state->set(self::DOUBT_SENT_KEY . $test->id, (string) time());
        } else {
            $this->markSignificanceNotified($test);
        }
        $this->send($subject, $body, $context);
    }

    /**
     * Email that the safety guardrail paused or ended a test
     */
    public function sendGuardrailTriggered(Test $test): void
    {
        $paused = $test->status === Test::STATUS_PAUSED;
        $subject = "A/B test '{$test->name}' was " . ($paused ? 'paused' : 'ended') . ' by its safety guardrail';

        $body = 'The safety guardrail ' . ($paused ? 'paused' : 'ended') . " the A/B test '{$test->name}'.\n\n";
        $body .= ($test->guardrailMessage ?? '') . "\n\n";
        $body .= 'Every visitor now sees the original page. ';
        $body .= $paused
            ? "The test's data is kept. Check the results, then start the test again or end it. "
                . "If you start it again with the same guardrail, it will pause again unless the results change.\n\n"
            : "The test has ended, and the original is kept.\n\n";
        if (ABTestCraft::getInstance()->stats->judgesOnRevenue($test)) {
            $body .= "This test is judged on revenue per visitor, and the guardrail watches how many visitors convert. "
                . "Look at the revenue too before you decide.\n\n";
        }
        $body .= 'View results: ' . $this->resultsUrl($test);

        $this->send($subject, $body, 'guardrail');
    }

    /**
     * Email that the guardrail switched off one variant of a test with
     * several (the rest of the test carries on)
     */
    public function sendVariantSwitchedOff(Test $test, string $key): void
    {
        $label = $test->getVersionLabel($key);
        $subject = "A/B test '{$test->name}': {$label} was switched off by the safety guardrail";

        $body = "The safety guardrail switched off {$label} in the A/B test '{$test->name}'.\n\n";
        $body .= ($test->getVariant($key)->disabledReason ?? '') . "\n\n";
        $body .= "Its visitors now see the original page, and its results are kept as they were. "
            . "The test carries on with the other versions.\n\n";
        $body .= 'View results: ' . $this->resultsUrl($test);

        $this->send($subject, $body, 'guardrail');
    }

    /**
     * Email that a scheduled test started
     */
    public function sendScheduledStart(Test $test): void
    {
        // (a paused test's planned start)
        $did = $test->startedAt !== null && $test->startedAt < new DateTime('-10 minutes') ? 'resumed' : 'started';
        $body = "The A/B test '{$test->name}' {$did} on schedule, and visitors are now being split.\n\n";
        $unchanged = array_map(
            fn(string $key) => $test->isMultiVariant() ? $test->getVersionLabel($key) : 'The variant',
            ABTestCraft::getInstance()->variantDrafts->getUnchangedVariants($test)
        );
        if ($unchanged !== []) {
            $body .= 'NOTE: ' . implode(', ', array_filter([implode(', ', array_slice($unchanged, 0, -2)),
                implode(' and ', array_slice($unchanged, -2))])) . (count($unchanged) > 1 ? ' have' : ' has')
                . ' no changes yet, so ' . (count($unchanged) > 1 ? 'their' : 'its')
                . " visitors see the same page as the original.\n\n";
        }
        $body .= 'View results: ' . $this->resultsUrl($test);

        $this->send("A/B test '{$test->name}' {$did}", $body, 'scheduled start');
    }

    /**
     * Email that a scheduled start couldn't happen
     */
    public function sendScheduledStartFailed(Test $test, string $reason): void
    {
        $body = "The A/B test '{$test->name}' was scheduled to start, but couldn't:\n\n{$reason}\n\n";
        $body .= "The schedule has been cleared. Fix the problem, then start the test or schedule it again.\n\n";
        $body .= 'Edit the test: ' . $this->cpLink($this->linkUrl("abtestcraft/tests/{$test->id}"));

        $this->send("A/B test '{$test->name}' couldn't start", $body, 'scheduled start failed');
    }

    /**
     * Email that a scheduled test ended
     *
     * @param string|null $notShown Why a winner that would be shown to everyone isn't
     */
    public function sendScheduledEnd(Test $test, array $stats, ?string $notShown = null): void
    {
        $body = "The A/B test '{$test->name}' ended on schedule.\n\n";

        if ($stats['isSignificant'] && !empty($stats['doubt'])) {
            $body .= 'By the numbers, ' . lcfirst(self::label($stats, (string) $stats['winner'])) . ' won, at '
                . number_format($stats['headlineConfidencePercent'], 1) . '% confidence. No winner was recorded, as '
                . "the result can't be trusted:\n{$stats['doubt']['text']}\n";
        } elseif ($test->winnerVariant) {
            $body .= 'Winner: ' . $test->getVersionLabel($test->winnerVariant) . "\n"
                . 'Confidence: ' . number_format($stats['confidencePercent'], 1) . '%' . self::faded($stats) . "\n"
                . self::judgedOn($stats);
            if ($test->isServingWinner()) {
                $body .= 'It is now shown to ' . self::winnerAudience($test)
                    . " on the original page.\n";
            } elseif ($notShown !== null) {
                $body .= self::NOT_SHOWN . $notShown . "\n";
            }
        } elseif ($stats['verdictReady']) {
            $body .= self::noWinner($stats) . self::pastWinner($stats) . "\n"
                . (empty($stats['doubt']) ? '' : "Don't rely on this result. {$stats['doubt']['text']}\n");
        } elseif (!empty($stats['unevenGoalSince'])) {
            $body .= 'No result could be called: a goal was added or changed and the traffic split changed during the '
                . "test, so its versions can't be compared fairly.\n";
        } else {
            $missing = [];
            if (!empty($stats['waitingForBaseline'])) {
                $missing[] = 'its planned sample (the original had no conversions)';
            } elseif (($stats['visitorsReached'] ?? false) && !$stats['sampleReached']) {
                $missing[] = "at least {$stats['revenue']['minBuyers']} buyers in each version";
            } elseif (!$stats['sampleReached']) {
                $missing[] = 'its planned sample (' . number_format((int) $stats['sampleSizeNeeded'])
                    . ' visitors per version)';
            }
            if (!$stats['durationReached']) {
                $missing[] = 'the minimum duration (' . self::days((int) $stats['minimumDays']) . ')';
            }
            $body .= "The test ended before a result could be called: it hadn't reached "
                . implode(' or ', $missing) . ".\n";
        }

        $body .= "\n" . self::forGroup($test) . $this->formatRates($stats)
            . "\nView results: " . $this->resultsUrl($test);

        $this->send("A/B test '{$test->name}' ended", $body, 'scheduled end');
    }

    /**
     * Send the weekly summary if it's switched on and due (Monday mornings,
     * site time, once that day)
     *
     * @param DateTime|null $now The current time (for tests)
     * @return bool Whether it was sent
     */
    public function sendWeeklySummaryIfDue(?DateTime $now = null): bool
    {
        if (!ABTestCraft::getInstance()->recipients->weeklySummaryOn() || !$this->hasRecipients()) {
            return false;
        }

        // Monday on the site's clock, whoever's request runs the check
        $now = SiteTime::at($now);
        $today = $now->format('Y-m-d');
        if ($now->format('N') !== '1' || (int) $now->format('G') < self::WEEKLY_SUMMARY_HOUR) {
            return false;
        }
        if (ABTestCraft::getInstance()->state->get(self::WEEKLY_SUMMARY_KEY) === $today) {
            return false;
        }

        // Claim today's summary first, so simultaneous checks don't both send it
        ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_KEY, $today);

        // Tests that ended since the last summary, not in the last 7 times 24 hours: the summary goes out with the
        // first visit after 8, so a test could be in none, or in two (R18-JD-1). A week when there's no recent one.
        $last = ABTestCraft::getInstance()->state->get(self::WEEKLY_SUMMARY_TIME_KEY);
        $since = is_numeric($last) && (int) $last > $now->getTimestamp() - 15 * 86400
            ? (new DateTime())->setTimestamp((int) $last)
            : null;
        ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_TIME_KEY, (string) $now->getTimestamp());

        $body = $this->buildWeeklySummary($now, $since);
        if ($body === null) {
            ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_OUTCOME_KEY, 'nothing to report');
            return false;
        }

        // "sending" while it waits in the queue; its delivery records how it went
        ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_OUTCOME_KEY, 'sending');
        $sent = $this->send('ABTestCraft weekly summary', $body, self::WEEKLY_SUMMARY_CONTEXT);
        if (!$sent) {
            ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_OUTCOME_KEY, "couldn't be sent");
        }

        return $sent;
    }

    /**
     * When the weekly summary was last due and what happened, for diagnostics:
     * "2026-12-07 (sent)", or null if it hasn't been due yet
     */
    public function weeklySummaryLastRun(): ?string
    {
        $state = ABTestCraft::getInstance()->state;
        $day = $state->get(self::WEEKLY_SUMMARY_KEY);
        if (!is_string($day) || $day === '') {
            return null;
        }
        $outcome = $state->get(self::WEEKLY_SUMMARY_OUTCOME_KEY);

        return $day . ($outcome ? " ({$outcome})" : '');
    }

    /**
     * The weekly summary text, or null when there are no tests to report
     *
     * @param DateTime|null $now When it's for (now)
     * @param DateTime|null $since Tests that ended after this are in it (a week before)
     */
    public function buildWeeklySummary(?DateTime $now = null, ?DateTime $since = null): ?string
    {
        $tests = ABTestCraft::getInstance()->tests;
        $stats = ABTestCraft::getInstance()->stats;
        $now ??= new DateTime();
        $since ??= (clone $now)->modify('-7 days');

        $active = array_filter(
            $tests->getTestsByStatus('active'),
            fn(Test $test) => $test->status !== Test::STATUS_DRAFT || $test->scheduledStartAt !== null
        );
        $recentlyCompleted = array_filter(
            $tests->getTestsByStatus('completed'),
            fn(Test $test) => $test->endedAt !== null && $test->endedAt > $since && $test->endedAt <= $now
        );

        if ($active === [] && $recentlyCompleted === []) {
            return null;
        }

        $body = "Your A/B tests this week.\n";

        if ($active !== []) {
            $body .= "\nRUNNING, PAUSED AND SCHEDULED\n";
            $missingCommerce = ABTestCraft::getInstance()->commerce->testsMissingCommerce(
                array_map(fn(Test $test) => (int) $test->id, array_values($active))
            );
            $missedThankYou = ABTestCraft::getInstance()->pageVisits->getMissedThankYouPages(array_values($active));
            foreach ($active as $test) {
                $body .= "\n" . $this->summariseTest(
                    $test,
                    $stats->getSummaryStats($test),
                    in_array((int) $test->id, $missingCommerce, true),
                    isset($missedThankYou[$test->id])
                );
            }
        }

        if ($recentlyCompleted !== []) {
            $body .= "\nENDED THIS WEEK\n";
            foreach ($recentlyCompleted as $test) {
                // A winner picked by hand isn't one the numbers gave, and "no winner" says nothing about why
                $result = $stats->getSummaryStats($test);
                $won = ($result['winner'] ?? null) === $test->winnerVariant ? ' won' : ' was chosen as the winner';
                // Nobody chose it: the variant did much worse
                $byGuardrail = $test->guardrailTriggeredAt !== null
                    && $test->getGuardrail()['action'] === Test::GUARDRAIL_END
                    && $test->winnerVariant === Test::VARIANT_CONTROL;
                if ($byGuardrail) {
                    $body .= "\n- {$test->name}: ended by the safety guardrail, Original kept\n";
                    continue;
                }
                $body .= "\n- {$test->name}: "
                    . ($test->winnerVariant ? $test->getVersionLabel($test->winnerVariant) . $won : 'no winner')
                    . ($test->isServingWinner() ? ' (shown to ' . self::winnerAudience($test) . ')' : '')
                    . ($result['verdictReady'] ? '' : ', ended before a result could be called') . "\n";
            }
        }

        $body .= "\nResults: " . $this->cpLink($this->linkUrl('abtestcraft/tests')) . "\n";
        $body .= "\nPeople who choose who gets ABTestCraft emails can switch the weekly summary off "
            . 'on the Emails page: ' . $this->cpLink($this->linkUrl('abtestcraft/emails'));

        return $body;
    }

    /**
     * Why a result is in doubt, and what to do about that as long as the test runs
     */
    private static function doubt(array $stats): ?string
    {
        return isset($stats['doubt'])
            ? $stats['doubt']['text'] . (isset($stats['doubt']['advice']) ? " {$stats['doubt']['advice']}" : '')
            : null;
    }

    /**
     * Email body for a test with a winner
     *
     * @param string|null $ifInDoubt What a doubt about the result means for the test, if anything
     */
    private function buildSignificanceEmailBody(
        Test $test,
        array $stats,
        string $winner,
        ?string $ifInDoubt = null
    ): string {
        // Against the winning (or best) variant
        $compared = Variant::isVariantKey($stats['winner'] ?? null)
            ? $stats['winner']
            : ($stats['bestVariant'] ?? Test::VARIANT_VARIANT);
        $byRevenue = ($stats['judgedOn'] ?? null) === 'revenue' && !empty($stats['revenue']);
        if ($byRevenue) {
            // Revenue per visitor (1.9.0): the change, its range, and the difference in money
            $revenue = $stats['revenue'];
            $comparison = $revenue['comparisons'][$compared] ?? [];
            $relativeLift = (float) ($comparison['lift'] ?? 0);
            $range = Percent::range($comparison['liftRange'] ?? null);
            $relativeLiftFormatted = self::lift($relativeLift)
                . ($range !== null ? " (likely between {$range[0]} and {$range[1]})" : '');
            $absoluteDiff = $revenue['versions'][$compared]['revenuePerVisitor']
                - $revenue['versions']['control']['revenuePerVisitor'];
            $absoluteDiffFormatted = ($absoluteDiff >= 0 ? '+' : '-')
                . self::money(abs($absoluteDiff), $revenue['currency']) . ' per visitor';
        } else {
            // From the unrounded rates, as the results page shows them
            $rate = fn(string $version) => ($stats['visitors'][$version] ?? 0) > 0
                ? $stats['convertedVisitors'][$version] / $stats['visitors'][$version] * 100
                : 0.0;
            $improvement = $stats['comparisons'][$compared]['improvement'] ?? null;
            // The original had no conversions: there's no relative lift to give
            $relativeLiftFormatted = $improvement !== null
                ? self::lift((float) $improvement)
                : 'not available (the original had no conversions)';

            // Absolute difference (percentage points)
            $absoluteDiff = $rate($compared) - $rate(Test::VARIANT_CONTROL);
            // (two decimals; four for very low rates, which showed "+0.00 pp")
            $absoluteDiffFormatted = ($absoluteDiff >= 0 ? '+' : '')
                . number_format($absoluteDiff, abs($absoluteDiff) < 0.01 ? 4 : 2) . ' pp';
        }

        $doubt = self::doubt($stats);
        $ifInDoubt ??= isset($stats['doubt']['advice']) ? null : "The test's results page says what to check.";
        $body = $doubt === null
            ? "Your A/B test '{$test->name}' has a result you can act on.\n\n"
            : "By the numbers, your A/B test '{$test->name}' has a winner, but don't act on it yet.\n\n"
                . $doubt . "\n\n" . ($ifInDoubt !== null ? "$ifInDoubt\n\n" : '');

        $body .= ($doubt === null ? 'WINNER' : 'AHEAD BY THE NUMBERS') . ": {$winner}\n";
        $body .= 'Confidence: '
            . number_format($stats['confidencePercent'] ?? min($stats['confidence'] * 100, 99.9), 1) . '%'
            . self::faded($stats) . "\n";
        $body .= "Primary goal: {$stats['primaryGoalLabel']}"
            . ($byRevenue ? ', judged on revenue per visitor' : '') . "\n" . self::forGroup($test) . "\n";

        // Named with several variants, and when the original won (the lift is then the variant's, below zero)
        $against = count($stats['versions'] ?? []) > 2 || !Variant::isVariantKey($stats['winner'] ?? null)
            ? ' (' . self::label($stats, $compared) . ' against the original)'
            : '';
        $body .= 'PERFORMANCE' . $against . "\n";
        $body .= "Relative lift: {$relativeLiftFormatted}\n";
        $body .= "Absolute lift: {$absoluteDiffFormatted}\n";
        if (!empty($stats['runnerUp'])) {
            $body .= self::label($stats, $stats['runnerUp']) . ' also beat the original; the difference between them '
                . "isn't clear.\n";
        }
        $body .= "\n";

        $body .= $this->formatRates($stats) . "\n";

        $body .= 'The test has reached its planned sample of ' . number_format((int) $stats['sampleSizeNeeded'])
            . ' visitors per version and has run for '
            . ((int) $stats['daysRunning'] > 0 ? self::days((int) $stats['daysRunning']) : 'less than a day') . ".\n\n";
        // Goods come back for weeks, and an ended test's result no longer follows (R22-JV-3)
        if ($byRevenue && $doubt === null && !$test->isCompleted()) {
            $body .= 'Refunds made while the test runs are still taken off. If many orders are returned, '
                . "let it run until most returns are in before you end it.\n\n";
        }

        $body .= 'View full results: ' . $this->resultsUrl($test);

        return $body;
    }

    /**
     * @param bool $commerceMissing The test's Purchases or Added to cart goal isn't counted: Commerce is gone
     * @param bool $missedThankYou The people who send the form don't reach the goal's thank-you page (R25-LA-1)
     */
    private function summariseTest(
        Test $test,
        array $stats,
        bool $commerceMissing = false,
        bool $missedThankYou = false,
    ): string {
        $commerceNote = $commerceMissing
            ? "\n  " . ABTestCraft::getInstance()->commerce->missingReason()
                . ", so purchases and carts aren't being counted."
            : '';
        if ($test->status === Test::STATUS_DRAFT) {
            $start = $test->scheduledStartAt
                ? SiteTime::at($test->scheduledStartAt)
                : null;
            // With the time zone: people read it wherever they are ("Dec 20, 9:00 am PST")
            return "- {$test->name}: scheduled to start " . ($start?->format('M j, g:i a T') ?? '')
                . $commerceNote . "\n";
        }
        // Judged on purchases that can't be counted: no time estimate, as it would never arrive
        $estimate = $commerceMissing && $test->primaryGoalType === Goal::TYPE_PURCHASE ? null : $stats['timeEstimate'];

        $line = "- {$test->name} (" . ($test->status === Test::STATUS_PAUSED ? 'paused' : 'running')
            . ', ' . ((int) $stats['daysRunning'] > 0
                ? 'day ' . number_format((int) $stats['daysRunning'])
                : 'less than a day') . '): ';

        if ($stats['isSignificant']) {
            $line .= self::label($stats, (string) $stats['winner']) . (empty($stats['winnerFaded'])
                ? (empty($stats['doubt'])
                    ? ' is winning, and the result can be called.'
                    : " is ahead by the numbers, but don't act on it yet.")
                : ' was called the winner, but the difference has become less clear: '
                    . number_format($stats['headlineConfidencePercent'], 1) . '% confidence'
                    . self::faded($stats) . '.');
        } elseif ($stats['verdictReady']) {
            $line .= empty($stats['clearlyWorse']) && empty($stats['switchedOff'])
                ? (empty($stats['isNearMiss']) ? 'no significant difference.' : 'no clear winner.')
                : lcfirst(self::noWinner($stats));
        } elseif (!empty($stats['unevenGoalSince'])) {
            $line .= "can't be trusted, as a goal and the split were changed during the test (see its results).";
        } elseif ($test->status === Test::STATUS_PAUSED) {
            // Not collecting anything while paused, so no estimate either
            $line .= 'too early to call.';
        } elseif ($estimate && !$estimate['reached']) {
            $daysLeft = (int) $estimate['daysRemaining'];
            $line .= 'collecting data, about ' . self::days($daysLeft, 'more ') . '.';
            if ($test->scheduledEndAt !== null && $test->scheduledEndAt < new DateTime("+{$daysLeft} days")) {
                $line .= ' It ends before that, on ' . SiteTime::at($test->scheduledEndAt)->format('M j') . '.';
            }
        } else {
            $line .= 'collecting data.';
        }

        $line .= self::pastWinner($stats);

        $parts = [];
        $byRevenue = ($stats['judgedOn'] ?? null) === 'revenue' && !empty($stats['revenue']);
        foreach ($stats['versions'] ?? ['control', 'variant'] as $i => $version) {
            $label = self::label($stats, $version);
            $perVisitor = $byRevenue ? $stats['revenue']['versions'][$version]['revenuePerVisitor'] : 0.0;
            $value = $byRevenue
                ? self::money($perVisitor, $stats['revenue']['currency']) . ' per visitor from '
                : "{$stats['conversionRates'][$version]}% of ";
            $visitors = (int) $stats['visitors'][$version];
            $switchedOff = $version !== Test::VARIANT_CONTROL
                && !in_array($version, $stats['activeVersions'] ?? [$version], true);
            $parts[] = ($i === 0 ? $label : lcfirst($label)) . " {$value}" . number_format($visitors)
                . ($i === 0 ? ' visitor' . ($visitors !== 1 ? 's' : '') : '')
                . ($switchedOff ? ' (switched off by the guardrail)' : '');
        }
        $line .= "\n  " . implode(', ', $parts) . ', on '
            . ($byRevenue ? 'revenue per visitor' : strtolower($stats['primaryGoalLabel']));

        // With several variants the guardrail's own status is about the variants left, so the test says it too
        $guardrailPaused = $test->status === Test::STATUS_PAUSED && $test->guardrailTriggeredAt !== null;
        if ($stats['guardrail']['status'] === 'triggered' || $guardrailPaused) {
            $line .= "\n  The safety guardrail paused this test.";
        }
        if (!empty($stats['doubt'])) {
            $line .= "\n  Warning: " . self::doubt($stats);
        }

        if ($missedThankYou) {
            // As the Tests list says
            $line .= "\n  Warning: The last visitors who sent the form didn't reach the goal's thank-you page, so they "
                . "weren't counted.";
        }

        return $line . $commerceNote . "\n";
    }

    /**
     * What an ended test was judged on and by how much the variant differed, which the conversion rates below it don't
     * show when that's revenue: the winner can have the lower one (R22-JV-4)
     */
    private static function judgedOn(array $stats): string
    {
        $compared = Variant::isVariantKey($stats['winner'] ?? null)
            ? $stats['winner']
            : ($stats['bestVariant'] ?? Test::VARIANT_VARIANT);
        $byRevenue = ($stats['judgedOn'] ?? null) === 'revenue' && !empty($stats['revenue']);
        $lift = $byRevenue
            ? $stats['revenue']['comparisons'][$compared]['lift'] ?? null
            : $stats['comparisons'][$compared]['improvement'] ?? null;

        return "Judged on: {$stats['primaryGoalLabel']}" . ($byRevenue ? ', by revenue per visitor' : '')
            . ($lift !== null
                ? ' (' . self::label($stats, $compared) . ': ' . self::lift((float) $lift) . ' against the original)'
                : '')
            . "\n";
    }

    /** After a winner's confidence: what it was when it was called, if it has dropped since */
    private static function faded(array $stats): string
    {
        return empty($stats['winnerFaded']) ? '' : ' (it was ' . number_format($stats['winnerCalledPercent'], 1)
            . '% when the winner was called on ' . SiteTime::at($stats['winnerCalledAt'])->format('M j') . ')';
    }

    /** A winner people had an email about, that isn't one any more (R20-W3) */
    private static function pastWinner(array $stats): string
    {
        $past = $stats['pastWinner'] ?? null;

        return $past === null ? '' : ' ' . self::label($stats, $past['variant']) . ' was called the winner on '
            . SiteTime::at($past['at'])->format('M j') . ', at ' . number_format($past['percent'], 1)
            . '% confidence, but the difference has faded too much since.';
    }

    /** Who a targeted test was for, on a line of its own: its result is about them only */
    private static function forGroup(Test $test): string
    {
        return $test->isTargeted() ? 'Who was in the test: ' . $test->getTargetingDescription() . "\n" : '';
    }

    /** The near miss in a test without a winner, saying which version was ahead (R21-S5) */
    private static function nearMiss(array $stats): string
    {
        $headline = (string) $stats['headlineVariant'];
        $label = count($stats['versions'] ?? []) > 2 ? self::label($stats, $headline) : 'the variant';

        return ($stats['comparisons'][$headline]['better'] ?? true
                ? ucfirst($label) . ' came close to beating the original'
                : "The original came close to beating {$label}")
            . ', at ' . number_format($stats['headlineConfidencePercent'], 1) . '% confidence, but a winner needed '
            . ($stats['needsOver999'] ? 'over ' : '') . $stats['neededPercent'] . '%.';
    }

    /** The planned sample reached with no winner, naming the variants that did clearly worse (R19-N2) */
    private static function noWinner(array $stats): string
    {
        $worse = array_map(fn(string $key) => self::label($stats, $key), $stats['clearlyWorse'] ?? []);
        if ($worse === []) {
            $off = array_map(fn(string $key) => self::label($stats, $key), $stats['switchedOff'] ?? []);
            $between = $off === [] ? 'between the versions' : 'between the versions still in the test';
            $text = empty($stats['isNearMiss'])
                ? (count($stats['activeVersions'] ?? $stats['versions'] ?? []) > 1
                    ? "There was no significant difference {$between}."
                    : 'No variant was left to compare.')
                : 'There was no clear winner. ' . self::nearMiss($stats);

            return $text . ($off === [] ? '' : ' The safety guardrail switched off ' . implode(' and ', $off)
                . ' for converting much worse on the goal it watches.');
        }
        $did = ($stats['judgedOn'] ?? null) === 'revenue' ? 'earned less per visitor' : 'converted worse';

        return 'No variant beat the original, and ' . implode(' and ', $worse) . " {$did} than it."
            . (empty($stats['isNearMiss']) ? '' : ' ' . self::nearMiss($stats));
    }

    /** Who sees an ended test's winner: "everyone", or the visitors the test was for */
    private static function winnerAudience(Test $test): string
    {
        return $test->isServingWinnerToGroup() ? lcfirst((string) $test->getTargetingDescription()) : 'everyone';
    }

    private function formatRates(array $stats): string
    {
        $text = "CONVERSION RATES (visitors who converted / visitors)\n";
        foreach ($stats['versions'] ?? ['control', 'variant'] as $version) {
            $text .= self::label($stats, $version) . ": {$stats['conversionRates'][$version]}% ("
                . number_format((int) $stats['convertedVisitors'][$version]) . '/'
                . number_format((int) $stats['visitors'][$version]) . ")\n";
        }

        // Purchases (1.9.0)
        $revenue = $stats['revenue'] ?? null;
        if ($revenue !== null) {
            $text .= "\nREVENUE (revenue per visitor, buyers, orders, revenue)\n";
            foreach ($stats['versions'] ?? ['control', 'variant'] as $version) {
                $row = $revenue['versions'][$version];
                $text .= self::label($stats, $version) . ': '
                    . self::money($row['revenuePerVisitor'], $revenue['currency'])
                    . ' per visitor (' . number_format((int) $row['buyers']) . ' buyers, '
                    . number_format((int) $row['orders']) . ' orders, '
                    . self::money($row['revenue'], $revenue['currency']) . ")\n";
            }
        }

        return $text;
    }

    /**
     * An amount in the store's currency (a plain number without one)
     */
    private static function money(float $value, ?string $currency): string
    {
        if (!$currency) {
            return number_format($value, 2);
        }
        // Not the request's formatter: after a visit to a French site that would give "2,90 $US"
        self::$englishFormatter ??= (new Locale(Craft::$app->sourceLanguage))->getFormatter();

        return self::$englishFormatter->asCurrency($value, $currency);
    }

    /**
     * "1 day", "12 days" ("1 more day" with $more = 'more ')
     */
    private static function days(int $days, string $more = ''): string
    {
        return number_format($days) . " {$more}day" . ($days !== 1 ? 's' : '');
    }

    /**
     * A change in percent as the results page shows it: up to two decimals ("+24.69%", "+31%", "-23.2%")
     */
    private static function lift(float $percent): string
    {
        $shown = rtrim(rtrim(number_format(round($percent, 2), 2, '.', ''), '0'), '.');

        return ($percent > 0 ? '+' : '') . ($shown === '-0' ? '0' : $shown) . '%';
    }

    /**
     * A version's name from the stats ("Original", "Variant B")
     */
    private static function label(array $stats, string $version): string
    {
        return $stats['versionLabels'][$version]
            ?? ($version === Test::VARIANT_CONTROL ? 'Original' : ucfirst($version));
    }

    /**
     * The last lines of an email: why this person gets it, and for people on
     * the list, a link to stop (an address in the settings can only be
     * removed there, by whoever looks after the site)
     *
     * @param array{email: string, source: string, token: string|null} $recipient
     */
    private function whyYouGetThis(array $recipient): string
    {
        if ($recipient['source'] === RecipientsService::SOURCE_SETTINGS || $recipient['token'] === null) {
            return "You get ABTestCraft emails because this address is in the plugin's settings. "
                . 'To stop them, ask whoever looks after the site to remove it.';
        }

        return ($recipient['source'] === RecipientsService::SOURCE_USER
                ? 'You get ABTestCraft emails because you chose "Email me" in the control panel.'
                : "You get ABTestCraft emails because this address is on the site's ABTestCraft email list.")
            . "\nStop getting them: "
            . $this->unsubscribeUrl($recipient['token']);
    }

    /**
     * The "Stop getting them" link: on the front end, like share links, so it
     * works for people outside the team when the control panel is behind an
     * IP allowlist or a login. The control panel on headless sites (their
     * front end is somewhere else, as Craft does for action URLs) and when the
     * primary site has no URLs.
     */
    public function unsubscribeUrl(string $token): string
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $path = $general->actionTrigger . '/' . self::UNSUBSCRIBE_ACTION;
        $params = [self::UNSUBSCRIBE_PARAM => $token];
        $site = Craft::$app->getSites()->getPrimarySite();
        if ($general->headlessMode || !$site->hasUrls || !$site->getBaseUrl()) {
            return $this->linkUrl($path, $params);
        }

        // A base URL from @web needs the address an admin last saw (see linkUrl)
        $usesWeb = str_contains((string) $site->getBaseUrl(false), '@web');
        $trusted = ABTestCraft::getInstance()->state->get(self::WEB_URL_KEY);
        if (!$usesWeb || $trusted === null || !Craft::$app->getRequest()->isWebAliasSetDynamically) {
            // The base URL's scheme: from the command line, with the script name in URLs,
            // Craft would otherwise use http
            $scheme = parse_url((string) $site->getBaseUrl(), PHP_URL_SCHEME);

            return UrlHelper::siteUrl($path, $params, is_string($scheme) ? $scheme : null, $site->id);
        }

        return $this->withWebUrl(
            $trusted,
            fn(?string $scheme) => UrlHelper::siteUrl($path, $params, $scheme, $site->id)
        );
    }

    /**
     * Results page link (respects the site's control panel path)
     */
    private function resultsUrl(Test $test): string
    {
        return $this->cpLink($this->linkUrl("abtestcraft/tests/{$test->id}/results"));
    }

    /**
     * Marks a control panel link in an email, around it: it goes only to recipients who can open the plugin there.
     * Others (a client, an agency on the email list) got a link to a login they don't have (R17-JA1).
     */
    private const CP_LINK = "\u{2063}";

    private function cpLink(string $url): string
    {
        return self::CP_LINK . $url . self::CP_LINK;
    }

    /**
     * The email as this recipient gets it: control panel links only if they can open them
     */
    private function bodyFor(string $body, string $email): string
    {
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail($email);
        $user = $user?->getStatus() === User::STATUS_ACTIVE ? $user : null;

        return (string) preg_replace_callback(
            '/' . self::CP_LINK . '(.*?)' . self::CP_LINK . '/u',
            // Each page has its own permission (R18-X4)
            fn(array $link) => match (true) {
                str_contains($link[1], 'abtestcraft/emails') => ABTestCraft::canManageEmails($user),
                preg_match('~abtestcraft/tests/\d+(?:$|[?&])~', $link[1]) === 1 => ABTestCraft::canManageTests($user),
                default => ABTestCraft::canViewResults($user),
            } ? $link[1] : "in the site's control panel, for people with an account there",
            $body
        );
    }

    /**
     * A control panel link for an email. Emails are often sent where Craft
     * can't be sure of the site's address: from the queue or cron on the
     * command line (none, so "@web/admin/..." links), or after a visitor's
     * request when `@web` isn't defined (Craft takes it from the request's
     * Host header, which a visitor can forge). There the address an admin
     * last saw in the control panel is used instead (see rememberWebUrl).
     * Sites that define `@web` or `baseCpUrl` keep their own (Craft uses
     * `baseCpUrl` only in URLs without index.php).
     *
     * @param array<string, string|int> $params Query parameters
     */
    public function linkUrl(string $path, array $params = []): string
    {
        $request = Craft::$app->getRequest();
        $general = Craft::$app->getConfig()->getGeneral();
        $trusted = ABTestCraft::getInstance()->state->get(self::WEB_URL_KEY);
        if (
            $trusted === null
            || !$request->isWebAliasSetDynamically
            || ($general->baseCpUrl && $general->omitScriptNameInUrls)
        ) {
            return UrlHelper::cpUrl($path, $params ?: null);
        }

        return $this->withWebUrl($trusted, fn(?string $scheme) => UrlHelper::cpUrl($path, $params ?: null, $scheme));
    }

    /**
     * Build a URL with `@web` set to a trusted address, and its scheme (Craft
     * would otherwise use http on the command line)
     *
     * @param callable(string|null): string $build
     */
    private function withWebUrl(string $webUrl, callable $build): string
    {
        $current = Craft::getAlias('@web', false);
        Craft::setAlias('@web', $webUrl);
        try {
            $scheme = parse_url($webUrl, PHP_URL_SCHEME);
            return $build(is_string($scheme) ? $scheme : null);
        } finally {
            Craft::setAlias('@web', $current === false ? null : $current);
        }
    }

    /**
     * Keep the site's address from admins' control panel requests (their
     * browser sends the real one), for the links in emails sent without a
     * trustworthy address (see linkUrl). Runs after every web request: a cache
     * read on most control panel pages, the database read again hourly, and a
     * write only when the address changes. Not other users: a forged Host
     * header from a less trusted account would otherwise change where the links
     * in everyone's emails go.
     */
    public function rememberWebUrl(): void
    {
        try {
            $request = Craft::$app->getRequest();
            if (!$request->getIsCpRequest()) {
                return;
            }
            $user = Craft::$app->getUser();
            if ($user->getIsGuest()) {
                return;
            }
            $webUrl = Craft::getAlias('@web', false);
            if (!is_string($webUrl) || !preg_match('#^https?://[^/@\s]+#i', $webUrl)) {
                return;
            }
            $webUrl = rtrim($webUrl, '/');

            // Already stored (as of the last hour)
            $cache = Craft::$app->getCache();
            if ($cache->get(self::WEB_URL_CACHE_KEY) === $webUrl) {
                return;
            }
            // Admins only: Craft takes @web from the request's Host header, so
            // anyone whose request is trusted here can choose where the links
            // in everyone's emails go
            if (!$user->getIdentity()?->admin) {
                return;
            }

            LockWait::bounded(static function () use ($webUrl): void {
                $state = ABTestCraft::getInstance()->state;
                if ($state->get(self::WEB_URL_KEY) !== $webUrl) {
                    $state->set(self::WEB_URL_KEY, $webUrl);
                }
            });
            $cache->set(self::WEB_URL_CACHE_KEY, $webUrl, 3600);
        } catch (\Throwable $e) {
            Craft::warning('Could not remember the site address for email links: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Record that a test's winner email was sent, so it isn't sent again
     */
    private function markSignificanceNotified(Test $test): void
    {
        if (!$test->id) {
            return;
        }

        try {
            // Stored in UTC like every Craft date, so it reads back correctly
            $now = new DateTime();
            TestRecord::updateAll(['significanceNotifiedAt' => Db::prepareDateForDb($now)], ['id' => $test->id]);
            $test->significanceNotifiedAt = $now;
        } catch (\Throwable $e) {
            Craft::error(
                "Failed to record the winner email for test '{$test->handle}': " . $e->getMessage(),
                __METHOD__
            );
        }
    }
}
