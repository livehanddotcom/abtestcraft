<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\elements\Entry;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;
use livehand\abtestcraft\cloudflare\PageList;
use livehand\abtestcraft\models\Activity;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\helpers\VisitorGroups;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\ABTestCraft;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Tests controller - CRUD operations for split tests
 */
class TestsController extends Controller
{
    use RequiresPluginAccess;

    /** Why the posted test can't be acted on (deleted or trashed in another tab), see getPostedTest() */
    private ?string $postedTestProblem = null;

    /**
     * A button on a page opened before the test was trashed or deleted for good gets a message on the Tests page, not
     * an error page (R18-A1). Requests from scripts keep the error.
     */
    public function runAction($id, $params = []): mixed
    {
        try {
            return parent::runAction($id, $params);
        } catch (\Throwable $e) {
            if ($this->postedTestProblem === null || $this->request->getAcceptsJson()) {
                throw $e;
            }
            Craft::$app->getSession()->setError($this->postedTestProblem);

            return $this->redirect(UrlHelper::cpUrl(
                'abtestcraft/tests',
                $e instanceof BadRequestHttpException ? ['status' => 'trashed'] : []
            ));
        }
    }

    /**
     * List all tests
     */
    public function actionIndex(): Response
    {
        $this->requireViewResults();

        $request = Craft::$app->getRequest();
        $site = $this->getSelectedSite();
        $siteId = $site->id;

        // Get status filter from query param, default to 'active'
        $statusFilter = $request->getQueryParam('status', 'active');
        if (!in_array($statusFilter, ['active', 'completed', 'all', 'trashed'], true)) {
            $statusFilter = 'active';
        }

        $tests = ABTestCraft::getInstance()->tests->getTestsByStatus($statusFilter, $siteId);

        // Cache test counts for 60 seconds (cleared by actions that move tests between tabs)
        $counts = Craft::$app->getCache()->getOrSet(self::countsCacheKey($siteId), function () use ($siteId) {
            return ABTestCraft::getInstance()->tests->getTestCounts($siteId);
        }, 60);

        // Batch load stats for all tests in a single query (the Trash tab shows none)
        $batchStats = $statusFilter === 'trashed'
            ? []
            : ABTestCraft::getInstance()->stats->getBatchTestStats($tests);

        // Tests still collecting data whose Purchases or Added to cart goal stopped counting when Commerce went
        $missingCommerce = $statusFilter === 'trashed'
            ? []
            : ABTestCraft::getInstance()->commerce->testsMissingCommerce(array_map(
                fn(Test $test) => (int) $test->id,
                array_filter($tests, fn(Test $test) => !$test->isCompleted())
            ));

        // Tests nobody is assigned to, or whose winner isn't shown, because a page is deleted or in the trash
        $missingPages = $statusFilter === 'trashed' ? [] : ABTestCraft::getInstance()->tests->getMissingPages($tests);

        // Tests whose form goal waits for a thank-you page nobody reaches
        $missedThankYou = ABTestCraft::getInstance()->pageVisits->getMissedThankYouPages($tests);

        // A winner is only shown while its page is live
        $shown = array_filter($tests, fn(Test $test) => !$test->isTrashed() && $test->isServingWinner());
        $livePages = $shown === [] ? [] : array_map('intval', Entry::find()
            ->id(array_map(fn(Test $test) => (int) $test->controlEntryId, $shown))
            ->siteId($siteId)
            ->status(Entry::STATUS_LIVE)
            ->ids());

        $testsWithStats = [];
        foreach ($tests as $test) {
            $stats = $batchStats[$test->id] ?? [];
            $commerceMissing = in_array((int) $test->id, $missingCommerce, true);
            $testsWithStats[] = [
                'test' => $test,
                'stats' => $stats,
                // Time to a callable result, for running tests. None for a test judged on purchases
                // that can't be counted: it would never arrive.
                'timeEstimate' => $test->isRunning()
                    && !($commerceMissing && $test->primaryGoalType === Goal::TYPE_PURCHASE)
                    ? ($stats['timeEstimate'] ?? null)
                    : null,
                'commerceMissing' => $commerceMissing,
                'missingPages' => $missingPages[$test->id] ?? [],
                'missedThankYou' => $missedThankYou[$test->id] ?? null,
                'isPageLive' => in_array((int) $test->controlEntryId, $livePages, true),
            ];
        }

        return $this->renderTemplate('abtestcraft/tests/_index', [
            'site' => $site,
            'tests' => $testsWithStats,
            'statusFilter' => $statusFilter,
            'counts' => $counts,
            'licenseInfo' => ABTestCraft::getInstance()->license->getStatusInfo(),
            'canManageTests' => Craft::$app->getUser()->checkPermission('abtestcraft:manageTests'),
            // A newer version is out: update, or renew first (admins only)
            'updateNotice' => ABTestCraft::getInstance()->license->getUpdateNoticeForCurrentUser(),
        ]);
    }

    /**
     * Create new test form
     *
     * After a failed save, actionSave() passes the unsaved test (with its
     * errors) back as route params, so the form re-renders what was typed.
     */
    public function actionNew(): Response
    {
        $this->requirePermission('abtestcraft:manageTests');

        [$test, $controlEntry, $variantEntry] = $this->getFailedSaveParams();

        if ($test === null) {
            $test = new Test();
            $test->siteId = $this->getSelectedSite()->id;
            // New tests change the page itself unless "Use a different entry" is chosen
            $test->variantType = Test::VARIANT_TYPE_DRAFT;

            // From "Create A/B test" in the entry editor
            $request = Craft::$app->getRequest();
            $controlId = (int) $request->getQueryParam('controlEntryId');
            if ($controlId) {
                $controlEntry = Entry::find()->id($controlId)->siteId($test->siteId)->status(null)->one();
                // Only a page they can see: the form would otherwise show any entry's title by its ID
                $user = static::currentUser();
                if ($controlEntry && (!$user || !Craft::$app->getElements()->canView($controlEntry, $user))) {
                    $controlEntry = null;
                }
                $test->controlEntryId = $controlEntry ? (int) $controlEntry->id : null;
            }
            if ($request->getQueryParam('variantType') === Test::VARIANT_TYPE_ENTRY) {
                $test->variantType = Test::VARIANT_TYPE_ENTRY;
            }
        }

        return $this->renderTemplate(
            'abtestcraft/tests/_form',
            $this->formVariables($test, true, $controlEntry, $variantEntry)
        );
    }

    /**
     * Edit test form
     *
     * After a failed save, actionSave() passes the unsaved test (with its
     * errors) back as route params, so the form re-renders what was typed.
     */
    public function actionEdit(int $testId): Response
    {
        $this->requirePermission('abtestcraft:manageTests');

        [$test, $controlEntry, $variantEntry] = $this->getFailedSaveParams();

        if ($test !== null) {
            return $this->renderTemplate(
                'abtestcraft/tests/_form',
                $this->formVariables($test, false, $controlEntry, $variantEntry)
            );
        }

        $test = ABTestCraft::getInstance()->tests->getTestById($testId);

        if (!$test) {
            throw new NotFoundHttpException('Test not found');
        }

        if ($test->isTrashed()) {
            return $this->redirectToTrash();
        }

        // Get the entry objects for the element select fields
        $controlEntry = $test->controlEntryId
            ? Entry::find()->id($test->controlEntryId)->siteId($test->siteId)->status(null)->one()
            : null;
        $variantEntry = $test->isDraftVariant() ? null : $test->getVariantEntry();

        return $this->renderTemplate(
            'abtestcraft/tests/_form',
            $this->formVariables($test, false, $controlEntry, $variantEntry)
        );
    }

