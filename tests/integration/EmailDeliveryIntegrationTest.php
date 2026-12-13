<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\User;
use craft\events\RegisterCpAlertsEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\i18n\Locale;
use craft\test\TestMailer;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\NotificationService;

/**
 * When Craft's email settings can't deliver ABTestCraft's emails (Sendmail on
 * Craft Cloud, say), the people who can fix it are told; and what emails say
 * reads the same whichever site's request sends them
 */
class EmailDeliveryIntegrationTest extends Unit
{
    private const STATE_KEYS = ['emailDeliveryFailure', 'emailWeeklySummary', 'emailListOnDevelopmentSites', 'weeklySummarySentOn', 'weeklySummaryTime', 'weeklySummaryOutcome'];

    /** @var array<string, string|null> */
    private array $stateBefore = [];

    /** @var array<int> */
    private array $userIds = [];

    private string $emailsBefore = '';
    private ?bool $productionBefore = null;
    private mixed $testToBefore = null;
    private mixed $identityBefore = null;

    /** @var callable|null */
    private $callbackBefore = null;

    /** @var array<int, string> The To address of each email sent */
    private array $sent = [];

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach (self::STATE_KEYS as $key) {
            $this->stateBefore[$key] = $plugin->state->get($key);
        }
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEYS]);
        $this->emailsBefore = $plugin->getSettings()->notificationEmails;
        // A development site that doesn't email the Emails page's list: only
        // the addresses in the settings get these emails
        $this->productionBefore = $plugin->getSettings()->productionSite;
        $plugin->getSettings()->productionSite = false;
        $this->identityBefore = Craft::$app->getUser()->getIdentity();

        // The test site sends every email to one address: see where they would go
        $general = Craft::$app->getConfig()->getGeneral();
        $this->testToBefore = $general->testToEmailAddress;
        $general->testToEmailAddress = null;
        $mailer = Craft::$app->getMailer();
        $this->assertInstanceOf(TestMailer::class, $mailer);
        $this->callbackBefore = $mailer->callback;
        $this->deliver();
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEYS]);
        foreach ($this->stateBefore as $key => $value) {
            if ($value !== null) {
                $plugin->state->set($key, $value);
            }
        }
        $plugin->getSettings()->notificationEmails = $this->emailsBefore;
        $plugin->getSettings()->productionSite = $this->productionBefore;
        Craft::$app->getMailer()->callback = $this->callbackBefore;
        Craft::$app->getConfig()->getGeneral()->testToEmailAddress = $this->testToBefore;
        Craft::$app->getUser()->setIdentity($this->identityBefore);
        foreach ($this->userIds as $id) {
            $user = User::find()->id($id)->status(null)->one();
            if ($user) {
                Craft::$app->getElements()->deleteElement($user, true);
            }
        }
    }

    /**
     * An email no one could be sent is remembered (which one, and when) until
     * one gets through, and diagnostics say so
     */
    public function testAFailedDeliveryIsRememberedUntilAnEmailGetsThrough(): void
    {
        $plugin = ABTestCraft::getInstance();
        $notifications = $plugin->notifications;

        // No one to email: nothing to remember
        $plugin->getSettings()->notificationEmails = '';
        $this->assertSame([], $plugin->recipients->getRecipients());
        $this->assertFalse($notifications->send('Subject', 'Body', 'winner'));
        $this->assertNull($notifications->lastDeliveryFailure());
        $this->assertStringContainsString('- Last email: delivered, or none sent yet', $plugin->diagnostics->build(null, false));

        // Craft's email settings fail
        $plugin->getSettings()->notificationEmails = 'owner@example.com, team@example.com';
        $this->failDelivery();
        $before = new \DateTime('-1 minute');
        $this->assertFalse($notifications->send('Subject', 'Body', 'winner'));
        $failure = $notifications->lastDeliveryFailure();
        $this->assertNotNull($failure);
        $this->assertSame('winner', $failure['email']);
        $this->assertGreaterThan($before, $failure['at']);
        $text = $plugin->diagnostics->build(null, false);
        $this->assertMatchesRegularExpression(
            "/- Last email: couldn't be delivered to anyone \\(winner, \\d{4}-\\d\\d-\\d\\d \\d\\d:\\d\\d UTC\\)/",
            $text
        );
        $this->assertStringNotContainsString('owner@example.com', $text);

        // The next failure replaces it
        $this->assertFalse($notifications->send('Subject', 'Body', 'scheduled end'));
        $this->assertSame('scheduled end', $notifications->lastDeliveryFailure()['email'] ?? null);

        // One delivered copy is enough to forget it
        $first = true;
        Craft::$app->getMailer()->callback = function($message) use (&$first): void {
            if ($first) {
                $first = false;
                throw new \Symfony\Component\Mailer\Exception\TransportException('Unable to connect');
            }
            $this->sent[] = (string) array_key_first((array) $message->getTo());
        };
        $this->assertTrue($notifications->send('Subject', 'Body', 'winner'));
        $this->assertSame(['team@example.com'], $this->sent);
        $this->assertNull($notifications->lastDeliveryFailure());
        $this->assertStringContainsString('- Last email: delivered, or none sent yet', $plugin->diagnostics->build(null, false));
    }

    /**
     * Admins (who can fix Craft's email settings) and people who manage
     * ABTestCraft's emails see the warning on ABTestCraft's pages; others don't
     */
    public function testTheDeliveryAlertIsForAdminsAndEmailManagers(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->notificationEmails = 'owner@example.com';
        $admin = $this->admin();
        $manager = $this->createUser(['abtestcraft:viewresults', 'abtestcraft:manageEmails']);
        $viewer = $this->createUser(['abtestcraft:viewresults']);

        // All delivered: no warning
        $this->assertSame([], $this->alertsFor($admin));

        $this->failDelivery();
        $plugin->notifications->send('Subject', 'Body', 'weekly summary');

        $alerts = $this->alertsFor($admin);
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('couldn’t send its last email (the weekly summary email, on ', $alerts[0]);
        $this->assertStringContainsString('Craft Cloud needs a mail adapter', $alerts[0]);
        $this->assertStringContainsString('settings/email', $alerts[0], 'Admins get a link to the email settings');

        $alerts = $this->alertsFor($manager);
        $this->assertCount(1, $alerts);
        $this->assertStringNotContainsString('settings/email', $alerts[0], 'Only admins can open the email settings');

        $this->assertSame([], $this->alertsFor($viewer));

        // Gone once an email gets through
        $this->deliver();
        $plugin->notifications->send('Subject', 'Body', 'winner');
        $this->assertSame([], $this->alertsFor($admin));
    }

    /**
     * Once the Emails page's switch is saved, the Send Weekly Summary setting
     * isn't used, and diagnostics say so (a site showing "true" in the
     * settings but getting no summaries is otherwise baffling)
     */
    public function testDiagnosticsSayWhenTheWeeklySummarySettingIsntUsed(): void
    {
        $plugin = ABTestCraft::getInstance();
        $recipients = $plugin->recipients;

        $this->assertFalse($recipients->weeklySummarySwitchDecides());
        $text = $plugin->diagnostics->build(null, false);
        $this->assertMatchesRegularExpression('/- sendWeeklySummary: (yes|no)\n/', $text);

        $recipients->setWeeklySummary(false);
        $this->assertTrue($recipients->weeklySummarySwitchDecides());
        $text = $plugin->diagnostics->build(null, false);
        $this->assertMatchesRegularExpression(
            "/- sendWeeklySummary: (yes|no) \\(not used: the Emails page's switch decides\\)\n/",
            $text
        );

        // config/abtestcraft.php wins over both
        $config = Craft::$app->getConfig();
        $dirBefore = $config->configDir;
        $dir = Craft::$app->getPath()->getTempPath() . '/abtc-config-' . StringHelper::randomString(8);
        mkdir($dir);
        file_put_contents("{$dir}/abtestcraft.php", "<?php return ['sendWeeklySummary' => true];");
        $config->configDir = $dir;
        try {
            $this->assertFalse($recipients->weeklySummarySwitchDecides());
        } finally {
            $config->configDir = $dirBefore;
            unlink("{$dir}/abtestcraft.php");
            rmdir($dir);
        }
    }

    /**
     * Craft's SMTP and Gmail settings use Symfony's EsmtpTransport: named SMTP
     */
    public function testDiagnosticsCallSmtpSmtp(): void
    {
        $mailerBefore = Craft::$app->getMailer();
        try {
            // Built without connecting
            Craft::$app->set('mailer', new \craft\mail\Mailer(['transport' => ['dsn' => 'smtp://localhost:2525']]));
            $this->assertStringContainsString('- Sent with: SMTP', ABTestCraft::getInstance()->diagnostics->build(null, false));
        } finally {
            Craft::$app->set('mailer', $mailerBefore);
        }
    }

    /**
     * Emails are in English, so amounts and counts are too, even when the
     * request that sends one (a visit to a French site, say) uses another
     * language's formats
     */
    public function testAmountsAndCountsInEmailsAreInEnglish(): void
    {
        $formatterBefore = Craft::$app->getFormatter();
        $cached = new \ReflectionProperty(NotificationService::class, 'englishFormatter');
        $cached->setValue(null, null);
        Craft::$app->set('formatter', (new Locale('fr-FR'))->getFormatter());
        try {
            $money = new \ReflectionMethod(NotificationService::class, 'money');
            $this->assertSame('$1,234.50', $money->invoke(null, 1234.5, 'USD'));
            $this->assertSame('1,234.50', $money->invoke(null, 1234.5, null));

            $days = new \ReflectionMethod(NotificationService::class, 'days');
            $this->assertSame('1,500 days', $days->invoke(null, 1500));
            $this->assertSame('1 more day', $days->invoke(null, 1, 'more '));
        } finally {
            Craft::$app->set('formatter', $formatterBefore);
            $cached->setValue(null, null);
        }
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * The alerts ABTestCraft adds about email delivery, for a user
     *
     * @return array<string>
     */
    private function alertsFor(User $user): array
    {
        Craft::$app->getUser()->setIdentity($user);
        $event = new RegisterCpAlertsEvent();
        $method = new \ReflectionMethod(ABTestCraft::class, 'registerDeliveryAlert');
        $method->invoke(ABTestCraft::getInstance(), $event);

        return $event->alerts;
    }

    /**
     * Safety guardrail and schedule emails are always sent, so with both optional emails off the "no one gets
     * them" alert still shows while a test that hasn't ended has a guardrail or a schedule
     */
    public function testTheNoRecipientsAlertShowsForAGuardrailWithOptionalEmailsOff(): void
    {
        $plugin = ABTestCraft::getInstance();
        $notificationsBefore = $plugin->notifications;
        $significanceBefore = $plugin->getSettings()->sendSignificanceEmail;
        $plugin->set('notifications', new class extends NotificationService {
            public function hasRecipients(): bool
            {
                return false;
            }
        });
        $plugin->getSettings()->sendSignificanceEmail = false;
        $plugin->state->set('emailWeeklySummary', '0');
        $plugin->getSettings()->productionSite = true;
        $alert = new \ReflectionMethod(ABTestCraft::class, 'noRecipientsAlert');
        $record = null;
        try {
            $hasOne = (new \ReflectionMethod(ABTestCraft::class, 'hasTestThatEmails'))->invoke($plugin);
            if (!$hasOne) {
                $this->assertNull($alert->invoke($plugin));
            }

            $entry = \craft\elements\Entry::find()->status(null)->one();
            $record = new \livehand\abtestcraft\records\TestRecord();
            $record->siteId = (int) $entry->siteId;
            $record->name = 'Guardrail alert test';
            $record->handle = 'guardrailAlert' . StringHelper::randomString(8);
            $record->status = \livehand\abtestcraft\models\Test::STATUS_DRAFT;
            $record->controlEntryId = (int) $entry->id;
            $record->goalType = 'phone';
            $record->guardrail = ['enabled' => true];
            $record->save(false);

            $this->assertStringContainsString('safety guardrail or a schedule', (string) $alert->invoke($plugin));
        } finally {
            $record?->delete();
            $plugin->set('notifications', $notificationsBefore);
            $plugin->getSettings()->sendSignificanceEmail = $significanceBefore;
        }
    }

    /**
     * R18-JD-1: the weekly summary listed tests that ended in the 7 times 24 hours before it went out, with the first
     * visit after 8: a test that ended in between was in no summary, or in two. R18-JD-2, JF-1: and what it says.
     */
    public function testTheWeeklySummaryCoversTheTimeSinceTheLastOne(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->notificationEmails = 'client@example.com';
        $plugin->state->set('emailWeeklySummary', '1');
        $zone = \livehand\abtestcraft\helpers\SiteTime::zone();
        $at = fn(string $time) => new \DateTime($time, new \DateTimeZone($zone instanceof \DateTimeZone ? $zone->getName() : $zone));
        $bodies = [];
        $before = $plugin->notifications;
        $plugin->set('notifications', new class($bodies) extends NotificationService {
            public function __construct(private array &$bodies)
            {
                parent::__construct();
            }

            public function send(string $subject, string $body, string $context): bool
            {
                $this->bodies[] = $body;
                return true;
            }
        });
        $ids = [];
        try {
            $entryId = (int) \craft\elements\Entry::find()->status(null)->ids()[0];
            $tests = [
                // After the first summary's week began, before and after it went out at 8:02
                'R18 ended Sunday' => '2030-03-10 12:00',
                'R18 ended Monday early' => '2030-03-11 08:01',
                'R18 ended Monday late' => '2030-03-11 08:30',
            ];
            foreach ($tests as $name => $ended) {
                $record = new \livehand\abtestcraft\records\TestRecord();
                $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
                $record->name = $name;
                $record->handle = 'summary' . StringHelper::randomString(8);
                $record->status = \livehand\abtestcraft\models\Test::STATUS_COMPLETED;
                $record->controlEntryId = $entryId;
                $record->goalType = 'phone';
                $record->startedAt = Db::prepareDateForDb($at('2030-03-01 12:00'));
                $record->endedAt = Db::prepareDateForDb($at($ended));
                $record->save(false);
                $ids[] = (int) $record->id;
            }
            // The last one's winner is shown to phones only
            $record->winnerVariant = 'variant';
            $record->serveWinner = true;
            $record->serveWinnerToGroup = true;
            $record->targeting = ['device' => 'mobile'];
            $record->save(false);

            // 8:02 one Monday, and not until 11 the next
            $this->assertTrue($plugin->notifications->sendWeeklySummaryIfDue($at('2030-03-11 08:02')));
            $this->assertTrue($plugin->notifications->sendWeeklySummaryIfDue($at('2030-03-18 11:00')));
        } finally {
            $plugin->set('notifications', $before);
            \livehand\abtestcraft\records\TestRecord::deleteAll(['id' => $ids]);
        }

        $this->assertCount(2, $bodies);
        $in = fn(string $body) => array_values(array_filter(array_keys($tests), fn(string $name) => str_contains($body, $name)));
        $this->assertSame(['R18 ended Sunday', 'R18 ended Monday early'], $in($bodies[0]));
        $this->assertSame(['R18 ended Monday late'], $in($bodies[1]));
        $this->assertStringContainsString('R18 ended Monday late: Variant was chosen as the winner (shown to mobile', $bodies[1]);
    }

    /**
     * An email decided during a web request is queued, so the visitor whose
     * request ran the check doesn't wait for the mail server (a minute per
     * address when it doesn't answer). The job has time for every address, so
     * the queue doesn't run it again; it sends and records as sending now does.
     */
    public function testEmailsDecidedDuringAWebRequestAreQueued(): void
    {
        $plugin = ABTestCraft::getInstance();
        $before = $plugin->notifications;
        $plugin->set('notifications', new class extends NotificationService {
            protected function sendsLater(): bool
            {
                return true;
            }
        });
        $queueIds = [];
        try {
            $addresses = array_map(fn(int $i) => "person{$i}@example.com", range(1, 6));
            $plugin->getSettings()->notificationEmails = implode(', ', $addresses);
            $lastId = (int) (new \craft\db\Query())->from('{{%queue}}')->max('id');

            $this->assertTrue($plugin->notifications->send('Subject', 'Body', 'scheduled start'));
            $this->assertSame([], $this->sent, 'Nothing sent during the request');
            $rows = (new \craft\db\Query())->select(['id', 'job', 'ttr', 'description'])->from('{{%queue}}')
                ->where(['>', 'id', $lastId])->all();
            $queueIds = array_column($rows, 'id');
            $this->assertCount(1, $rows);
            $this->assertSame('Sending an ABTestCraft email', $rows[0]['description']);
            $this->assertSame(70 * 6 + 60, (int) $rows[0]['ttr'], 'A minute and more for each address');

            // The job sends it to everyone, as sending at once does
            $job = Craft::$app->getQueue()->serializer->unserialize(
                is_resource($rows[0]['job']) ? stream_get_contents($rows[0]['job']) : $rows[0]['job']
            );
            $this->assertInstanceOf(\livehand\abtestcraft\jobs\SendEmailJob::class, $job);
            $job->execute(Craft::$app->getQueue());
            $this->assertSame($addresses, $this->sent);

            // A job that can't deliver is remembered for the control panel's alert
            $this->failDelivery();
            $job->execute(Craft::$app->getQueue());
            $this->assertSame('scheduled start', $plugin->notifications->lastDeliveryFailure()['email'] ?? null);
        } finally {
            Db::delete('{{%queue}}', ['id' => $queueIds]);
            $plugin->set('notifications', $before);
        }
    }

    /**
     * A queue worker started before the update still has 1.9.0's email service
     * loaded, which has no deliver(): the job sends with its send() instead
     */
    public function testAQueuedEmailIsSentByAWorkerStartedBeforeTheUpdate(): void
    {
        $plugin = ABTestCraft::getInstance();
        $before = $plugin->notifications;
        $old = new class extends \yii\base\Component {
            /** @var array<int, string> */
            public array $sent = [];

            public function send(string $subject, string $body, string $context): bool
            {
                $this->sent[] = "{$context}: {$subject}";
                return true;
            }
        };
        $plugin->set('notifications', $old);
        try {
            (new \livehand\abtestcraft\jobs\SendEmailJob(['subject' => 'Subject', 'body' => 'Body', 'context' => 'guardrail']))
                ->execute(Craft::$app->getQueue());
            $this->assertSame(['guardrail: Subject'], $old->sent);
        } finally {
            $plugin->set('notifications', $before);
        }
    }

    private function failDelivery(): void
    {
        Craft::$app->getMailer()->callback = function(): void {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Unable to connect');
        };
    }

    private function deliver(): void
    {
        Craft::$app->getMailer()->callback = function($message): void {
            $this->sent[] = (string) array_key_first((array) $message->getTo());
        };
    }

    private function admin(): User
    {
        $admin = User::find()->admin()->status(null)->one();
        $this->assertNotNull($admin, 'Needs an admin user');

        return $admin;
    }

    /**
     * @param string[] $permissions
     * @param bool $canOpenPlugin With Craft's "Access the control panel" and "Access ABTestCraft", without which the
     * plugin's own permissions don't count (ABTestCraft::canAccessPlugin())
     */
    private function createUser(array $permissions, bool $canOpenPlugin = true): User
    {
        $user = new User([
            'username' => 'delivery-' . strtolower(StringHelper::randomString(8)),
            'email' => 'delivery-' . strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        $this->userIds[] = (int) $user->id;
        Craft::$app->getUserPermissions()->saveUserPermissions(
            $user->id,
            $canOpenPlugin ? array_values(array_unique([...$permissions, 'accesscp', 'accessplugin-abtestcraft'])) : $permissions
        );

        return User::find()->id($user->id)->status(null)->one();
    }

    public function testDiagnosticsSaysHowManyEmailsWaitInTheQueue(): void
    {
        // R13 J4: with no queue runner, emails sent from a page view wait in the queue; Diagnostics said only
        // "delivered, or none sent yet"
        $queue = Craft::$app->getQueue();
        if (!$queue instanceof \craft\queue\Queue) {
            $this->markTestSkipped('Needs Craft\'s database queue');
        }
        $plugin = ABTestCraft::getInstance();
        $before = $this->waitingLine($plugin->diagnostics->build(null, false));
        $id = $queue->push(new \livehand\abtestcraft\jobs\SendEmailJob([
            'subject' => 'Waiting',
            'body' => 'Body',
            'context' => 'winner',
        ]));
        try {
            $after = $this->waitingLine($plugin->diagnostics->build(null, false));
            $this->assertSame($before + 1, $after);
        } finally {
            \craft\helpers\Db::delete(\craft\db\Table::QUEUE, ['id' => $id]);
        }
    }

    private function waitingLine(string $diagnostics): int
    {
        $this->assertMatchesRegularExpression('/- Waiting in the queue: \d+ emails?; /', $diagnostics);
        preg_match('/- Waiting in the queue: (\d+) email/', $diagnostics, $m);
        return (int) $m[1];
    }
}
