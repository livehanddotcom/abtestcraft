<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use craft\web\Controller;
use livehand\abtestcraft\ABTestCraft;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Sends a tested page that's ready, where Craft would have looked up its entry (ReadyPagesService). Never asked for by
 * its own address.
 */
class ReadyPageController extends Controller
{
    /** Like any page of the site: not while the site is offline */
    protected array|bool|int $allowAnonymous = ['send' => self::ALLOW_ANONYMOUS_LIVE];

    public $enableCsrfValidation = false;

    public function actionSend(): Response
    {
        return ABTestCraft::getInstance()->readyPages->respond() ?? throw new NotFoundHttpException();
    }
}
