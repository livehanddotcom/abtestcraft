<?php

/**
 * For the Commerce job: a site that had Commerce and lost it. Records a
 * running test judged on revenue (orders, buyers, a linked cart), uninstalls
 * Commerce and removes it with Composer (so its classes are gone too), then,
 * in a new process, checks that the test still runs and its revenue results
 * are kept:
 *
 *   php commerce-uninstall-check.php <site-dir>
 *
 * Needs the site served at its URL (the front-end check requests a page).
 */

declare(strict_types=1);

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;

[$script, $siteDir, $step] = array_pad($argv, 3, 'before');
if (!$siteDir || !is_file($siteDir . '/bootstrap.php')) {
    fwrite(STDERR, "Usage: php commerce-uninstall-check.php <site-dir>\n");
    exit(1);
}

require $siteDir . '/bootstrap.php';
/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

const HANDLE = 'commercegone';
const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

$failures = 0;
$check = function(bool $ok, string $what) use (&$failures): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    $failures += $ok ? 0 : 1;
};
$run = function(array $command, ?string &$output = null) use ($siteDir): int {
    $line = implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1';
    exec('cd ' . escapeshellarg($siteDir) . ' && ' . $line, $lines, $code);
    $output = implode("\n", $lines);

    return $code;
};

if ($step === 'before') {
    $check(Craft::$app->getPlugins()->isPluginEnabled('commerce'), 'Commerce is installed to begin with');
    record();

    $code = $run([PHP_BINARY, 'craft', 'plugin/uninstall', 'commerce', '--interactive=0'], $output);
    $check($code === 0, 'Commerce uninstalled' . ($code ? ": {$output}" : ''));
    $code = $run(['composer', 'remove', 'craftcms/commerce', '--no-interaction', '--no-progress'], $output);
    $check($code === 0, 'Commerce removed with Composer' . ($code ? ": {$output}" : ''));

    // The rest in a new process, without Commerce's classes
    passthru(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, $siteDir, 'after'])), $code);
    $failures += $code === 0 ? 0 : 1;
} else {
    after($check, $run);
}

if ($failures) {
    fwrite(STDERR, "Commerce uninstall check ({$step}) failed\n");
    exit(1);
}
echo "Commerce uninstall check ({$step}) passed\n";

// ========================================
// Steps
// ========================================

/**
 * A running test judged on revenue per visitor, with two buyers' orders, a
 * linked cart and its daily stats (as the plugin records them)
 */
