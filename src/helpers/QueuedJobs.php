<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\helpers\App;
use craft\helpers\Queue as QueueHelper;
use craft\queue\JobInterface;
use craft\queue\Queue;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;

/**
 * Queue a job so that it runs soon, whichever request queued it.
 *
 * With `runQueueAutomatically` on (Craft's default) and no queue worker, Craft runs a job queued during a site request
 * by adding a script to that request's own page. Nothing ran it after a tracking request (JSON), a redirect, the
 * control panel's "still logged in?" requests or a page sent to a bot: a winner's email waited until someone opened the
 * control panel, for days on a quiet site (R21-JP-1). After those, the job runs here once the response has been sent,
 * as Craft's own queue/run does.
 */
final class QueuedJobs
{
    /** @var string[] Jobs queued in this request */
    private static array $ids = [];

    private static bool $isListening = false;

    /**
     * @param int|null $ttr How many seconds it may take before the queue takes it for stuck
     */
    public static function push(JobInterface $job, ?int $ttr = null): void
    {
        $id = QueueHelper::push($job, null, null, $ttr);
        if (
            $id === null
            || Craft::$app->getRequest()->getIsConsoleRequest()
            || !Craft::$app->getConfig()->getGeneral()->runQueueAutomatically
            || !Craft::$app->getQueue() instanceof Queue
        ) {
            return;
        }

        self::$ids[] = $id;
        if (!self::$isListening) {
            self::$isListening = true;
            Event::on(Response::class, Response::EVENT_AFTER_SEND, static function (Event $event) {
                if ($event->sender instanceof Response) {
                    self::runAfter($event->sender);
                }
            });
        }
    }

    private static function runAfter(Response $response): void
    {
        $request = Craft::$app->getRequest();
        $isSite = $request->getIsSiteRequest();
        $type = (string) $response->getContentType();
        $filter = ABTestCraft::getInstance()->visitorFilter;
        $isRunByPage = self::isRunByPage(
            in_array($type, ['text/html', 'application/xhtml+xml'], true) && !$response->getIsRedirection(),
            $isSite,
            $request->getIsAjax(),
            $isSite && ($filter->isBot() || $filter->isHeadRequest())
        );
        // Without PHP-FPM the connection stays open until we're done: fine for our own tracking script and the control
        // panel's polling, which nobody waits for, not for a visitor's form sent by the site's script (R22-R-7)
        $finish = array_filter(['fastcgi_finish_request', 'litespeed_finish_request'], 'function_exists');
        $isWaitedFor = $isSite && ($request->getActionSegments()[0] ?? null) !== 'abtestcraft';
        if ($isRunByPage || ($finish === [] && ($type !== 'application/json' || $isWaitedFor))) {
            return;
        }

        try {
            ignore_user_abort(true);
            if (Craft::$app->has('session', true)) {
                Craft::$app->getSession()->close();
            }
            foreach (array_slice($finish, 0, 1) as $function) {
                $function();
            }
            App::maxPowerCaptain();
            $queue = Craft::$app->getQueue();
            // A job can queue another (a rules check its email)
            while ($queue instanceof Queue && ($id = array_shift(self::$ids)) !== null) {
                $queue->executeJob($id);
            }
        } catch (\Throwable $e) {
            // It stays in the queue, as before
            Craft::error("Running ABTestCraft's queued jobs failed: " . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Whether the page itself gets the queue run: Craft's script in a page it shows, or the control panel's own
     *
     * @param bool $isPage HTML that a browser shows (not a redirect)
     * @param bool $isWithoutScripts Sent to something that doesn't run them, such as a bot
     */
    public static function isRunByPage(bool $isPage, bool $isSite, bool $isAjax, bool $isWithoutScripts): bool
    {
        return $isPage && !$isAjax && !($isSite && $isWithoutScripts);
    }
}
