<?php

/**
 * Pages and tests for tests/cloudflare/site.test.mjs, on a disposable site with Blitz (file storage).
 *
 *   php fixture.php <site root> setup            A tested page, one below it, the home page (a test each), a goal page
 *   php fixture.php <site root> count <test id>  Its visitors, views and converted visitors, per version
 *   php fixture.php <site root> settings <JSON>  The plugin's settings, for every request from now on
 *   php fixture.php <site root> <change> <test id>  save, edit (the variant's title), pause, start, end
 *   php fixture.php <site root> forget           The check's results
 *   php fixture.php <site root> check <address>  Runs the check now
 *   php fixture.php <site root> purge <test id>  The addresses a purger of Cloudflare is given for the test's copies
 *   php fixture.php <site root> finish           Every test it made goes to the trash, and the settings are the site's
 */

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeCopies;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\versioncache\VersionKey;
use putyourlightson\blitz\helpers\SiteUriHelper;

[, $root, $mode] = array_pad($argv, 3, '');
$root = rtrim($root, '/');
$fail = static function (string $what): never {
    fwrite(STDERR, "fixture: {$what}\n");
    exit(1);
};
// Craft can print too (its random garbage collection does), so the result has a line of its own
$result = static function (mixed $data): never {
    echo "\nfixture-result:" . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
};

$settings = "{$root}/storage/abtestcraft-copies.json";
$file = "{$root}/config/abtestcraft.php";
$config = "<?php // tests/cloudflare/fixture.php\nreturn json_decode(file_get_contents('{$settings}'), true);\n";
$isOurs = is_file($file) && file_get_contents($file) === $config;
if ($mode === 'settings') {
    if (is_file($file) && !$isOurs) {
        $fail("{$file} isn't this fixture's");
    }
    file_put_contents("{$settings}.new", json_encode(json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR)));
    rename("{$settings}.new", $settings);
    file_put_contents($file, $config);
    $result(true);
}

require $root . '/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$plugin = ABTestCraft::getInstance();
$elements = Craft::$app->getElements();

if ($mode === 'count') {
    $counts = [];
    foreach ((new Query())->from('{{%abtestcraft_daily_stats}}')->where(['testId' => (int) $argv[3]])->all() as $row) {
        $counts[$row['variant']] ??= ['visitors' => 0, 'impressions' => 0];
        if ($row['goalType'] === null) {
            $counts[$row['variant']]['visitors'] += (int) $row['visitors'];
            $counts[$row['variant']]['impressions'] += (int) $row['impressions'];
        } else {
            $counts[$row['variant']][$row['goalType']] = ($counts[$row['variant']][$row['goalType']] ?? 0)
                + (int) $row['convertedVisitors'];
        }
    }
    $result($counts);
}
if ($mode === 'forget') {
    $plugin->edgeCheck->forget();
    $result(true);
}
if ($mode === 'check') {
    $result(['reason' => $plugin->edgeCheck->run($argv[3])] + (array) $plugin->edgeCheck->last($argv[3]));
}
if ($mode === 'purge') {
    $uris = SiteUriHelper::getSiteUrisFromTags([VersionKey::tag((int) $argv[3])]);
    $result(SiteUriHelper::getUrlsFromSiteUris(EdgeCopies::purged($uris)));
}
if ($mode === 'finish') {
    // Also those of a run that was stopped halfway: a running test keeps other tests off its page
    foreach ($plugin->tests->getAllTests() as $test) {
        if (preg_match('/^copies(tested|below|home)\d{6}$/D', $test->handle) === 1) {
            $plugin->tests->deleteTest($test) || $fail("delete {$test->handle}");
        }
    }
    $isOurs && unlink($file);
    $result(true);
}

$admin = User::find()->admin()->status(null)->one() ?? $fail('no admin user');
Craft::$app->getUser()->setIdentity($admin);
$variantOf = static fn(Test $test): Entry => Entry::find()->draftId($test->getVariants()[0]->draftId)->status(null)->one();