    /**
     * View test results
     */
    public function actionResults(int $testId): Response
    {
        $this->requireViewResults();

        $test = ABTestCraft::getInstance()->tests->getTestById($testId);

        if (!$test) {
            throw new NotFoundHttpException('Test not found');
        }

        if ($test->isTrashed()) {
            return $this->redirectToTrash();
        }

        $stats = ABTestCraft::getInstance()->stats->getTestStats($test);
        $stats['earlierPages'] = ABTestCraft::getInstance()->stats->hasEarlierPages($test, $stats);
        // None for a test judged on purchases that can't be counted, as on the Tests page (R18-A4)
        $timeEstimate = ABTestCraft::getInstance()->commerce->cantReachResult($test) ? null : $stats['timeEstimate'];

        // Links shared with people without control panel access, with their URLs
        $shareLinks = [];
        if (ABTestCraft::canShareTests(static::currentUser())) {
            $service = ABTestCraft::getInstance()->shareLinks;
            // A preview link shows the variants' content, drafts included: its address only for someone who could
            // create it (R17-P1). Anyone who can share can still revoke it.
            $canPreview = $this->canViewTestEntries($test);
            foreach ($service->getLinksForTest((int) $test->id) as $link) {
                $shareLinks[] = [
                    'link' => $link,
                    'url' => $link->isPreview() && !$canPreview ? null : $service->getUrl($link, $test),
                    'hidden' => $link->isPreview() && !$canPreview,
                ];
            }
        }

        return $this->renderTemplate('abtestcraft/tests/_results', [
            'test' => $test,
            'pageProblem' => ABTestCraft::canManageTests(static::currentUser()) ? $this->pageProblem($test) : null,
            'isNewToCloudflare' => PageList::lacks($test),
            'stats' => $stats,
            'timeEstimate' => $timeEstimate,
            'shareLinks' => $shareLinks,
            'unchangedVariants' => ABTestCraft::getInstance()->variantDrafts->getUnchangedVariants($test),
            'expiryOptions' => ShareLink::EXPIRY_OPTIONS,
            'history' => ABTestCraft::getInstance()->activity->getForTest((int) $test->id),
        ]);
    }

    /**
     * Save test
     */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $request = Craft::$app->getRequest();
        $testId = $this->getTestIdParam(false);

        // The settings as they were, to record what this save changes
        $settingsBefore = null;
        if ($testId) {
            $test = $this->getPostedTest();
            $settingsBefore = ABTestCraft::getInstance()->activity->describeSettings($test);
        } else {
            $test = new Test();
            // Only new tests take a site: the one the form was opened for (or
            // the site selected in the control panel). Re-saving an existing
            // test with the site switcher on another site mustn't move it.
            $postedSiteId = (int) $request->getBodyParam('siteId');
            // A site this user can't edit is refused, not swapped for another (the test would end up on
            // a different site from the one asked for)
            if ($postedSiteId && !in_array($postedSiteId, Craft::$app->getSites()->getEditableSiteIds(), true)) {
                throw new ForbiddenHttpException('You can’t edit that site.');
            }
            $test->siteId = $postedSiteId ?: $this->getSelectedSite()->id;
        }

        // A field left out of the request (or sent as an array) is treated as empty, so it gets a
        // validation message rather than a type error
        $name = $request->getBodyParam('name');
        $handle = $request->getBodyParam('handle');
        $test->name = is_string($name) ? $name : '';
        $test->handle = is_string($handle) ? $handle : '';

        // Auto-generate handle from name if empty or still matches a previous auto-generation
        $test->generateHandle();

        $test->hypothesis = self::text($request->getBodyParam('hypothesis'));
        $test->variantDescription = self::text($request->getBodyParam('variantDescription'));

        // Element select returns an array of IDs, get the first one and cast to int
        $controlEntryIds = $request->getBodyParam('controlEntryId');
        $variantEntryIds = $request->getBodyParam('variantEntryId');
        $controlId = is_array($controlEntryIds) ? ($controlEntryIds[0] ?? null) : $controlEntryIds;
        $variantId = is_array($variantEntryIds) ? ($variantEntryIds[0] ?? null) : $variantEntryIds;
        $previousControlId = $test->controlEntryId;
        $first = $test->getFirstVariant();
        $previousDraftId = $first->draftId;
        $test->controlEntryId = $controlId ? (int) $controlId : null;

        // Where the variant comes from: a draft of the original page, or another entry
        // Fixed once the test has started: switching would leave it with no variant, its draft released (R13-E3)
        $variantType = $request->getBodyParam('variantType');
        $started = $test->id && ($test->startedAt !== null || $test->status !== Test::STATUS_DRAFT);
        if (!$started && in_array($variantType, [Test::VARIANT_TYPE_DRAFT, Test::VARIANT_TYPE_ENTRY], true)) {
            $test->variantType = $variantType;
        }
        // The first variant (the form's other variants follow in applyVariantsFromRequest())
        if ($test->isDraftVariant()) {
            $first->entryId = null;
            // An existing draft of the page, or empty to create one on save (not for an ended test)
            $draftId = (int) $request->getBodyParam('variantDraftId');
            // A draft deleted since the form was opened ("Delete the variant draft"): as if none was chosen
            if ($draftId && !Entry::find()->draftId($draftId)->site('*')->status(null)->exists()) {
                $draftId = 0;
            }
            // The test's own draft, which this user can't view (someone else's, without "View other
            // users' drafts"): they couldn't have chosen to replace it, so it stays (R13-E1)
            if (!$draftId && $previousDraftId && $previousControlId === $test->controlEntryId) {
                $current = Entry::find()->draftId($previousDraftId)->siteId($test->siteId)->status(null)->one();
                $user = static::currentUser();
                $hidden = $current !== null && !$user?->admin
                    && ($user === null || !Craft::$app->getElements()->canView($current, $user));
                // An ended test gets no new draft, and without one visitors stop seeing its winner (R22-F-7)
                if ($hidden || ($test->isCompleted() && $current !== null)) {
                    $draftId = (int) $previousDraftId;
                }
            }
            $first->draftId = $draftId ?: null;
            $test->createVariantDraft = !$draftId && !$test->isCompleted();
            // A different original page needs its own draft (the old one is left as a regular draft)
            if ($previousControlId && $previousControlId !== $test->controlEntryId && $first->draftId) {
                $draft = $test->getVariantEntry();
                if (!$draft || (int) $draft->getCanonicalId() !== $test->controlEntryId) {
                    $first->draftId = null;
                    $test->createVariantDraft = !$test->isCompleted();
                }
            }
        } else {
            // A started test's variant entry stays unless another is posted (as for its other variants)
            if ($variantEntryIds !== null || !$started) {
                $first->entryId = $variantId ? (int) $variantId : null;
            }
            $first->draftId = null;
        }

