<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use craft\helpers\UrlHelper;
use craft\web\Controller;
use livehand\abtestcraft\ABTestCraft;
use yii\web\Response;

/**
 * The note on the Tests page when a newer version of ABTestCraft is out
 */
class UpdateNoteController extends Controller
{
    /**
     * Hide the note until a newer version is out
     */
    public function actionHide(): Response
    {
        $this->requirePostRequest();
        $this->requireCpRequest();
        $this->requireAdmin(false);

        ABTestCraft::getInstance()->license->hideUpdateNotice();

        return $this->asSuccess(null, [], UrlHelper::cpUrl('abtestcraft/tests'))
            ?? $this->redirect(UrlHelper::cpUrl('abtestcraft/tests'));
    }
}
