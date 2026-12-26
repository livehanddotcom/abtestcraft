<?php

declare(strict_types=1);

namespace livehand\abtestcraft\jobs;

use Craft;
use craft\queue\BaseJob;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\services\CascadeService;

/**
 * Queue job for rebuilding cascade descendant mappings asynchronously
 * Used when a test has more than 50 descendants to avoid timeouts
 */
class RebuildCascadeJob extends BaseJob
{
    /**
     * @var int The test ID to rebuild descendants for
     */
    public int $testId;

    /**
     * @var bool Clear the test's page cache after rebuilding. Set when a test
     * starts: child pages only count as "under test" once mapped, so Blitz may
     * have cached some of them while this job waited in the queue.
     */
    public bool $clearPageCache = false;

    /**
     * Execute the job
     */
    public function execute($queue): void
    {
        if (!Craft::$app->getPlugins()->isPluginEnabled('abtestcraft')) {
            // Switched off while this waited (R43-J-1): switching it on maps every test's child pages again
            return;
        }
        // Started: pages saved from now on may come after this run reads the structure, so they queue another
        ABTestCraft::getInstance()->state->set(CascadeService::QUEUED_REBUILD_KEY . $this->testId, '');
        $test = ABTestCraft::getInstance()->tests->getTestById($this->testId);

        if (!$test) {
            Craft::warning(
                "RebuildCascadeJob: Test {$this->testId} not found, skipping",
                __METHOD__
            );
            return;
        }

        $result = ABTestCraft::getInstance()->cascade->doRebuildDescendants($test);

        $live = !$test->isTrashed() && ($test->isRunning() || $test->isServingWinner());
        if ($result && $this->clearPageCache && $live) {
            ABTestCraft::getInstance()->pageCache->clearTestPages($test);
        }

        if ($result) {
            Craft::info(
                "RebuildCascadeJob: Successfully rebuilt descendants for test '{$test->handle}'",
                __METHOD__
            );
        } else {
            Craft::error(
                "RebuildCascadeJob: Failed to rebuild descendants for test '{$test->handle}'",
                __METHOD__
            );
        }
    }

    /**
     * Get the job description for the queue manager
     */
    protected function defaultDescription(): ?string
    {
        // (not translated: Craft's queue asks for it while ABTestCraft is switched off too, R44-R-1)
        return 'Rebuilding A/B test cascade mappings';
    }
}
