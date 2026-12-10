<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\EmailsController;
use livehand\abtestcraft\services\NotificationService;
use livehand\abtestcraft\services\RecipientsService;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The Emails page's actions, as the control panel and the link in each email
 * call them: who may use each, and what each changes
 */
class EmailsControllerIntegrationTest extends Unit
{
    private const STATE_KEYS = ['emailWeeklySummary', 'emailListOnDevelopmentSites'];

    /** @var array<string, string|null> */
    private array $stateBefore = [];

    /** @var int[] */
    private array $idsBefore = [];

    /** @var int[] */
    private array $userIds = [];

    private ?User $previousIdentity = null;

    private mixed $previousController = null;

    private ?string $previousMethod = null;

    private ?bool $productionBefore = null;

    private string $emailsBefore = '';

    private ?string $previousCookieKey = null;

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        foreach (self::STATE_KEYS as $key) {
            $this->stateBefore[$key] = $plugin->state->get($key);
        }
        $this->idsBefore = array_map('intval', (new Query())->select(['id'])->from(RecipientsService::TABLE)->column());
        $this->previousIdentity = Craft::$app->getUser()->getIdentity();
        $this->previousController = Craft::$app->controller;
        $this->previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->previousCookieKey = Craft::$app->getRequest()->cookieValidationKey;
        Craft::$app->getRequest()->cookieValidationKey = 'abtestcraft-test-cookie-key';
        $settings = $plugin->getSettings();
        $this->productionBefore = $settings->productionSite;
        $this->emailsBefore = $settings->notificationEmails;
        $settings->notificationEmails = '';
    }

    protected function _after(): void
    {
        $plugin = ABTestCraft::getInstance();
        Db::delete(RecipientsService::TABLE, ['not', ['id' => $this->idsBefore ?: [0]]]);
        foreach ($this->userIds as $id) {
            if ($user = User::find()->id($id)->status(null)->one()) {
                Craft::$app->getElements()->deleteElement($user, true);
            }
        }
        foreach ($this->stateBefore as $key => $value) {
            $value === null ? Db::delete('{{%abtestcraft_state}}', ['key' => $key]) : $plugin->state->set($key, $value);
        }
        $settings = $plugin->getSettings();
        $settings->productionSite = $this->productionBefore;
        $settings->notificationEmails = $this->emailsBefore;
        Craft::$app->getUser()->setIdentity($this->previousIdentity);
        Craft::$app->controller = $this->previousController;
        $request = Craft::$app->getRequest();
        $request->cookieValidationKey = $this->previousCookieKey;
        $request->setBodyParams([]);
        $request->setQueryParams([]);
        $request->setAcceptableContentTypes(null);
        $request->getHeaders()->remove('Accept');
        if ($this->previousMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->previousMethod;
        }
    }

    /**
     * The page and its changes need both results access and "Manage emails"; "Email me" needs only results
     * access
     */
    public function testWhoCanUseEachAction(): void
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->recipients->addAddress('kept@example.com');
        $id = (int) (new Query())->select(['id'])->from(RecipientsService::TABLE)->where(['email' => 'kept@example.com'])->scalar();

        foreach ([['abtestcraft:viewresults'], ['abtestcraft:manageemails'], []] as $permissions) {
            Craft::$app->getUser()->setIdentity($this->createUser(['accessplugin-abtestcraft', ...$permissions]));
            foreach ([
                ['index', 'GET', []],
                ['add', 'POST', ['email' => 'sneaky@example.com']],
                ['remove', 'POST', ['id' => $id]],
                ['save', 'POST', ['weeklySummary' => '0']],
            ] as [$action, $method, $params]) {
                $this->assertRefused($action, $method, $params, implode(', ', $permissions) ?: 'no permissions');
            }
        }
        $emails = (new Query())->select(['email'])->from(RecipientsService::TABLE)->column();
        $this->assertContains('kept@example.com', $emails);
        $this->assertNotContains('sneaky@example.com', $emails);

        // Every permission, but no access to the control panel or to ABTestCraft (R6): Craft doesn't check those
        // on action requests, so the plugin does
        foreach ([[], ['accesscp']] as $access) {
            Craft::$app->getUser()->setIdentity($this->createUser([...$access, 'abtestcraft:viewresults', 'abtestcraft:manageemails', 'abtestcraft:managetests'], false));
            $this->assertRefused('add', 'POST', ['email' => 'sneaky@example.com'], 'no access: add');
            $this->assertRefused('email-me', 'POST', ['on' => '1'], 'no access: email me');
            $this->assertRefused('index', 'GET', [], 'no access: the Emails page');
        }

        // "Email me" without results access
        Craft::$app->getUser()->setIdentity($this->createUser(['accessplugin-abtestcraft', 'abtestcraft:manageemails']));
        $this->assertRefused('email-me', 'POST', ['on' => '1'], 'manage emails only');

        // With both, the page opens
        Craft::$app->getUser()->setIdentity($this->manager());
        $html = $this->page();
        $this->assertStringContainsString('kept@example.com', $html);
    }

    public function testAddingAndRemovingAddresses(): void
    {
        Craft::$app->getUser()->setIdentity($this->manager());

        $result = $this->post('add', ['email' => ' Client@Example.COM ']);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('client@example.com gets ABTestCraft emails now.', $result['message']);
        $this->assertContains('client@example.com', $this->listedEmails());

        // (a list comes only from a hand-made request: refused like an empty box, not an error page)
        foreach (['not an address', '', 'client@example.com', ['a@example.com']] as $bad) {
            $result = $this->post('add', ['email' => $bad]);
            $this->assertFalse($result['success'], 'Added ' . json_encode($bad));
            $this->assertSame('Couldn’t add the address.', $result['message']);
            $this->assertNotEmpty($result['data']['errors']['email'][0] ?? null, 'Says why');
        }
        $this->assertSame(1, count(array_keys($this->listedEmails(), 'client@example.com')), 'Listed once');

        // Without JavaScript the page shows the error next to what was typed
        $this->post('add', ['email' => 'not an address'], false);
        $params = Craft::$app->getUrlManager()->getRouteParams();
        $this->assertSame('not an address', $params['addValue'] ?? null);
        $this->assertNotEmpty($params['addError'] ?? null);

        $id = (int) (new Query())->select(['id'])->from(RecipientsService::TABLE)->where(['email' => 'client@example.com'])->scalar();
        $result = $this->post('remove', ['id' => $id]);
        $this->assertTrue($result['success']);
        $this->assertNotContains('client@example.com', $this->listedEmails());
    }

    /**
     * The development-site switch only exists off the live site: saving there always leaves it off, so a
     * copy of the live database starts with it off
     */
    public function testSavingTheSwitches(): void
    {
        $plugin = ABTestCraft::getInstance();
        Craft::$app->getUser()->setIdentity($this->manager());

        $plugin->getSettings()->productionSite = false;
        $this->assertTrue($this->post('save', ['weeklySummary' => '1', 'listOnDevelopmentSites' => '1'])['success']);
        $this->assertTrue($plugin->recipients->weeklySummaryOn());
        $this->assertTrue($plugin->recipients->listOnDevelopmentSites());

        $this->post('save', ['weeklySummary' => '', 'listOnDevelopmentSites' => '']);
        $this->assertFalse($plugin->recipients->weeklySummaryOn());
        $this->assertFalse($plugin->recipients->listOnDevelopmentSites());

        $plugin->getSettings()->productionSite = true;
        $this->post('save', ['weeklySummary' => '1', 'listOnDevelopmentSites' => '1']);
        $this->assertTrue($plugin->recipients->weeklySummaryOn());
        $this->assertFalse($plugin->recipients->listOnDevelopmentSites(), 'Never switched on from the live site');
    }

    public function testEmailMe(): void
    {
        $plugin = ABTestCraft::getInstance();
        $viewer = $this->createUser(['accessplugin-abtestcraft', 'abtestcraft:viewresults']);
        Craft::$app->getUser()->setIdentity($viewer);

        $plugin->getSettings()->productionSite = true;
        $result = $this->post('email-me', ['on' => '1']);
        $this->assertSame("You’ll get ABTestCraft emails at {$viewer->email}.", $result['message']);
        $this->assertTrue($plugin->recipients->hasUser((int) $viewer->id));

        $result = $this->post('email-me', ['on' => '']);
        $this->assertSame('You won’t get ABTestCraft emails any more.', $result['message']);
        $this->assertFalse($plugin->recipients->hasUser((int) $viewer->id));

        // On a development site it's saved, with a word that the list isn't emailed here
        $plugin->getSettings()->productionSite = false;
        $plugin->recipients->setListOnDevelopmentSites(false);
        $result = $this->post('email-me', ['on' => '1']);
        $this->assertStringContainsString('doesn’t email the list', $result['message']);
        $this->assertTrue($plugin->recipients->hasUser((int) $viewer->id));

        // An address in the plugin's settings can't be removed from here, and says so
        $plugin->getSettings()->notificationEmails = (string) $viewer->email;
        $result = $this->post('email-me', ['on' => '']);
        $this->assertStringContainsString('is in the plugin’s settings, so it still gets', $result['message']);
    }

    /**
     * The link in each email asks first: opening it (as a mail scanner does) removes no one
     */
    public function testTheStopLinkAsksBeforeRemoving(): void
    {
        $recipients = ABTestCraft::getInstance()->recipients;
        $recipients->addAddress('client@example.com');
        $token = (string) (new Query())->select(['token'])->from(RecipientsService::TABLE)->where(['email' => 'client@example.com'])->scalar();
        Craft::$app->getUser()->setIdentity(null);

        [$html, $response] = $this->unsubscribe('GET', $token);
        $this->assertStringContainsString('client@example.com', $html);
        $this->assertContains('client@example.com', $this->listedEmails(), 'Opening the link removes no one');
        $this->assertStringContainsString('no-store', (string) $response->getHeaders()->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $response->getHeaders()->get('X-Robots-Tag'));
        $this->assertSame('no-referrer', $response->getHeaders()->get('Referrer-Policy'));

        $this->unsubscribe('POST', $token);
        $this->assertNotContains('client@example.com', $this->listedEmails());

        // A used or wrong token shows nobody's address and changes nothing
        $recipients->addAddress('other@example.com');
        [$html] = $this->unsubscribe('POST', $token);
        $this->assertStringNotContainsString('@example.com', $html);
        $this->assertContains('other@example.com', $this->listedEmails());
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * @return array{success: bool, message: string, data: array<string, mixed>}
     */
    private function post(string $action, array $params, bool $json = true): array
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($params);
        $json ? $request->getHeaders()->set('Accept', 'application/json') : $request->getHeaders()->remove('Accept');
        // (Yii keeps the Accept header it read first)
        $request->setAcceptableContentTypes(null);
        Craft::$app->getUrlManager()->setRouteParams([], false);
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        Craft::$app->getResponse()->setStatusCode(200);

        $response = $this->controller()->runAction($action);
        if (!$json) {
            return ['success' => $response !== null, 'message' => '', 'data' => []];
        }
        $this->assertInstanceOf(Response::class, $response);
        $data = (array) $response->data;

        return ['success' => $response->getStatusCode() < 400, 'message' => (string) ($data['message'] ?? ''), 'data' => $data];
    }

    private function page(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        Craft::$app->getRequest()->getHeaders()->remove('Accept');
        Craft::$app->getRequest()->setAcceptableContentTypes(null);
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $response = $this->controller()->runAction('index');
        $this->assertInstanceOf(Response::class, $response);
        (fn() => $this->prepare())->call($response);

        return (string) $response->content;
    }

    /**
     * @return array{string, Response}
     */
    private function unsubscribe(string $method, string $token): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $request = Craft::$app->getRequest();
        $request->getHeaders()->remove('Accept');
        $request->setAcceptableContentTypes(null);
        $request->setQueryParams([NotificationService::UNSUBSCRIBE_PARAM => $token]);
        $request->setBodyParams($method === 'POST' ? [NotificationService::UNSUBSCRIBE_PARAM => $token] : []);
        $response = $this->controller()->runAction('unsubscribe');
        $this->assertInstanceOf(Response::class, $response);
        (fn() => $this->prepare())->call($response);

        return [(string) $response->content, $response];
    }

    private function assertRefused(string $action, string $method, array $params, string $who): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        Craft::$app->getRequest()->setBodyParams($params);
        Craft::$app->getRequest()->getHeaders()->set('Accept', 'application/json');
        Craft::$app->getRequest()->setAcceptableContentTypes(null);
        try {
            $this->controller()->runAction($action);
            $this->fail("{$who}: {$action} was allowed");
        } catch (ForbiddenHttpException) {
            $this->addToAssertionCount(1);
        }
    }

    private function controller(): EmailsController
    {
        $controller = new EmailsController('emails', ABTestCraft::getInstance());
        $controller->enableCsrfValidation = false;
        Craft::$app->controller = $controller;

        return $controller;
    }

    /**
     * @return string[]
     */
    private function listedEmails(): array
    {
        return (new Query())->select(['email'])->from(RecipientsService::TABLE)->column();
    }

    private function manager(): User
    {
        return $this->createUser(['accessplugin-abtestcraft', 'abtestcraft:viewresults', 'abtestcraft:manageemails']);
    }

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
}
