<?php

declare(strict_types=1);

namespace livehand\abtestcraft\console\controllers;

use craft\console\Controller;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\EdgeSync;
use yii\console\ExitCode;

/**
 * Sets up Cloudflare for serving test visitors (edge delivery)
 */
class CloudflareController extends Controller
{
    /**
     * Connect this site to Cloudflare with ABTESTCRAFT_CLOUDFLARE_TOKEN, and set up the Worker and its routes.
     */
    public function actionConnect(): int
    {
        return $this->report(static fn(EdgeSync $sync) => $sync->connect());
    }

    /**
     * Bring the Worker and its routes in step with the running tests now. Useful after a deploy.
     */
    public function actionSync(): int
    {
        return $this->report(static fn(EdgeSync $sync) => $sync->sync(true));
    }

    /**
     * Remove the Worker and its routes from Cloudflare.
     */
    public function actionDisconnect(): int
    {
        return $this->report(static fn(EdgeSync $sync) => $sync->disconnect());
    }

    /**
     * Show the connection to Cloudflare.
     */
    public function actionStatus(): int
    {
        $this->stdout((EdgeSync::summary() ?: 'Not connected to Cloudflare.') . "\n");
        return ExitCode::OK;
    }

    /** @param \Closure(EdgeSync): list<string> $work */
    private function report(\Closure $work): int
    {
        try {
            foreach ($work(new EdgeSync(ABTestCraft::getInstance())) as $line) {
                $this->stdout("$line\n");
            }
            return ExitCode::OK;
        } catch (CloudflareException $e) {
            $this->stderr($e->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }
}
