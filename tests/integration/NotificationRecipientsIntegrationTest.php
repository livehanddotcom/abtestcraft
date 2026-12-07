<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\test\TestMailer;
use livehand\abtestcraft\ABTestCraft;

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
}
