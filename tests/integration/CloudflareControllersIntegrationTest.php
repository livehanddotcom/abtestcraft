<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\behaviors\SessionBehavior;
use craft\console\Controller as ConsoleController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\web\View;
use GuzzleHttp\Psr7\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Api;
use livehand\abtestcraft\cloudflare\Check;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Login;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\cloudflare\Status;
use livehand\abtestcraft\console\controllers\CloudflareController as Commands;
use livehand\abtestcraft\controllers\CloudflareController;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\TestsService;
use livehand\abtestcraft\tests\Support\CloudflareClock;
use livehand\abtestcraft\tests\Support\FakeCloudflare;
use livehand\abtestcraft\tests\Support\FakeZone;
use Psr\Http\Message\RequestInterface;
use yii\base\ExitException;
use yii\caching\ArrayCache;
use yii\console\ExitCode;
use yii\log\Target;
use yii\web\HttpException;

require_once dirname(__DIR__) . '/_support/CloudflareClock.php';

/**
 * The settings page's Cloudflare buttons and the `abtestcraft/cloudflare` commands: who may use them, what they do in
 * Cloudflare and what they say
 */
class CloudflareControllersIntegrationTest extends Unit
{
    private const ACTIONS = ['check', 'connect', 'disconnect', 'sign-in'];
    private const SIGN_IN = 'abtestcraft.cloudflareLogin';
    private const HOST = 'www.example.com';

    private const CONNECTED = 'Connected: ABTestCraft’s rules are in Cloudflare for example.com.';
    private const DISCONNECTED = 'Disconnected: within about ten minutes, every page comes from this server again.';

    private FakeCloudflare $cloudflare;
    private User $admin;
    /** @var \Closure[] */
    private array $restore = [];

    protected function _before(): void
    {
        $plugin = ABTestCraft::getInstance();
        $settings = $plugin->getSettings();
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser();
        $view = Craft::$app->getView();
        $transaction = Craft::$app->getDb()->beginTransaction();
        [$cache, $check, $identity, $controller, $keepsReady] = [
            Craft::$app->getCache(), $plugin->cloudflareCheck, $user->getIdentity(), Craft::$app->controller,
            $settings->versionCache,
        ];
        [$isCp, $mode, $method] = [$request->getIsCpRequest(), $view->getTemplateMode(), $_SERVER['REQUEST_METHOD'] ?? null];
        $this->restore = [static function () use (
            $plugin, $settings, $request, $user, $view, $transaction, $cache, $check, $identity, $controller,
            $keepsReady, $isCp, $mode, $method,
        ) {
            $transaction->rollBack();
            Craft::$app->set('cache', $cache);
            $plugin->set('cloudflareCheck', $check);
            $settings->versionCache = $keepsReady;
            Craft::$container->clear(Api::class);
            Craft::$container->clear(Login::class);
            $user->setIdentity($identity);
            Craft::$app->controller = $controller;
            $request->setIsCpRequest($isCp);
            $request->setBodyParams([]);
            $request->setAcceptableContentTypes(null);
            $request->getHeaders()->remove('Accept');
            $view->setTemplateMode($mode);
            $_SERVER['REQUEST_METHOD'] = $method;
            if ($method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            }
            CloudflareClock::$later = 0;
        }];
        $general = Craft::$app->getConfig()->getGeneral();
        $isOmitted = $general->omitScriptNameInUrls;
        $this->restore[] = static fn() => $general->omitScriptNameInUrls = $isOmitted;
        $general->omitScriptNameInUrls = true;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $base = $site->getBaseUrl(false);
            $this->restore[] = static fn() => $site->setBaseUrl($base);
            $site->setBaseUrl('https://' . self::HOST . '/');
        }

