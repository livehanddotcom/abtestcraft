<?php

/**
 * A module of the site the tests visit, for its opening hours: a page in the control panel, and an action on the site
 */

declare(strict_types=1);

use craft\web\Controller;
use yii\base\Module;
use yii\web\Response;

final class HoursController extends Controller
{
    protected array|bool|int $allowAnonymous = ['add'];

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

    /** Adds to the hours. With ?leave=1 the request ends there and then. */
    public function actionAdd(): Response
    {
        $db = Craft::$app->getDb();
        $db->createCommand("INSERT INTO {{%opening_hours}} ([[hours]]) VALUES ('added')")->execute();
        if ($this->request->getQueryParam('leave')) {
            exit;
        }

        return $this->asJson(['did' => 'added', 'id' => (int) $db->getLastInsertID('{{%opening_hours}}')]);
    }
}

Craft::$app->setModule('hours', [
    'class' => Module::class,
    'controllerMap' => ['hours' => HoursController::class],
]);