        // Several variants (1.8.0): how many, each one's entry or draft, and the split
        $this->applyVariantsFromRequest($test);

        // Keep legacy fields for backward compatibility
        // (the form always sends them; a request without them keeps the test's own)
        $test->goalType = self::text($request->getBodyParam('goalType')) ?? $test->goalType;
        $test->goalValue = self::text($request->getBodyParam('goalValue')) ?? $test->goalValue;

        // The goal results are judged on (empty = any goal). It has to be one
        // of the goals enabled in this same form.
        $goalsData = (array) $request->getBodyParam('goals', []);
        $primaryGoalType = self::text($request->getBodyParam('primaryGoalType')) ?? '';
        $test->primaryGoalType = $primaryGoalType !== '' ? $primaryGoalType : null;
        $primaryGoalDisabled = $test->primaryGoalType !== null
            && empty($goalsData[$test->primaryGoalType]['isEnabled']);

        // The same for the guardrail's own goal: switched off, it never has a conversion to act on (R21-JR-F4)
        $guardrailData = (array) $request->getBodyParam('guardrail', []);
        $guardrailGoalType = self::text($guardrailData['goalType'] ?? null) ?? '';
        $guardrailGoalDisabled = !empty($guardrailData['enabled']) && $guardrailGoalType !== ''
            && empty($goalsData[$guardrailGoalType]['isEnabled']);

        // Schedule (date/time fields post in the editor's timezone). A running
        // test has already started; a start time left on it would restart it
        // if it were paused later.
        $previousStartAt = $test->scheduledStartAt;
        $previousWinnerRule = $test->whenWinnerFound;
        $test->scheduledStartAt = $test->isRunning()
            ? null
            : self::postedDate($request->getBodyParam('scheduledStartAt'), $previousStartAt);
        $test->scheduledEndAt = self::postedDate($request->getBodyParam('scheduledEndAt'), $test->scheduledEndAt);

        $test->whenWinnerFound = self::text($request->getBodyParam('whenWinnerFound')) ?? Test::WINNER_NOTIFY;

        // Who's in the test (null: everyone)
        $test->targeting = VisitorGroups::normalizeTargeting($request->getBodyParam('targeting'));

        // Where goals count. Not sent when nothing is chosen (a test from
        // before 1.7.0 whose option hasn't been picked): keep what it has
        $goalScope = $request->getBodyParam('goalScope');
        if (is_string($goalScope) && $goalScope !== '') {
            $test->goalScope = $goalScope;
        }

        // Safety guardrail
        $guardrail = (array) $request->getBodyParam('guardrail', []);
        $guardrailGoal = self::text($guardrail['goalType'] ?? null) ?? '';
        $test->guardrail = [
            'enabled' => !empty($guardrail['enabled']),
            'drop' => (int) ($guardrail['drop'] ?? Test::GUARDRAIL_DEFAULTS['drop']),
            'goalType' => $guardrailGoal !== '' ? $guardrailGoal : null,
            'confidence' => (float) ($guardrail['confidence'] ?? Test::GUARDRAIL_DEFAULTS['confidence']),
            'minVisitors' => (int) ($guardrail['minVisitors'] ?? Test::GUARDRAIL_DEFAULTS['minVisitors']),
            'minConversions' => (int) ($guardrail['minConversions'] ?? Test::GUARDRAIL_DEFAULTS['minConversions']),
            'action' => self::text($guardrail['action'] ?? null) ?? Test::GUARDRAIL_DEFAULTS['action'],
        ];

        // Creating or choosing the variant draft follows Craft's draft permissions
        $draftProblem = ABTestCraft::getInstance()->variantDrafts->draftChoiceProblem(
            $test,
            $previousDraftId,
            static::currentUser()
        );

        // Goals missing what they count (a Page Visits goal without its URL) would never count anything
        $goalsToSave = $this->goalsFromRequest($goalsData);
        $goalProblems = [];
        foreach ($goalsToSave as $goalData) {
            $problem = Goal::configProblem($goalData['goalType'], $goalData['config']);
            if ($problem !== null) {
                $goalProblems[$goalData['goalType']] = $problem;
            }
        }
        // Only pages this user may edit can be tested, and only entries they can see used as variants. A new start
        // time, or "show the winner to everyone", shows the variant to visitors later with nobody to check then: it
        // needs the same rights as starting the test or showing its winner (R18-X1).
        $showsLater = ($test->scheduledStartAt !== null && $test->scheduledStartAt != $previousStartAt)
            || ($test->whenWinnerFound === Test::WINNER_SERVE && $previousWinnerRule !== Test::WINNER_SERVE);
        $entryProblems = $this->entryAccessProblems($test, $showsLater);
        // Saved by someone else since this form was opened: saving would undo their changes (the form sends
        // every setting as it was then). Refused until the page is reloaded.
        $openedAt = $request->getBodyParam('savedAt');
        $savedSince = $testId && is_numeric($openedAt) && $test->dateUpdated !== null
            && $test->dateUpdated->getTimestamp() > (int) $openedAt;
        // As when starting it: a test that's on without goals counted nothing from then on, and kept its old verdict
        $nothingCounted = $goalsToSave === []
            && in_array($test->status, [Test::STATUS_RUNNING, Test::STATUS_PAUSED], true);
        $refused = $primaryGoalDisabled || $draftProblem !== null || $goalProblems !== [] || $entryProblems !== []
            || $savedSince || $guardrailGoalDisabled || $nothingCounted;

        // Checked again as it's saved, under the test's lock: two people saving at once can't both win
        $openedAtTime = $testId && is_numeric($openedAt) ? (int) $openedAt : null;
        if ($refused || !ABTestCraft::getInstance()->tests->saveSettings($test, $openedAtTime)) {
            if ($refused) {
                $test->validate();
            }
            if ($primaryGoalDisabled) {
                $test->addError('primaryGoalType', 'The primary goal must be one of the enabled goals.');
            }
            if ($guardrailGoalDisabled) {
                $test->addError('guardrail', 'The guardrail\'s goal must be one of the enabled goals.');
            }
            if ($nothingCounted) {
                $test->addError('goals', 'At least one goal must stay enabled until the test ends.');
            }
            if ($draftProblem !== null) {
                $test->addError('variantDraftIds', $draftProblem);
            }
            foreach ($goalProblems as $goalType => $problem) {
                $test->addError('goals.' . $goalType, $problem);
            }
            foreach ($entryProblems as $field => $problem) {
                $test->addError($field, $problem);
            }
            if ($savedSince || $test->hasErrors('savedAt')) {
                if (!$test->hasErrors('savedAt')) {
                    $test->addError('savedAt', 'This test was saved after you opened it (by someone else, or by you in '
                        . 'another tab), so saving would undo those changes. Reload the page to see them, then make '
                        . 'your changes again.');
                }
                // The form keeps the time it was opened, so saving again is refused too
                $test->dateUpdated = (new \DateTime())->setTimestamp((int) $openedAt);
            }
            // The form shows the goals as they were posted, not as they're stored
            $test->setPostedGoals(array_map(fn(array $goalData) => new Goal([
                'testId' => $test->id,
                'goalType' => $goalData['goalType'],
                'isEnabled' => true,
                'config' => $goalData['config'],
            ]), $goalsToSave));
            // The messages themselves (each field shows its own under it), without field names
            $errorMessages = array_values(array_unique(array_merge(...array_values($test->getErrors()))));
            Craft::$app->getSession()->setError('Could not save test. ' . implode(' ', $errorMessages));

            // Get entry objects for re-displaying the form
            $controlEntry = $test->controlEntryId
                ? Entry::find()->id($test->controlEntryId)->siteId($test->siteId)->status(null)->one()
                : null;
            Craft::$app->getUrlManager()->setRouteParams([
                'test' => $test,
                'controlEntry' => $controlEntry,
                'variantEntry' => $test->isDraftVariant() ? null : $test->getVariantEntry(),
            ]);

            return null;
        }