        // (Others may have left theirs, and Cloudflare's list has the pages of all)
        TestRecord::updateAll(['dateDeleted' => Db::prepareDateForDb(new \DateTime())]);
        Craft::$app->set('cache', new ArrayCache());
        $this->cloudflare = new FakeCloudflare();
        Craft::$container->set(
            Api::class,
            fn($container, array $params) => new Api($params[0], $this->cloudflare->client()),
        );
        Craft::$container->set(Login::class, fn() => new Login($this->cloudflare->client()));
        $settings->versionCache = true;
        $plugin->set('cloudflareCheck', new Check(['wait' => 0]));
        $this->zone();
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->setAcceptableContentTypes(null);
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        // As in Craft's own configuration
        Craft::$app->getSession()->attachBehavior('session', SessionBehavior::class);
        $this->admin = User::find()->admin()->status(null)->one() ?? $this->markTestSkipped('Needs an admin user');
        $user->setIdentity($this->admin);
    }

    protected function _after(): void
    {
        $this->haveInEnvironment(null);
        array_map(static fn(\Closure $restore) => $restore(), array_reverse($this->restore));
    }

    public function testOnlyForAdministrators(): void
    {
        $user = new User([
            'username' => 'cloudflare-' . strtolower(StringHelper::randomString(8)),
            'email' => 'cloudflare-' . strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        try {
            Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
                'accesscp', 'accessplugin-abtestcraft', 'abtestcraft:viewresults', 'abtestcraft:managetests',
            ]);
            Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());
            foreach (self::ACTIONS as $action) {
                $this->assertRefused([403], $action, 'POST');
            }
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testNotByOpeningAnAddress(): void
    {
        foreach (self::ACTIONS as $action) {
            // (Craft's answer depends on its version)
            $this->assertRefused([400, 405], $action, 'GET');
        }
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testOneButtonConnectsAndAnotherDisconnects(): void
    {
        $page = $this->settingsPage();
        self::assertStringContainsString('Connect to Cloudflare', $page);
        self::assertStringNotContainsString('Check now', $page);
        self::assertStringNotContainsString(Setup::TOKEN, $page, 'One thing at a time');

        self::assertSame(self::CONNECTED, $this->press('connect', FakeCloudflare::TOKEN));
        // (The third is off: no page is tested yet)
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE));
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        self::assertCount(1, $this->cloudflare->ids(Setup::HEADERS));
        self::assertNotNull(Connection::since(self::HOST));
        $page = $this->settingsPage();
        self::assertStringContainsString('It works: Cloudflare keeps a copy of each version', $page);
        self::assertStringContainsString('Check now', $page);
        self::assertStringContainsString(Setup::TOKEN . '</code>, and you won’t have to do this again', $page);
        self::assertStringNotContainsString(FakeCloudflare::TOKEN, $page);

        self::assertSame('Checked: Cloudflare works.', $this->press('check'));

        self::assertSame(
            self::DISCONNECTED . ' You can delete ABTestCraft’s rules at Cloudflare, unless another site needs them.',
            $this->press('disconnect'),
        );
        self::assertNull(Connection::since(self::HOST));
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE), 'Without a token they stay');
        self::assertStringNotContainsString('Check now', $this->settingsPage());
    }

    public function testNothingIsPastedWhereATokenIsInTheEnvironment(): void
    {
        $this->offerSignIn();
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        $button = 'data-abtc-usable data-abtc-do="connect">';
        $page = $this->settingsPage();
        self::assertStringContainsString("btn submit\" {$button}Connect to Cloudflare", $page);
        self::assertStringContainsString('With the token in the site’s environment', $page);
        self::assertStringNotContainsString('type="password"', $page);
        self::assertStringNotContainsString('data-abtc-do="sign-in"', $page);

        self::assertSame(self::CONNECTED, $this->press('connect', ''));

        $page = $this->settingsPage();
        self::assertStringContainsString('at Cloudflare is renewed by itself', $page);
        self::assertStringNotContainsString($button, $page, 'It works: nothing left to do');
        self::assertStringNotContainsString(FakeCloudflare::TOKEN, $page);
        self::assertStringContainsString('data-abtc-do="disconnect" data-abtc-remove>Disconnect and remove', $page);

        $this->press('disconnect');
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE), 'Only what was asked for');
        $this->press('connect', '');
        self::assertSame(
            self::DISCONNECTED . ' ABTestCraft’s rules are gone from example.com.',
            $this->press('disconnect', isRemoval: true),
        );
        self::assertSame([], $this->cloudflare->ids(Setup::REWRITE));
        self::assertNull(Connection::since(self::HOST));

        // One that's typed goes first, and without either there's nothing to do it with
        self::assertStringStartsWith('Cloudflare refused this.', $this->press('connect', 'another-token-entirely'));
        $this->haveInEnvironment(null);
        self::assertStringStartsWith('That isn’t a token.', $this->press('connect', ''));
        $this->press('connect', FakeCloudflare::TOKEN);
        self::assertStringEndsWith('unless another site needs them.', $this->press('disconnect', isRemoval: true));
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE));
    }

    /** One that has expired, say: what's missing at Cloudflare is shown again, and why */
    public function testATokenInTheEnvironmentThatDoesntWorkAnyMore(): void
    {
        $this->haveOnePageTested();
        $this->press('connect', FakeCloudflare::TOKEN);
        Connection::setPages(self::HOST, []);
        $this->haveInEnvironment('an-expired-token-0123456789');
        $button = 'btn submit" data-abtc-usable data-abtc-do="connect">Connect again';
        $isMissing = 'doesn’t know yet that this page is tested';
        $why = 'couldn’t be renewed with the token in the site’s environment. Cloudflare refused this.';
        self::assertStringNotContainsString($isMissing, $this->settingsPage(), 'It’s about to be renewed');

        self::assertFalse(Setup::renewList(self::HOST));

        $page = $this->settingsPage();
        self::assertStringContainsString($isMissing, $page);
        self::assertStringContainsString($why, $page);
        self::assertStringContainsString($button, $page);
        self::assertStringNotContainsString('renewed by itself', $page);
        self::assertStringContainsString($why, $this->command('check')[1]);
        self::assertStringStartsWith('Cloudflare refused this.', $this->press('connect', ''));

        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        self::assertSame(self::CONNECTED, $this->press('connect', ''));
        $page = $this->settingsPage();
        self::assertStringContainsString('renewed by itself', $page);
        self::assertStringNotContainsString($why, $page);
    }

    /** Someone who has added the rules by hand has nothing to connect but the check */
    public function testAHostThatPassesIsConnected(): void
    {
        $this->zone(['rewrite' => false]);
        self::assertStringStartsWith('Checked: something isn’t right yet.', $this->press('check'));
        self::assertNull(Connection::since(self::HOST));

        $this->zone();
        self::assertSame('Checked: Cloudflare works.', $this->press('check'));
        self::assertNotNull(Connection::since(self::HOST));

        // ... and one that fails later stays connected, with what to do about it
        $this->zone(['mixes' => true]);
        self::assertStringStartsWith('Checked: something isn’t right yet.', $this->press('check'));
        self::assertNotNull(Connection::since(self::HOST));
        self::assertStringContainsString('the copy of another', $this->settingsPage());
    }

    /** “Check now”: something has changed, and it can concern each page. Connecting again only adds pages. */
    public function testCheckingForgetsWhatWasFoundOnEveryPage(): void
    {
        $check = ABTestCraft::getInstance()->cloudflareCheck;
        $page = 'https://' . self::HOST . '/pricing';
        $check->run('https://' . self::HOST . '/');
        $isKnownAfter = static function (\Closure $do) use ($check, $page): bool {
            $check->run($page);
            $do();

            return $check->hasPassed($page);
        };

        self::assertTrue($isKnownAfter(fn() => $this->press('connect', FakeCloudflare::TOKEN)));
        self::assertFalse($isKnownAfter(fn() => $this->press('check')));
        self::assertFalse($isKnownAfter(fn() => $this->command('check')));
        self::assertTrue($check->hasPassed('https://' . self::HOST . '/'));
    }

    /** Its domain is in someone else's account, say. No rules were put in there, so there's nothing to wait for. */
    public function testAHostThatCouldntBeConnectedIsTriedOnce(): void
    {
        $other = new Site(['id' => 9999, 'handle' => 'other', 'language' => 'de', 'hasUrls' => true]);
        $other->setBaseUrl('https://www.example.de/');
        $sites = Craft::$app->getSites();
        foreach (['_allSitesById', '_enabledSitesById'] as $name) {
            $known = new \ReflectionProperty($sites, $name);
            $was = $known->getValue($sites);
            $this->restore[] = static fn() => $known->setValue($sites, $was);
            $known->setValue($sites, $was + [$other->id => $other]);
        }
        $this->haveInEnvironment(FakeCloudflare::TOKEN);

        foreach ([fn() => $this->press('connect'), fn() => $this->command('connect')[1]] as $connect) {
            $zone = $this->zone(['rewrite' => false]);
            self::assertStringContainsString('Cloudflare shows no active domain for www.example.de.', $connect());
            self::assertSame(5 + 1, $zone->asked);
        }
    }

    public function testRulesThatAreInAndDontWorkYet(): void
    {
        $this->zone(['down' => true]);

        self::assertSame(
            self::CONNECTED . ' But the check found something that isn’t right yet. See “Cloudflare” below.',
            $this->press('connect', FakeCloudflare::TOKEN),
        );

        self::assertStringContainsString('couldn’t reach the page', $this->settingsPage());
    }

    /** The rules are in Cloudflare, not in the project config: this works in production too */
    public function testWhereAdminChangesArentAllowed(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $allowed = $general->allowAdminChanges;
        $this->restore[] = static fn() => $general->allowAdminChanges = $allowed;
        $general->allowAdminChanges = false;
        $settings = ABTestCraft::getInstance()->getSettings();
        $settings->versionCache = false;
        $toDo = 'Now switch on “Keep tested pages ready” where settings can be changed, and deploy that.';

        self::assertSame(self::CONNECTED . " $toDo", $this->press('connect', FakeCloudflare::TOKEN));
        self::assertFalse($settings->versionCache);
        self::assertStringContainsString('It does nothing while “Keep tested pages ready” is off', $this->settingsPage());

        $settings->versionCache = true;
        self::assertSame('Checked: Cloudflare works.', $this->press('check'));
        self::assertStringNotContainsString('It does nothing while', $this->settingsPage());
    }

    public function testWhatIsntATokenIsntSentToCloudflare(): void
    {
        $this->cloudflare->before = static fn() => self::fail('Cloudflare was asked');
        foreach (['', 'short', 'two words that are long enough', "a-token-with-a-line-break-in-it\n\nX-More: 1"] as $token) {
            self::assertStringStartsWith('That isn’t a token.', $this->press('connect', $token));
        }
    }

    public function testATokenThatDoesntWorkChangesNothing(): void
    {
        self::assertStringStartsWith('Cloudflare refused this.', $this->press('connect', 'another-token-entirely'));

        $this->cloudflare = new FakeCloudflare(['example.org' => 'active']);
        self::assertStringStartsWith(
            'Cloudflare shows no active domain for www.example.com.',
            $this->press('connect', FakeCloudflare::TOKEN),
        );
        self::assertNull(Connection::since(self::HOST));
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testTheCommandsAddAndRemoveTheRules(): void
    {
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        [$code, $said] = $this->command('connect');
        self::assertSame(ExitCode::OK, $code, $said);
        self::assertStringContainsString("www.example.com: The rules are in example.com.\n", $said);
        self::assertStringContainsString('www.example.com: It works: ', $said);
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        self::assertNotNull(Connection::since(self::HOST));

        [$code, $said] = $this->command('disconnect');
        self::assertSame(ExitCode::OK, $code);
        self::assertSame(self::DISCONNECTED . "\nwww.example.com: The rules are gone from example.com.\n", $said);
        self::assertSame([], $this->cloudflare->ids(Setup::CACHE));
        self::assertNull(Connection::since(self::HOST));

        // A deploy has to notice when it doesn't work
        $this->zone(['down' => true]);
        [$code, $said] = $this->command('connect');
        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
        self::assertStringContainsString('couldn’t reach the page', $said);

        $this->haveInEnvironment('another-token-entirely');
        [$code, $said] = $this->command('connect');
        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
        self::assertStringContainsString('Cloudflare refused this', $said);
        self::assertStringNotContainsString('another-token-entirely', $said);

        $this->haveInEnvironment(null);
        [$code, $said] = $this->command('connect');
        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
        self::assertStringContainsString('Set ABTESTCRAFT_CLOUDFLARE_TOKEN', $said);
        [$code, $said] = $this->command('disconnect');
        self::assertSame(ExitCode::OK, $code, 'That needs no token');
        self::assertStringStartsWith(self::DISCONNECTED . "\nThe rules are still at Cloudflare. To remove them", $said);
    }

    public function testTheCheckCommandSaysWhatIsLeftToDo(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $allowed = $general->allowAdminChanges;
        $this->restore[] = static fn() => $general->allowAdminChanges = $allowed;
        $general->allowAdminChanges = false;
        ABTestCraft::getInstance()->getSettings()->versionCache = false;

        [$code, $said] = $this->command('check');

        self::assertSame(ExitCode::OK, $code);
        self::assertStringContainsString('Now switch on "Keep tested pages ready" (versionCache)', $said);
        $this->zone(['mixes' => true]);
        [$code, $said] = $this->command('check');
        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code);
        self::assertStringContainsString('the copy of another', $said);
    }

    public function testTheDebugToolbarDoesntWriteTheTokenToDisk(): void
    {
        $log = Craft::$app->getLog();
        $was = $log->targets;
        $this->restore[] = static fn() => $log->targets = $was;
        foreach ([$this->admin, null] as $user) {
            $log->targets['debug'] = $toolbar = new class extends Target {
                public function export(): void
                {
                }
            };
            Craft::$app->getUser()->setIdentity($user);

            try {
                $this->press('connect', FakeCloudflare::TOKEN);
            } catch (HttpException | ExitException) {
                // Refused, and not written either
            }

            self::assertFalse($toolbar->getEnabled());
        }
    }

    public function testSigningInAddsTheRulesAndGivesTheAccessBack(): void
    {
        $this->offerSignIn();
        $asked = $this->startSignIn();

        self::assertSame(['code', 'our-app', 'S256', 'https://abtestcraft.com/connect/cloudflare'], [
            $asked['response_type'], $asked['client_id'], $asked['code_challenge_method'], $asked['redirect_uri'],
        ]);
        self::assertSame('zone.read zone-transform-rules.write cache-settings.write', $asked['scope']);
        $state = json_decode((string) base64_decode(strtr($asked['state'], '-_', '+/')), true);
        // (Craft adds ?site= where there are several)
        self::assertSame('https://cp.example.com/admin/actions/abtestcraft/cloudflare/connected', strtok($state['to'], '?'));

        self::assertSame(self::CONNECTED, $this->comeBack($asked));
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE));
        self::assertCount(1, $this->cloudflare->ids(Setup::CACHE));
        self::assertNotNull(Connection::since(self::HOST));
        [$trade, $revoke] = $this->cloudflare->signIns;
        self::assertSame(['token', 'revoke'], [$trade['what'], $revoke['what']]);
        self::assertArrayNotHasKey('client_secret', $trade);
        self::assertSame([FakeCloudflare::TOKEN], $this->cloudflare->tokens, 'Its access has ended');
        // What went through the browser is no use without this
        self::assertStringNotContainsString($trade['code_verifier'], (string) json_encode([$asked, $state]));

        self::assertSame(
            self::DISCONNECTED . ' ABTestCraft’s rules are gone from example.com.',
            $this->comeBack($this->startSignIn(true)),
        );
        self::assertSame([], $this->cloudflare->ids(Setup::REWRITE));
        self::assertNull(Connection::since(self::HOST));
        self::assertSame([FakeCloudflare::TOKEN], $this->cloudflare->tokens);
    }

    public function testAnApprovalWorksOnceForWhoAskedAndNotTooLate(): void
    {
        $this->offerSignIn();
        $session = Craft::$app->getSession();
        $refused = 'This approval wasn’t asked for here, or took too long. Start again.';
        $asked = $this->startSignIn();
        // A wrong answer ends it
        self::assertSame($refused, $this->comeBack(['state' => 'another'] + $asked));
        self::assertSame($refused, $this->comeBack($asked));
        self::assertSame($refused, $this->comeBack(['state' => ''] + $asked));

        $asked = $this->startSignIn();
        $session->set(self::SIGN_IN, ['time' => time() - 601] + $session->get(self::SIGN_IN));
        self::assertSame($refused, $this->comeBack($asked));

        $asked = $this->startSignIn();
        $session->set(self::SIGN_IN, ['user' => $this->admin->id + 1] + $session->get(self::SIGN_IN));
        self::assertSame($refused, $this->comeBack($asked));
        self::assertSame([], $this->cloudflare->signIns, 'Cloudflare isn’t even asked');

        // Someone else's approval, with a state of ours
        $asked = $this->startSignIn();
        self::assertSame(
            'Cloudflare didn’t accept the approval. Start again.',
            $this->comeBack(['code_challenge' => 'theirs'] + $asked),
        );
        self::assertSame([], $this->cloudflare->changes);
    }

    public function testTheAccessIsGivenBackWhateverHappens(): void
    {
        $this->offerSignIn();
        $this->cloudflare->readOnly = [Setup::CACHE];
        self::assertStringContainsString('Cloudflare refused this', $this->comeBack($this->startSignIn()));
        self::assertSame([FakeCloudflare::TOKEN], $this->cloudflare->tokens);

        // An account without the site's domain
        $this->cloudflare = new FakeCloudflare(['example.org' => 'active']);
        self::assertStringContainsString('choose the account it’s in', $this->comeBack($this->startSignIn()));
        self::assertSame([FakeCloudflare::TOKEN], $this->cloudflare->tokens);
        self::assertSame([], $this->cloudflare->changes);

        // Cloudflare can't take it back: the rules are in all the same
        $this->cloudflare = new FakeCloudflare();
        $this->cloudflare->before = static fn(RequestInterface $request) =>
            str_ends_with((string) $request->getUri(), '/revoke') ? new Response(503) : null;
        self::assertSame(self::CONNECTED, $this->comeBack($this->startSignIn()));
    }

    /** Whoever disconnects is disconnected, whatever Cloudflare says about the rules */
    public function testDisconnectingWorksWithoutCloudflare(): void
    {
        $this->offerSignIn();
        $this->comeBack($this->startSignIn());
        $this->cloudflare->readOnly = [Setup::CACHE];

        self::assertStringStartsWith(
            self::DISCONNECTED . ' Cloudflare refused this.',
            $this->comeBack($this->startSignIn(true)),
        );

        self::assertNull(Connection::since(self::HOST));
        self::assertCount(2, $this->cloudflare->ids(Setup::REWRITE), 'All or none');
    }

    public function testWhenThereIsAButtonToSignIn(): void
    {
        $button = 'data-abtc-usable data-abtc-do="sign-in">';
        self::assertStringNotContainsString($button, $this->settingsPage(), 'Until our app is public');
        $this->offerSignIn();
        self::assertStringContainsString("btn submit\" {$button}Connect to Cloudflare", $this->settingsPage());
        $this->press('connect', FakeCloudflare::TOKEN);
        self::assertStringNotContainsString($button, $this->settingsPage(), 'It works: nothing left to do');
        $this->zone(['mixes' => true]);
        $this->press('check');
        self::assertStringContainsString("btn submit\" {$button}Connect again", $this->settingsPage());
    }

    /** Whoever comes back gets their copies all the same */
    public function testNoRoomForTheRulesForNewVisitors(): void
    {
        $this->cloudflare->add(Setup::HEADERS, ['expression' => 'true', 'action' => 'rewrite']);
        $this->cloudflare->most = 1;

        $said = $this->press('connect', FakeCloudflare::TOKEN);

        self::assertStringStartsWith(
            self::CONNECTED . ' New visitors still get their first page from this server. ',
            $said,
        );
        self::assertStringContainsString('allows 1 active Request Header Transform Rules', $said);
        self::assertNotNull(Connection::since(self::HOST));
        // It's still there the next time somebody looks
        $this->offerSignIn();
        $page = $this->settingsPage();
        self::assertStringContainsString('the list of tested pages isn’t in Cloudflare. The domain’s plan at', $page);
        self::assertStringContainsString('btn submit" data-abtc-usable data-abtc-do="sign-in">Connect again', $page);
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        self::assertStringNotContainsString('renewed by itself', $this->settingsPage());
        [$code, $said] = $this->command('connect');
        self::assertSame(ExitCode::UNSPECIFIED_ERROR, $code, 'A deploy says so');
        self::assertStringContainsString('The rules are in example.com. New visitors still get', $said);
    }

    /** What connecting again would change, and that it can: nobody has to know the rules */
    public function testTheSettingsPageSaysWhenCloudflaresListIsOutOfDate(): void
    {
        $button = 'data-abtc-usable data-abtc-do="sign-in">Connect again';
        $isTested = $this->haveOnePageTested();
        $path = '/a-page-of-this-test';
        $this->press('connect', FakeCloudflare::TOKEN);
        $page = $this->settingsPage();
        self::assertStringNotContainsString('Cloudflare’s list', $page);
        self::assertStringNotContainsString('doesn’t know yet', $page);

        Connection::setPages(self::HOST, []);
        self::assertStringContainsString('<details style="margin-bottom: 8px;" open>', $this->settingsPage());
        $this->offerSignIn();
        $page = $this->settingsPage();
        self::assertStringContainsString("doesn’t know yet that this page is tested: <code>$path</code>. Connect", $page);
        self::assertStringContainsString("btn submit\" $button", $page);

        // One that's over costs nothing but a page cache's help
        Connection::setPages(self::HOST, [$path, '/over']);
        $page = $this->settingsPage();
        self::assertStringContainsString('but not tested any more: <code>/over</code>.', $page);
        self::assertStringContainsString("btn\" $button", $page, 'When it suits them');
        self::assertStringNotContainsString("btn submit\" $button", $page);

        CloudflareClock::$later = 160 * 86400;
        self::assertStringContainsString('six months, and they’re nearly over. Connect again', $this->settingsPage());
        CloudflareClock::$later = 190 * 86400;
        $page = $this->settingsPage();
        self::assertStringContainsString('six months, and they’re over. Connect again.', $page);
        self::assertStringContainsString("btn submit\" $button", $page);
        foreach (['nearly over', 'doesn’t know yet', 'not tested any more'] as $other) {
            self::assertStringNotContainsString($other, $page, 'Once is enough');
        }
        CloudflareClock::$later = 0;
        $isTested->value = false;
        self::assertStringContainsString("not tested any more: <code>$path</code>, <code>/over</code>", $this->settingsPage());

        // With a token in the environment that's done without anybody
        $this->haveInEnvironment(FakeCloudflare::TOKEN);
        self::assertStringNotContainsString('Connect again', $this->settingsPage());
    }

    public function testTheSettingsPageSaysWhatNewVisitorsGet(): void
    {
        $this->press('connect', FakeCloudflare::TOKEN);
        $page = $this->settingsPage(['all' => 3, 'copies' => 2, 'forNew' => 1]);
        self::assertStringContainsString('can have copies: 1 of 3 for new visitors, 2 of 3 for those who come back.', $page);
        self::assertStringContainsString('A page has them after a few visitors', $page);
        self::assertStringNotContainsString('New visitors still get', $page);

        $this->zone(['losesQuery' => true]);
        $this->press('check');
        $page = $this->settingsPage(['all' => 1, 'copies' => 1, 'forNew' => 1]);
        self::assertStringContainsString('It works: Cloudflare keeps a copy of each version, and keeps them apart. New '
            . 'visitors still get their first page from this server: what ads add to a page’s address doesn’t', $page);
        self::assertStringNotContainsString('A page has them after a few visitors', $page);
        $this->offerSignIn();
        $button = 'data-abtc-do="sign-in">Connect again';
        self::assertStringContainsString($button, $this->settingsPage());
        // The page's own policy, say, is nothing to do with the rules
        $this->zone(['policy' => "script-src 'self'"]);
        $this->press('check');
        $page = $this->settingsPage();
        self::assertStringContainsString('Content-Security-Policy doesn’t let', $page);
        self::assertStringNotContainsString($button, $page);

        // The page that's checked needn't be a tested one
        $this->zone(['listedAfter' => 100]);
        $this->press('check');
        self::assertStringNotContainsString('New visitors still get', $this->settingsPage());
        Connection::setPages(self::HOST, ['/']);
        self::assertStringContainsString('third rule doesn’t name this page, or its six months are', $this->settingsPage());
    }

    public function testTheRulesCommandShowsAllOfThem(): void
    {
        [$code, $said] = $this->command('rules');
        self::assertSame(ExitCode::OK, $code);
        self::assertStringContainsString(Rules::rewriteWhen(), $said);
        self::assertStringContainsString(Rules::cacheWhen(), $said);
        self::assertStringContainsString('New visitors need two more', $said);
        // (Cloudflare asks for one, and whoever deletes them later looks for these)
        self::assertSame(['ABTestCraft 1', 'ABTestCraft 2'], self::namesIn($said));

        $this->haveOnePageTested();
        [, $said] = $this->command('rules');
        self::assertStringContainsString(NewVisitorRules::numberWhen(self::HOST, ['/a-page-of-this-test']), $said);
        self::assertStringContainsString(NewVisitorRules::queryTo(), $said);
        self::assertSame(
            ['ABTestCraft 1', 'ABTestCraft 2', 'ABTestCraft 3 for ' . self::HOST, 'ABTestCraft 4'],
            self::namesIn($said),
        );
        [, $said] = $this->command('rules', ['json' => true]);
        self::assertEquals([
            Setup::REWRITE => [Rules::rewrite(), NewVisitorRules::number(self::HOST, ['/a-page-of-this-test'])],
            Setup::CACHE => [Rules::cache()],
            Setup::HEADERS => [NewVisitorRules::query()],
        ], json_decode($said, true));
    }

    public function testWhereSigningInCantWork(): void
    {
        self::assertStringEndsWith('Use a token instead.', $this->press('sign-in'));
        $this->offerSignIn();
        $general = Craft::$app->getConfig()->getGeneral();
        $general->sameSiteCookieValue = 'Strict';
        self::assertStringContainsString('sameSiteCookieValue is Strict', $this->press('sign-in'));
        $general->sameSiteCookieValue = null;
        $general->baseCpUrl = 'http://cp.example.com/';
        self::assertStringContainsString('on https://', $this->press('sign-in'));
    }

    private function offerSignIn(): void
    {
        $general = Craft::$app->getConfig()->getGeneral();
        $was = [$general->baseCpUrl, $general->omitScriptNameInUrls, $general->sameSiteCookieValue];
        $_SERVER['ABTESTCRAFT_CLOUDFLARE_CLIENT'] = 'our-app';
        $this->restore[] = static function () use ($general, $was) {
            [$general->baseCpUrl, $general->omitScriptNameInUrls, $general->sameSiteCookieValue] = $was;
            unset($_SERVER['ABTESTCRAFT_CLOUDFLARE_CLIENT']);
            Craft::$app->getSession()->remove(self::SIGN_IN);
        };
        [$general->baseCpUrl, $general->omitScriptNameInUrls] = ['https://cp.example.com/', true];
    }

    /** @return array<string, string> What the button asks Cloudflare */
    private function startSignIn(bool $isRemoval = false): array
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams(['remove' => $isRemoval ? '1' : '0']);
        $url = $this->controller()->runAction('sign-in')->data['url'];
        self::assertStringStartsWith('https://dash.cloudflare.com/oauth2/auth?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);

        return $asked;
    }

    /** Approve it there and come back through the page on our site. Returns what the settings page then says. */
    private function comeBack(array $asked): string
    {
        $code = 'code-' . StringHelper::randomString(8);
        $this->cloudflare->codes[$code] = $asked['code_challenge'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $session = Craft::$app->getSession();
        $session->removeAllFlashes();
        $response = $this->controller()->runAction('connected', ['code' => $code, 'state' => $asked['state']]);
        self::assertSame(302, $response->getStatusCode());
        $location = strtok($response->getHeaders()->get('Location'), '?');
        self::assertSame('https://cp.example.com/admin/settings/plugins/abtestcraft', $location);
        self::assertSame('no-referrer', $response->getHeaders()->get('Referrer-Policy'));

        return $session->getSuccess() ?? $session->getError();
    }

    /** Press a button. Returns what the page then says: at once, or once it has loaded again. */
    private function press(string $action, ?string $token = null, bool $isRemoval = false): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams($token === null ? ['remove' => (int) $isRemoval] : ['token' => $token]);
        // (The answers share one response here)
        Craft::$app->getResponse()->setStatusCode(200);
        $session = Craft::$app->getSession();
        $session->removeAllFlashes();
        $response = $this->controller()->runAction($action);
        self::assertStringNotContainsString(FakeCloudflare::TOKEN, (string) json_encode($response->data));
        if (isset($response->data['message'])) {
            self::assertSame(400, $response->getStatusCode());

            return $response->data['message'];
        }
        self::assertSame([200, ['isDone' => true]], [$response->getStatusCode(), $response->data]);

        return $session->getSuccess() ?? $session->getError();
    }

    /** Put a token in the site's environment, or take it out */
    private function haveInEnvironment(?string $token): void
    {
        unset($_ENV[Setup::TOKEN], $_SERVER[Setup::TOKEN]);
        if ($token !== null) {
            $_ENV[Setup::TOKEN] = $_SERVER[Setup::TOKEN] = $token;
        }
    }

    /** @param array<string, int> $ready See ReadyPagesService::summary() */
    private function settingsPage(array $ready = []): string
    {
        $plugin = ABTestCraft::getInstance();
        $html = Craft::$app->getView()->renderTemplate('abtestcraft/_cloudflare', [
            'plugin' => $plugin, 'settings' => $plugin->getSettings(), 'ready' => $ready,
            'cloudflare' => Status::forSettings(),
        ]);

        return html_entity_decode($html, ENT_QUOTES);
    }

    /** @return string[] The names that the command `rules` gives them */
    private static function namesIn(string $said): array
    {
        preg_match_all('/^Rule name: (.+)$/m', $said, $names);

        return $names[1];
    }

    /** Cloudflare in front of the site, for the check */
    private function zone(array $faults = []): FakeZone
    {
        $zone = new FakeZone($faults);
        ABTestCraft::getInstance()->cloudflareCheck->setClient($zone->client());

        return $zone;
    }

    /** @param int[] $codes */
    private function assertRefused(array $codes, string $action, string $method): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        Craft::$app->getRequest()->setBodyParams(['token' => FakeCloudflare::TOKEN]);
        try {
            $this->controller()->runAction($action);
        } catch (HttpException $e) {
            self::assertContains($e->statusCode, $codes, $action);

            return;
        }
        self::fail("$action was allowed");
    }

    private function controller(): CloudflareController
    {
        $controller = new CloudflareController('cloudflare', ABTestCraft::getInstance());
        $controller->enableCsrfValidation = false;
        Craft::$app->controller = $controller;

        return $controller;
    }

    /**
     * The site has one test, at /a-page-of-this-test, as far as Cloudflare's list goes
     *
     * @return object{value: bool} Whether it still has
     */
    private function haveOnePageTested(): object
    {
        $page = (new Query())->from(Table::ELEMENTS_SITES)->where(['not', ['uri' => null]])
            ->andWhere(['siteId' => Craft::$app->getSites()->getPrimarySite()->id])->one();
        Db::update(Table::ELEMENTS_SITES, ['uri' => 'a-page-of-this-test'], ['id' => $page['id']]);
        $isTested = (object) ['value' => true];
        $plugin = ABTestCraft::getInstance();
        $was = $plugin->tests;
        $this->restore[] = static fn() => $plugin->set('tests', $was);
        $plugin->set('tests', new class ($page, $isTested) extends TestsService {
            public function __construct(private readonly array $page, private readonly object $isTested)
            {
                parent::__construct();
            }

            public function getActiveTests(int|string|null $siteId = null): array
            {
                return [];
            }

            public function getTestsByStatus(string $filter = 'active', int|string|null $siteId = null): array
            {
                return $this->isTested->value ? [new Test([
                    'id' => 999_999_999, 'siteId' => (int) $this->page['siteId'], 'status' => Test::STATUS_RUNNING,
                    'controlEntryId' => (int) $this->page['elementId'], 'variantType' => Test::VARIANT_TYPE_DRAFT,
                ])] : [];
            }
        });

        return $isTested;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string} The exit code, and what it said
     */
    private function command(string $action, array $options = []): array
    {
        $command = new class ('cloudflare', ABTestCraft::getInstance()) extends Commands {
            public string $said = '';

            public function stdout($string): int
            {
                $this->said .= $string;

                return strlen($string);
            }

            public function stderr($string): int
            {
                return $this->stdout($string);
            }
        };
        assert($command instanceof ConsoleController);
        $command->interactive = false;
        Craft::configure($command, $options);

        return [$command->{'action' . ucfirst($action)}(), $command->said];
    }
}
