<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\test\TestMailer;
use DateTime;
use DateTimeZone;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\NotificationService;
use livehand\abtestcraft\services\RecipientsService;

/**
 * The Emails page: who gets ABTestCraft emails besides the addresses in the
 * settings (typed addresses and "Email me"), the link to stop in each email,
 * development sites, and the weekly summary's switch
 */
class EmailListIntegrationTest extends Unit
{
    private const STATE_KEYS = ['emailWeeklySummary', 'emailListOnDevelopmentSites', 'weeklySummarySentOn'];

    /** @var array<string, string|null> */
    private array $stateBefore = [];

    /** @var array<int> */
    private array $idsBefore = [];

    /** @var array<int> */
    private array $userIds = [];

    private string $emailsBefore = '';
    private ?bool $productionBefore = null;
    private bool $weeklyBefore = false;
    private bool $devModeBefore = true;
    private mixed $testToBefore = null;
    private mixed $environmentBefore = null;
    private bool $hadEnvironment = false;

    /** @var callable|null */
    private $callbackBefore = null;

    /** @var array<int, array{to: string, body: string}> */
    private array $sent = [];

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach (self::STATE_KEYS as $key) {
            $this->stateBefore[$key] = $plugin->state->get($key);
        }
        $this->idsBefore = array_map('intval', (new Query())->select(['id'])->from(RecipientsService::TABLE)->column());
        $settings = $plugin->getSettings();
        $this->emailsBefore = $settings->notificationEmails;
        $this->productionBefore = $settings->productionSite;
        $this->weeklyBefore = $settings->sendWeeklySummary;
        $general = Craft::$app->getConfig()->getGeneral();
        $this->devModeBefore = $general->devMode;
        $this->testToBefore = $general->testToEmailAddress;
        $this->hadEnvironment = array_key_exists('CRAFT_ENVIRONMENT', $_SERVER);
        $this->environmentBefore = $_SERVER['CRAFT_ENVIRONMENT'] ?? null;

