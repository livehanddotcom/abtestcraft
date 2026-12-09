<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\View;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\TestsController;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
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
        foreach ($this->testIds as $id) {
            GoalRecord::deleteAll(['testId' => $id]);
            TestRecord::deleteAll(['id' => $id]);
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

    public function testStartingAPausedTestSaysItResumed(): void
    {
        $test = $this->createTest(['status' => Test::STATUS_PAUSED, 'pausedAt' => '-1 day']);
        Craft::$app->getUser()->setIdentity($this->admin());

        $result = $this->post('start', ['testId' => $test->id]);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('Test resumed.', $result['message']);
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

    // ========================================
    // Helpers
    // ========================================

    /**
     * Posts to a TestsController action
     *
     * @param array<string, mixed> $params
     * @return array{success: bool, message: string}
     */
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
     */
    private function grantSection(User $user, ?Entry $page): void
    {
        $permissions = ['abtestcraft:managetests'];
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
        foreach (Entry::find()->siteId($siteId)->status(null)->uri(':notempty:')->limit(200)->all() as $entry) {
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
     */
    private function createUser(array $permissions): User
    {
        $user = new User([
            'username' => 'perm-' . strtolower(StringHelper::randomString(8)),
            'email' => 'perm-' . strtolower(StringHelper::randomString(8)) . '@example.com',
            'active' => true,
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($user, false));
        $this->userIds[] = (int) $user->id;
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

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
