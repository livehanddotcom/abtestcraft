<?php

/**
 * Pages and tests for the *.test.mjs here, on a disposable site built by tests/ci/setup-site.sh.
 *
 *   php fixture.php <site root> settings <JSON>  The plugin's settings, for every request from now on, and under "env"
 *                                                what's in the site's environment
 *   php fixture.php <site root> setup            A tested page, one below it, the home page (a test each), a goal page.
 *                                                Connects the site to Cloudflare, and gives the rules it needs there
 *                                                ("setup alone": it doesn't)
 *   php fixture.php <site root> later <seconds>  Ready pages and copies go by a clock that's this much further on.
 *                                                "next": a minute after a full or half hour, when they're made again
 *   php fixture.php <site root> extras <Twig>    What's on every page from now on, near its end ("": nothing)
 *   php fixture.php <site root> connect|disconnect   (connect gives the rules, too)
 *   php fixture.php <site root> count <test id>  Its visitors, views and converted visitors, per version
 *   php fixture.php <site root> <change> <test id>  save, edit (the variant's title), pause, start, end
 *   php fixture.php <site root> forget           The check's results
 *   php fixture.php <site root> check <address>  Runs the check now
 *   php fixture.php <site root> report           What "Get help" says about ready pages
 *   php fixture.php <site root> enter            A link that signs its visitor in as an administrator, once
 *   php fixture.php <site root> finish           Every test it made goes to the trash, its pages are deleted, and the
 *                                                settings are the site's ("Keep tested pages ready", which connecting
 *                                                switches on, is off)
 *
 * With STAND_IN=<proxy.mjs's address> in the environment, the site also asks that one whatever it asks Cloudflare.
 */

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Address;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\PageList;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\readypages\Report;
use livehand\abtestcraft\readypages\SitesTurn;
use livehand\abtestcraft\services\TrackingService;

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

$tests = dirname(__DIR__);
$settings = "{$root}/storage/abtestcraft-copies.json";
$clock = "{$tests}/_output/later";
$files = [
    // The site as the integration tests visit it: without dev mode, and with a clock that can be moved
    "{$root}/config/abtestcraft.php" => "<?php // tests/cloudflare/fixture.php\n\$cache = [];\n"
        . "require_once '{$tests}/_support/site/ready-pages.php';\n"
        . "\$settings = json_decode(file_get_contents('{$settings}'), true);\n"
        . "foreach (\$settings['env'] ?? [] as \$name => \$value) {\n    putenv(\"{\$name}={\$value}\");\n}\n"
        . "unset(\$settings['env']);\nreturn \$settings;\n",
];
if (is_dir("{$root}/vendor/putyourlightson/craft-blitz")) {
    // Where Blitz is installed, it stores every page it may
    $files["{$root}/config/blitz.php"] = "<?php // tests/cloudflare/fixture.php\n"
        . "return ['cachingEnabled' => true, 'includedUriPatterns' => [['siteId' => '', 'uriPattern' => '.*']]];\n";
}
if (getenv('STAND_IN')) {
    $files["{$root}/config/guzzle.php"] = "<?php // tests/cloudflare/fixture.php\n"
        . "return (require '{$tests}/cloudflare/guzzle.php')('" . getenv('STAND_IN') . "');\n";
}
$isOurs = static fn(string $file): bool => is_file($file) && file_get_contents($file) === $files[$file];
$later = static function (string $what) use ($clock): void {
    $shift = (int) @file_get_contents($clock);
    $shift += $what === 'next' ? 1860 - (time() + $shift) % 1800 : (int) $what;
    is_dir(dirname($clock)) || mkdir(dirname($clock));
    file_put_contents($clock, $shift);
};
if ($mode === 'settings') {
    file_put_contents("{$settings}.new", json_encode(json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR)));
    rename("{$settings}.new", $settings);
    foreach ($files as $file => $text) {
        !is_file($file) || $isOurs($file) || $fail("{$file} isn't this fixture's");
        file_put_contents($file, $text);
    }
    $result(true);
}
if ($mode === 'later') {
    $later($argv[3]);
    $result(true);
}
$extras = "{$root}/templates/_extras.twig";
$note = "{# tests/cloudflare/fixture.php #}\n";
$showExtras = static function (string $twig) use ($extras, $note, $fail): void {
    $isOurs = !is_file($extras) || str_starts_with((string) file_get_contents($extras), $note);
    $isOurs || $fail("{$extras} isn't this fixture's");
    // (Twig only sees a change in a later second than the one it last read the template in)
    $at = max(time(), (int) @filemtime($extras)) + 1;
    file_put_contents($extras, $note . $twig);
    touch($extras, $at);
};
if ($mode === 'extras') {
    $showExtras($argv[3]);
    $result(true);
}

