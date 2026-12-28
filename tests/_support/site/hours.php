<?php

/**
 * A module of the site the tests visit, with a page in the control panel for its opening hours
 */

declare(strict_types=1);

use craft\web\Controller;
use yii\base\Module;
use yii\web\Response;

final class HoursController extends Controller
{
    /** Looks something up */
    public function actionLook(): Response
    {
        $this->requirePostRequest();
        Craft::$app->getDb()->createCommand('SELECT COUNT(*) FROM {{%opening_hours}}')->queryScalar();

        return $this->asJson(['did' => 'looked']);
    }

    /** Saves the hours, and keeps them in Craft's cache for its pages */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        Craft::$app->getDb()->createCommand("UPDATE {{%opening_hours}} SET [[hours]] = 'second'")->execute();
        Craft::$app->getCache()->set('abtestcraft.test.note', 'second');

        return $this->asJson(['did' => 'saved']);
    }
}

Craft::$app->setModule('hours', [
    'class' => Module::class,
    'controllerMap' => ['hours' => HoursController::class],
]);
