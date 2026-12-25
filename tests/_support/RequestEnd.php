<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use Craft;
use yii\base\Application;

/**
 * The end of a request, as Yii gets there: what Craft and the plugin have left for it is done, and what they leave for
 * it from then on is done at once. (That's where a save of a page with a required field went on without end, R44-O-8)
 */
final class RequestEnd
{
    public static function reach(): void
    {
        $app = Craft::$app;
        $before = $app->state;
        $app->state = Application::STATE_AFTER_REQUEST;
        try {
            $app->trigger(Application::EVENT_AFTER_REQUEST);
        } finally {
            $app->state = $before;
        }
    }
}
