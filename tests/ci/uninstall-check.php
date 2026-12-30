<?php

/**
 * Uninstalls ABTestCraft, checks that it removed all of its tables, then
 * installs it again and checks they're back, with the same columns, indexes
 * and foreign keys as before: on a site upgraded from an earlier release,
 * that's the upgraded schema matching a fresh install's.
 *
 *   php uninstall-check.php <site-dir>
 */

declare(strict_types=1);

$siteDir = $argv[1] ?? null;
if (!$siteDir || !is_file($siteDir . '/craft')) {
    fwrite(STDERR, "Usage: php uninstall-check.php <site-dir>\n");
    exit(1);
}

require $siteDir . '/bootstrap.php';
/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$expected = [
    'abtestcraft_activity',
    'abtestcraft_carts',
    'abtestcraft_daily_stats',
    'abtestcraft_goals',
    'abtestcraft_orders',
    'abtestcraft_rate_limits',
    'abtestcraft_recipients',
    'abtestcraft_segment_stats',
    'abtestcraft_share_links',
    'abtestcraft_state',
    'abtestcraft_test_descendants',
    'abtestcraft_tests',
    'abtestcraft_variants',
    'abtestcraft_visitor_goals',
    'abtestcraft_visitors',
];
$expected = array_map(static fn(string $name) => Craft::$app->getDb()->tablePrefix . $name, $expected);

$craft = function(string ...$args) use ($siteDir): void {
    $command = array_merge([PHP_BINARY, $siteDir . '/craft'], $args, ['--interactive=0']);
    passthru(implode(' ', array_map('escapeshellarg', $command)), $code);
    if ($code !== 0) {
        fwrite(STDERR, 'Failed: craft ' . implode(' ', $args) . "\n");
        exit(1);
    }
};
$tables = function(): array {
    $db = Craft::$app->getDb();
    $db->getSchema()->refresh();
    $names = array_filter($db->getSchema()->getTableNames(), fn($name) => str_contains($name, 'abtestcraft'));
    sort($names);

    return array_values($names);
};
/**
 * Every table's columns (in any order), indexes and foreign keys, by what
 * they cover rather than their names (which differ between installs)
 *
 * @return array<string, array{columns: array<string, string>, indexes: string[], foreignKeys: string[]}>
 */
$schema = function() use ($tables): array {
    $db = Craft::$app->getDb();
    $schema = [];
    foreach ($tables() as $name) {
        $table = $db->getSchema()->getTableSchema($name, true);
        $columns = [];
        foreach ($table->columns as $column) {
            $default = $column->defaultValue instanceof yii\db\Expression ? (string) $column->defaultValue : $column->defaultValue;
            $columns[$column->name] = implode(' ', array_filter([
                $column->dbType,
                $column->size !== null ? "size {$column->size}" : null,
                $column->scale !== null ? "scale {$column->scale}" : null,
                $column->unsigned ? 'unsigned' : null,
                $column->allowNull ? 'null' : 'not null',
                $column->autoIncrement ? 'auto increment' : null,
                $default !== null ? 'default ' . json_encode($default) : null,
            ]));
        }
        ksort($columns);
        $indexes = array_map(
            fn(yii\db\IndexConstraint $index) => implode(',', $index->columnNames)
                . ($index->isPrimary ? ' primary' : ($index->isUnique ? ' unique' : '')),
            $db->getSchema()->getTableIndexes($name, true),
        );
        sort($indexes);
        $foreignKeys = array_map(
            fn(yii\db\ForeignKeyConstraint $key) => implode(',', $key->columnNames)
                . ' -> ' . $key->foreignTableName . '(' . implode(',', $key->foreignColumnNames) . ')'
                . ' on delete ' . strtolower((string) $key->onDelete) . ', on update ' . strtolower((string) $key->onUpdate),
            $db->getSchema()->getTableForeignKeys($name, true),
        );
        sort($foreignKeys);
        $schema[$name] = ['columns' => $columns, 'indexes' => array_values($indexes), 'foreignKeys' => array_values($foreignKeys)];
    }

    return $schema;
};
/**
 * What's in one schema and not the other, one line each
 *
 * @return string[]
 */
$differences = function(array $before, array $after): array {
    $lines = [];
    foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $table) {
        foreach (['columns', 'indexes', 'foreignKeys'] as $part) {
            $was = $before[$table][$part] ?? [];
            $now = $after[$table][$part] ?? [];
            if ($part === 'columns') {
                foreach (array_unique([...array_keys($was), ...array_keys($now)]) as $column) {
                    if (($was[$column] ?? null) !== ($now[$column] ?? null)) {
                        $lines[] = "{$table}.{$column}: before " . ($was[$column] ?? 'missing') . '; fresh ' . ($now[$column] ?? 'missing');
                    }
                }
                continue;
            }
            foreach (array_diff($was, $now) as $item) {
                $lines[] = "{$table} {$part}: {$item} only before";
            }
            foreach (array_diff($now, $was) as $item) {
                $lines[] = "{$table} {$part}: {$item} only in the fresh install";
            }
        }
    }

    return $lines;
};
$installed = fn(): bool => (bool) (new craft\db\Query())->from('{{%plugins}}')->where(['handle' => 'abtestcraft'])->exists();