        // A live site, no addresses in the settings, and see where emails would go
        $settings->notificationEmails = '';
        $settings->productionSite = true;
        $general->testToEmailAddress = null;
        $mailer = Craft::$app->getMailer();
        $this->assertInstanceOf(TestMailer::class, $mailer);
        $this->callbackBefore = $mailer->callback;
        $mailer->callback = function($message): void {
            $this->sent[] = [
                'to' => (string) array_key_first((array) $message->getTo()),
                'body' => (string) $message->getSymfonyEmail()->getTextBody(),
            ];
        };
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        Db::delete(RecipientsService::TABLE, ['not', ['id' => $this->idsBefore ?: [0]]]);
        foreach ($this->userIds as $id) {
            if ($user = User::find()->id($id)->status(null)->trashed(null)->one()) {
                Craft::$app->getElements()->deleteElement($user, true);
            }
        }
        foreach ($this->stateBefore as $key => $value) {
            $value === null ? Db::delete('{{%abtestcraft_state}}', ['key' => $key]) : $plugin->state->set($key, $value);
        }
        $settings = $plugin->getSettings();
        $settings->notificationEmails = $this->emailsBefore;
        $settings->productionSite = $this->productionBefore;
        $settings->sendWeeklySummary = $this->weeklyBefore;
        $general = Craft::$app->getConfig()->getGeneral();
        $general->devMode = $this->devModeBefore;
        $general->testToEmailAddress = $this->testToBefore;
        if ($this->hadEnvironment) {
            $_SERVER['CRAFT_ENVIRONMENT'] = $this->environmentBefore;
        } else {
            unset($_SERVER['CRAFT_ENVIRONMENT']);
        }
        Craft::$app->getMailer()->callback = $this->callbackBefore;
    }

    public function testTheListAndEmailMeGetEmailsEachWithAWayToStop(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->notificationEmails = 'Dev@Example.com';
        $this->assertNull($plugin->recipients->addAddress(' Client@Example.com '));
        $this->assertNull($plugin->recipients->addAddress('dev@example.com'), 'Also in the settings: listed, sent once');
        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $plugin->recipients->addUser($viewer);
        $plugin->recipients->addUser($viewer);

        $this->assertTrue($plugin->notifications->send('Subject', 'Body', 'test'));

        $byAddress = array_column($this->sent, 'body', 'to');
        $this->assertSame(['Dev@Example.com', 'client@example.com', $viewer->email], array_keys($byAddress));
        $this->assertStringStartsWith('Body', $byAddress['Dev@Example.com']);
        $this->assertStringContainsString("because this address is in the plugin's settings", $byAddress['Dev@Example.com']);
        $this->assertStringNotContainsString('Stop getting them', $byAddress['Dev@Example.com']);
        $this->assertStringContainsString("on the site's ABTestCraft email list", $byAddress['client@example.com']);
        $this->assertStringContainsString('you chose "Email me"', $byAddress[$viewer->email]);

        // Each list member's own link
        $entries = $plugin->recipients->getListEntries();
        $client = $this->entryFor('client@example.com', $entries);
        $this->assertStringContainsString(NotificationService::UNSUBSCRIBE_PATH, $byAddress['client@example.com']);
        $this->assertStringContainsString(NotificationService::UNSUBSCRIBE_PARAM . '=' . $client['token'], $byAddress['client@example.com']);
        $this->assertStringNotContainsString($client['token'], $byAddress[$viewer->email]);
        $this->assertCount(3, $entries, 'Email me twice is one entry');
    }

    public function testAddingAnAddress(): void
    {
        $recipients = ABTestCraft::getInstance()->recipients;
        $this->assertSame('Enter a valid email address.', $recipients->addAddress('not-an-email'));
        $this->assertNull($recipients->addAddress('team@example.com'));
        $this->assertSame('That address is already on the list.', $recipients->addAddress('TEAM@example.com'));

        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $recipients->addUser($viewer);
        $this->assertSame('That address is already on the list.', $recipients->addAddress($viewer->email));
    }

    public function testEmailMeFollowsTheAccount(): void
    {
        $recipients = ABTestCraft::getInstance()->recipients;
        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $recipients->addUser($viewer);
        $this->assertTrue($recipients->hasUser((int) $viewer->id));

        // A new address on the account is used
        $viewer->email = 'renamed-' . strtolower(StringHelper::randomString(6)) . '@example.com';
        $this->assertTrue(Craft::$app->getElements()->saveElement($viewer, false));
        $this->assertSame([$viewer->email], array_column($recipients->getRecipients(), 'email'));

        // Without permission to view results: kept, not emailed
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, []);
        $this->assertSame([], $recipients->getRecipients());
        $this->assertSame("can't view results", $recipients->getListEntries()[0]['reason']);
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, ['abtestcraft:viewresults']);
        $this->assertCount(1, $recipients->getRecipients());

        // A suspended account isn't emailed
        Craft::$app->getUsers()->suspendUser(User::find()->id($viewer->id)->status(null)->one());
        $this->assertSame([], $recipients->getRecipients());
        $this->assertSame('account not active', $recipients->getListEntries()[0]['reason']);

        // Deleting the user removes their entry
        Craft::$app->getElements()->deleteElement(User::find()->id($viewer->id)->status(null)->one(), true);
        $this->assertFalse($recipients->hasUser((int) $viewer->id));
        $this->assertSame([], $recipients->getListEntries());

        // And "Stop emailing me"
        $other = $this->createUser(['abtestcraft:viewresults']);
        $recipients->addUser($other);
        $recipients->removeUser((int) $other->id);
        $this->assertFalse($recipients->hasUser((int) $other->id));
    }

    public function testTheListIsntEmailedFromDevelopmentSitesUnlessSwitchedOn(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->notificationEmails = 'dev@example.com';
        $plugin->getSettings()->productionSite = false;
        $plugin->recipients->addAddress('client@example.com');

        $this->assertFalse($plugin->recipients->usesListHere());
        $this->assertSame(['dev@example.com'], array_column($plugin->recipients->getRecipients(), 'email'));

        $plugin->recipients->setListOnDevelopmentSites(true);
        $this->assertSame(
            ['dev@example.com', 'client@example.com'],
            array_column($plugin->recipients->getRecipients(), 'email')
        );
    }

    public function testWhetherThisIsTheLiveSite(): void
    {
        $recipients = ABTestCraft::getInstance()->recipients;
        $general = Craft::$app->getConfig()->getGeneral();
        ABTestCraft::getInstance()->getSettings()->productionSite = null;

        $general->devMode = true;
        $_SERVER['CRAFT_ENVIRONMENT'] = 'production';
        $this->assertFalse($recipients->isProductionSite());
        $this->assertSame('dev mode is on', $recipients->siteKindReason());

        $general->devMode = false;
        $this->assertTrue($recipients->isProductionSite());
        $_SERVER['CRAFT_ENVIRONMENT'] = 'Live';
        $this->assertTrue($recipients->isProductionSite());
        $_SERVER['CRAFT_ENVIRONMENT'] = 'staging';
        $this->assertFalse($recipients->isProductionSite());
        $this->assertSame('CRAFT_ENVIRONMENT is “staging”', $recipients->siteKindReason());
        $_SERVER['CRAFT_ENVIRONMENT'] = '';
        $this->assertTrue($recipients->isProductionSite(), 'Not set and dev mode off (Craft Cloud)');

        // Set in config/abtestcraft.php
        ABTestCraft::getInstance()->getSettings()->productionSite = false;
        $this->assertFalse($recipients->isProductionSite());
        $this->assertSame('set by productionSite in config/abtestcraft.php', $recipients->siteKindReason());
    }

    public function testLeavingFromTheLinkInAnEmail(): void
    {
        $recipients = ABTestCraft::getInstance()->recipients;
        $recipients->addAddress('client@example.com');
        $token = $this->entryFor('client@example.com', $recipients->getListEntries())['token'];

        $this->assertNull($recipients->findEmailByToken('wrong'));
        $this->assertNull($recipients->findEmailByToken(''));
        $this->assertSame('client@example.com', $recipients->findEmailByToken($token));
        $this->assertTrue($recipients->removeByToken($token));
        $this->assertNull($recipients->findEmailByToken($token), 'Used');
        $this->assertFalse($recipients->removeByToken($token));
        $this->assertSame([], $recipients->getRecipients());
    }

    public function testTheWeeklySummarySwitch(): void
    {
        $plugin = ABTestCraft::getInstance();
        $recipients = $plugin->recipients;
        $recipients->addAddress('client@example.com');
        $monday = new DateTime('2026-12-07 09:00', new DateTimeZone(Craft::$app->getTimeZone()));

        // Until the Emails page is saved: the setting (1.8.0 and before)
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEYS]);
        $plugin->getSettings()->sendWeeklySummary = true;
        $this->assertTrue($recipients->weeklySummaryOn());

        $recipients->setWeeklySummary(false);
        $this->assertFalse($recipients->weeklySummaryOn(), 'The Emails page wins');
        $this->assertFalse($plugin->notifications->sendWeeklySummaryIfDue($monday));

        $plugin->getSettings()->sendWeeklySummary = false;
        $recipients->setWeeklySummary(true);
        $this->assertTrue($recipients->weeklySummaryOn());
        if ($plugin->notifications->buildWeeklySummary() !== null) {
            $this->assertTrue($plugin->notifications->sendWeeklySummaryIfDue($monday));
            $this->assertSame('client@example.com', $this->sent[0]['to']);
            $this->assertStringContainsString('abtestcraft/emails', $this->sent[0]['body']);
        }
    }

    public function testDiagnosticsCountTheListWithoutAddresses(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->recipients->addAddress('client@example.com');
        $plugin->recipients->addUser($this->createUser(['abtestcraft:viewresults']));
        $plugin->recipients->addUser($this->createUser([]));

        $text = $plugin->diagnostics->build();

        $this->assertStringContainsString('## Emails', $text);
        $this->assertStringContainsString(
            '- Email list: 1 typed, 2 "Email me", 1 not emailed (no account, not active or can\'t view results)',
            $text
        );
        $this->assertStringContainsString('- This site: live (set by productionSite in config/abtestcraft.php)', $text);
        $this->assertStringContainsString('- Emails go to: 2 addresses', $text);
        $this->assertStringNotContainsString('client@example.com', $text);
    }

    /**
     * @param array<string> $permissions
     */
    private function createUser(array $permissions): User
    {
        $user = new User([
            'username' => 'emails-' . strtolower(StringHelper::randomString(8)),
            'email' => 'emails-' . strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        $this->userIds[] = (int) $user->id;
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

        return User::find()->id($user->id)->status(null)->one();
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private function entryFor(string $email, array $entries): array
    {
        foreach ($entries as $entry) {
            if ($entry['email'] === $email) {
                return $entry;
            }
        }
        $this->fail("No entry for {$email}");
    }
}
