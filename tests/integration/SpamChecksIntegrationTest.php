<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\web\Controller;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\controllers\EmailsController;
use livehand\abtestcraft\controllers\TrackController;
use yii\base\ActionEvent;
use yii\base\Event;

/**
 * Snaptcha, a plugin against spam, checks everything that visitors send for the field it has put into the site's forms.
 * What ABTestCraft's own script and pages send has none
 */
class SpamChecksIntegrationTest extends Unit
{
    private ?string $previousMethod = null;

    private bool $wasCpRequest = false;

    protected function _before(): void
    {
        $this->previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $this->wasCpRequest = $request->getIsCpRequest();
        $request->setIsCpRequest(false);
    }

    protected function _after(): void
    {
        Craft::$app->getRequest()->setIsCpRequest($this->wasCpRequest);
        if ($this->previousMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->previousMethod;
        }
    }

    /**
     * R54-P1-1: it answered each report of the page script with an error, so goals on phone and email links, downloads,
     * pages and custom events counted nothing. It has a way for a controller to say that its forms aren't the site's
     * (Snaptcha 5.0 to 5.3: Snaptcha::validateField())
     *
     * @dataProvider requests
     * @param class-string<Controller> $class
     */
    public function testSnaptchaLeavesWhatThePluginsOwnPagesSendAlone(string $class, string $action): void
    {
        $asked = [];
        $check = static function (ActionEvent $event) use (&$asked): void {
            $asked[] = $event->action->getUniqueId();
            $sender = $event->sender;
            $event->isValid = isset($sender->enableSnaptchaValidation) && $sender->enableSnaptchaValidation === false;
        };
        [$id, $actionId] = explode('/', $action);
        $controller = new $class($id, ABTestCraft::getInstance());
        // (a visitor's browser has the token that the page came with)
        $controller->enableCsrfValidation = false;

        Event::on(Controller::class, Controller::EVENT_BEFORE_ACTION, $check);
        try {
            $isLetThrough = $controller->beforeAction($controller->createAction($actionId));
        } finally {
            Event::off(Controller::class, Controller::EVENT_BEFORE_ACTION, $check);
        }

        $this->assertSame(["abtestcraft/$action"], $asked, 'The check ran');
        $this->assertTrue($isLetThrough);
    }

    /** @return array<string, array{class-string<Controller>, string}> What anyone can send without logging in */
    public static function requests(): array
    {
        return [
            'a goal' => [TrackController::class, 'track/convert'],
            'a page view' => [TrackController::class, 'track/page'],
            '"Stop the emails"' => [EmailsController::class, 'emails/unsubscribe'],
        ];
    }
}
