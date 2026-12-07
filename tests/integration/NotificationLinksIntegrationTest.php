<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;

/**
 * Links in emails: sent from the queue or cron (no address) or after a
 * visitor's request (an address from the Host header, which they can forge),
 * they use the address a signed-in control panel user last saw
 */
class NotificationLinksIntegrationTest extends Unit
{
    private const STATE_KEY = 'controlPanelWebUrl';

    private mixed $web;
    private bool $dynamic;
    private ?string $baseCpUrl;
    private bool $omitScriptName;
    private ?string $siteBaseUrl;
    private ?string $stored;

    protected function _before(): void
    {
        $this->web = Craft::getAlias('@web', false);
        $this->dynamic = Craft::$app->getRequest()->isWebAliasSetDynamically;
        $this->baseCpUrl = Craft::$app->getConfig()->getGeneral()->baseCpUrl;
        $this->omitScriptName = Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls;
        $site = Craft::$app->getSites()->getCurrentSite();
        $this->siteBaseUrl = $site->getBaseUrl(false);
        $this->stored = ABTestCraft::getInstance()->state->get(self::STATE_KEY);

        // A site whose URL is @web, without a configured control panel URL
        Craft::$app->getConfig()->getGeneral()->baseCpUrl = null;
        $site->setBaseUrl('@web');
    }

    protected function _after(): void
    {
        Craft::setAlias('@web', $this->web === false ? null : $this->web);
        Craft::$app->getRequest()->isWebAliasSetDynamically = $this->dynamic;
        Craft::$app->getConfig()->getGeneral()->baseCpUrl = $this->baseCpUrl;
        Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls = $this->omitScriptName;
        Craft::$app->getSites()->getCurrentSite()->setBaseUrl($this->siteBaseUrl);
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEY]);
        Craft::$app->getCache()->delete('abtestcraft_cp_web_url');
        if ($this->stored !== null) {
            ABTestCraft::getInstance()->state->set(self::STATE_KEY, $this->stored);
        }
    }

    public function testQueueAndCronEmailsLinkToTheAddressSeenInTheControlPanel(): void
    {
        // The command line: Craft sets @web itself, and it's no use for links
        Craft::setAlias('@web', '');
        Craft::$app->getRequest()->isWebAliasSetDynamically = true;
        $notifications = ABTestCraft::getInstance()->notifications;
        $this->assertStringNotContainsString('shop.example', $notifications->linkUrl('abtestcraft'), 'Nothing stored yet: as Craft builds it');

        ABTestCraft::getInstance()->state->set(self::STATE_KEY, 'https://shop.example');
        $url = $notifications->linkUrl('abtestcraft/tests/7/results');
        $this->assertStringStartsWith('https://shop.example/', $url);
        // (multi-site installs add the site to control panel links)
        $this->assertStringContainsString('abtestcraft/tests/7/results', $url);
        $this->assertSame('', Craft::getAlias('@web', false), '@web is put back');
    }

    public function testAVisitorsHostHeaderIsntUsedForLinks(): void
    {
        // After a visitor's request, with @web taken from their (forged) Host header
        Craft::setAlias('@web', 'https://attacker.example');
        Craft::$app->getRequest()->isWebAliasSetDynamically = true;
        ABTestCraft::getInstance()->state->set(self::STATE_KEY, 'https://shop.example');

        $url = ABTestCraft::getInstance()->notifications->linkUrl('abtestcraft');
        $this->assertStringStartsWith('https://shop.example/', $url);
        $this->assertStringNotContainsString('attacker', $url);
    }

    public function testASiteThatDefinesItsAddressKeepsIt(): void
    {
        Craft::setAlias('@web', 'https://own.example');
        Craft::$app->getRequest()->isWebAliasSetDynamically = false;
        ABTestCraft::getInstance()->state->set(self::STATE_KEY, 'https://shop.example');

        $url = ABTestCraft::getInstance()->notifications->linkUrl('abtestcraft');
        $this->assertStringContainsString('://own.example/', $url);
        $this->assertStringNotContainsString('shop.example', $url);
    }

    public function testAControlPanelUrlInTheConfigIsUsedAsItIs(): void
    {
        Craft::setAlias('@web', '');
        Craft::$app->getRequest()->isWebAliasSetDynamically = true;
        Craft::$app->getConfig()->getGeneral()->omitScriptNameInUrls = true;
        Craft::$app->getConfig()->getGeneral()->baseCpUrl = 'https://cp.example';
        // Seen over http (say behind a proxy Craft can't see through)
        ABTestCraft::getInstance()->state->set(self::STATE_KEY, 'http://shop.example');

        $url = ABTestCraft::getInstance()->notifications->linkUrl('abtestcraft');
        $this->assertStringStartsWith('https://cp.example/', $url);
    }

    public function testOnlySignedInControlPanelRequestsAreRemembered(): void
    {
        Db::delete('{{%abtestcraft_state}}', ['key' => self::STATE_KEY]);
        Craft::setAlias('@web', 'https://attacker.example');

        // A console request (as here), like a guest's site request, isn't remembered
        ABTestCraft::getInstance()->notifications->rememberWebUrl();
        $this->assertNull(ABTestCraft::getInstance()->state->get(self::STATE_KEY));
    }
}
