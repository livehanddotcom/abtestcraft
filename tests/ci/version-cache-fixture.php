<?php

declare(strict_types=1);

use craft\db\Query;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\VariantsService;
use livehand\abtestcraft\versioncache\VersionInvalidation;
use livehand\abtestcraft\versioncache\VersionKey;
use putyourlightson\blitz\helpers\SiteUriHelper;

// Only for a disposable, seeded phase 0 clone. The caller discards that database after the run.
if (PHP_SAPI !== 'cli' || !str_starts_with(getcwd(), '/tmp/abtc-l1/')) {
    exit(2);
}
require getcwd() . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$db = $app->getDb();
if (!preg_match('/dbname=abtc_l1_[a-z]+(?:;|$)/', $db->dsn) || $db->driverName !== 'pgsql') {
    exit(3);
}
$test = TestRecord::findOne(['handle' => 'campaignLayout']);
if (!$test || $test->id != 1) {
    exit(4);
}
$action = $argv[1];
switch ($action) {
    case 'goals':
        if (GoalRecord::find()->where(['testId' => 1])->column() === []
            || GoalRecord::find()->where(['testId' => 1])->andWhere(['<>', 'goalType', 'phone'])->exists()
        ) {
            exit(8);
        }
        $order = 1;
        foreach ([
            'page' => ['pageUrl' => '/about', 'matchType' => 'exact'],
            'download' => ['extensions' => ['pdf']],
            'form' => ['formSelector' => '#example', 'successMethod' => 'any'],
            'custom' => ['eventName' => 'sampleClick'],
        ] as $type => $config) {
            $goal = new GoalRecord();
            $goal->testId = 1;
            $goal->goalType = $type;
            $goal->config = $config;
            $goal->isEnabled = true;
            $goal->sortOrder = $order++;
            if (!$goal->save(false)) {
                exit(9);
            }
        }
        break;
    case 'remove-goals':
        foreach (GoalRecord::findAll(['testId' => 1, 'goalType' => ['page', 'download', 'form', 'custom']]) as $goal) {
            $goal->delete();
        }
        break;
    case 'breakdown':
        $counts = [];
        foreach ([DailyStatsRecord::tableName(), '{{%abtestcraft_segment_stats}}'] as $table) {
            foreach ((new Query())->from($table)->where(['testId' => 1])->all() as $row) {
                $group = [$row['date'], $row['variant'], $row['goalType'], $row['dimension'] ?? null, $row['value'] ?? null];
                foreach (['visitors', 'convertedVisitors', 'conversions', 'impressions'] as $metric) {
                    $counts[json_encode([$table, $group, $metric])] = (int)($row[$metric] ?? 0);
                }
            }
        }
        echo json_encode($counts);
        break;
    case 'stats':
        $result = [];
        foreach (['control', 'variant'] as $version) {
            $scope = ['testId' => 1, 'variant' => $version];
            $stats = (new Query())->from(DailyStatsRecord::tableName())->where($scope + ['goalType' => null]);
            foreach (['visitors', 'convertedVisitors', 'conversions', 'impressions'] as $field) {
                $result[$version][$field] = (int)$stats->sum("[[$field]]");
            }
            $result[$version]['rows'] = (int)VisitorRecord::find()->where($scope)->count();
        }
        echo json_encode($result);
        break;
    case 'copies':
        echo count(SiteUriHelper::getSiteUrisFromTags([VersionKey::tag(1)]));
        break;
    case 'refresh':
        $uris = SiteUriHelper::getSiteUrisFromTags([VersionKey::tag(1)]);
        if (!$uris || rtrim($app->sites->primarySite->getBaseUrl(), '/') !== 'http://127.0.0.1:8941') {
            exit(7);
        }
        $app->plugins->getPlugin('blitz')->refreshCache->refreshSiteUris($uris);
        $app->trigger(yii\base\Application::EVENT_AFTER_REQUEST);
        break;
    case 'clear':
        VersionInvalidation::invalidate();
        break;
    case 'control':
    case 'variant':
    case 'disabled':
    case 'target':
    case 'reset':
    case 'end':
        $share = match ($action) {
            'reset' => 50,
            'control', 'disabled' => 0,
            default => 100,
        };
        $db->createCommand()->update(VariantsService::TABLE, [
            'trafficShare' => $share,
            'disabledAt' => $action === 'disabled' ? gmdate('Y-m-d H:i:s') : null,
        ], ['testId' => 1, 'key' => 'variant'])->execute();
        $test->status = $action === 'end' ? Test::STATUS_COMPLETED : Test::STATUS_RUNNING;
        $test->targeting = $action === 'target' ? ['device' => 'mobile'] : null;
        if (!$test->save(false)) {
            exit(5);
        }
        $model = ABTestCraft::getInstance()->tests->getTestById(1);
        ABTestCraft::getInstance()->pageCache->clearTestPages($model);
        break;
    default:
        exit(6);
}