function record(): void
{
    $db = Craft::$app->getDb();
    $now = Db::prepareDateForDb(new DateTime());
    // The pages themselves, not a draft of one a test suite left behind with the same slug (Postgres returns
    // rows in no fixed order, so the draft came first now and then: the check's test then had no variant, R15-X)
    $pageId = fn(string $slug): int => (int) (new Query())->select(['e.id'])
        ->from(['e' => '{{%elements}}'])
        ->innerJoin(['es' => '{{%elements_sites}}'], '[[es.elementId]] = [[e.id]]')
        ->where(['es.slug' => $slug, 'e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
        ->orderBy(['e.id' => SORT_ASC])
        ->scalar();
    $page = $pageId('upgrade-original');
    $variantPage = $pageId('upgrade-variant');
    if (!$page || !$variantPage) {
        fwrite(STDERR, "The upgrade pages are missing (tests/ci/seed.php)\n");
        exit(1);
    }

    $db->createCommand()->insert('{{%abtestcraft_tests}}', [
        'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        'name' => 'Commerce gone',
        'handle' => HANDLE,
        'status' => 'running',
        'controlEntryId' => $page,
        'goalType' => 'phone',
        'primaryGoalType' => 'purchase',
        'goalScope' => 'any',
        'startedAt' => Db::prepareDateForDb(new DateTime('-3 days')),
        'dateCreated' => Db::prepareDateForDb(new DateTime('-4 days')),
        'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ])->execute();
    $testId = (int) $db->getLastInsertID();
    $rows = [
        ['{{%abtestcraft_variants}}', ['key' => 'variant', 'sortOrder' => 0, 'entryId' => $variantPage, 'trafficShare' => 50]],
        ['{{%abtestcraft_goals}}', ['goalType' => 'purchase', 'isEnabled' => true, 'config' => '{"judgeOn":"revenue"}', 'sortOrder' => 0]],
        ['{{%abtestcraft_goals}}', ['goalType' => 'addToCart', 'isEnabled' => true, 'config' => '[]', 'sortOrder' => 1]],
    ];
    $date = (new DateTime('-1 day'))->format('Y-m-d');
    foreach (['control' => [100, 1, 40.0], 'variant' => [100, 1, 60.0]] as $variant => [$visitors, $buyers, $amount]) {
        $visitorId = StringHelper::UUID();
        $rows[] = ['{{%abtestcraft_visitors}}', ['visitorId' => $visitorId, 'variant' => $variant, 'converted' => true]];
        $rows[] = ['{{%abtestcraft_orders}}', [
            'orderId' => null, 'visitorId' => $visitorId, 'variant' => $variant, 'currency' => 'USD',
            'dateOrdered' => Db::prepareDateForDb(new DateTime('-1 day')), 'amountNet' => $amount, 'amountTotal' => $amount + 5,
            'countsAsPurchase' => true,
        ]];
        foreach ([null, 'purchase'] as $goalType) {
            $rows[] = ['{{%abtestcraft_daily_stats}}', [
                'date' => $date, 'variant' => $variant, 'goalType' => $goalType,
                'visitors' => $visitors, 'convertedVisitors' => $buyers, 'impressions' => $visitors, 'conversions' => $buyers,
            ]];
        }
    }
    foreach ($rows as [$table, $columns]) {
        $columns += ['testId' => $testId, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()];
        $schema = $db->getSchema()->getTableSchema($table);
        $db->createCommand()->insert($table, array_intersect_key($columns, array_flip($schema->getColumnNames())))->execute();
    }
    // A cart still linked to a visitor (an order Commerce took with it)
    $db->createCommand()->insert('{{%abtestcraft_carts}}', [
        'orderId' => 999999, 'visitorId' => StringHelper::UUID(), 'dateCreated' => $now, 'dateUpdated' => $now,
        'uid' => StringHelper::UUID(),
    ])->execute();
    echo "Recorded a test judged on revenue with two buyers\n";
}

function after(callable $check, callable $run): void
{
    $plugin = livehand\abtestcraft\ABTestCraft::getInstance();
    $check(!class_exists(\craft\commerce\Plugin::class), 'Commerce\'s classes are gone');
    $check(!$plugin->commerce->isCommerceInstalled(), 'The plugin knows Commerce isn\'t installed');

    $test = $plugin->tests->getTestByHandle(HANDLE);
    $check($test !== null && $test->isRunning(), 'The test is still running');
    if ($test === null) {
        return;
    }
    $check(
        array_map(fn($goal) => $goal->goalType, $test->getGoals()) === ['purchase', 'addToCart'],
        'Its Purchases and Added to cart goals are kept',
    );

    $stats = $plugin->stats->getTestStats($test);
    $revenue = $stats['revenue'] ?? null;
    $check(
        $revenue !== null && ($revenue['currency'] ?? null) === 'USD'
            && abs((float) ($revenue['versions']['variant']['revenue'] ?? 0) - 60.0) < 0.01,
        'Its revenue results are kept: ' . json_encode([
            'currency' => $revenue['currency'] ?? null,
            'variant' => $revenue['versions']['variant']['revenue'] ?? null,
        ]),
    );
    $check(str_contains($plugin->diagnostics->build($test), '- not installed'), 'Diagnostics say Commerce isn\'t installed');

    $code = $run([PHP_BINARY, 'craft', 'abtestcraft/tests/stats', HANDLE], $output);
    $check($code === 0 && str_contains($output, 'Buyers'), 'Console stats still show the buyers' . ($code ? ": {$output}" : ''));
    $code = $run([PHP_BINARY, 'craft', 'abtestcraft/tests/export', HANDLE], $output);
    $check($code === 0, 'The CSV export still works' . ($code ? ": {$output}" : ''));

    // A visitor still gets a version of the page
    $url = rtrim((string) Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/') . '/pages/upgrade-original';
    $curl = curl_init($url);
    $cookies = [];
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => BROWSER,
        CURLOPT_HEADERFUNCTION => function($curl, string $line) use (&$cookies): int {
            if (preg_match('/^set-cookie:\s*([^=;]+)=([^;]*)/i', $line, $m)) {
                $cookies[urldecode($m[1])] = urldecode($m[2]);
            }
            return strlen($line);
        },
    ]);
    curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    // The version, then a dot and a code for the test
    $version = explode('.', $cookies['_abtestcraft_' . $test->siteId . '_' . HANDLE] ?? '')[0];
    $check($status === 200 && in_array($version, ['control', 'variant'], true), "The page still assigns visitors (HTTP {$status}, {$version})");
    if (!in_array($version, ['control', 'variant'], true)) {
        // Why not: the cookies sent, and what Craft logged
        fwrite(STDERR, '    cookies: ' . json_encode(array_keys($cookies)) . "\n");
        foreach (glob(Craft::getAlias('@storage/logs') . '/web*.log') ?: [] as $log) {
            foreach (array_slice(file($log) ?: [], -400) as $line) {
                if (preg_match('/abtestcraft|\.(ERROR|WARNING)/i', $line)) {
                    fwrite(STDERR, '    ' . substr(trim($line), 0, 600) . "\n");
                }
            }
        }
    }

    // Clean up, so the uninstall check starts from the tables alone
    $db = Craft::$app->getDb();
    $db->createCommand()->delete('{{%abtestcraft_tests}}', ['id' => $test->id])->execute();
    $db->createCommand()->delete('{{%abtestcraft_carts}}', ['orderId' => 999999])->execute();
    $check(!(new Query())->from('{{%abtestcraft_orders}}')->where(['testId' => $test->id])->exists(), 'Deleting the test deletes its orders');
}
