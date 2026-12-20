<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\events\TemplateEvent;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\TemplateResponseFormatter;
use craft\web\View;
use yii\base\Event;

final class VersionCacheContractTest extends Unit
{
    public function testCancelledPageOverwritesContentAndSkipsAfterEvent(): void
    {
        $calls = [];
        $cancel = static function (TemplateEvent $event) use (&$calls) {
            $calls[] = 'before';
            $event->isValid = false;
        };
        $after = static function () use (&$calls) {
            $calls[] = 'after';
        };
        $view = Craft::$app->getView();
        $response = new Response();
        $response->content = 'previous';
        $response->headers->set('Content-Type', 'text/html');
        $response->attachBehavior(TemplateResponseBehavior::NAME, [
            'class' => TemplateResponseBehavior::class,
            'template' => 'must-never-render',
            'templateMode' => View::TEMPLATE_MODE_SITE,
            'variables' => [],
        ]);
        $view->on(View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, $cancel);
        $view->on(View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, $after);
        try {
            (new TemplateResponseFormatter())->format($response);
            self::assertSame(['before'], $calls);
            self::assertSame('', $response->content);
        } finally {
            $view->off(View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, $cancel);
            $view->off(View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, $after);
        }
    }

    /** @group needs-blitz */
    public function testBlitzEventsCanIsolateAndVetoTheResponse(): void
    {
        $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
        if (!$blitz || !defined($blitz->cacheRequest::class . '::EVENT_BEFORE_SAVE_AND_PREPARE_RESPONSE')) {
            $this->markTestSkipped('Requires Blitz with cancellable response saves');
        }
        $service = $blitz->cacheRequest;
        $uri = new \putyourlightson\blitz\models\SiteUriModel(['siteId' => 1, 'uri' => 'sample']);
        $caller = new Response();
        $isolated = new Response();
        foreach ([$service::EVENT_BEFORE_GET_RESPONSE, $service::EVENT_BEFORE_SAVE_AND_PREPARE_RESPONSE] as $name) {
            $event = new \putyourlightson\blitz\events\ResponseEvent(['siteUri' => $uri, 'response' => $caller]);
            $handler = static function (Event $event) use ($isolated) {
                $event->response = $isolated;
                $event->isValid = false;
            };
            $service->on($name, $handler);
            try {
                $service->trigger($name, $event);
                self::assertFalse($event->isValid);
                self::assertSame($isolated, $event->response);
                self::assertSame($uri, $event->siteUri);
            } finally {
                $service->off($name, $handler);
            }
        }
    }
}
