<?php

declare(strict_types=1);

use craft\db\Query;
use craft\db\Table;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\records\TestDescendantRecord;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\versioncache\Generations;

// Synthetic page rows only in the disposable PG clone. The clone and DB must be discarded after this run.
if (PHP_SAPI !== 'cli' || getcwd() !== '/tmp/abtc-l2/site') {
    exit(2);
}
require getcwd() . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$db = $app->getDb();
if ($db->driverName !== 'pgsql' || !preg_match('/dbname=abtc_l2_local(?:;|$)/', $db->dsn)) {
    exit(3);
}
$test = ABTestCraft::getInstance()->tests->getTestById(1);
$entryId = (int)$test->controlEntryId;
$variant = (int)$test->getFirstVariant()->entryId;
$prefix = 'campaign/l2-measure-';
if (!$variant || (new Query())->from(Table::ELEMENTS_SITES)->where(['like', 'uri', $prefix])->exists()) {
    exit(4);
}
$tx = $db->beginTransaction();
try {
    $ids = $db->createCommand("SELECT nextval(pg_get_serial_sequence('elements','id')) FROM generate_series(1,2001)")
        ->queryColumn();
    foreach ([Table::ELEMENTS, Table::ENTRIES, Table::ELEMENTS_SITES] as $table) {
        $sites = $table === Table::ELEMENTS_SITES;
        $row = (new Query())->from($table)->where($sites ? ['elementId' => $entryId, 'siteId' => 1] : ['id' => $entryId])->one();
        if ($sites) {
            unset($row['id']);
            $row['content'] = null;
        }
        foreach (array_chunk($ids, 100) as $chunk) {
            $batch = [];
            foreach ($chunk as $id) {
                $copy = $row;
                $copy[$sites ? 'elementId' : 'id'] = $id;
                if (array_key_exists('uid', $copy)) {
                    $copy['uid'] = StringHelper::UUID();
                }
                if ($sites) {
                    $copy['uri'] = $prefix . $id;
                    $copy['slug'] = 'l2-measure-' . $id;
                }
                $batch[] = array_values($copy);
            }
            $db->createCommand()->batchInsert($table, array_keys($row), $batch)->execute();
        }
    }
    $db->createCommand()->batchInsert(TestDescendantRecord::tableName(),
        ['testId', 'controlEntryId', 'descendantEntryId', 'variantAncestorId', 'depth', 'siteId'],
        array_map(fn($id) => [1, $entryId, $id, $variant, 1, 1], $ids))->execute();
    $tx->commit();
} catch (Throwable $error) {
    $tx->rollBack();
    fwrite(STDERR, get_class($error) . ' code ' . $error->getCode() . PHP_EOL);
    exit(5);
}
PageCacheService::forgetTestedPages();
Generations::rotate();
PageCacheService::isTestedPageUri(1, 'campaign');
$set = $app->getCache()->get(PageCacheService::TESTED_PAGES_CACHE_KEY . '1');
echo count($set['uris']) . " candidates\n";
