<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\PluginLanguage;
use livehand\abtestcraft\helpers\PrivatePage;
use livehand\abtestcraft\services\NotificationService;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Who gets ABTestCraft emails: the Emails page (the list, the weekly summary,
 * development sites), "Email me" for anyone who can view results, and the
 * "Stop getting them" page linked from each email (no login needed).
 */
class EmailsController extends Controller
{
    use RequiresPluginAccess;

    protected array|int|bool $allowAnonymous = ['unsubscribe'];

    /** For Snaptcha, as in TrackController: "Stop the emails" is no form of the site's */
    public bool $enableSnaptchaValidation = false;

    public function actionIndex(): Response
    {
        $this->requireManageEmails();
        $plugin = ABTestCraft::getInstance();
        $settings = $plugin->getSettings();
        $recipients = $plugin->recipients;
        // Set by actionAdd when an address couldn't be added. Route params only:
        // action arguments can also come from the query string
        $routeParams = Craft::$app->getUrlManager()->getRouteParams();
        $addError = $routeParams['addError'] ?? null;
        $addValue = $routeParams['addValue'] ?? null;

        return $this->renderTemplate('abtestcraft/emails/_index', [
            'entries' => $recipients->getListEntries(),
            'settingsEmails' => $settings->getNotificationEmailsArray(),
            'settingsRaw' => trim($settings->notificationEmails),
            'settingsFromVariable' => $settings->usesEnvironmentVariable(),
            'weeklySummary' => $recipients->weeklySummaryOn(),
            'weeklySummaryFromConfigFile' => $recipients->weeklySummaryFromConfigFile() !== null,
            'listOnDevelopmentSites' => $recipients->listOnDevelopmentSites(),
            'isProductionSite' => $recipients->isProductionSite(),
            'siteKindReason' => $recipients->siteKindReason(),
            'usesListHere' => $recipients->usesListHere(),
            'sendSignificanceEmail' => $settings->sendSignificanceEmail,
            'addError' => is_string($addError) ? $addError : null,
            'addValue' => is_string($addValue) ? $addValue : null,
        ]);
    }

    /**
     * The weekly summary and development-site switches
     */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireManageEmails();
        $recipients = ABTestCraft::getInstance()->recipients;

        if ($recipients->weeklySummaryFromConfigFile() === null) {
            $recipients->setWeeklySummary((bool) $this->request->getBodyParam('weeklySummary'));
        }
        // Not on the live site (no switch there): copies of its database start with it off
        $recipients->setListOnDevelopmentSites(
            !$recipients->isProductionSite() && $this->request->getBodyParam('listOnDevelopmentSites')
        );

        return $this->asSuccess(Craft::t('abtestcraft', 'Email settings saved.'));
    }

    public function actionAdd(): ?Response
    {
        $this->requirePostRequest();
        $this->requireManageEmails();
        // A list (from a hand-made request) counts as empty, so it gets the usual message
        $email = $this->request->getBodyParam('email');
        $email = is_string($email) ? trim($email) : '';

        $error = ABTestCraft::getInstance()->recipients->addAddress($email, (int) Craft::$app->getUser()->getId());
        if ($error !== null) {
            $error = Craft::t('abtestcraft', $error);

            return $this->asFailure(
                Craft::t('abtestcraft', 'Couldn’t add the address.'),
                ['errors' => ['email' => [$error]]],
                ['addError' => $error, 'addValue' => $email]
            );
        }

        return $this->asSuccess(Craft::t(
            'abtestcraft',
            '{email} gets ABTestCraft emails now.',
            ['email' => mb_strtolower($email)]
        ));
    }

    public function actionRemove(): ?Response
    {
        $this->requirePostRequest();
        $this->requireManageEmails();
        ABTestCraft::getInstance()->recipients->remove((int) $this->request->getRequiredBodyParam('id'));

        return $this->asSuccess(Craft::t('abtestcraft', 'Removed from the email list.'));
    }

    /**
     * "Email me" / "Stop emailing me", for anyone who can view results
     */
    public function actionEmailMe(): ?Response
    {
        $this->requirePostRequest();
        $this->requireViewResults();
        $recipients = ABTestCraft::getInstance()->recipients;
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user instanceof User) {
            return $this->asFailure();
        }

        $inSettings = $recipients->isInSettings((string) $user->email);

        if (!$this->request->getBodyParam('on')) {
            $recipients->removeUser($user);

            return $this->asSuccess($inSettings
                ? Craft::t(
                    'abtestcraft',
                    'You’re off the email list, but {email} is in the plugin’s settings, so it still gets '
                    . 'ABTestCraft emails. Only a developer can remove it there.',
                    ['email' => $user->email]
                )
                : Craft::t('abtestcraft', 'You won’t get ABTestCraft emails any more.'));
        }

        if ($inSettings) {
            return $this->asSuccess(Craft::t(
                'abtestcraft',
                'You already get ABTestCraft emails: {email} is in the plugin’s settings.',
                ['email' => $user->email]
            ));
        }

        $recipients->addUser($user);
        $message = $recipients->usesListHere()
            ? Craft::t('abtestcraft', 'You’ll get ABTestCraft emails at {email}.', ['email' => $user->email])
            : Craft::t(
                'abtestcraft',
                'Saved, but this development or staging site doesn’t email the list. '
                . 'To get emails from the live site, use “Email me” there.'
            );

        return $this->asSuccess($message);
    }

    /**
     * The "Stop getting them" link in each email: asks first (so a mail scanner
     * opening the link doesn't take anyone off the list), then removes them
     */
    public function actionUnsubscribe(): Response
    {
        $plugin = ABTestCraft::getInstance();
        $plugin->pageCache->excludeCurrentRequest();
        $headers = Craft::$app->getResponse()->getHeaders();
        $headers->set('Cache-Control', 'private, no-store');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
        $headers->set('Referrer-Policy', 'no-referrer');
        PrivatePage::protect(true);
        PluginLanguage::apply();

        $token = $this->request->getParam(NotificationService::UNSUBSCRIBE_PARAM);
        $token = is_string($token) ? $token : null;
        $email = $plugin->recipients->findEmailByToken($token);

        $done = false;
        if ($email !== null && $this->request->getIsPost()) {
            $done = $plugin->recipients->removeByToken($token);
        }

        return $this->renderTemplate('abtestcraft/emails/_unsubscribe', [
            'token' => $token,
            'email' => $email,
            'done' => $done,
            // Still emailed from there after leaving the list
            'inSettings' => $email !== null && $email !== '' && $plugin->recipients->isInSettings($email),
            'siteName' => Craft::$app->getSystemName(),
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * Choosing who gets the emails takes results access too (the emails carry
     * results)
     */
    private function requireManageEmails(): void
    {
        $this->requireViewResults();
        $this->requirePermission('abtestcraft:manageEmails');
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
}