$failures = 0;
$check = function(bool $ok, string $what) use (&$failures): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    $failures += $ok ? 0 : 1;
};

$check($tables() === $expected, 'Installed: ' . implode(', ', $tables()));
$before = $schema();

// The dashboard widget on the admin's dashboard, and a job waiting in the queue
$admin = craft\elements\User::find()->admin()->status(null)->one();
Craft::$app->getUser()->setIdentity($admin);
$widget = Craft::$app->getDashboard()->createWidget(['type' => livehand\abtestcraft\widgets\TestsWidget::class]);
$check(Craft::$app->getDashboard()->saveWidget($widget), 'Added the A/B Tests widget to the dashboard');
Craft::$app->getQueue()->push(new livehand\abtestcraft\jobs\RebuildCascadeJob(['testId' => 1]));
$widgets = fn(): int => (int) (new craft\db\Query())->from('{{%widgets}}')
    ->where(['type' => 'livehand\abtestcraft\widgets\TestsWidget'])->count();
$jobs = fn(): int => count(array_filter(
    Craft::$app->getQueue()->getJobInfo(),
    fn(array $info) => str_contains((string) $info['description'], 'cascade')
));
$check($widgets() >= 1 && $jobs() >= 1, 'A widget and a queued job to begin with');

// While tested pages are kept ready, every change to the site is noted in a table of the plugin's
$plugin = Craft::$app->getPlugins()->getPlugin('abtestcraft');
$check(Craft::$app->getPlugins()->savePluginSettings($plugin, ['versionCache' => true]), 'Tested pages are kept ready');
Craft::$app->getProjectConfig()->saveModifiedConfigData();
$errors = fn(): int => array_sum(array_map(
    fn(string $file) => substr_count((string) file_get_contents($file), '[abtestcraft.ERROR]'),
    glob($siteDir . '/storage/logs/abtestcraft-*.log') ?: [],
));
$errorsBefore = $errors();

$craft('plugin/uninstall', 'abtestcraft');
$check($errors() === $errorsBefore, 'Uninstalling logs no error');
$check($tables() === [], 'Uninstalling removes every table' . ($tables() ? ' (left: ' . implode(', ', $tables()) . ')' : ''));
$check(!$installed(), 'Uninstalling removes the plugin record');
$check($widgets() === 0, 'Uninstalling removes the dashboard widget (it would show as a missing widget)');
$check($jobs() === 0, 'Uninstalling removes the plugin\'s queued jobs (they could only fail)');

$craft('plugin/install', 'abtestcraft');
$check($tables() === $expected, 'Installing again creates every table');
$check($installed(), 'Installed again');
$changes = $differences($before, $schema());
$check($changes === [], 'Installing again gives the same columns, indexes and foreign keys as before');
foreach ($changes as $change) {
    echo "          {$change}\n";
}

// Tables left by an earlier install (one that failed part way on MySQL, which
// can't roll back creating tables, or the plugin removed without uninstalling it)
$forget = fn() => Craft::$app->getDb()->createCommand()->delete('{{%plugins}}', ['handle' => 'abtestcraft'])->execute();
$forget();
$craft('plugin/install', 'abtestcraft');
$check($installed() && $tables() === $expected && $differences($before, $schema()) === [], 'Installing over empty leftover tables works');

$now = craft\helpers\Db::prepareDateForDb(new DateTime());
Craft::$app->getDb()->createCommand()->insert('{{%abtestcraft_tests}}', [
    'siteId' => Craft::$app->getSites()->getPrimarySite()->id, 'name' => 'Left behind', 'handle' => 'leftbehind',
    'status' => 'completed', 'controlEntryId' => (int) (new craft\db\Query())->select(['id'])->from('{{%entries}}')->scalar(),
    'goalType' => 'phone', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => craft\helpers\StringHelper::UUID(),
])->execute();
$forget();
$command = array_map('escapeshellarg', [PHP_BINARY, $siteDir . '/craft', 'plugin/install', 'abtestcraft', '--interactive=0']);
exec(implode(' ', $command) . ' 2>&1', $output, $code);
$output = implode("\n", $output);
$check(
    !$installed() && str_contains($output, 'still in the database, with 1 test(s)'),
    'Installing over leftover tables with tests in them stops and says why'
);
$check(
    $tables() === $expected && (new craft\db\Query())->from('{{%abtestcraft_tests}}')->where(['handle' => 'leftbehind'])->exists(),
    'Those tables and their test are kept'
);
// Back to installed, for anything after this
Craft::$app->getDb()->createCommand()->delete('{{%abtestcraft_tests}}', ['handle' => 'leftbehind'])->execute();
$craft('plugin/install', 'abtestcraft');
$check($installed(), 'Installed again after removing the leftover test');

if ($failures) {
    fwrite(STDERR, "{$failures} uninstall check(s) failed\n");
    exit(1);
}
echo "Uninstall check passed\n";
