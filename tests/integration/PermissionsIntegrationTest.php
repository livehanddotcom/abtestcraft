<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use yii\base\Event;
use craft\events\TemplateEvent;
use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\View;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\TestsController;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\VisitorFilterService;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\tests\Support\TestVariants;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Who can do what: viewing results, the Settings link, and testing only pages
 * a person can edit (1.9.1)
 */
class PermissionsIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    /** @var int[] */
    private array $userIds = [];

    private ?User $previousIdentity = null;

    private mixed $previousController = null;

    private ?string $previousCookieKey = null;

    private ?string $previousMethod = null;

    protected function _before(): void
    {
        $this->previousIdentity = Craft::$app->getUser()->getIdentity();
        $this->previousController = Craft::$app->controller;
        $request = Craft::$app->getRequest();
        $this->previousCookieKey = $request->cookieValidationKey;
        $request->cookieValidationKey = 'abtestcraft-test-cookie-key';
        $this->previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    }

    protected function _after(): void
    {
        // The variant drafts the tests made (a draft has its page's slug: left behind, CI's checks found it, R15-X)
        $draftIds = $this->testIds === [] ? [] : (new Query())->select(['draftId'])
            ->from('{{%abtestcraft_variants}}')
            ->where(['testId' => $this->testIds])->andWhere(['not', ['draftId' => null]])->column();
        foreach ($this->testIds as $id) {
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
        }
        // (after their tests: a test's variant draft can't be deleted while the test holds it)
        foreach ($draftIds as $draftId) {
            $draft = Entry::find()->draftId((int) $draftId)->site('*')->status(null)->one();
            if ($draft) {
                Craft::$app->getElements()->deleteElement($draft, true);
            }
        }
        foreach ($this->userIds as $id) {
            $user = User::find()->id($id)->status(null)->one();
            if ($user) {
                Craft::$app->getElements()->deleteElement($user, true);
            }
        }
        Craft::$app->getUser()->setIdentity($this->previousIdentity);
        Craft::$app->controller = $this->previousController;
        $request = Craft::$app->getRequest();
        $request->cookieValidationKey = $this->previousCookieKey;
        $request->setBodyParams([]);
        $request->getHeaders()->remove('Accept');
        if ($this->previousMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->previousMethod;
        }
    }

    public function testPeopleWhoManageTestsCanViewResults(): void
    {
        $this->assertFalse(ABTestCraft::canViewResults(null));
        $this->assertFalse(ABTestCraft::canViewResults($this->createUser([])));
        $this->assertTrue(ABTestCraft::canViewResults($this->createUser(['abtestcraft:viewresults'])));
        $this->assertTrue(ABTestCraft::canViewResults($this->createUser(['abtestcraft:managetests'])));
        $this->assertTrue(ABTestCraft::canViewResults($this->admin()));
    }

    /**
     * Craft checks "Access the control panel" and "Access ABTestCraft" on the plugin's pages, not on action
     * requests: without them the plugin's own permissions mustn't count, or someone whose control panel access
     * was taken away could still pause or end tests by posting to the site's /actions/ URL (R6)
     */
    public function testThePluginsPermissionsNeedAccessToTheControlPanelAndThePlugin(): void
    {
        $all = ['abtestcraft:managetests', 'abtestcraft:viewresults', 'abtestcraft:sharetests', 'abtestcraft:manageemails'];
        $test = $this->createTest();
        foreach (['no control panel access' => $all, 'no access to ABTestCraft' => [...$all, 'accesscp']] as $who => $permissions) {
            $user = $this->createUser($permissions, false);
            $this->assertFalse(ABTestCraft::canAccessPlugin($user), $who);
            $this->assertFalse(ABTestCraft::canViewResults($user), $who);
            $this->assertFalse(ABTestCraft::canManageTests($user), $who);
            $this->assertFalse(ABTestCraft::canManageEmails($user), $who);

            Craft::$app->getUser()->setIdentity($user);
            $this->assertFalse(\livehand\abtestcraft\widgets\TestsWidget::isSelectable(), "{$who}: the widget");
            foreach (['pause' => ['testId' => $test->id], 'complete' => ['testId' => $test->id], 'add-note' => ['testId' => $test->id, 'note' => 'x']] as $action => $params) {
                try {
                    $this->post($action, $params);
                    $this->fail("{$who}: {$action} was allowed");
                } catch (ForbiddenHttpException) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->assertSame(Test::STATUS_RUNNING, $this->reload($test)->status, $who);
        }

        // "Access ABTestCraft" alone: no nav item leading to a 403 page
        Craft::$app->getUser()->setIdentity($this->createUser([]));
        $this->assertNull(ABTestCraft::getInstance()->getCpNavItem());

        // With both, the plugin's permissions count again (and admins need neither)
        $user = $this->createUser($all);
        $this->assertTrue(ABTestCraft::canAccessPlugin($user));
        $this->assertTrue(ABTestCraft::canManageTests($user));
        $this->assertTrue(ABTestCraft::canAccessPlugin($this->admin()));
        Craft::$app->getUser()->setIdentity($user);
        $this->assertTrue($this->post('pause', ['testId' => $test->id])['success']);
    }

    public function testOnlyAdminsSeeTheSettingsLink(): void
    {
        $plugin = ABTestCraft::getInstance();

        Craft::$app->getUser()->setIdentity($this->admin());
        $this->assertArrayHasKey('settings', $plugin->getCpNavItem()['subnav']);

        // Craft only lets admins open plugin settings, so others would get a 403
        Craft::$app->getUser()->setIdentity($this->createUser(['abtestcraft:managetests', 'abtestcraft:viewresults']));
        $subnav = $plugin->getCpNavItem()['subnav'];
        $this->assertArrayHasKey('tests', $subnav);
        $this->assertArrayNotHasKey('settings', $subnav);
    }

    public function testTheTestsListNeedsResultsOrManagePermission(): void
    {
        Craft::$app->getUser()->setIdentity($this->createUser(['accessplugin-abtestcraft']));
        try {
            $this->runPage('index');
            $this->fail('Someone who can neither view results nor manage tests opened the Tests list');
        } catch (ForbiddenHttpException) {
        }

        // Managing tests is enough to open the list and a test's results
        $test = $this->createTest();
        Craft::$app->getUser()->setIdentity($this->createUser(['accessplugin-abtestcraft', 'abtestcraft:managetests']));
        $this->assertSame(200, $this->runPage('index')->getStatusCode());
        $this->assertSame(200, $this->runPage('results', ['testId' => $test->id])->getStatusCode());
    }

    /**
     * A draft test has no results yet and its settings need "Manage tests": for someone who can only view
     * results, its name on the Tests list isn't a link to a page they'd be refused
     */
    public function testADraftsNameLinksOnlyForPeopleWhoManageTests(): void
    {
        $draft = $this->createTest(['status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $editUrl = 'abtestcraft/tests/' . $draft->id . '"';
        $name = htmlspecialchars((string) $draft->name);

        Craft::$app->getUser()->setIdentity($this->createUser(['abtestcraft:viewresults']));
        $html = (string) $this->runPage('index', ['status' => 'active'])->content;
        $this->assertStringContainsString('<span class="abtc-name">' . $name . '</span>', $html);
        $this->assertStringNotContainsString($editUrl, $html);

        Craft::$app->getUser()->setIdentity($this->createUser(['abtestcraft:managetests']));
        $html = (string) $this->runPage('index', ['status' => 'active'])->content;
        $this->assertStringContainsString($editUrl, $html);
    }

    /**
     * The dashboard widget offers Resume only to someone who could resume the test: Pause always, as on the
     * results page
     */
    public function testTheWidgetOffersResumeOnlyWithThePage(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['status' => Test::STATUS_PAUSED, 'pausedAt' => '-1 day',
            'controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $resume = 'aria-label="Resume ' . htmlspecialchars((string) $test->name) . '"';

        $manager = $this->createUser(['abtestcraft:managetests']);
        Craft::$app->getUser()->setIdentity($manager);
        $html = (string) (new \livehand\abtestcraft\widgets\TestsWidget())->getBodyHtml();
        $this->assertStringContainsString(htmlspecialchars((string) $test->name), $html);
        $this->assertStringNotContainsString($resume, $html);

        $this->grantSection($manager, $page);
        Craft::$app->getUser()->setIdentity(User::find()->id($manager->id)->status(null)->one());
        $html = (string) (new \livehand\abtestcraft\widgets\TestsWidget())->getBodyHtml();
        $this->assertStringContainsString($resume, $html);
    }

    /**
     * Settings opened before "Delete the variant draft" and saved after it: saved as if no draft was chosen,
     * not a database error
     */
    public function testSavingAfterTheVariantDraftWasDeleted(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $draft = Craft::$app->getDrafts()->createDraft($page, null, 'R11 deleted draft');
        $test = $this->createTest(['status' => Test::STATUS_COMPLETED, 'controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        Db::update('{{%abtestcraft_tests}}', ['variantType' => Test::VARIANT_TYPE_DRAFT], ['id' => $test->id]);
        Db::update('{{%abtestcraft_variants}}', ['entryId' => null, 'draftId' => (int) $draft->draftId], ['testId' => $test->id]);
        $draftId = (int) $draft->draftId;
        Craft::$app->getElements()->deleteElement($draft, true);

        Craft::$app->getUser()->setIdentity($this->admin());
        $result = $this->post('save', [
            'testId' => $test->id, 'name' => $test->name, 'handle' => $test->handle,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_DRAFT, 'variantDraftId' => $draftId,
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);

        $this->assertTrue($result['success'], 'Saved');
        $this->assertNull($this->reload($test)->getFirstVariant()->draftId);
    }

    /**
     * R13-E1: a manager who can edit the page but not view other people's drafts saves a test whose variant
     * is someone else's draft. It keeps that draft (the form used to post "create a new draft", replacing the
     * variant of a running test or dropping the winner shown to everyone).
     */
    public function testSavingKeepsAVariantDraftTheEditorCantView(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin()->id, 'R13 someone else\'s draft');
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        Db::update('{{%abtestcraft_tests}}', ['variantType' => Test::VARIANT_TYPE_DRAFT], ['id' => $test->id]);
        Db::update('{{%abtestcraft_variants}}', ['entryId' => null, 'draftId' => (int) $draft->draftId], ['testId' => $test->id]);

        $manager = $this->createUser(['abtestcraft:managetests']);
        $this->grantSection($manager, $page);
        $uid = $page->getSection()->uid;
        $permissions = array_diff(Craft::$app->getUserPermissions()->getPermissionsByUserId($manager->id), ["viewpeerentrydrafts:$uid", "savepeerentrydrafts:$uid"]);
        Craft::$app->getUserPermissions()->saveUserPermissions($manager->id, $permissions);
        $this->grantSection($manager, null, $permissions);
        $this->assertFalse(Craft::$app->getElements()->canView($draft, Craft::$app->getUser()->getIdentity()), 'Can\'t view the draft');

        // The form as it posted before: "create a new draft"
        $result = $this->post('save', [
            'testId' => $test->id, 'name' => $test->name, 'handle' => $test->handle,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_DRAFT, 'variantDraftId' => '',
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);

        $this->assertTrue($result['success'], 'Saved');
        $this->assertSame((int) $draft->draftId, $this->reload($test)->getFirstVariant()->draftId, 'Kept the draft they can\'t view');
    }

    /**
     * R13-E3: a started test's variant type can't be switched (it saved with no variant)
     */
    public function testAStartedTestKeepsItsVariantType(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['status' => Test::STATUS_RUNNING, 'controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        Craft::$app->getUser()->setIdentity($this->admin());

        $result = $this->post('save', [
            'testId' => $test->id, 'name' => $test->name, 'handle' => $test->handle,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_DRAFT, 'variantDraftId' => '',
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);

        $this->assertTrue($result['success'], 'Saved');
        $saved = $this->reload($test);
        $this->assertSame(Test::VARIANT_TYPE_ENTRY, $saved->variantType);
        $this->assertSame((int) $other->id, $saved->getFirstVariant()->entryId, 'Still its variant entry');
    }

    public function testOnlyPagesYouCanEditCanBeTested(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id, 'status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $manager = $this->createUser(['abtestcraft:managetests']);
        Craft::$app->getUser()->setIdentity($manager);

        // ABTestCraft's permission alone isn't enough to put a variant on someone else's page
        $result = $this->post('start', ['testId' => $test->id]);
        $this->assertFalse($result['success'], 'Started a test on a page they can’t edit');
        $this->assertStringContainsString('You can’t edit this page (on this site), so you can’t test it.', $result['message']);
        $this->assertStringContainsString('Variant is an entry you can’t view', $result['message']);
        $this->assertSame(Test::STATUS_DRAFT, $this->reload($test)->status);

        // Nor to save settings for it
        $this->post('save', [
            'testId' => $test->id, 'name' => $test->name, 'handle' => $test->handle,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);
        $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
        $this->assertInstanceOf(Test::class, $refused);
        $this->assertSame(['You can’t edit this page (on this site), so you can’t test it.'], $refused->getErrors('controlEntryId'));
        // The form shown again doesn't show those entries: a posted ID can be any entry
        $html = (string) $this->runPage('edit', ['testId' => $test->id])->content;
        foreach ([$page, $other] as $entry) {
            $this->assertDoesNotMatchRegularExpression('/data-id="' . $entry->id . '"/', $html);
            if ($entry->getUrl()) {
                $this->assertStringNotContainsString((string) $entry->getUrl(), $html);
            }
        }

        // With the section's permissions (as in the entry editor) it starts
        $this->grantSection($manager, $page);
        $result = $this->post('start', ['testId' => $test->id]);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('Test started.', $result['message']);
        $this->assertSame(Test::STATUS_RUNNING, $this->reload($test)->status);

        // Pausing is always allowed: it stops the variant being shown
        $this->grantSection($manager, null);
        $result = $this->post('pause', ['testId' => $test->id]);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(Test::STATUS_PAUSED, $this->reload($test)->status);
    }

    /**
     * Resuming, ending with the winner shown, and showing a winner afterwards all put the variant on the
     * page: like starting, only for people who can edit it. Ending without showing it, and going back to
     * the original, stay allowed.
     */
    public function testShowingTheVariantNeedsThePagesPermissions(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $pages = ['controlEntryId' => $page->id, 'variantEntryId' => $other->id];
        $manager = $this->createUser(['abtestcraft:managetests']);
        Craft::$app->getUser()->setIdentity($manager);

        $paused = $this->createTest($pages + ['status' => Test::STATUS_PAUSED, 'pausedAt' => '-1 day']);
        $result = $this->post('start', ['testId' => $paused->id]);
        $this->assertFalse($result['success'], 'Resumed a test on a page they can’t edit');
        $this->assertStringContainsString('You can’t edit this page', $result['message']);
        $this->assertSame(Test::STATUS_PAUSED, $this->reload($paused)->status);

        $test = $this->createTest($pages);
        $this->post('complete', ['testId' => $test->id, 'winner' => Test::VARIANT_VARIANT, 'serveWinner' => '1'], false);
        $this->assertSame(Test::STATUS_RUNNING, $this->reload($test)->status, 'Ended showing the winner on a page they can’t edit');
        $this->assertFalse($this->reload($test)->isServingWinner());

        $this->post('complete', ['testId' => $test->id, 'winner' => Test::VARIANT_VARIANT], false);
        $this->assertSame(Test::STATUS_COMPLETED, $this->reload($test)->status, 'Ending without showing the winner is allowed');
        $this->assertFalse($this->reload($test)->isServingWinner());

        $this->post('serve-winner', ['testId' => $test->id, 'serve' => '1'], false);
        $this->assertFalse($this->reload($test)->isServingWinner(), 'Showed the winner on a page they can’t edit');

        $this->grantSection($manager, $page);
        $this->post('serve-winner', ['testId' => $test->id, 'serve' => '1'], false);
        $this->assertTrue($this->reload($test)->isServingWinner());

        $this->grantSection($manager, null);
        $this->post('serve-winner', ['testId' => $test->id, 'serve' => '0'], false);
        $this->assertFalse($this->reload($test)->isServingWinner(), 'Going back to the original is always allowed');
    }

    /**
     * A new test for a site the person can't edit is refused, not moved to another site
     */
    public function testANewTestForASiteYouCantEditIsRefused(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->createUser(['abtestcraft:managetests']));
        $handle = 'perm' . StringHelper::randomString(8);

        try {
            $this->post('save', [
                'siteId' => 999999, 'name' => 'Another site', 'handle' => $handle,
                'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
            ], false);
            $this->fail('Saved a test for a site they can’t edit');
        } catch (ForbiddenHttpException) {
        }
        $this->assertFalse((new Query())->from('{{%abtestcraft_tests}}')->where(['handle' => $handle])->exists());
    }

    /**
     * Refusals from the history and share panels without JavaScript (no JSON) come back as a page, not
     * a 500 from an action typed to always return a response
     */
    public function testRefusalsWithoutJsonArentErrors(): void
    {
        $test = $this->createTest();
        Craft::$app->getUser()->setIdentity($this->admin());

        $this->post('add-note', ['testId' => $test->id, 'note' => ''], false);
        $this->post('add-note', ['testId' => $test->id, 'note' => str_repeat('a', Test::MAX_TEXT_LENGTH + 1)], false);
        $this->assertFalse((new Query())->from('{{%abtestcraft_activity}}')->where(['testId' => $test->id, 'type' => 'note'])->exists());

        // A preview needs the page's URL: without one, the link is refused
        $db = Craft::$app->getDb();
        $uris = (new Query())->select(['id', 'uri'])->from('{{%elements_sites}}')
            ->where(['elementId' => $test->controlEntryId])->pairs();
        $db->createCommand()->update('{{%elements_sites}}', ['uri' => null], ['elementId' => $test->controlEntryId])->execute();
        try {
            $this->post('create-share-link', ['testId' => $test->id, 'type' => 'preview', 'expiry' => 'never'], false);
        } finally {
            foreach ($uris as $id => $uri) {
                $db->createCommand()->update('{{%elements_sites}}', ['uri' => $uri], ['id' => $id])->execute();
            }
        }
        $this->assertFalse((new Query())->from('{{%abtestcraft_share_links}}')->where(['testId' => $test->id])->exists());
    }

    /**
     * A preview link shows the variants' content (drafts included) to anyone who has it: only someone who
     * can view the test's entries can make one. A results link shows results only.
     */
    public function testPreviewLinksNeedToSeeTheTestsEntries(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $sharer = $this->createUser(['abtestcraft:viewresults', 'abtestcraft:sharetests']);
        Craft::$app->getUser()->setIdentity($sharer);
        $links = fn() => (int) (new Query())->from('{{%abtestcraft_share_links}}')->where(['testId' => $test->id])->count();

        $result = $this->post('create-share-link', ['testId' => $test->id, 'type' => 'preview', 'expiry' => '7']);
        $this->assertFalse($result['success'], 'Made a preview of entries they can’t view');
        $this->assertStringContainsString('you can’t share a preview', $result['message']);
        $this->assertSame(0, $links());

        $result = $this->post('create-share-link', ['testId' => $test->id, 'type' => 'report', 'expiry' => '7']);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(1, $links());

        $this->grantSection($sharer, $page, ['abtestcraft:viewresults', 'abtestcraft:sharetests']);
        $result = $this->post('create-share-link', ['testId' => $test->id, 'type' => 'preview', 'expiry' => '7']);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(2, $links());
    }

    /**
     * "Share tests with clients" without results access (granted some other way than the permissions
     * page, which nests it under "View test results") doesn't let anyone make a results link
     */
    public function testShareLinksNeedResultsAccess(): void
    {
        $test = $this->createTest();
        Craft::$app->getUser()->setIdentity($this->createUser(['abtestcraft:sharetests']));

        foreach (['create-share-link' => ['testId' => $test->id, 'type' => 'report', 'expiry' => '7'], 'revoke-share-link' => ['linkId' => 1]] as $action => $params) {
            try {
                $this->post($action, $params);
                $this->fail("{$action} worked without results access");
            } catch (ForbiddenHttpException) {
            }
        }
        $this->assertFalse((new Query())->from('{{%abtestcraft_share_links}}')->where(['testId' => $test->id])->exists());
    }

    /**
     * "Create A/B test" passes the page's ID: the form only fills it in for someone who can see that
     * page, or any entry's title could be read by its ID
     */
    public function testTheNewTestFormOnlyFillsInAPageYouCanSee(): void
    {
        [$page] = $this->twoPagesInOneSection();
        $manager = $this->createUser(['abtestcraft:managetests']);
        Craft::$app->getUser()->setIdentity($manager);
        // The page the form is given (read before rendering: the entry's thumbnail needs a filesystem)
        $chosen = function () use ($page): bool {
            $given = null;
            $listener = function (TemplateEvent $event) use (&$given) {
                $given = $event->variables['test']->controlEntryId ?? null;
                throw new \RuntimeException('rendered');
            };
            Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, $listener);
            try {
                $this->runPage('new', ['controlEntryId' => $page->id]);
            } catch (\Throwable) {
            } finally {
                Event::off(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, $listener);
            }

            return (int) $given === (int) $page->id;
        };

        $this->assertFalse($chosen(), 'Showed an entry they can’t view');
        $this->grantSection($manager, $page);
        $this->assertTrue($chosen());
    }

    /**
     * R47-X1: a test's own page reloads right after, so the message was gone before anyone could read it. It waits for the
     * page as it comes back now
     */
    public function testStartingAPausedTestSaysItResumed(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_PAUSED, 'pausedAt' => '-1 day']);
        Craft::$app->getUser()->setIdentity($this->admin());

        foreach (['start' => 'Test resumed.', 'pause' => 'Test paused.'] as $action => $message) {
            $result = $this->post($action, ['testId' => $test->id]);
            $this->assertTrue($result['success'], $result['message']);
            $this->assertSame($message, $result['message']);
            $this->assertStringContainsString($message, json_encode(Craft::$app->getSession()->getAllFlashes(true)));
        }
    }

    /**
     * Text over 16,000 characters (MySQL's text column holds 64 KB) is refused
     * with a message saying so, not a database error
     */
    public function testLongTextIsRefusedWithAMessage(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $tooLong = str_repeat('🧪', Test::MAX_TEXT_LENGTH + 1);

        $this->post('save', [
            'name' => 'Long hypothesis', 'handle' => 'longHypothesis' . StringHelper::randomString(4), 'hypothesis' => $tooLong,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);
        $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
        $this->assertInstanceOf(Test::class, $refused);
        $this->assertNull($refused->id);
        $this->assertSame(['Hypothesis should contain at most 16,000 characters.'], $refused->getErrors('hypothesis'));
        $this->assertSame([], $refused->getErrors('variantEntries_variant'), 'Not blamed on the variants');

        // The most allowed fits, in 4-byte characters
        $test = $this->createTest([]);
        $test->hypothesis = str_repeat('🧪', Test::MAX_TEXT_LENGTH);
        $this->assertTrue(ABTestCraft::getInstance()->tests->saveTest($test), json_encode($test->getErrors()));

        $this->post('save-learnings', ['testId' => $test->id, 'learnings' => $tooLong], false);
        $this->assertSame('Could not save learnings. Learnings should contain at most 16,000 characters.',
            Craft::$app->getSession()->getFlash('error', null, true));

        $note = $this->post('add-note', ['testId' => $test->id, 'note' => $tooLong]);
        $this->assertFalse($note['success']);
        $this->assertSame('A note can be at most 16,000 characters.', $note['message']);
        $note = $this->post('add-note', ['testId' => $test->id, 'note' => str_repeat('🧪', Test::MAX_TEXT_LENGTH)]);
        $this->assertTrue($note['success'], $note['message']);
    }

    public function testASaveCantUndoSomeoneElsesChanges(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $stored = fn() => ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $fields = fn(string $name, ?int $savedAt) => array_filter([
            'testId' => $test->id, 'savedAt' => $savedAt, 'name' => $name, 'handle' => $test->handle,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], fn($value) => $value !== null);
        $savedAt = $stored()->dateUpdated->getTimestamp();

        // Someone else saved a minute after this form was opened
        $this->post('save', $fields('Opened before', $savedAt - 60), false);
        $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
        $this->assertInstanceOf(Test::class, $refused);
        $this->assertStringStartsWith('This test was saved after you opened it', (string) $refused->getFirstError('savedAt'));
        $this->assertSame($savedAt - 60, $refused->dateUpdated->getTimestamp(), 'The form keeps the time it was opened');
        $this->assertSame($test->name, $stored()->name, 'Nothing saved');

        // Opened after the last save, or a form from before this check: saved
        $this->post('save', $fields('Opened after', $savedAt), false);
        $this->assertSame('Opened after', $stored()->name);
        $this->post('save', $fields('No time sent', null), false);
        $this->assertSame('No time sent', $stored()->name);
    }

    /**
     * R22-F-1: goals, the split and variants are in other tables, so a save that changed only those left the test's
     * own date as it was, and a form opened before it undid them without a word
     */
    public function testAnOlderFormCantUndoGoalsOrTheSplit(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $opened = new DateTime('-5 minutes');
        $openedAt = $opened->getTimestamp();
        $goal = fn(string $type) => [$type => ['isEnabled' => '1', 'goalType' => $type, 'mode' => 'smart']];
        $save = fn(array $goals, string $share, ?int $savedAt) => $this->post('save', [
            'testId' => $test->id, 'savedAt' => $savedAt, 'name' => $test->name, 'handle' => $test->handle,
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
            'goalType' => Goal::TYPE_FORM, 'goals' => $goals, 'trafficMode' => 'custom', 'trafficShares' => ['variant' => $share],
            'whenWinnerFound' => Test::WINNER_NOTIFY,
        ], false);

        // Two forms open since then: the first one adds a goal and changes the split, and nothing else
        $save($goal(Goal::TYPE_FORM), '50', null);
        Db::update('{{%abtestcraft_tests}}', ['dateUpdated' => Db::prepareDateForDb($opened)], ['id' => $test->id]);
        $save($goal(Goal::TYPE_FORM) + $goal(Goal::TYPE_PHONE), '30', $openedAt);
        $this->assertCount(2, $this->reload($test)->getEnabledGoals());
        $save($goal(Goal::TYPE_FORM), '50', $openedAt);
        $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
        $this->assertStringStartsWith('This test was saved after you opened it', (string) $refused?->getFirstError('savedAt'));
        $this->assertCount(2, $this->reload($test)->getEnabledGoals());
        $this->assertSame(30, $this->reload($test)->getTrafficShares()['variant']);
    }

    /**
     * R22-F-4: a running test saved without goals counted nothing from then on
     */
    public function testARunningTestKeepsAGoal(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        foreach ([Test::STATUS_RUNNING => 1, Test::STATUS_PAUSED => 1, Test::STATUS_DRAFT => 0] as $status => $left) {
            $test = $this->createTest(['status' => $status, 'controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
            $this->post('save', [
                'testId' => $test->id, 'name' => $test->name, 'handle' => $test->handle, 'controlEntryId' => $page->id,
                'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id, 'goalType' => Goal::TYPE_FORM, 'goals' => [],
            ], false);
            $this->assertCount($left, $this->reload($test)->getEnabledGoals(), $status);
        }
    }

    /**
     * R22-F-7, F-10: saving an ended test's settings could drop the draft visitors see as its winner, and change the
     * split its visitors are checked against
     */
    public function testAnEndedTestKeepsItsDraftAndItsSplit(): void
    {
        [$page] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin()->id, 'R22 winner');
        try {
            $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $page->id]);
            Db::update('{{%abtestcraft_tests}}', [
                'variantType' => Test::VARIANT_TYPE_DRAFT, 'status' => Test::STATUS_COMPLETED, 'serveWinner' => true,
                'winnerVariant' => Test::VARIANT_VARIANT, 'endedAt' => Db::prepareDateForDb(new DateTime('-1 day')),
            ], ['id' => $test->id]);
            Db::update('{{%abtestcraft_variants}}', ['entryId' => null, 'draftId' => $draft->draftId], ['testId' => $test->id]);
            $this->assertTrue($this->reload($test)->isServingWinner());

            $this->post('save', [
                'testId' => $test->id, 'name' => 'Renamed after the end', 'handle' => $test->handle, 'controlEntryId' => $page->id,
                'variantType' => Test::VARIANT_TYPE_DRAFT, 'variantDraftId' => '', 'goalType' => Goal::TYPE_FORM,
                'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
                'trafficMode' => 'custom', 'trafficShares' => ['variant' => '10'],
            ], false);

            $after = $this->reload($test);
            $this->assertSame('Renamed after the end', $after->name);
            $this->assertSame((int) $draft->draftId, (int) $after->getFirstVariant()->draftId);
            $this->assertTrue($after->isServingWinner());
            $this->assertSame(50, $after->getTrafficShares()['variant']);
        } finally {
            Craft::$app->getElements()->deleteElement($draft, true);
        }
    }

    public function testEndingAnEndedTestIsRefused(): void
    {
        Craft::$app->getUser()->setIdentity($this->admin());
        $test = $this->createTest([]);
        // Opened before the scheduled end, which comes first
        $stale = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertTrue(ABTestCraft::getInstance()->tests->completeTest(
            ABTestCraft::getInstance()->tests->getTestById((int) $test->id)
        ));
        $endedAt = ABTestCraft::getInstance()->tests->getTestById((int) $test->id)->endedAt;

        $this->assertFalse(ABTestCraft::getInstance()->tests->completeTest($stale, Test::VARIANT_VARIANT, true));
        $this->assertStringStartsWith('This test has already ended.', (string) $stale->getFirstError('status'));

        $this->post('complete', ['testId' => $test->id, 'winner' => Test::VARIANT_VARIANT, 'serveWinner' => '1'], false);
        $this->assertStringStartsWith('This test has already ended.', (string) Craft::$app->getSession()->getFlash('error', null, true));

        $after = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        $this->assertNull($after->winnerVariant, 'The first ending stands');
        $this->assertFalse($after->serveWinner);
        $this->assertEquals($endedAt, $after->endedAt);
        $this->assertSame(1, (int) (new Query())->from('{{%abtestcraft_activity}}')
            ->where(['testId' => $test->id, 'type' => 'completed'])->count(), 'One "Ended" in the history');
    }

    /**
     * R21-JR-F4: the guardrail took a goal the test doesn't have on, and never acted
     */
    public function testTheGuardrailsGoalMustBeOn(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $save = function(array $guardrail) use ($page, $other): ?Test {
            $handle = 'guardGoal' . StringHelper::randomString(4);
            $this->post('save', [
                'name' => 'Guardrail goal ' . StringHelper::randomString(4), 'handle' => $handle,
                'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
                'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
                'guardrail' => $guardrail + ['drop' => '25', 'confidence' => '0.99'],
            ], false);
            array_push($this->testIds, ...array_map(intval(...), TestRecord::find()->select(['id'])->where(['handle' => $handle])->column()));

            return Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
        };

        $refused = $save(['enabled' => '1', 'goalType' => Goal::TYPE_PHONE]);
        $this->assertStringContainsString('must be one of the enabled goals', $refused?->getErrors('guardrail')[0] ?? '');
        // Its own goal that's on, the primary goal, or a guardrail that's off: no matter
        foreach ([['enabled' => '1', 'goalType' => Goal::TYPE_FORM], ['enabled' => '1', 'goalType' => ''], ['enabled' => '', 'goalType' => Goal::TYPE_PHONE]] as $guardrail) {
            $this->assertSame([], $save($guardrail)?->getErrors('guardrail') ?? []);
        }
    }

    public function testSavingWithoutAHandleIsAValidationMessage(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());

        // No name or handle at all, then both sent as arrays: refused with a message, not a type error
        foreach ([[], ['name' => ['x'], 'handle' => ['y']]] as $fields) {
            $this->post('save', $fields + [
                'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
                'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
            ], false);
            $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
            $this->assertInstanceOf(Test::class, $refused);
            $this->assertNull($refused->id);
            $this->assertNotEmpty($refused->getErrors('name'));
        }
    }

    public function testAListWhereOneValueBelongsIsAMessageNotAnErrorPage(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());

        // Every single-value field of the test form sent as a list (only a hand-made request does that)
        $this->post('save', [
            'name' => 'Lists ' . StringHelper::randomString(4), 'controlEntryId' => $page->id,
            'variantType' => Test::VARIANT_TYPE_ENTRY, 'variantEntryId' => $other->id,
            'hypothesis' => ['a'], 'variantDescription' => ['a'], 'goalType' => ['a'], 'goalValue' => ['a'],
            'primaryGoalType' => ['a'], 'whenWinnerFound' => ['a'],
            'scheduledStartAt' => ['date' => ['a'], 'time' => ['b']], 'scheduledEndAt' => ['date' => ['a']],
            'guardrail' => ['goalType' => ['a'], 'action' => ['a']],
            'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);
        $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
        $this->assertInstanceOf(Test::class, $refused);
        $this->assertNull($refused->id);
        $this->assertSame(['Goal Type cannot be blank.'], $refused->getErrors('goalType'));
        $this->assertNull($refused->scheduledStartAt);

        // The results page's actions
        $test = $this->createTest();
        $this->post('save-learnings', ['testId' => $test->id, 'learnings' => ['a']], false);
        $this->post('add-note', ['testId' => $test->id, 'note' => 'A note', 'date' => ['date' => ['a']]], false);
        $this->post('complete', ['testId' => $test->id, 'winner' => ['a']], false);
        // (not the same as "no winner", which ended the test: R18)
        $this->assertSame(Test::STATUS_RUNNING, $this->reload((int) $test->id)->status);

        // Plugin settings (saved by Craft's own controller): reported, and the setting is left as it was
        $settings = new Settings();
        $settings->setAttributes(['cookieDuration' => ['a'], 'trackPhoneClicks' => ['a'], 'consentCookie' => ['a']]);
        $this->assertFalse($settings->validate());
        $this->assertSame('Cookie Duration must be a single value.', $settings->getFirstError('cookieDuration'));
        $this->assertNotEmpty($settings->getErrors('trackPhoneClicks'));
        $this->assertSame(30, $settings->cookieDuration);
        $settings->setAttributes(['cookieDuration' => '45']);
        $this->assertTrue($settings->validate(), 'A later, proper save is not refused');
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * Posts to a TestsController action
     *
     * @param array<string, mixed> $params
     * @return array{success: bool, message: string}
     */
    /**
     * R16-Z1: in Craft 5 anyone who can view an entry can make drafts of it, so "can edit" checked as "can make
     * drafts" let someone who can only view a section start a test there (and show its winner to everyone),
     * putting the variant in front of visitors on a page they can't publish
     */
    /**
     * R16-J3-F4: `?abtestcraft=variant` showed a test's variant to anyone with control panel access, though a
     * variant draft is unpublished content they may not be allowed to see in Craft
     */
    public function testPreviewingAVariantNeedsPermissionToSeeIt(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $editor = $this->createUser([]);
        $this->setPermissions($editor, ['accesscp']);
        $editor = User::find()->id($editor->id)->status(null)->one();
        Craft::$app->getUser()->setIdentity($editor);
        $request = Craft::$app->getRequest();
        $query = $request->getQueryParams();
        $filter = ABTestCraft::getInstance()->visitorFilter;
        try {
            $request->setQueryParams(['abtestcraft' => 'variant']);
            $this->assertFalse(Craft::$app->getElements()->canView($other, $editor));
            $this->assertNull($filter->getEditorPreviewVariant($test), 'Not for someone who can\'t see the variant');

            $request->setQueryParams(['abtestcraft' => 'control']);
            $this->assertSame('control', $filter->getEditorPreviewVariant($test), 'The original is the live page');

            $uid = $other->getSection()->uid;
            $this->setPermissions($editor, ['accesscp', "viewentries:$uid", "viewpeerentries:$uid", 'editsite:' . $other->getSite()->uid]);
            $editor = User::find()->id($editor->id)->status(null)->one();
            Craft::$app->getUser()->setIdentity($editor);
            $request->setQueryParams(['abtestcraft' => 'variant']);
            $this->assertSame('variant', $filter->getEditorPreviewVariant($test), 'For someone who can');
        } finally {
            $request->setQueryParams($query);
        }
    }

    /**
     * R16-G4: an editor using "Log in as" to try the shop as a customer was counted as a visitor (and their test
     * orders as purchases), though "Exclude control panel users" leaves editors out
     */
    public function testAnEditorLoggedInAsACustomerIsStillLeftOut(): void
    {
        $customer = $this->createUser([]);
        $this->setPermissions($customer, []);
        $customer = User::find()->id($customer->id)->status(null)->one();
        Craft::$app->getUser()->setIdentity($customer);
        $settings = ABTestCraft::getInstance()->getSettings();
        $exclude = $settings->excludeControlPanelUsers;
        $settings->excludeControlPanelUsers = true;
        $plugin = ABTestCraft::getInstance();
        $filter = $plugin->visitorFilter;
        try {
            $this->assertFalse($filter->isExcludedControlPanelUser(), 'A customer is counted');

            $admin = $this->admin();
            $plugin->set('visitorFilter', new class($admin) extends VisitorFilterService {
                public function __construct(private User $admin)
                {
                    parent::__construct();
                }

                protected function impersonator(): ?User
                {
                    return $this->admin;
                }
            });
            $this->assertTrue($plugin->visitorFilter->isExcludedControlPanelUser(), 'An editor logged in as them isn\'t');
        } finally {
            $plugin->set('visitorFilter', $filter);
            $settings->excludeControlPanelUsers = $exclude;
        }
    }

    public function testViewingAPageIsntEnoughToTestIt(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id, 'status' => Test::STATUS_DRAFT, 'startedAt' => null]);
        $manager = $this->createUser(['abtestcraft:managetests']);
        $uid = $page->getSection()->uid;
        $this->setPermissions($manager, [
            'abtestcraft:managetests', 'accesscp', 'accessplugin-abtestcraft',
            "viewentries:$uid", "viewpeerentries:$uid", 'editsite:' . $page->getSite()->uid,
        ]);
        $manager = User::find()->id($manager->id)->status(null)->one();
        Craft::$app->getUser()->setIdentity($manager);
        $this->assertTrue(Craft::$app->getElements()->canView($page, $manager));
        $this->assertFalse(Craft::$app->getElements()->canSave($page, $manager));

        $result = $this->post('start', ['testId' => $test->id]);
        $this->assertFalse($result['success'], 'Started a test on a page they can only view');
        $this->assertStringContainsString('You can’t edit this page', $result['message']);
        $this->assertSame(Test::STATUS_DRAFT, $this->reload($test)->status);
    }

    /**
     * R16-Z1: a variant entry that isn't live (disabled) is published by the test: it needs saving rights, not
     * only viewing ones
     */
    public function testAVariantThatIsntLiveNeedsSavingRights(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $manager = $this->createUser(['abtestcraft:managetests']);
        $uid = $page->getSection()->uid;
        // Their own entries only: the page is theirs, the variant someone else's
        $this->setPermissions($manager, [
            'abtestcraft:managetests', 'accesscp', 'accessplugin-abtestcraft',
            "viewentries:$uid", "viewpeerentries:$uid", "saveentries:$uid", 'editsite:' . $page->getSite()->uid,
        ]);
        $manager = User::find()->id($manager->id)->status(null)->one();
        $elements = Craft::$app->getElements();
        $pageAuthors = $page->getAuthorIds();
        $wasEnabled = $other->enabled;
        $otherAuthors = $other->getAuthorIds();
        try {
            $page->setAuthorIds([(int) $manager->id]);
            $this->assertTrue($elements->saveElement($page, false));
            $other->setAuthorIds([(int) $this->admin()->id]);
            $other->enabled = false;
            $this->assertTrue($elements->saveElement($other, false));
            $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id, 'status' => Test::STATUS_DRAFT, 'startedAt' => null]);
            Craft::$app->getUser()->setIdentity($manager);

            $result = $this->post('start', ['testId' => $test->id]);
            $this->assertFalse($result['success'], 'Published a disabled entry they can\'t save');
            $this->assertStringContainsString('Variant isn’t live, and you can’t publish it', $result['message']);

            // Live, it can be shown
            Craft::$app->getUser()->setIdentity($this->admin());
            $other->enabled = true;
            $this->assertTrue($elements->saveElement($other, false));
            Craft::$app->getUser()->setIdentity($manager);
            $this->assertTrue($this->post('start', ['testId' => $test->id])['success']);
        } finally {
            Craft::$app->getUser()->setIdentity($this->admin());
            $page->setAuthorIds($pageAuthors);
            $elements->saveElement($page, false);
            $other->setAuthorIds($otherAuthors);
            $other->enabled = $wasEnabled;
            $elements->saveElement($other, false);
        }
    }

    /**
     * R17-P2: a "Change this page" test shows its draft to visitors, which is publishing it. Someone who can save the
     * page but not view or save another person's drafts could start the test, or show the draft to everyone.
     */
    public function testShowingSomeoneElsesDraftNeedsRightsToIt(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin()->id, 'R17 someone else\'s draft');
        $test = $this->createTest([
            'controlEntryId' => $page->id, 'variantEntryId' => $other->id, 'status' => Test::STATUS_DRAFT, 'startedAt' => null,
        ]);
        Db::update('{{%abtestcraft_tests}}', ['variantType' => Test::VARIANT_TYPE_DRAFT], ['id' => $test->id]);
        Db::update('{{%abtestcraft_variants}}', ['entryId' => null, 'draftId' => (int) $draft->draftId], ['testId' => $test->id]);

        $manager = $this->createUser(['abtestcraft:managetests']);
        $this->grantSection($manager, $page);
        $uid = $page->getSection()->uid;
        $all = Craft::$app->getUserPermissions()->getPermissionsByUserId($manager->id);
        $this->grantSection($manager, null, array_diff($all, ["viewpeerentrydrafts:$uid", "savepeerentrydrafts:$uid"]));
        $manager = Craft::$app->getUser()->getIdentity();
        $this->assertTrue(Craft::$app->getElements()->canSave($page, $manager), 'Can publish the page');
        $this->assertFalse(Craft::$app->getElements()->canView($draft, $manager), 'Can\'t view the draft');

        $result = $this->post('start', ['testId' => $test->id]);
        $this->assertFalse($result['success'], 'Showed someone else\'s draft to visitors');
        $this->assertStringContainsString('someone else’s draft you can’t edit', $result['message']);
        $this->assertSame(Test::STATUS_DRAFT, $this->reload($test)->status);

        Db::update('{{%abtestcraft_tests}}', [
            'status' => Test::STATUS_COMPLETED, 'winnerVariant' => Test::VARIANT_VARIANT,
            'startedAt' => Db::prepareDateForDb(new DateTime('-10 days')),
        ], ['id' => $test->id]);
        $this->post('serve-winner', ['testId' => $test->id, 'serve' => '1'], false);
        $this->assertFalse($this->reload($test)->isServingWinner(), 'Showed someone else\'s draft to everyone');

        $this->grantSection($manager, null, [
            'abtestcraft:managetests', 'abtestcraft:viewresults', "viewentries:$uid", "viewpeerentries:$uid",
            "viewpeerentrydrafts:$uid", 'editsite:' . $page->getSite()->uid,
        ]);
        $html = (string) $this->runPage('results', ['testId' => $test->id])->content;
        $this->assertStringContainsString('abtc-page-problem', $html);
        $this->assertStringNotContainsString('delete-variant-draft', $html);
        $this->assertStringNotContainsString('You can pause or end', $html);
        $this->assertStringNotContainsString('You can show the winning variant', $html);

        $this->grantSection($manager, $page);
        $this->post('serve-winner', ['testId' => $test->id, 'serve' => '1'], false);
        $this->assertTrue($this->reload($test)->isServingWinner(), 'With rights to the draft');
    }

    /**
     * R18-X1: the check above runs when the test is started or its winner shown by hand. Someone without rights to the
     * draft could have the plugin do either for them: with a start time, or "show the winner to everyone".
     *
     * @dataProvider showsLaterProvider
     */
    public function testHavingSomeoneElsesDraftShownLaterNeedsRightsToIt(array $setting, bool $allowed): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        Craft::$app->getUser()->setIdentity($this->admin());
        $draft = Craft::$app->getDrafts()->createDraft($page, (int) $this->admin()->id, 'R18 someone else\'s draft');
        $test = $this->createTest([
            'controlEntryId' => $page->id, 'variantEntryId' => $other->id, 'status' => Test::STATUS_DRAFT, 'startedAt' => null,
        ]);
        Db::update('{{%abtestcraft_tests}}', ['variantType' => Test::VARIANT_TYPE_DRAFT], ['id' => $test->id]);
        Db::update('{{%abtestcraft_variants}}', ['entryId' => null, 'draftId' => (int) $draft->draftId], ['testId' => $test->id]);

        $manager = $this->createUser(['abtestcraft:managetests']);
        $this->grantSection($manager, $page);
        $uid = $page->getSection()->uid;
        $all = Craft::$app->getUserPermissions()->getPermissionsByUserId($manager->id);
        $this->grantSection($manager, null, array_diff($all, ["viewpeerentrydrafts:$uid", "savepeerentrydrafts:$uid"]));

        $save = fn(): array => $this->post('save', $setting + [
            'testId' => $test->id, 'name' => $test->name, 'handle' => $test->handle, 'hypothesis' => 'Saved by the manager',
            'controlEntryId' => $page->id, 'variantType' => Test::VARIANT_TYPE_DRAFT, 'variantDraftId' => (int) $draft->draftId,
            'goalType' => Goal::TYPE_FORM, 'goals' => [Goal::TYPE_FORM => ['isEnabled' => '1', 'goalType' => Goal::TYPE_FORM, 'mode' => 'smart']],
        ], false);
        $save();
        $this->assertSame($allowed, $this->reload($test)->hypothesis === 'Saved by the manager');
        if (!$allowed) {
            $refused = Craft::$app->getUrlManager()->getRouteParams()['test'] ?? null;
            $this->assertStringContainsString('someone else’s draft you can’t edit', json_encode($refused?->getErrors(), JSON_UNESCAPED_UNICODE));

            // With the rights it's saved, and from then on their other changes are too
            $this->grantSection($manager, $page);
            $save();
            $this->assertSame('Saved by the manager', $this->reload($test)->hypothesis);
        }
    }

    public static function showsLaterProvider(): array
    {
        return [
            'a start time' => [['scheduledStartAt' => ['date' => '2099-01-05', 'time' => '09:00']], false],
            'show the winner' => [['whenWinnerFound' => Test::WINNER_SERVE], false],
            'neither' => [['whenWinnerFound' => Test::WINNER_NOTIFY], true],
            'an end time' => [['scheduledEndAt' => ['date' => '2099-02-05', 'time' => '09:00']], true],
        ];
    }

    /**
     * R18-A1: a button on a page opened before the test was trashed, or deleted for good, gave an error page
     */
    public function testAButtonForATestThatsGoneGivesAMessage(): void
    {
        $test = $this->createTest();
        Craft::$app->getUser()->setIdentity($this->admin());
        $tests = ABTestCraft::getInstance()->tests;
        $this->assertTrue($tests->deleteTest($test));
        $session = Craft::$app->getSession();

        $this->post('pause', ['testId' => $test->id], false);
        $this->assertSame(302, Craft::$app->getResponse()->getStatusCode());
        $this->assertStringContainsString('This test is in the trash. Restore it first.', (string) $session->getFlash('cp-error', '', true) . $session->getError());
        $this->assertStringContainsString('status=trashed', (string) Craft::$app->getResponse()->getHeaders()->get('Location'));

        $this->assertTrue($tests->hardDeleteTest($this->reload($test)));
        $this->post('restore', ['testId' => $test->id], false);
        $this->assertSame(302, Craft::$app->getResponse()->getStatusCode());

        // A script's request still gets the error
        $this->expectException(\yii\web\NotFoundHttpException::class);
        $this->post('restore', ['testId' => $test->id]);
    }

    /**
     * An end time that passed in the trash is cleared, and the message says so
     */
    public function testRestoringATestSaysThatItsEndTimeWasCleared(): void
    {
        $test = $this->createTest();
        Craft::$app->getUser()->setIdentity($this->admin());
        $this->assertTrue(ABTestCraft::getInstance()->tests->deleteTest($test));
        TestRecord::updateAll(['scheduledEndAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $test->id]);

        $this->assertSame(
            'Test restored and paused. Start it again when you’re ready. '
                . 'Its end time passed while it was in the trash, so it has none now.',
            $this->post('restore', ['testId' => $test->id])['message'],
        );
    }

    /**
     * R18-X3: the history named the entries a test was changed from and to for anyone who can see results
     */
    public function testTheHistoryNamesOnlyEntriesTheViewerCanView(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $activity = ABTestCraft::getInstance()->activity;
        $before = $activity->describeSettings($test);
        $test->getFirstVariant()->entryId = (int) $page->id;
        $item = $activity->recordSettingsChanges($test, $before);
        $this->assertNotNull($item);

        $viewer = $this->createUser(['abtestcraft:viewresults']);
        $hidden = 'An entry you can’t view';
        $this->assertSame([['label' => 'Variant', 'from' => $hidden, 'to' => $hidden]], $item->getChangesFor($viewer));
        $this->grantSection($viewer, $page, ['abtestcraft:viewresults']);
        $named = [['label' => 'Variant', 'from' => (string) $other->title, 'to' => (string) $page->title]];
        $this->assertSame($named, $item->getChangesFor(Craft::$app->getUser()->getIdentity()));
        $this->assertSame($named, $item->getChangesFor($this->admin()));
    }

    /**
     * R18-X4: an email linked to a page its reader can open the plugin for, but not that page
     */
    public function testEmailsLinkOnlyToPagesTheReaderCanOpen(): void
    {
        $notifications = ABTestCraft::getInstance()->notifications;
        $mark = (new \ReflectionClassConstant($notifications, 'CP_LINK'))->getValue();
        $bodyFor = new \ReflectionMethod($notifications, 'bodyFor');
        $body = implode("\n", array_map(fn(string $path) => "{$mark}https://example.com/admin/{$path}{$mark}", [
            'results' => 'abtestcraft/tests/7/results', 'form' => 'abtestcraft/tests/7', 'emails' => 'abtestcraft/emails',
        ]));
        $links = fn(User $user): array => array_map(
            fn(string $line) => str_starts_with($line, 'https://'),
            explode("\n", $bodyFor->invoke($notifications, $body, (string) $user->email))
        );
        $this->assertSame([true, false, false], $links($this->createUser(['abtestcraft:viewresults'])));
        $this->assertSame([true, true, false], $links($this->createUser(['abtestcraft:managetests'])));
        $this->assertSame([false, false, false], $links($this->createUser([])));
        $this->assertSame([true, true, true], $links($this->admin()));
    }

    /**
     * R18-JD-7: the time field can't say which of the two 1:30s of the night the clocks go back is meant, so saving
     * the form unchanged moved a time in the second one an hour earlier
     */
    public function testSavingAnUnchangedTimeKeepsIt(): void
    {
        $posted = new \ReflectionMethod(TestsController::class, 'postedDate');
        $stored = new DateTime('2026-11-01 06:30', new \DateTimeZone('UTC')); // the second 1:30 in New York
        $field = fn(string $time) => ['date' => '2026-11-01', 'time' => $time, 'timezone' => 'America/New_York'];

        $this->assertSame($stored->getTimestamp(), $posted->invoke(null, $field('01:30'), $stored)?->getTimestamp());
        $this->assertSame($stored->getTimestamp() + 3600, $posted->invoke(null, $field('02:30'), $stored)?->getTimestamp());
        $this->assertNull($posted->invoke(null, ['date' => '', 'time' => ''], $stored), 'Cleared');
    }

    /**
     * R17-P1: the Share panel listed every link's address to anyone who can share, so someone refused a preview link
     * (the test's entries are ones they can't view) could copy one made by someone who can
     */
    public function testAPreviewLinksAddressIsOnlyForPeopleWhoCouldMakeIt(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $service = ABTestCraft::getInstance()->shareLinks;
        $preview = $service->getUrl($service->create($test, 'preview', 7), $test);
        $report = $service->getUrl($service->create($test, 'report', 7), $test);

        $sharer = $this->createUser(['abtestcraft:viewresults', 'abtestcraft:sharetests']);
        Craft::$app->getUser()->setIdentity($sharer);
        $html = (string) $this->runPage('results', ['testId' => $test->id])->content;
        $this->assertStringNotContainsString(htmlspecialchars($preview), $html, 'The preview link\'s address');
        $this->assertStringContainsString('Only people who can view the page and its variants see this link', $html);
        $this->assertStringContainsString(htmlspecialchars($report), $html, 'Results links stay');

        $this->grantSection($sharer, $page, ['abtestcraft:viewresults', 'abtestcraft:sharetests']);
        $html = (string) $this->runPage('results', ['testId' => $test->id])->content;
        $this->assertStringContainsString(htmlspecialchars($preview), $html);
    }

    /**
     * R17-P3: the results page and History named and linked the test's entries for anyone with results access,
     * where the test form shows only entries the person can view
     */
    public function testTheResultsPageNamesOnlyEntriesTheViewerCanView(): void
    {
        [$page, $other] = $this->twoPagesInOneSection();
        $test = $this->createTest(['controlEntryId' => $page->id, 'variantEntryId' => $other->id]);
        $viewer = $this->createUser(['abtestcraft:viewresults']);
        Craft::$app->getUser()->setIdentity($viewer);

        $html = (string) $this->runPage('results', ['testId' => $test->id])->content;
        $this->assertStringNotContainsString(htmlspecialchars((string) $other->getCpEditUrl()), $html);
        $this->assertStringNotContainsString(htmlspecialchars((string) $page->getCpEditUrl()), $html);
        $this->assertStringContainsString('An entry you can’t view', $html);

        $this->grantSection($viewer, $page, ['abtestcraft:viewresults']);
        $html = (string) $this->runPage('results', ['testId' => $test->id])->content;
        $this->assertStringContainsString(htmlspecialchars((string) $other->getCpEditUrl()), $html);
    }

    /**
     * R17-P4: the entry editor's notice told people who can't pause the test to pause it first
     */
    public function testTheEditorNoticeAsksSomeoneWhoCanPauseIt(): void
    {
        $test = $this->createTest();
        $render = fn(bool $canManage) => Craft::$app->getView()->renderTemplate('abtestcraft/_editor/notice', [
            'kind' => 'original', 'test' => $test, 'canView' => $canManage, 'canManage' => $canManage,
        ], View::TEMPLATE_MODE_CP);

        $this->assertStringContainsString('pause the test first', $render(true));
        $this->assertStringContainsString('ask someone who manages A/B tests to pause it first', $render(false));
    }

    /**
     * R18-A3: on a paused test's page the notice said some visitors see the variant. R18-JF-1: with the winner shown
     * to a group only, it said everyone sees the variant.
     */
    public function testTheEditorNoticeSaysWhoSeesTheVariant(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_PAUSED, 'pausedAt' => '-1 day']);
        $render = fn(string $kind) => (string) preg_replace('/\s+/', ' ', Craft::$app->getView()->renderTemplate(
            'abtestcraft/_editor/notice',
            ['kind' => $kind, 'test' => $test, 'canView' => true, 'canManage' => true],
            View::TEMPLATE_MODE_CP
        ));
        $this->assertStringContainsString('While the test is paused, everyone sees this page. Once it\'s resumed, some visitors see another entry instead.', html_entity_decode($render('original'), ENT_QUOTES));
        $test->status = Test::STATUS_RUNNING;
        $this->assertStringContainsString('> Some visitors see another entry instead.', $render('original'));

        $test->status = Test::STATUS_COMPLETED;
        $test->winnerVariant = Test::VARIANT_VARIANT;
        $test->serveWinner = true;
        $this->assertStringContainsString('(ended, shown to everyone)', $render('variantEntry'));
        $this->assertStringContainsString('Everyone sees this entry', $render('variantEntry'));
        $test->targeting = ['device' => 'mobile', 'visitorType' => 'all', 'campaigns' => [], 'sources' => []];
        $test->serveWinnerToGroup = true;
        $who = lcfirst((string) $test->getTargetingDescription());
        $this->assertStringContainsString("(ended, shown to {$who})", $render('variantEntry'));
        $this->assertStringNotContainsString('veryone sees', $render('variantEntry') . $render('variantDraft'));
    }

    /**
     * R18-JF-5: with more tests running than the dashboard widget shows, one the safety guardrail paused was never in it
     */
    public function testTheWidgetShowsAGuardrailPauseBeforeRunningTests(): void
    {
        $rank = new \ReflectionMethod(\livehand\abtestcraft\widgets\TestsWidget::class, 'rank');
        $row = fn(string $status, bool $guardrail = false, bool $won = false): int => $rank->invoke(null, [
            'test' => new Test(['status' => $status, 'guardrailTriggeredAt' => $guardrail ? new DateTime() : null]),
            'stats' => ['isSignificant' => $won],
        ]);
        $order = [
            $row(Test::STATUS_RUNNING, false, true), $row(Test::STATUS_PAUSED, true), $row(Test::STATUS_RUNNING), $row(Test::STATUS_PAUSED),
        ];
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertCount(4, array_unique($order));
    }

    private function setPermissions(User $user, array $permissions): void
    {
        $service = Craft::$app->getUserPermissions();
        $service->saveUserPermissions($user->id, $permissions);
        // Craft remembers permissions per user (reset() isn't in Craft 5.0)
        (function () {
            foreach (['_permissionsByUserId', '_permissionMapsByUserId'] as $property) {
                if (property_exists($this, $property)) {
                    $this->$property = [];
                }
            }
        })->call($service);
    }

    private function post(string $action, array $params, bool $json = true): array
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->setBodyParams($params);
        if ($json) {
            $request->getHeaders()->set('Accept', 'application/json');
        } else {
            $request->getHeaders()->remove('Accept');
        }
        // (Yii keeps the Accept header it read first)
        $request->setAcceptableContentTypes(null);
        Craft::$app->getUrlManager()->setRouteParams([], false);
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        // One response object serves every action here: a refusal's 400 would otherwise stay
        Craft::$app->getResponse()->setStatusCode(200);

        $controller = new TestsController('tests', ABTestCraft::getInstance());
        $controller->enableCsrfValidation = false;
        Craft::$app->controller = $controller;
        $response = $controller->runAction($action);
        if (!$json) {
            return ['success' => $response !== null, 'message' => ''];
        }

        $this->assertInstanceOf(Response::class, $response);
        $data = (array) $response->data;

        return [
            'success' => $response->getStatusCode() < 400,
            'message' => (string) ($data['message'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function runPage(string $action, array $query = []): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $request = Craft::$app->getRequest();
        $request->setQueryParams($query);
        $request->getHeaders()->remove('Accept');
        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);

        $controller = new TestsController('tests', ABTestCraft::getInstance());
        Craft::$app->controller = $controller;
        $response = $controller->runAction($action, $query);
        $this->assertInstanceOf(Response::class, $response);
        (fn() => $this->prepare())->call($response);

        return $response;
    }

    /**
     * The page's section permissions, as the entry editor needs them (null takes them away again)
     *
     * @param string[] $plugin The plugin's permissions to keep
     */
    private function grantSection(User $user, ?Entry $page, array $plugin = ['abtestcraft:managetests']): void
    {
        $permissions = [...$plugin, 'accesscp', 'accessplugin-abtestcraft'];
        if ($page) {
            $uid = $page->getSection()->uid;
            $permissions = array_merge($permissions, [
                "viewentries:$uid", "createentries:$uid", "saveentries:$uid",
                "viewpeerentrydrafts:$uid", "savepeerentrydrafts:$uid",
                "viewpeerentries:$uid", "savepeerentries:$uid",
                'editsite:' . $page->getSite()->uid,
            ]);
        }
        $service = Craft::$app->getUserPermissions();
        $service->saveUserPermissions($user->id, $permissions);
        // Craft remembers permissions per user (reset() isn't in Craft 5.0)
        (function () {
            foreach (['_permissionsByUserId', '_permissionMapsByUserId'] as $property) {
                if (property_exists($this, $property)) {
                    $this->$property = [];
                }
            }
        })->call($service);
        Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());
    }

    /**
     * Two pages with URLs in the same (non-single) section, on the primary site
     *
     * @return array{Entry, Entry}
     */
    private function twoPagesInOneSection(): array
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $bySection = [];
        // (Not the home page, if it's in a section with others: every address of the site starts with its own)
        $uri = ['and', ':notempty:', 'not ' . Entry::HOMEPAGE_URI];
        foreach (Entry::find()->siteId($siteId)->status(null)->uri($uri)->limit(200)->all() as $entry) {
            $section = $entry->getSection();
            if ($section && $section->type !== 'single') {
                $bySection[$section->id][] = $entry;
                if (count($bySection[$section->id]) === 2) {
                    return $bySection[$section->id];
                }
            }
        }
        $this->markTestSkipped('Needs two pages in one section');
    }

    private function admin(): User
    {
        $admin = User::find()->admin()->status(null)->one();
        if (!$admin) {
            $this->markTestSkipped('Needs an admin user');
        }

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
            'username' => 'perm-' . strtolower(StringHelper::randomString(8)),
            'email' => 'perm-' . strtolower(StringHelper::randomString(8)) . '@example.com',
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

    private function reload(Test|int $test): Test
    {
        $fresh = ABTestCraft::getInstance()->tests->getTestById($test instanceof Test ? (int) $test->id : $test);
        $this->assertNotNull($fresh);

        return $fresh;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createTest(array $attributes = []): Test
    {
        if (!isset($attributes['controlEntryId'])) {
            [$page, $other] = $this->twoPagesInOneSection();
            $attributes += ['controlEntryId' => $page->id, 'variantEntryId' => $other->id];
        }

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = 'Permissions test ' . StringHelper::randomString(6);
        $record->handle = 'perm' . StringHelper::randomString(8);
        $record->status = $attributes['status'] ?? Test::STATUS_RUNNING;
        $record->controlEntryId = (int) $attributes['controlEntryId'];
        $record->variantType = Test::VARIANT_TYPE_ENTRY;
        $record->goalType = Goal::TYPE_FORM;
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        foreach (['startedAt' => '-10 days', 'pausedAt' => null] as $field => $default) {
            $value = array_key_exists($field, $attributes) ? $attributes[$field] : $default;
            $record->$field = $value !== null ? Db::prepareDateForDb(new DateTime($value)) : null;
        }
        $record->save(false);
        $this->testIds[] = (int) $record->id;
        TestVariants::add($record->id, (int) $attributes['variantEntryId']);

        $goal = new GoalRecord();
        $goal->testId = $record->id;
        $goal->goalType = Goal::TYPE_FORM;
        $goal->isEnabled = true;
        $goal->config = ['mode' => 'smart'];
        $goal->sortOrder = 0;
        $goal->save(false);

        return $this->reload((int) $record->id);
    }
}
