<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support\Helper;

use Codeception\Module;
use Codeception\TestInterface;
use Craft;
use craft\helpers\App;
use yii\db\Connection;

/**
 * Integration Helper
 *
 * Provides helper methods for integration tests that require
 * full Craft CMS context.
 */
class Integration extends Module
{
    /**
     * Craft's test bootstrap gives the database connection Yii's own schema
     * classes, not Craft's, so anything that uses Craft's (saving an element
     * on MySQL, for one) fails in tests although it works on a real site.
     * Use Craft's, as a real Craft app does.
     */
    public function _before(TestInterface $test): void
    {
        $db = Craft::$app->getDb();
        $config = App::dbConfig();
        $driver = $db->getDriverName();
        // Craft's Command adds dateCreated/dateUpdated/uid to batch inserts, which Craft's own code relies on
        $db->commandClass = \craft\db\Command::class;
        if (($db->schemaMap[$driver] ?? null) === ($config['schemaMap'][$driver] ?? null)) {
            return;
        }

        $db->schemaMap = $config['schemaMap'];
        $db->commandMap = $config['commandMap'];
        // Forget the schema object already made with the old map
        \Closure::bind(function () {
            $this->_schema = null;
        }, $db, Connection::class)();
    }

    /**
     * Get the ABTestCraft plugin instance
     */
    public function getABTestCraftPlugin(): ?\livehand\abtestcraft\ABTestCraft
    {
        return \livehand\abtestcraft\ABTestCraft::getInstance();
    }
}
