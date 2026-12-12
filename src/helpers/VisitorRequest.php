<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use yii\base\Event;
use yii\queue\Queue;

/**
 * Whether what's happening now is the doing of the visitor whose request this is.
 *
 * Not while a queue job runs: with `runQueueAutomatically` on (Craft's default), a visitor's browser runs the queue
 * in a site request with that visitor's cookies, whoever the jobs are about. An order a payment plugin completed in a
 * job was credited to them (R18-O1).
 */
final class VisitorRequest
{
    private static bool $inJob = false;

    public static function registerEventHandlers(): void
    {
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, static function () {
            self::$inJob = true;
        });
        foreach ([Queue::EVENT_AFTER_EXEC, Queue::EVENT_AFTER_ERROR] as $name) {
            Event::on(Queue::class, $name, static function () {
                self::$inJob = false;
            });
        }
    }

    /** A site request (never the console or control panel), outside any queue job */
    public static function isOwn(): bool
    {
        return !self::$inJob && Craft::$app->getRequest()->getIsSiteRequest();
    }
}
