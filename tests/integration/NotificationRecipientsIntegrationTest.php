<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\test\TestMailer;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\log\RecentProblemsTarget;

/**
 * The Notification Emails setting can be an environment variable
 * (`$ABTESTCRAFT_EMAILS`), so each environment emails its own people, or no one
 */
class NotificationRecipientsIntegrationTest extends Unit
{
    private string $emailsBefore = '';

    private mixed $testToBefore = null;

    /** @var callable|null */
    private $callbackBefore = null;

    /** @var array<int, array<string>> The To addresses of each email sent */
    private array $sent = [];

    protected function _before(): void
    {
        $this->emailsBefore = ABTestCraft::getInstance()->getSettings()->notificationEmails;
        // The test site sends every email to one address: see where they would go
        $general = Craft::$app->getConfig()->getGeneral();
        $this->testToBefore = $general->testToEmailAddress;
        $general->testToEmailAddress = null;
        $mailer = Craft::$app->getMailer();
        $this->assertInstanceOf(TestMailer::class, $mailer);
        $this->callbackBefore = $mailer->callback;
        $mailer->callback = function($message): void {
            $this->sent[] = array_keys((array) $message->getTo());
        };
    }

    protected function _after(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = $this->emailsBefore;
        Craft::$app->getMailer()->callback = $this->callbackBefore;
        Craft::$app->getConfig()->getGeneral()->testToEmailAddress = $this->testToBefore;
        unset($_SERVER['ABTESTCRAFT_TEST_EMAILS']);
    }

    public function testEmailsGoToTheAddressesInTheEnvironmentVariable(): void
    {
        $_SERVER['ABTESTCRAFT_TEST_EMAILS'] = 'owner@example.com, team@example.com';
        ABTestCraft::getInstance()->getSettings()->notificationEmails = '$ABTESTCRAFT_TEST_EMAILS';
        $notifications = ABTestCraft::getInstance()->notifications;

        $this->assertTrue($notifications->hasRecipients());
        $this->assertTrue($notifications->send('Subject', 'Body', 'test'));
        $this->assertSame([['owner@example.com'], ['team@example.com']], $this->sent);
    }

    public function testAnUnsetEnvironmentVariableSendsNothing(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = '$ABTESTCRAFT_TEST_EMAILS';
        $notifications = ABTestCraft::getInstance()->notifications;

        $this->assertFalse($notifications->hasRecipients());
        $this->assertFalse($notifications->send('Subject', 'Body', 'test'));
        $this->assertSame([], $this->sent);
    }

    /**
     * A send the email settings can't deliver (Sendmail on Craft Cloud, which
     * has no mail server, say) isn't counted, and says so in diagnostics
     * without the address
     */
    public function testAnEmailThatCantBeDeliveredIsntCountedAsSent(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'owner@example.com';
        Craft::$app->getMailer()->callback = function(): void {
            throw new \Symfony\Component\Mailer\Exception\TransportException('Unable to connect');
        };

        // Catch what's logged
        $loggerBefore = \Yii::getLogger();
        $logger = new \yii\log\Logger(['flushInterval' => 1000000]);
        \Yii::setLogger($logger);
        try {
            $this->assertFalse(ABTestCraft::getInstance()->notifications->send('Subject', 'Body', 'test'));
        } finally {
            \Yii::setLogger($loggerBefore);
        }

        // The error logged, kept for diagnostics as at the end of a request
        $logged = array_values(array_filter(
            $logger->messages,
            // Craft 5.0.0's mailer throws (caught: "Failed to send"); later ones return false
            fn($message) => is_string($message[0]) && preg_match("/^(Couldn't|Failed to) send test email/", $message[0])
        ));
        $this->assertCount(1, $logged);
        $this->assertStringContainsString('owner@example.com', $logged[0][0], 'The site\'s own log names the address');

        $state = ABTestCraft::getInstance()->state;
        $problemsBefore = $state->get(RecentProblemsTarget::STATE_KEY);
        try {
            $target = new RecentProblemsTarget();
            $target->messages = $logged;
            $target->export();

            $text = ABTestCraft::getInstance()->diagnostics->build(null, false);
            $this->assertMatchesRegularExpression("/(Couldn't|Failed to) send test email to \\[email\\]: /", $text);
            $this->assertStringNotContainsString('owner@example.com', $text);
            $this->assertMatchesRegularExpression('/- Sent with: \w+/', $text);
            $this->assertStringNotContainsString('Sent with: unknown', $text, 'The transport is named');
        } finally {
            $state->set(RecentProblemsTarget::STATE_KEY, $problemsBefore ?? '[]');
        }
    }
}
