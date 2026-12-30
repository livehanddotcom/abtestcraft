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
    /** How many queue jobs are running, one inside the other (a job can run the queue itself: R19-Q1) */
    private static int $jobs = 0;

    /** @var bool|null Work left for later, while it runs: whether a job left it */
    private static ?bool $leftByJob = null;

    public static function registerEventHandlers(): void
    {
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, static function () {
            self::$jobs++;
        });
        foreach ([Queue::EVENT_AFTER_EXEC, Queue::EVENT_AFTER_ERROR] as $name) {
            Event::on(Queue::class, $name, static function () {
                self::$jobs = max(0, self::$jobs - 1);
            });
        }
    }

    /**
     * Whether a queue job is at work: one is running, or the whole request is there to run the queue (what listens
     * for the end of a job runs after it)
     */
    public static function inJob(): bool
    {
        return self::$leftByJob
            ?? (self::$jobs > 0 || Craft::$app->controller?->action?->getUniqueId() === 'queue/run');
    }

    /**
     * Whether what's true now can be another thing later in the same process: a command, or a browser that runs a long
     * queue in one request (R19-Q3)
     */
    public static function isLongRunning(): bool
    {
        return Craft::$app->getRequest()->getIsConsoleRequest() || self::inJob();
    }

    /**
     * Run work that was left for later as whoever left it: a job's work can wait for a transaction of the visitor's
     * that commits after the job (R19-Q1)
     */
    public static function runLeftWork(bool $leftByJob, callable $work): mixed
    {
        $before = self::$leftByJob;
        self::$leftByJob = $leftByJob;
        try {
            return $work();
        } finally {
            self::$leftByJob = $before;
        }
    }

    /** A site request (never the console or control panel), outside any queue job */
    public static function isOwn(): bool
    {
        return !self::inJob() && Craft::$app->getRequest()->getIsSiteRequest();
    }
}
