<?php

namespace livehand\abtestcraft\controllers;

use livehand\abtestcraft\ABTestCraft;
use yii\base\Action;
use yii\web\ForbiddenHttpException;

/**
 * For the plugin's control panel controllers: every action that isn't public
 * needs Craft's "Access the control panel" and "Access ABTestCraft" (admins
 * have both). Craft checks those on the plugin's pages, but not on action
 * requests, so without this someone whose control panel access was taken
 * away could still pause, end or change tests, or add themselves to the email
 * list, by posting to the site's /actions/ URL.
 */
trait RequiresPluginAccess
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        if (!$this->isPublicAction($action)) {
            // Guests were already turned away (or sent to the login page) by Craft
            $user = static::currentUser();
            if ($user !== null && !ABTestCraft::canAccessPlugin($user)) {
                throw new ForbiddenHttpException('User is not authorized to perform this action.');
            }
        }

        return true;
    }

    private function isPublicAction(Action $action): bool
    {
        // Craft turns ['unsubscribe'] into ['unsubscribe' => ALLOW_ANONYMOUS_LIVE]; either form counts
        $anonymous = is_array($this->allowAnonymous) ? $this->allowAnonymous : [];
        return array_key_exists($action->id, $anonymous) || in_array($action->id, $anonymous, true);
    }
}
