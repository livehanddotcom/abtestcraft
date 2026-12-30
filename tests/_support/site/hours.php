<?php

/**
 * A module of the site the tests visit, for its opening hours: a page in the control panel, and what others can open on
 * the site, as an action or at an address of its own (`/hours/add`)
 */

declare(strict_types=1);

use craft\events\RegisterUrlRulesEvent;
use craft\web\Controller;
use craft\web\UrlManager;
use yii\base\Event;
use yii\base\Module;
use yii\web\Response;

final class HoursController extends Controller
{
    protected array|bool|int $allowAnonymous = ['add', 'swap'];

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

    /** Puts another table in the place of the one with the hours */
    public function actionSwap(): Response
    {
        $db = Craft::$app->getDb();
        $db->createCommand('ALTER TABLE {{%opening_hours}} RENAME TO {{%closing_hours}}')->execute();
        $db->createCommand('ALTER TABLE {{%new_hours}} RENAME TO {{%opening_hours}}')->execute();

        return $this->asJson(['did' => 'swapped']);
    }
}

Craft::$app->setModule('hours', [
    'class' => Module::class,
    'controllerMap' => ['hours' => HoursController::class],
]);
Event::on(
    UrlManager::class,
    UrlManager::EVENT_REGISTER_SITE_URL_RULES,
    static function (RegisterUrlRulesEvent $event): void {
        $event->rules['hours/<action:\w+>'] = 'hours/hours/<action>';
    },
);
