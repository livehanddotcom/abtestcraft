<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;

/**
 * Sends an ABTestCraft email decided during a web request, so the visitor
 * whose request ran the check doesn't wait for the mail server: Craft runs
 * a job queued during a site request after sending the page (or a queue
 * worker runs it). See NotificationService::send().
 */
class SendEmailJob extends BaseJob
{
    public string $subject = '';

    public string $body = '';

    /** Which email this is, for the log ("guardrail", "weekly summary") */
    public string $context = '';

    public function execute($queue): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('abtestcraft')) {
            // Switched off while this waited (R43-J-1). Nothing decides on the email again, so it stays in Craft's
            // queue as failed, to be sent from there or left out.
            throw new \RuntimeException(
                'ABTestCraft is switched off, so this email wasn’t sent. Switch it on, then retry this job.'
            );
        }
        $notifications = ABTestCraft::getInstance()->notifications;
        // A queue worker started before an update from 1.9.0 or earlier may still have the old
        // service loaded, without deliver(): its send() sends at once in a worker
        if (!method_exists($notifications, 'deliver')) {
            $notifications->send($this->subject, $this->body, $this->context);
            return;
        }
        $notifications->deliver($this->subject, $this->body, $this->context);
    }

    protected function defaultDescription(): ?string
    {
        return 'Sending an ABTestCraft email';
    }
}