require $root . '/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$plugin = ABTestCraft::getInstance();
$elements = Craft::$app->getElements();
$host = Address::host((string) Craft::$app->getSites()->getPrimarySite()->getBaseUrl());

if ($mode === 'count') {
    $counts = [];
    foreach ((new Query())->from('{{%abtestcraft_daily_stats}}')->where(['testId' => (int) $argv[3]])->all() as $row) {
        $counts[$row['variant']] ??= ['visitors' => 0, 'impressions' => 0];
        if ($row['goalType'] === null) {
            $counts[$row['variant']]['visitors'] += (int) $row['visitors'];
            $counts[$row['variant']]['impressions'] += (int) $row['impressions'];
        } elseif ($row['goalType'] === TrackingService::MISSED) {
            // (Of its visitors, those it only knew of later)
            $counts[$row['variant']]['missed'] = ($counts[$row['variant']]['missed'] ?? 0) + (int) $row['visitors'];
        } else {
            $counts[$row['variant']][$row['goalType']] = ($counts[$row['variant']][$row['goalType']] ?? 0)
                + (int) $row['convertedVisitors'];
        }
    }
    $result($counts);
}
// As the button does, besides telling Cloudflare
$connect = static function () use ($host): array {
    Connection::begin($host);
    Connection::setPages($host, PageList::of($host));

    return Setup::rules([$host => Connection::pages($host)['paths']]);
};
if ($mode === 'connect') {
    $result($connect());
}
if ($mode === 'disconnect') {
    Connection::end($host);
    $result(true);
}
if ($mode === 'forget') {
    $plugin->cloudflareCheck->forget();
    $result(true);
}
if ($mode === 'check') {
    $result(['result' => $plugin->cloudflareCheck->run($argv[3])] + (array) $plugin->cloudflareCheck->last($argv[3]));
}
if ($mode === 'report') {
    $result(Report::lines(null, false));
}
if ($mode === 'finish') {
    // Also those of a run that was stopped halfway: a running test keeps other tests off its page
    foreach ($plugin->tests->getAllTests() as $test) {
        if (preg_match('/^copies(tested|below|home)\d{6}$/D', $test->handle) === 1) {
            $plugin->tests->deleteTest($test) || $fail("delete {$test->handle}");
        }
    }
    foreach (Entry::find()->section('pages')->title('Copies *')->status(null)->all() as $entry) {
        if (preg_match('/^Copies (goal|plain|tested|below|home) \d{6}$/D', (string) $entry->title) === 1) {
            $elements->deleteElement($entry, true) || $fail("delete {$entry->title}");
        }
    }
    Connection::end($host);
    $plugin->cloudflareCheck->forget();
    if (Craft::$app->getProjectConfig()->get('plugins.abtestcraft.settings.versionCache')) {
        Craft::$app->getProjectConfig()->set('plugins.abtestcraft.settings.versionCache', false);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
    foreach (array_filter(array_keys($files), $isOurs) as $file) {
        unlink($file);
    }
    if (is_file($extras)) {
        $showExtras('');
        unlink($extras);
    }
    @unlink($settings);
    @unlink($clock);
    $result(true);
}

$admin = User::find()->admin()->status(null)->one() ?? $fail('no admin user');
if ($mode === 'enter') {
    $route = ['users/impersonate-with-token', ['userId' => $admin->id, 'prevUserId' => $admin->id]];
    $token = Craft::$app->getTokens()->createToken($route, 1, new DateTime('+1 hour')) ?: $fail('no token');
    $result(UrlHelper::urlWithToken(UrlHelper::cpUrl(), $token));
}
Craft::$app->getUser()->setIdentity($admin);
$variantOf = static fn(Test $test): Entry => Entry::find()->draftId($test->getVariants()[0]->draftId)->status(null)->one();
// What a request does as it ends: what the change concerns isn't ready any more
$end = static function (): void {
    SitesTurn::isOver();
    Craft::$app->trigger(yii\base\Application::EVENT_AFTER_REQUEST);
};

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
    $end();
    $result(true);
}

// (So that the tests go the same whenever they run)
$later('next');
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
        'address' => Address::ofPage((int) $entry->siteId, $uri === Entry::HOMEPAGE_URI ? '' : $uri),
        'titles' => ['control' => $entry->title, 'variant' => $draft->title],
    ];
}
$end();
$result($out + (($argv[3] ?? '') === 'alone' ? [] : ['rules' => $connect()]));
