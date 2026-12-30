<?php

declare(strict_types=1);

namespace livehand\abtestcraft\controllers;

use Craft;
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
    /** What shows any other page, for code of the site's that goes by it: a list of what guests may ask for, say */
    private const NAME = 'templates';

    /** Like any page of the site: not while the site is offline */
    protected array|bool|int $allowAnonymous = ['render' => self::ALLOW_ANONYMOUS_LIVE];

    public $enableCsrfValidation = false;

    public function init(): void
    {
        parent::init();
        [$this->id, $this->module] = [self::NAME, Craft::$app];
        Craft::$app->requestedRoute = self::NAME . '/render';
    }

    public function actionRender(): Response
    {
        return ABTestCraft::getInstance()->readyPages->respond() ?? throw new NotFoundHttpException();
    }
}
