<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use craft\web\View;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\NotificationService;
use yii\web\Response;

/**
 * Who gets ABTestCraft emails: the Emails page (the list, the weekly summary,
 * development sites), "Email me" for anyone who can view results, and the
 * "Stop getting them" page linked from each email (no login needed).
 */
class EmailsController extends Controller
{
    protected array|int|bool $allowAnonymous = ['unsubscribe'];

    public function actionIndex(?string $addError = null, ?string $addValue = null): Response
    {
        $this->requirePermission('abtestcraft:manageEmails');
        $plugin = ABTestCraft::getInstance();
        $settings = $plugin->getSettings();
        $recipients = $plugin->recipients;

        return $this->renderTemplate('abtestcraft/emails/_index', [
            'entries' => $recipients->getListEntries(),
            'settingsEmails' => $settings->getNotificationEmailsArray(),
            'settingsRaw' => trim($settings->notificationEmails),
            'settingsFromVariable' => $settings->usesEnvironmentVariable(),
            'weeklySummary' => $recipients->weeklySummaryOn(),
            'listOnDevelopmentSites' => $recipients->listOnDevelopmentSites(),
            'isProductionSite' => $recipients->isProductionSite(),
            'siteKindReason' => $recipients->siteKindReason(),
            'usesListHere' => $recipients->usesListHere(),
            'sendSignificanceEmail' => $settings->sendSignificanceEmail,
            'isMeOnList' => $recipients->hasUser((int) Craft::$app->getUser()->getId()),
            'addError' => $addError,
            'addValue' => $addValue,
        ]);
    }

    /**
     * The weekly summary and development-site switches
     */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageEmails');
        $recipients = ABTestCraft::getInstance()->recipients;

        $recipients->setWeeklySummary((bool) $this->request->getBodyParam('weeklySummary'));
        $recipients->setListOnDevelopmentSites((bool) $this->request->getBodyParam('listOnDevelopmentSites'));

        return $this->asSuccess(Craft::t('abtestcraft', 'Email settings saved.'));
    }

    public function actionAdd(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageEmails');
        $email = trim((string) $this->request->getBodyParam('email'));

        $error = ABTestCraft::getInstance()->recipients->addAddress($email, (int) Craft::$app->getUser()->getId());
        if ($error !== null) {
            return $this->asFailure(
                Craft::t('abtestcraft', 'Couldn’t add the address.'),
                [],
                ['addError' => Craft::t('abtestcraft', $error), 'addValue' => $email]
            );
        }

        return $this->asSuccess(Craft::t('abtestcraft', '{email} gets ABTestCraft emails now.', ['email' => $email]));
    }

    public function actionRemove(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:manageEmails');
        ABTestCraft::getInstance()->recipients->remove((int) $this->request->getRequiredBodyParam('id'));

        return $this->asSuccess(Craft::t('abtestcraft', 'Removed from the email list.'));
    }

    /**
     * "Email me" / "Stop emailing me", for anyone who can view results
     */
    public function actionEmailMe(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('abtestcraft:viewResults');
        $recipients = ABTestCraft::getInstance()->recipients;
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user instanceof User) {
            return $this->asFailure();
        }

        if (!$this->request->getBodyParam('on')) {
            $recipients->removeUser((int) $user->id);

            return $this->asSuccess(Craft::t('abtestcraft', 'You won’t get ABTestCraft emails any more.'));
        }

        $recipients->addUser($user);
        $message = $recipients->usesListHere()
            ? Craft::t('abtestcraft', 'You’ll get ABTestCraft emails at {email}.', ['email' => $user->email])
            : Craft::t(
                'abtestcraft',
                'Saved. This development site doesn’t email the list, '
                . 'so you’ll get ABTestCraft emails from the live site.'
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
            'siteName' => Craft::$app->getSystemName(),
        ], View::TEMPLATE_MODE_CP);
    }
}
