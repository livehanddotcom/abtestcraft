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
use livehand\abtestcraft\migrations\m261207_000001_email_recipients;
use livehand\abtestcraft\services\NotificationService;
use livehand\abtestcraft\services\DiagnosticsService;
use livehand\abtestcraft\services\RecipientsService;

/**
 * The Emails page: who gets ABTestCraft emails besides the addresses in the
 * settings (typed addresses and "Email me"), the link to stop in each email,
 * development sites, and the weekly summary's switch
 */
class EmailListIntegrationTest extends Unit
{
    private const STATE_KEYS = ['emailWeeklySummary', 'emailListOnDevelopmentSites', 'weeklySummarySentOn', 'weeklySummaryOutcome'];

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
        $this->assertSame(
            'That address is in the plugin’s settings, so it already gets every email.',
            $plugin->recipients->addAddress('dev@example.com')
        );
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
        $this->assertStringContainsString(NotificationService::UNSUBSCRIBE_ACTION, $byAddress['client@example.com']);
        $this->assertStringContainsString(NotificationService::UNSUBSCRIBE_PARAM . '=' . $client['token'], $byAddress['client@example.com']);
        $this->assertStringNotContainsString($client['token'], $byAddress[$viewer->email]);
        $this->assertCount(2, $entries, 'Email me twice is one entry');
    }

    /**
     * R17-JA1: everyone got the control panel links, though the list is for people without an account too (a
     * client, an agency): a link to a login they don't have
     */
    public function testControlPanelLinksGoOnlyToPeopleWhoCanOpenThem(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->getSettings()->notificationEmails = 'Dev@Example.com';
        $this->assertNull($plugin->recipients->addAddress('client@example.com'));
        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $plugin->recipients->addUser($viewer);
        $admin = $this->createUser([]);
        $admin->admin = true;
        $this->assertTrue(Craft::$app->getElements()->saveElement($admin, false));
        $this->assertNull($plugin->recipients->addAddress((string) $admin->email));

        $test = new \livehand\abtestcraft\models\Test(['id' => 7]);
        $link = (new \ReflectionMethod($plugin->notifications, 'resultsUrl'))->invoke($plugin->notifications, $test);
        $this->assertTrue($plugin->notifications->send('Subject', "View results: {$link}", 'test'));

        $byAddress = array_column($this->sent, 'body', 'to');
        $url = $plugin->notifications->linkUrl('abtestcraft/tests/7/results');
        foreach ([$viewer->email, $admin->email] as $email) {
            $this->assertStringStartsWith("View results: {$url}\n", $byAddress[$email], "{$email} can open it");
        }
        foreach (['Dev@Example.com', 'client@example.com'] as $email) {
            $this->assertStringStartsWith(
                "View results: in the site's control panel, for people with an account there\n",
                $byAddress[$email],
                "{$email} has no account"
            );
        }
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
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, ['accesscp', 'accessplugin-abtestcraft']);
        $this->assertSame([], $recipients->getRecipients());
        $this->assertSame("can't view results", $recipients->getListEntries()[0]['reason']);
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, ['abtestcraft:viewresults', 'accesscp', 'accessplugin-abtestcraft']);
        $this->assertCount(1, $recipients->getRecipients());

        // Control panel access taken away (R6): the emails carry results, so they stop too
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, ['abtestcraft:viewresults', 'accessplugin-abtestcraft']);
        $this->assertSame([], $recipients->getRecipients());
        $this->assertSame("can't open ABTestCraft", $recipients->getListEntries()[0]['reason']);
        Craft::$app->getUserPermissions()->saveUserPermissions($viewer->id, ['abtestcraft:viewresults', 'accesscp', 'accessplugin-abtestcraft']);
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
        $recipients->removeUser($other);
        $this->assertFalse($recipients->hasUser((int) $other->id));
    }

    /**
     * A queue worker (`queue/listen`) or daemon stays running for days. Access
     * taken away in the control panel (another process) must stop its emails
     * at once, though Craft remembers each user's permissions in the process.
     */
    public function testAccessRemovedElsewhereStopsTheEmailsAtOnce(): void
    {
        $recipients = ABTestCraft::getInstance()->recipients;
        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $recipients->addUser($viewer);

        // This process now remembers the user's permissions
        $this->assertTrue($viewer->can('abtestcraft:viewresults'));
        $this->assertCount(1, $recipients->getRecipients());

        // Another process takes the permission away (straight in the database,
        // as this process wouldn't hear about it)
        $permissionId = (new Query())->select(['id'])->from('{{%userpermissions}}')
            ->where(['name' => 'abtestcraft:viewresults'])->scalar();
        Db::delete('{{%userpermissions_users}}', ['userId' => $viewer->id, 'permissionId' => $permissionId]);

        $this->assertTrue($viewer->can('abtestcraft:viewresults'), 'Craft still remembers the old permissions');
        $this->assertSame([], $recipients->getRecipients());
        $this->assertSame("can't view results", $recipients->getListEntries()[0]['reason']);
    }

    public function testAnAddressIsOnTheListOnceSoOneStopIsEnough(): void
    {
        $plugin = ABTestCraft::getInstance();
        $recipients = $plugin->recipients;
        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $this->assertNull($recipients->emailStatus($viewer));

        // Typed first, then "Email me": the user's entry replaces the typed one
        $this->assertNull($recipients->addAddress(strtoupper((string) $viewer->email)));
        $this->assertSame(RecipientsService::SOURCE_LIST, $recipients->emailStatus($viewer), 'Typed counts as on');
        $recipients->addUser($viewer);
        $entries = $recipients->getListEntries();
        $this->assertCount(1, $entries);
        $this->assertSame((int) $viewer->id, $entries[0]['userId']);

        // "Stop emailing me" also removes a typed entry with their address
        Db::delete(RecipientsService::TABLE, ['userId' => $viewer->id]);
        $this->assertNull($recipients->addAddress((string) $viewer->email));
        $recipients->removeUser($viewer);
        $this->assertSame([], $recipients->getListEntries());

        // The link in an email removes every entry with that address (here an
        // account whose address was changed to a typed one)
        $this->assertNull($recipients->addAddress('shared@example.com'));
        $recipients->addUser($viewer);
        $viewer->email = 'shared@example.com';
        $this->assertTrue(Craft::$app->getElements()->saveElement($viewer, false));
        $this->assertCount(2, $recipients->getListEntries());
        $this->assertSame(['shared@example.com'], array_column($recipients->getRecipients(), 'email'));
        $this->assertTrue($recipients->removeByToken($this->entryFor('shared@example.com', $recipients->getListEntries())['token']));
        $this->assertSame([], $recipients->getListEntries());
        $this->assertSame([], $recipients->getRecipients());

        // An address in the settings: only a developer can stop it
        $plugin->getSettings()->notificationEmails = 'Shared@Example.com';
        $this->assertSame(RecipientsService::SOURCE_SETTINGS, $recipients->emailStatus($viewer));
        $this->assertTrue($recipients->isInSettings(' shared@example.COM'));
    }

    public function testTheStopLinkIsOnTheFrontEnd(): void
    {
        $notifications = ABTestCraft::getInstance()->notifications;
        $general = Craft::$app->getConfig()->getGeneral();
        $triggerBefore = $general->actionTrigger;
        $headlessBefore = $general->headlessMode;
        $site = Craft::$app->getSites()->getPrimarySite();
        $baseUrlBefore = $site->getBaseUrl(false);
        try {
            $site->setBaseUrl('https://www.example.com/');
            $url = $notifications->unsubscribeUrl('abc');
            // ("index.php?p=actions/..." where the script name isn't left out of URLs)
            $this->assertStringStartsWith('https://www.example.com/', $url);
            $this->assertStringContainsString('actions/abtestcraft/emails/unsubscribe', $url);
            $this->assertStringContainsString('stop=abc', $url);
            $this->assertStringNotContainsString($general->cpTrigger . '/', $url);

            // The site's own action trigger
            $general->actionTrigger = 'do';
            $this->assertStringContainsString('do/abtestcraft/emails/unsubscribe', $notifications->unsubscribeUrl('abc'));

            // Headless (the front end is somewhere else), or a site without a URL: the control panel
            $general->headlessMode = true;
            $this->assertStringContainsString(
                $general->cpTrigger . '/do/abtestcraft/emails/unsubscribe',
                $notifications->unsubscribeUrl('abc')
            );
            $general->headlessMode = false;
            $site->setBaseUrl(null);
            $this->assertStringContainsString(
                $general->cpTrigger . '/do/abtestcraft/emails/unsubscribe',
                $notifications->unsubscribeUrl('abc')
            );
        } finally {
            $general->actionTrigger = $triggerBefore;
            $general->headlessMode = $headlessBefore;
            $site->setBaseUrl($baseUrlBefore);
        }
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
        $_SERVER['CRAFT_ENVIRONMENT'] = 'production-eu';
        $this->assertTrue($recipients->isProductionSite());
        $_SERVER['CRAFT_ENVIRONMENT'] = 'prd';
        $this->assertTrue($recipients->isProductionSite());
        $_SERVER['CRAFT_ENVIRONMENT'] = 'preprod';
        $this->assertFalse($recipients->isProductionSite());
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

        // Only the exact token (MySQL's usual collation ignores case)
        $recipients->addAddress('client@example.com');
        $token = $this->entryFor('client@example.com', $recipients->getListEntries())['token'];
        $changed = strtoupper($token) !== $token ? strtoupper($token) : strtolower($token);
        $this->assertNull($recipients->findEmailByToken($changed));
        $this->assertFalse($recipients->removeByToken($changed));
        $this->assertNull($recipients->findEmailByToken(str_repeat('a', 500)), 'Long input is refused');
        $this->assertCount(1, $recipients->getListEntries());
    }

    /**
     * Choosing who gets the emails takes results access too: the emails carry
     * results
     */
    public function testChoosingWhoGetsEmailsNeedsResultsAccess(): void
    {
        $this->assertFalse(ABTestCraft::canManageEmails($this->createUser(['abtestcraft:manageemails'])));
        $this->assertFalse(ABTestCraft::canManageEmails($this->createUser(['abtestcraft:viewresults'])));
        $this->assertTrue(ABTestCraft::canManageEmails(
            $this->createUser(['abtestcraft:viewresults', 'abtestcraft:manageemails'])
        ));
        $this->assertFalse(ABTestCraft::canManageEmails(null));
    }

    public function testDiagnosticsMaskVisitorIdsAndAnyAddress(): void
    {
        $this->assertSame(
            'visitor [id] failed',
            DiagnosticsService::maskVisitorIds('visitor 1b4e28ba-2fa1-41d2-883f-0016d3cca427 failed')
        );
        $this->assertSame('to [email] now', DiagnosticsService::maskEmailAddresses('to josé@exämple.de now'));
        $this->assertSame('to [email] now', DiagnosticsService::maskEmailAddresses('to a.b+c@example.co.uk now'));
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
        if ($plugin->notifications->buildWeeklySummary($monday) !== null) {
            $this->assertTrue($plugin->notifications->sendWeeklySummaryIfDue($monday));
            $this->assertSame('client@example.com', $this->sent[0]['to']);
            $this->assertStringContainsString("on the Emails page: in the site's control panel", $this->sent[0]['body']);
        }

        // sendWeeklySummary in config/abtestcraft.php wins (per environment, on a copy of the live database)
        $config = Craft::$app->getConfig();
        $dirBefore = $config->configDir;
        $dirs = [];
        $useConfig = function(string $php) use ($config, &$dirs): void {
            // A new folder each time, so opcache can't serve an earlier file
            $dir = Craft::$app->getPath()->getTempPath() . '/abtc-config-' . StringHelper::randomString(8);
            mkdir($dir);
            file_put_contents("{$dir}/abtestcraft.php", $php);
            $dirs[] = $dir;
            $config->configDir = $dir;
        };
        try {
            $useConfig("<?php return ['*' => [], 'nowhere' => ['sendWeeklySummary' => false]];");
            $this->assertNull($recipients->weeklySummaryFromConfigFile(), 'Set for another environment');
            $this->assertTrue($recipients->weeklySummaryOn());
            $useConfig("<?php return ['sendWeeklySummary' => false];");
            $this->assertFalse($recipients->weeklySummaryFromConfigFile());
            $this->assertFalse($recipients->weeklySummaryOn());
        } finally {
            $config->configDir = $dirBefore;
            foreach ($dirs as $dir) {
                unlink("{$dir}/abtestcraft.php");
                rmdir($dir);
            }
        }
    }

    public function testTheUpgradeKeepsTheWeeklySummaryOn(): void
    {
        $plugin = ABTestCraft::getInstance();
        $recipients = $plugin->recipients;
        $migrate = function(): void {
            $migration = new m261207_000001_email_recipients();
            $migration->compact = true;
            $this->assertTrue($migration->safeUp());
        };

        // On in the settings (1.8.0): kept on, now from the Emails page, so saving
        // the settings page later (which drops the old setting) doesn't switch it off
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEYS]);
        $plugin->getSettings()->sendWeeklySummary = true;
        $migrate();
        $this->assertSame('1', $plugin->state->get('emailWeeklySummary'));
        $plugin->getSettings()->sendWeeklySummary = false;
        $this->assertTrue($recipients->weeklySummaryOn());

        // Off: nothing stored, the default
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEYS]);
        $migrate();
        $this->assertNull($plugin->state->get('emailWeeklySummary'));
        $this->assertFalse($recipients->weeklySummaryOn());

        // Already chosen on the Emails page: left alone
        $recipients->setWeeklySummary(false);
        $plugin->getSettings()->sendWeeklySummary = true;
        $migrate();
        $this->assertFalse($recipients->weeklySummaryOn());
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
            '- Email list: 1 typed, 2 "Email me", 1 not emailed (account deleted or not active, or can\'t open ABTestCraft or view results)',
            $text
        );
        $this->assertStringContainsString('- This site: live (set by productionSite in config/abtestcraft.php)', $text);
        $this->assertStringContainsString('- Emails go to: 2 addresses', $text);
        $this->assertStringNotContainsString('client@example.com', $text);

        // When the weekly summary last went out
        $plugin->state->set('weeklySummarySentOn', '');
        $this->assertMatchesRegularExpression('/- Weekly summary: (on|off); last due never/', $plugin->diagnostics->build());
        $plugin->state->set('weeklySummarySentOn', '2026-12-07');
        $plugin->state->set('weeklySummaryOutcome', "couldn't be sent");
        $this->assertMatchesRegularExpression(
            "/- Weekly summary: (on|off); last due 2026-12-07 \\(couldn't be sent\\)/",
            $plugin->diagnostics->build()
        );
    }

    /**
     * @param array<string> $permissions
     */
    /**
     * @param string[] $permissions
     * @param bool $canOpenPlugin With Craft's "Access the control panel" and "Access ABTestCraft", without which the
     * plugin's own permissions don't count (ABTestCraft::canAccessPlugin())
     */
    private function createUser(array $permissions, bool $canOpenPlugin = true): User
    {
        $user = new User([
            'username' => 'emails-' . strtolower(StringHelper::randomString(8)),
            'email' => 'emails-' . strtolower(StringHelper::randomString(8)) . '@example.com',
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