if ($mode !== 'setup') {
    $test = $plugin->tests->getTestById((int) ($argv[3] ?? 0)) ?? $fail('no such test');
    if ($mode === 'edit') {
        $draft = $variantOf($test);
        $draft->title .= '!';
        $elements->saveElement($draft) || $fail('draft: ' . json_encode($draft->getErrors()));
    } else {
        $done = match ($mode) {
            'save' => $plugin->tests->saveTest($test),
            'pause' => $plugin->tests->pauseTest($test),
            'start' => $plugin->tests->startTest($test),
            'end' => $plugin->tests->completeTest($test),
            default => $fail('unknown command'),
        };
        $done === true || $fail("{$mode}: " . json_encode([$done, $test->getErrors()]));
    }
    // What a request does as it ends: Blitz clears what the change concerns
    Craft::$app->trigger(yii\base\Application::EVENT_AFTER_REQUEST);
    $result(true);
}

$section = Craft::$app->getEntries()->getSectionByHandle('pages') ?? $fail('no Pages section (run seed.php)');
$run = date('His');
$page = static function (string $title, ?string $uri = null) use ($section, $admin, $elements, $fail): Entry {
    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => $title]);
    $entry->setAuthorIds([$admin->id]);
    $elements->saveElement($entry) || $fail("page {$title}: " . json_encode($entry->getErrors()));
    if ($uri !== null) {
        // The section's own URI format has one shape only
        Db::delete('{{%elements_sites}}', ['and', ['uri' => $uri], ['not', ['elementId' => $entry->id]]]);
        Db::update('{{%elements_sites}}', ['uri' => $uri], ['elementId' => $entry->id]);
        $entry = Entry::find()->id($entry->id)->one();
    }

    return $entry;
};
$goal = $page("Copies goal {$run}");
$path = static fn(Entry $e): string => (string) parse_url((string) $e->getUrl(), PHP_URL_PATH) ?: '/';
$out = ['goal' => $path($goal), 'plain' => $path($page("Copies plain {$run}"))];
$pages = ['tested' => "copies-{$run}", 'below' => "copies-{$run}/team", 'home' => Entry::HOMEPAGE_URI];
foreach ($pages as $which => $uri) {
    $entry = $page("Copies {$which} {$run}", $uri);
    $test = new Test([
        'siteId' => $entry->siteId,
        'name' => "Copies {$which} {$run}",
        'handle' => "copies{$which}{$run}",
        'controlEntryId' => $entry->id,
        'variantType' => Test::VARIANT_TYPE_DRAFT,
    ]);
    $test->setVariants([
        new Variant(['key' => 'variant', 'sortOrder' => 0, 'trafficShare' => 50, 'createDraft' => true]),
    ]);
    $plugin->tests->saveTest($test) || $fail('test: ' . json_encode($test->getErrors()));
    $plugin->goals->saveGoalsForTest($test, [
        ['goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => []],
        [
            'goalType' => Goal::TYPE_PAGE,
            'isEnabled' => true,
            'config' => ['pageUrl' => $path($goal), 'matchType' => Goal::MATCH_EXACT],
        ],
    ]);
    $draft = $variantOf($plugin->tests->getTestById($test->id));
    $draft->title = "{$entry->title} (B)";
    $elements->saveElement($draft) || $fail('draft: ' . json_encode($draft->getErrors()));
    $started = $plugin->tests->startTest($plugin->tests->getTestById($test->id));
    $started === true || $fail("start: {$started}");
    $out[$which] = [
        'id' => (int) $test->id,
        'path' => $path($entry),
        'address' => EdgeCopies::address((int) $entry->siteId, $uri === Entry::HOMEPAGE_URI ? '' : $uri),
        'titles' => ['control' => $entry->title, 'variant' => $draft->title],
    ];
}
$result($out);