        // Save goals (new multi-goal system)
        ABTestCraft::getInstance()->goals->saveGoalsForTest($test, $goalsToSave);

        if ($settingsBefore !== null) {
            ABTestCraft::getInstance()->activity->recordSettingsChanges($test, $settingsBefore);
        }

        $this->clearTestCounts($test);
        Craft::$app->getSession()->setNotice(
            $test->isDraftVariant() && !$testId
                ? 'Test saved. Make your changes in the variant ' . ($test->isMultiVariant() ? 'drafts' : 'draft')
                    . ($test->scheduledStartAt !== null
                        ? ' before the test starts by itself at its scheduled time.'
                        : ', then start the test.')
                : 'Test saved.'
        );

        return $this->redirectToPostedUrl($test);
    }

    /**
     * "The variant", or with several variants its name ("Variant B")
     */
    private static function variantName(Test $test, string $key): string
    {
        return $test->isMultiVariant() ? $test->getVersionLabel($key) : 'The variant';
    }

    /**
     * The variants from the form: the number of variants (fixed once the test
     * has started), each extra variant's entry (entry tests) or a new draft
     * (draft tests), and the traffic split (equal, or a share per version)
     */
    private function applyVariantsFromRequest(Test $test): void
    {
        $request = Craft::$app->getRequest();
        $existing = $test->getVariants();
        $started = $test->startedAt !== null || $test->status !== Test::STATUS_DRAFT;

        $count = (int) $request->getBodyParam('variantCount', count($existing));
        $count = $started ? count($existing) : max(1, min(Test::MAX_VARIANTS, $count));

        $first = $existing[0];
        $first->createDraft = $test->createVariantDraft;
        $variants = [$first];
        $entries = (array) $request->getBodyParam('variantEntries', []);
        for ($i = 1; $i < $count; $i++) {
            $key = Variant::KEYS[$i];
            $variant = $test->getVariant($key) ?? new Variant(['key' => $key]);
            if ($test->isDraftVariant()) {
                $variant->entryId = null;
                // A draft of another page (the original page was changed): this variant gets a new one
                if ($variant->draftId) {
                    $draft = $test->getVariantEntry($key);
                    if (!$draft || (int) $draft->getCanonicalId() !== (int) $test->controlEntryId) {
                        $variant->draftId = null;
                    }
                }
                $variant->createDraft = !$variant->draftId && !$test->isCompleted();
            } else {
                $variant->draftId = null;
                $chosen = $entries[$key] ?? null;
                $chosen = is_array($chosen) ? ($chosen[0] ?? null) : $chosen;
                if ($chosen !== null || !$started) {
                    $variant->entryId = $chosen ? (int) $chosen : null;
                }
            }
            $variants[] = $variant;
        }

        // The split: equal (the original gets any remainder), or a share per version. An ended test keeps the one it
        // ran with: its visitors are checked against it.
        $versions = $count + 1;
        if ($test->isCompleted()) {
            $test->setVariants($variants);
            return;
        }
        if ($request->getBodyParam('trafficMode', 'equal') === 'custom') {
            $shares = (array) $request->getBodyParam('trafficShares', []);
            foreach ($variants as $variant) {
                $variant->trafficShare = max(0, min(100, (int) ($shares[$variant->key] ?? $variant->trafficShare)));
            }
        } elseif ($request->getBodyParam('trafficMode') === 'equal' || $count > 1) {
            foreach ($variants as $variant) {
                $variant->trafficShare = intdiv(100, $versions);
            }
        } else {
            // A one-variant test from a form without the split choice
            $first->trafficShare = (int) $request->getBodyParam('trafficSplit', 50);
        }

        $test->setVariants($variants);
    }

    /**
     * Save learnings for a test (from results page)
     */
    public function actionSaveLearnings(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        $test->learnings = self::text(Craft::$app->getRequest()->getBodyParam('learnings'));

        if (!ABTestCraft::getInstance()->tests->saveSettings($test)) {
            $reason = $test->getFirstError('learnings') ?? '';
            Craft::$app->getSession()->setError(trim('Could not save learnings. ' . $reason));
            return null;
        }

        Craft::$app->getSession()->setNotice('Learnings saved.');

        return $this->redirectToPostedUrl($test);
    }

    /**
     * Create a link for people without control panel access: a preview of
     * the test's versions, or its read-only results
     */
    public function actionCreateShareLink(): ?Response
    {
        $this->requirePostRequest();
        $this->requireShareTests();

        $test = $this->getPostedTest();
        $request = Craft::$app->getRequest();

        $type = $request->getBodyParam('type');
        if (!in_array($type, [ShareLink::TYPE_PREVIEW, ShareLink::TYPE_REPORT], true)) {
            throw new BadRequestHttpException('Unknown link type');
        }
        // "never" or a number of days from the offered choices
        $expiry = $request->getBodyParam('expiry');
        $days = $expiry === 'never' ? null : (int) $expiry;
        if ($days !== null && !in_array($days, ShareLink::EXPIRY_OPTIONS, true)) {
            throw new BadRequestHttpException('Unsupported expiry');
        }
        if ($type === ShareLink::TYPE_PREVIEW && !$test->getControlEntry()?->getUrl()) {
            return $this->asFailure(
                Craft::t('abtestcraft', 'The original page has no URL, so it can\'t be previewed.')
            );
        }
        // A preview link shows the variants' content, drafts included: only to someone who can see it
        if ($type === ShareLink::TYPE_PREVIEW && !$this->canViewTestEntries($test)) {
            return $this->asFailure(Craft::t(
                'abtestcraft',
                'You can’t view this test’s page or one of its variants, so you can’t share a preview of them.'
            ));
        }

        $label = $request->getBodyParam('label');
        $link = ABTestCraft::getInstance()->shareLinks->create($test, $type, $days, is_string($label) ? $label : null);

        return $this->asSuccess(
            $type === ShareLink::TYPE_PREVIEW
                ? Craft::t('abtestcraft', 'Preview link created.')
                : Craft::t('abtestcraft', 'Results link created.'),
            ['url' => ABTestCraft::getInstance()->shareLinks->getUrl($link, $test)],
        );
    }

    /**
     * Revoke a share link: it stops working at once
     */
    public function actionRevokeShareLink(): Response
    {
        $this->requirePostRequest();
        $this->requireShareTests();

        $id = Craft::$app->getRequest()->getRequiredBodyParam('linkId');
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $link = is_numeric($id) ? $shareLinks->getLinkById((int) $id) : null;
        if (!$link) {
            throw new NotFoundHttpException('Link not found');
        }

        $shareLinks->revoke($link);

        return $this->asSuccess(Craft::t('abtestcraft', 'Link revoked.'));
    }

    /**
     * Add a note to a test's history: on its own (now or on an earlier date),
     * or on an item in it
     */
    public function actionAddNote(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        $request = Craft::$app->getRequest();
        $text = $request->getBodyParam('note');
        if (!is_string($text) || trim($text) === '') {
            return $this->asFailure(Craft::t('abtestcraft', 'Write a note first.'));
        }
        if (mb_strlen($text) > Test::MAX_TEXT_LENGTH) {
            return $this->asFailure(self::noteTooLong());
        }

        $activityId = $request->getBodyParam('activityId');
        if ($activityId !== null && $activityId !== '') {
            $activity = $this->getPostedActivity($test);
            ABTestCraft::getInstance()->activity->saveNote($activity, $text);
        } else {
            $date = self::postedDate($request->getBodyParam('date'));
            ABTestCraft::getInstance()->activity->addNote($test, $text, $date);
        }

        return $this->asSuccess(Craft::t('abtestcraft', 'Note saved.'));
    }

    /**
     * Change or remove a note in a test's history
     */
    public function actionSaveNote(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        $activity = $this->getPostedActivity($test);
        $text = Craft::$app->getRequest()->getBodyParam('note');
        if (is_string($text) && mb_strlen($text) > Test::MAX_TEXT_LENGTH) {
            return $this->asFailure(self::noteTooLong());
        }
        ABTestCraft::getInstance()->activity->saveNote($activity, is_string($text) ? $text : null);

        return $this->asSuccess(is_string($text) && trim($text) !== ''
            ? Craft::t('abtestcraft', 'Note saved.')
            : Craft::t('abtestcraft', 'Note removed.'));
    }

    private static function noteTooLong(): string
    {
        return Craft::t('abtestcraft', 'A note can be at most {max} characters.', [
            'max' => number_format(Test::MAX_TEXT_LENGTH),
        ]);
    }

    /**
     * The posted history item, which must belong to the posted test
     *
     * @throws NotFoundHttpException
     */
    private function getPostedActivity(Test $test): Activity
    {
        $id = Craft::$app->getRequest()->getBodyParam('activityId');
        $activity = is_string($id) && ctype_digit($id)
            ? ABTestCraft::getInstance()->activity->getById((int) $id)
            : null;
        if (!$activity || $activity->testId !== $test->id) {
            throw new NotFoundHttpException('History item not found');
        }

        return $activity;
    }

    /**
     * Read the posted test ID, accepting only a positive whole number.
     *
     * A plain (int) cast would turn junk into a real ID, e.g. an array
     * (`testId[]=7`) becomes 1 and would act on test #1.
     *
     * @throws BadRequestHttpException
     */
    private function getTestIdParam(bool $required = true): ?int
    {
        $value = $this->request->getBodyParam('testId');

        if (!$required && ($value === null || $value === '')) {
            return null;
        }

        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value) || (int) $value < 1) {
            throw new BadRequestHttpException('Invalid test ID.');
        }

        return (int) $value;
    }

    /**
     * Load the test named by the posted testId.
     *
     * Tests in the trash must be restored before they can be saved, started,
     * paused, completed or trashed again, so they're rejected unless
     * $allowTrashed is set.
     *
     * @throws BadRequestHttpException|NotFoundHttpException
     */
    private function getPostedTest(bool $allowTrashed = false): Test
    {
        $test = ABTestCraft::getInstance()->tests->getTestById($this->getTestIdParam());

        if (!$test) {
            $this->postedTestProblem = Craft::t(
                'abtestcraft',
                'This test doesn’t exist any more: it was permanently deleted, maybe in another tab.'
            );
            throw new NotFoundHttpException('Test not found');
        }

        if ($test->isTrashed() && !$allowTrashed) {
            $this->postedTestProblem = Craft::t('abtestcraft', 'This test is in the trash. Restore it first.');
            throw new BadRequestHttpException(
                Craft::t('abtestcraft', 'This test is in the trash. Restore it first.')
            );
        }

        return $test;
    }

    /**
     * Send the user to the Trash tab when they open a trashed test's pages.
     */
    private function redirectToTrash(): Response
    {
        Craft::$app->getSession()->setError(
            Craft::t('abtestcraft', 'This test is in the trash. Restore it to view or edit it.')
        );

        return $this->redirect(UrlHelper::cpUrl('abtestcraft/tests', ['status' => 'trashed']));
    }

    /**
     * The site selected in the control panel (the site switcher's `site`
     * param), or the primary site. Sites::getCurrentSite() is always the
     * primary site in the control panel, so tests on other sites couldn't be
     * listed or created.
     */
    private function getSelectedSite(): Site
    {
        return Cp::requestedSite() ?? Craft::$app->getSites()->getPrimarySite();
    }

    /**
     * Cache key for the tab counts on the Tests page.
     */
    private static function countsCacheKey(int|string|null $siteId): string
    {
        return "abtestcraft_counts_{$siteId}";
    }

    /**
     * Clear the cached tab counts after a test moves between tabs.
     */
    private function clearTestCounts(Test $test): void
    {
        Craft::$app->getCache()->delete(self::countsCacheKey($test->siteId));
    }

    /**
     * The unsaved test and entries actionSave() hands back after a failed save.
     *
     * Read from Craft's route params rather than action arguments: Yii also
     * binds query-string values to action arguments, so `?test=1` would pass
     * a string into a Test-typed parameter and throw a TypeError.
     *
     * @return array{0: ?Test, 1: ?Entry, 2: ?Entry}
     */
    private function getFailedSaveParams(): array
    {
        $params = Craft::$app->getUrlManager()->getRouteParams() ?? [];

        $test = $params['test'] ?? null;
        $controlEntry = $params['controlEntry'] ?? null;
        $variantEntry = $params['variantEntry'] ?? null;

        return [
            $test instanceof Test ? $test : null,
            $controlEntry instanceof Entry ? $controlEntry : null,
            $variantEntry instanceof Entry ? $variantEntry : null,
        ];
    }

    /**
     * The enabled goals from form data, each with its settings
     *
     * @return array<int, array{goalType: string, isEnabled: true, config: array}>
     */
    private function goalsFromRequest(array $goalsData): array
    {
        $goalsToSave = [];

        foreach ($goalsData as $goalType => $goalData) {
            // Check if this goal is enabled (lightswitch returns '1' when on)
            $isEnabled = !empty($goalData['isEnabled']);

            if (!$isEnabled) {
                continue;
            }

            $config = $goalData['config'] ?? [];

            // Process config based on goal type
            if ($goalType === 'form') {
                $config = $this->processFormGoalConfig($config);
            } elseif ($goalType === Goal::TYPE_PURCHASE) {
                // Only what Purchases uses: revenue per visitor unless the purchase rate is chosen
                $config = ['judgeOn' => ($config['judgeOn'] ?? null) === Goal::JUDGE_RATE
                    ? Goal::JUDGE_RATE
                    : Goal::JUDGE_REVENUE];
            } elseif ($goalType === Goal::TYPE_ADD_TO_CART) {
                $config = [];
            } elseif ($goalType === Goal::TYPE_DOWNLOAD && isset($config['extensions'])) {
                // "PDF, .docx" is saved as ["pdf", "docx"]
                $config['extensions'] = Goal::normalizeExtensions(
                    is_array($config['extensions']) ? $config['extensions'] : (string) $config['extensions']
                );
            }

            // "partner.example/landing" is saved as https://partner.example/landing (R23-JW-1)
            if ($goalType === Goal::TYPE_PAGE && is_string($config['pageUrl'] ?? null)) {
                $config['pageUrl'] = Goal::completeAddress($config['pageUrl']);
            }

            $goalsToSave[] = [
                'goalType' => (string) $goalType,
                'isEnabled' => true,
                'config' => is_array($config) ? $config : [],
            ];
        }

        return $goalsToSave;
    }

    /**
     * Process form goal configuration
     * Handles both smart mode (multi-select forms) and advanced mode (CSS selectors)
     */
    private function processFormGoalConfig(array $config): array
    {
        $mode = $config['mode'] ?? 'advanced';

        if ($mode === 'smart') {
            // Get array of selected forms (checkboxes)
            // Forms are submitted as 'plugin:handle' strings
            $forms = $config['forms'] ?? [];

            // Ensure forms is an array (could be empty)
            if (!is_array($forms)) {
                $forms = [];
            }

            // Filter out empty values
            $forms = array_filter($forms, fn($f) => !empty($f));
            $config['forms'] = array_values($forms);

            // Clear legacy single-form fields
            unset($config['formId']);
            unset($config['pluginHandle']);
            unset($config['formHandle']);

            // Clear advanced mode fields when in smart mode
            unset($config['formSelector']);
            unset($config['successMethod']);
            unset($config['successSelector']);
        } else {
            // Advanced mode - clear smart mode fields
            unset($config['formId']);
            unset($config['forms']);
            unset($config['pluginHandle']);
            unset($config['formHandle']);
        }

        return $config;
    }

    /**
     * Move a test to the trash (soft delete). A trashed test stops running.
     */
    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();

        if (!ABTestCraft::getInstance()->tests->deleteTest($test)) {
            return $this->asFailure(Craft::t('abtestcraft', 'Could not delete test.'));
        }

        $this->clearTestCounts($test);

        // Also flashed for JSON requests: the page redirects to the Tests list
        // and shows it there
        $message = Craft::t('abtestcraft', 'Test moved to the trash.');
        Craft::$app->getSession()->setNotice($message);

        return $this->asSuccess($message, ['success' => true], UrlHelper::cpUrl('abtestcraft/tests'));
    }

    /**
     * Restore a test from the trash. A test that was running comes back paused.
     */
    public function actionRestore(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest(true);
        // The stored status, not isRunning(): that's always false in the trash
        $wasRunning = $test->status === Test::STATUS_RUNNING;
        $wasServing = $test->status === Test::STATUS_COMPLETED && $test->serveWinner;
        $startPassed = $test->scheduledStartAt !== null && $test->scheduledStartAt <= new \DateTime();
        $hadEnd = $test->scheduledEndAt !== null;

        if (!ABTestCraft::getInstance()->tests->restoreTest($test)) {
            return $this->asFailure(Craft::t('abtestcraft', 'Could not restore test.'));
        }

        $this->clearTestCounts($test);

        $message = match (true) {
            $wasRunning => Craft::t('abtestcraft', 'Test restored and paused. Start it again when you’re ready.'),
            $wasServing => Craft::t(
                'abtestcraft',
                'Test restored. Its winner isn’t shown to everyone any more; show it again from its results page.'
            ),
            $startPassed => Craft::t(
                'abtestcraft',
                'Test restored. Its start time passed while it was in the trash, so start it, or give it a new one.'
            ),
            default => Craft::t('abtestcraft', 'Test restored.'),
        };
        if ($hadEnd && $test->scheduledEndAt === null) {
            $message .= ' ' . Craft::t(
                'abtestcraft',
                'Its end time passed while it was in the trash, so it has none now.'
            );
        }

        return $this->asSuccess($message);
    }

    /**
     * Permanently delete a test from the trash, with all its results.
     *
     * Only trashed tests can be permanently deleted, so a test always passes
     * through the trash first.
     */
    public function actionDeletePermanently(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest(true);

        if (!$test->isTrashed()) {
            throw new BadRequestHttpException(
                Craft::t('abtestcraft', 'Only tests in the trash can be permanently deleted.')
            );
        }

        if (!ABTestCraft::getInstance()->tests->hardDeleteTest($test)) {
            return $this->asFailure(Craft::t('abtestcraft', 'Could not delete test.'));
        }

        $this->clearTestCounts($test);

        return $this->asSuccess(Craft::t('abtestcraft', 'Test permanently deleted.'));
    }

    /**
     * Start test
     */
    public function actionStart(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        // Starting a paused test resumes it
        $resuming = $test->status === Test::STATUS_PAUSED;

        // Visitors would see the variant on a page this user can't edit (pausing is always allowed)
        $entryProblems = $this->entryAccessProblems($test);
        $result = $entryProblems !== []
            ? implode(' ', array_unique($entryProblems))
            : ABTestCraft::getInstance()->tests->startTest($test);

        if ($result !== true) {
            // $result is an error message string
            if (Craft::$app->getRequest()->getAcceptsJson()) {
                return $this->asFailure($result);
            }
            Craft::$app->getSession()->setError($result);
            return $this->redirectToPostedUrl($test);
        }

        // Also flashed for JSON requests: the page that sent it reloads, and shows it then
        $message = $resuming ? 'Test resumed.' : 'Test started.';
        Craft::$app->getSession()->setNotice($message);
        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asSuccess($message);
        }

        return $this->redirectToPostedUrl($test);
    }

    /**
     * Pause test
     */
    public function actionPause(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();

        if (!ABTestCraft::getInstance()->tests->pauseTest($test)) {
            $message = $test->getFirstError('status') ?? 'Could not pause test.';
            if (Craft::$app->getRequest()->getAcceptsJson()) {
                return $this->asFailure($message);
            }
            Craft::$app->getSession()->setError($message);
            return $this->redirectToPostedUrl($test);
        }

        // Also flashed for JSON requests, as in actionStart()
        $message = 'Test paused.';
        Craft::$app->getSession()->setNotice($message);
        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asSuccess($message);
        }

        return $this->redirectToPostedUrl($test);
    }

    /**
     * Complete test and declare winner
     */
    public function actionComplete(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        // A list (a hand-made request): not the same as no winner, which would end the test
        if (is_array(Craft::$app->getRequest()->getBodyParam('winner'))) {
            Craft::$app->getSession()->setError('Choose one winner.');
            return $this->redirectToPostedUrl($test);
        }
        $winner = self::text(Craft::$app->getRequest()->getBodyParam('winner')) ?: null;
        $serveWinner = (bool) Craft::$app->getRequest()->getBodyParam('serveWinner');
        $serveToGroup = (bool) Craft::$app->getRequest()->getBodyParam('serveToGroup');
        $publish = (bool) Craft::$app->getRequest()->getBodyParam('publishVariant');

        // The End test dialog (several variants): the winner, then what to do with it
        $endAction = Craft::$app->getRequest()->getBodyParam('endAction');
        if (is_string($endAction) && $endAction !== '') {
            $publish = $endAction === 'publish';
            $serveWinner = in_array($endAction, ['serve', 'serveGroup'], true);
            $serveToGroup = $endAction === 'serveGroup';
        }

        if ($winner !== null && !in_array($winner, $test->getVersionKeys(), true)) {
            throw new BadRequestHttpException('Invalid winner.');
        }

        // "Variant wins, publish it": end the test, then apply that variant's draft to the page. The one-variant
        // menu doesn't send a winner with it; the dialog must name a variant
        $publish = $publish && $test->isDraftVariant();
        if ($publish && $winner === null && !$test->isMultiVariant()) {
            $winner = $test->getVariantKeys()[0] ?? Variant::KEY_FIRST;
        }
        if ($publish && !Variant::isVariantKey($winner)) {
            Craft::$app->getSession()->setError('Choose the winning variant to publish.');
            return $this->redirectToPostedUrl($test);
        }
        if ($publish) {
            // Check first, so a draft that can't be published doesn't end the test either
            $warnings = (array) Craft::$app->getRequest()->getBodyParam('draftWarning', []);
            $problem = ABTestCraft::getInstance()->variantDrafts
                ->publishProblem($test, static::currentUser(), $winner, $warnings);
            if ($problem !== null) {
                Craft::$app->getSession()->setError($problem);
                return $this->redirectToPostedUrl($test);
            }
            $serveWinner = false;
        }

        // Showing the winner puts the variant on the page for everyone: like starting, only on pages
        // this user can edit (ending without showing a winner is always allowed)
        $entryProblems = $serveWinner ? $this->entryAccessProblems($test) : [];
        if ($entryProblems !== []) {
            Craft::$app->getSession()->setError(implode(' ', array_unique($entryProblems)));
            return $this->redirectToPostedUrl($test);
        }

        if (!ABTestCraft::getInstance()->tests->completeTest($test, $winner, $serveWinner, $serveToGroup)) {
            Craft::$app->getSession()->setError($test->getFirstError('status') ?? 'Could not complete test.');
            return $this->redirectToPostedUrl($test);
        }

        $this->clearTestCounts($test);

        if ($publish) {
            $result = ABTestCraft::getInstance()->variantDrafts
                ->publish($test, static::currentUser(), $winner, $warnings);
            $result === true
                ? Craft::$app->getSession()->setNotice('Test completed. ' . self::variantName($test, (string) $winner)
                    . ' is now published to the page.')
                : Craft::$app->getSession()->setError('Test completed, but the variant wasn’t published. ' . $result);
            return $this->redirectToPostedUrl($test);
        }

        Craft::$app->getSession()->setNotice(match (true) {
            $test->isServingWinnerToGroup() => 'Test completed. '
                . self::variantName($test, (string) $test->winnerVariant) . ' is now shown to '
                . lcfirst((string) $test->getTargetingDescription()) . '.',
            $test->isServingWinner() => 'Test completed. ' . self::variantName($test, (string) $test->winnerVariant)
                . ' is now shown to everyone.',
            default => 'Test completed.',
        });
        return $this->redirectToPostedUrl($test);
    }

    /**
     * Show a completed test's winning variant to everyone, or stop
     */
    public function actionServeWinner(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        $serve = (bool) Craft::$app->getRequest()->getBodyParam('serve');
        $toGroup = (bool) Craft::$app->getRequest()->getBodyParam('toGroup');

        // Stopping is always allowed; showing the winner only on pages this user can edit
        $entryProblems = $serve ? $this->entryAccessProblems($test) : [];
        $result = $entryProblems !== []
            ? implode(' ', array_unique($entryProblems))
            : ABTestCraft::getInstance()->tests->setServeWinner($test, $serve, $toGroup);
        if ($result !== true) {
            Craft::$app->getSession()->setError($result);
            return $this->redirectToPostedUrl($test);
        }

        Craft::$app->getSession()->setNotice(match (true) {
            $test->isServingWinnerToGroup() => self::variantName($test, (string) $test->winnerVariant)
                . ' is now shown to ' . lcfirst((string) $test->getTargetingDescription()) . '.',
            $serve => self::variantName($test, (string) $test->winnerVariant) . ' is now shown to everyone.',
            default => 'Everyone now sees the original page again.',
        });
        return $this->redirectToPostedUrl($test);
    }

    /**
     * Apply an ended test's variant draft to its page
     */
    public function actionPublishVariant(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        if (!$test->isCompleted()) {
            Craft::$app->getSession()->setError('End the test before publishing its variant.');
            return $this->redirectToPostedUrl($test);
        }

        // The variant asked for, else the winner (or the only variant)
        $key = self::text(Craft::$app->getRequest()->getBodyParam('variant')) ?: null;
        $warnings = (array) Craft::$app->getRequest()->getBodyParam('draftWarning', []);
        $result = ABTestCraft::getInstance()->variantDrafts->publish($test, static::currentUser(), $key, $warnings);
        $key ??= Variant::isVariantKey((string) $test->winnerVariant)
            ? (string) $test->winnerVariant
            : ($test->getVariantKeys()[0] ?? Variant::KEY_FIRST);
        $result === true
            ? Craft::$app->getSession()->setNotice(self::variantName($test, $key) . ' is now published to the page.')
            : Craft::$app->getSession()->setError($result);

        return $this->redirectToPostedUrl($test);
    }

    /**
     * Delete an ended test's variant draft
     */
    public function actionDeleteVariantDraft(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageTests');

        $test = $this->getPostedTest();
        if ($test->locksVariantDraft()) {
            Craft::$app->getSession()->setError(
                'End the test (or stop showing the variant) before deleting its draft.'
            );
            return $this->redirectToPostedUrl($test);
        }

        // The variant asked for, else the winner (or the only variant)
        $key = self::text(Craft::$app->getRequest()->getBodyParam('variant')) ?: null;
        $result = ABTestCraft::getInstance()->variantDrafts->delete($test, static::currentUser(), $key);
        $key ??= Variant::isVariantKey((string) $test->winnerVariant)
            ? (string) $test->winnerVariant
            : ($test->getVariantKeys()[0] ?? Variant::KEY_FIRST);
        $result === true
            ? Craft::$app->getSession()->setNotice(
                ($test->isMultiVariant() ? $test->getVersionLabel($key) . '’s draft' : 'The variant draft')
                    . ' was deleted.'
            )
            : Craft::$app->getSession()->setError($result);

        return $this->redirectToPostedUrl($test);
    }

    /**
     * "Get help"'s diagnostics, with and without names, when the dialog is
     * opened: built with every page, they read the whole orders table twice
     * (R10: about a second with a million orders)
     */
    public function actionDiagnostics(): Response
    {
        $this->requireAcceptsJson();
        $this->requireViewResults();

        $testId = (int) Craft::$app->getRequest()->getQueryParam('testId') ?: null;
        $test = $testId ? ABTestCraft::getInstance()->tests->getTestById($testId) : null;
        if ($testId && !$test) {
            throw new NotFoundHttpException('Test not found');
        }

        $diagnostics = ABTestCraft::getInstance()->diagnostics;

        return $this->asJson([
            'full' => $diagnostics->build($test, false),
            'hidden' => $diagnostics->build($test, true),
        ]);
    }

    /**
     * The drafts of a page that can be a test's variant, for the form's
     * "Variant draft" menu when the original page is chosen
     */
    public function actionVariantDraftOptions(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePermission('abtestcraft:manageTests');

        $request = Craft::$app->getRequest();
        $entryId = (int) $request->getRequiredQueryParam('entryId');
        $siteId = (int) $request->getRequiredQueryParam('siteId');
        $testId = (int) $request->getQueryParam('testId') ?: null;

        $options = array_map(fn(array $option) => [
            'value' => $option['draftId'],
            'label' => $this->draftOptionLabel($option),
        ], ABTestCraft::getInstance()->variantDrafts->getDraftOptions(
            $entryId,
            $siteId,
            $testId,
            static::currentUser()
        ));

        return $this->asJson(['options' => $options]);
    }

    /**
     * The form's variables, including the variant draft and the page's other drafts
     */
    private function formVariables(Test $test, bool $isNew, ?Entry $controlEntry, ?Entry $variantEntry): array
    {
        $draftOptions = [];
        if ($test->controlEntryId && $test->siteId) {
            $draftOptions = ABTestCraft::getInstance()->variantDrafts->getDraftOptions(
                $test->controlEntryId,
                $test->siteId,
                $test->id,
                static::currentUser()
            );
        }

        // Never an entry the user can't view (a refused save shows what was posted, which can be any entry)
        $user = static::currentUser();
        $canView = fn(Entry $entry) => $user?->admin
            || ($user !== null && Craft::$app->getElements()->canView($entry, $user));
        $viewable = fn(?Entry $entry) => $entry !== null && $canView($entry) ? $entry : null;
        $versionEntries = [];
        foreach ($test->getVariants() as $variant) {
            $versionEntries[$variant->key] = $viewable($test->getVariantEntry($variant->key));
        }

        return [
            'test' => $test,
            'pageProblem' => $test->controlEntryId ? $this->pageProblem($test) : null,
            'isNewToCloudflare' => $test->controlEntryId && PageList::lacks($test),
            'unchangedVariants' => $test->id && !$test->isCompleted()
                ? ABTestCraft::getInstance()->variantDrafts->getUnchangedVariants($test)
                : [],
            // Whether it stops saving too, or only what shows the variant to visitors (see actionSave())
            'canSaveTest' => !$test->controlEntryId || $this->entryAccessProblems($test, false) === [],
            'isNew' => $isNew,
            'controlEntry' => $viewable($controlEntry),
            'variantEntry' => $test->isDraftVariant() ? null : $viewable($variantEntry),
            'variantDraft' => $test->isDraftVariant() ? $viewable($test->getVariantEntry()) : null,
            // A variant draft this user can't view: kept, without its name (R13-E1)
            'hiddenVariantDraftId' => $test->isDraftVariant()
                && $test->getVariantEntry() && !$viewable($test->getVariantEntry())
                    ? $test->getFirstVariant()->draftId : null,
            'versionEntries' => $versionEntries,
            'draftOptions' => array_map(fn(array $option) => [
                'value' => $option['draftId'],
                'label' => $this->draftOptionLabel($option),
            ], $draftOptions),
        ];
    }

    private function draftOptionLabel(array $option): string
    {
        $parts = array_filter([
            $option['creator'] ? 'by ' . $option['creator'] : null,
            $option['updated'] ? 'updated ' . Craft::$app->getFormatter()->asDate($option['updated'], 'short') : null,
        ]);

        $name = $option['name'] !== '' ? $option['name'] : 'Untitled draft';

        return $name . ($parts ? ' (' . implode(', ', $parts) . ')' : '');
    }

    /**
     * Results access: "View test results", or "Manage A/B tests"
     */
    private function requireViewResults(): void
    {
        if (!ABTestCraft::canViewResults(Craft::$app->getUser()->getIdentity())) {
            throw new ForbiddenHttpException('User is not authorized to perform this action.');
        }
    }

    /**
     * Why this user can't start the test, or show or publish its variant (not
     * allowed to edit its page on its site), for the pages to say up front
     * rather than offer buttons that are refused
     */
    /**
     * A posted value as text. A list (only a hand-made request sends one for these fields) counts as empty, so
     * it gets a validation message rather than a type error.
     */
    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A posted date and time field, or null when it's empty or not a date (a list where the date or time
     * should be counts as empty, as in text()). The stored time when it's the same one.
     */
    private static function postedDate(mixed $value, ?\DateTime $stored = null): ?\DateTime
    {
        if (is_array($value) && array_filter($value, fn($part) => $part !== null && !is_scalar($part))) {
            return null;
        }
        $posted = DateTimeHelper::toDateTime($value) ?: null;

        // The field has no room for which of the two 1:30s of the night the clocks go back is meant, so saving the
        // form unchanged moved a time in the second one an hour earlier (R18-JD-7)
        if ($posted !== null && $stored !== null) {
            // On the form's own clock, the editor's
            $zone = is_array($value) ? ($value['timezone'] ?? null) : null;
            $zone = is_string($zone) ? DateTimeHelper::normalizeTimeZone($zone) : false;
            $zone = new \DateTimeZone($zone ?: Craft::$app->getTimeZone());
            $sameOnTheClock = (clone $stored)->setTimezone($zone)->format('Y-m-d H:i')
                === (clone $posted)->setTimezone($zone)->format('Y-m-d H:i');
            if ($sameOnTheClock) {
                return $stored;
            }
        }

        return $posted;
    }

    private function pageProblem(Test $test): ?string
    {
        $problems = array_unique($this->entryAccessProblems($test));

        return $problems === [] ? null : implode(' ', $problems);
    }

    /**
     * "Share tests with clients", with results access (see ABTestCraft::canShareTests())
     */
    private function requireShareTests(): void
    {
        if (!ABTestCraft::canShareTests(static::currentUser())) {
            throw new ForbiddenHttpException('User is not authorized to perform this action.');
        }
    }

    /**
     * Whether the current user can view the test's page and every variant
     * (its drafts, for a "Change this page" test) on the test's site, as a
     * preview link shows them to anyone who has it. Admins can.
     */
    private function canViewTestEntries(Test $test): bool
    {
        $user = static::currentUser();
        if (!$user) {
            return false;
        }
        if ($user->admin) {
            return true;
        }

        $elements = Craft::$app->getElements();
        $entries = [$test->getControlEntry()];
        foreach ($test->getVariantKeys() as $key) {
            $entries[] = $test->getVariantEntry($key);
        }
        foreach (array_filter($entries) as $entry) {
            if (!$elements->canView($entry, $user)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What stops the current user testing this page (see ABTestCraft::pageAccessProblems())
     *
     * @return array<string, string>
     */
    private function entryAccessProblems(Test $test, bool $showing = true): array
    {
        return ABTestCraft::pageAccessProblems($test, static::currentUser(), $showing);
    }
}
