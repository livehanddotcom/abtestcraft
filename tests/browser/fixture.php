<?php

/**
 * Fixture for the real-browser check (tests/browser/chrome-check.js), on a site
 * built by tests/ci/setup-site.sh.
 *
 *   php fixture.php <site root> setup
 *       Creates four pages (tested, goal, plain, second), a running 50/50 draft
 *       test on the tested page with Phone Clicks, Page Visits and form goals, one
 *       on the second with Phone Clicks counted on that page only, and a static
 *       page whose speculation rules prefetch the tested page. Prints them as JSON.
 *   php fixture.php <site root> count <test id>
 *       Prints the test's visitors, impressions and converted visitors per goal.
 */

use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

$root = rtrim($argv[1] ?? '', '/');
$mode = $argv[2] ?? '';
require $root . '/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

// Craft can print too (its random garbage collection does, as it starts or as it ends), so the result has a line of its
// own, which chrome-check.js looks for
$result = static function (array $data): void {
    echo "\nfixture-result:" . json_encode($data, JSON_THROW_ON_ERROR) . "\n";
};

$fail = static function (string $what): never {
    fwrite(STDERR, "fixture: {$what}\n");
    exit(1);
};

if ($mode === 'count') {
    $id = (int) ($argv[3] ?? 0);
    $rows = fn() => (new Query())->from('{{%abtestcraft_daily_stats}}')->where(['testId' => $id]);
    $out = [
        'visitors' => (int) $rows()->andWhere(['goalType' => null])->sum('[[visitors]]'),
        'impressions' => (int) $rows()->andWhere(['goalType' => null])->sum('[[impressions]]'),
    ];
    $goals = $rows()->andWhere(['not', ['goalType' => null]])
        ->select(['goalType', 'converted' => 'SUM([[convertedVisitors]])'])->groupBy('goalType')->all();
    foreach ($goals as $row) {
        $out[$row['goalType']] = (int) $row['converted'];
    }
    $result($out);
    exit(0);
}
if ($mode !== 'setup') {
    $fail('usage: fixture.php <site root> setup|count <test id>');
}

$plugin = ABTestCraft::getInstance();
$admin = User::find()->admin()->status(null)->one() ?? $fail('no admin user');
Craft::$app->getUser()->setIdentity($admin);
$section = Craft::$app->getEntries()->getSectionByHandle('pages') ?? $fail('no Pages section (run seed.php)');
$run = date('His');

$page = static function (string $title) use ($section, $admin, $fail): Entry {
    $entry = new Entry(['sectionId' => $section->id, 'typeId' => $section->getEntryTypes()[0]->id, 'title' => $title]);
    $entry->setAuthorIds([$admin->id]);
    Craft::$app->getElements()->saveElement($entry) || $fail("page {$title}: " . json_encode($entry->getErrors()));

    return $entry;
};
$tested = $page("Browser tested {$run}");
$goal = $page("Browser goal {$run}");
$plain = $page("Browser plain {$run}");
$second = $page("Browser second {$run}");
$path = static fn(Entry $e): string => (string) parse_url((string) $e->getUrl(), PHP_URL_PATH);

$test = new Test([
    'siteId' => $tested->siteId,
    'name' => "Browser check {$run}",
    'handle' => "browserCheck{$run}",
    'controlEntryId' => $tested->id,
    'variantType' => Test::VARIANT_TYPE_DRAFT,
]);
$test->setVariants([new Variant(['key' => 'variant', 'sortOrder' => 0, 'trafficShare' => 50, 'createDraft' => true])]);
$plugin->tests->saveTest($test) || $fail('test: ' . json_encode($test->getErrors()));
$plugin->goals->saveGoalsForTest($test, [
    ['goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => []],
    [
        'goalType' => Goal::TYPE_PAGE,
        'isEnabled' => true,
        'config' => ['pageUrl' => $path($goal), 'matchType' => Goal::MATCH_EXACT],
    ],
    // Advanced mode: counted when the form's thank-you message appears (the check adds the form to the page)
    [
        'goalType' => Goal::TYPE_FORM,
        'isEnabled' => true,
        'config' => [
            'mode' => 'advanced',
            // (a list inside brackets, which was split at its comma: R22-G-F3)
            'formSelector' => 'form:is(.abtc-none, .abtc-check)',
            'successMethod' => 'element',
            'successSelector' => '.abtc-thanks',
        ],
    ],
]);
$test = $plugin->tests->getTestById($test->id);
$draft = Entry::find()->draftId($test->getVariants()[0]->draftId)->status(null)->one() ?? $fail('no variant draft');
$draft->title = $tested->title . ' (B)';
Craft::$app->getElements()->saveElement($draft) || $fail('draft: ' . json_encode($draft->getErrors()));
($started = $plugin->tests->startTest($plugin->tests->getTestById($test->id))) === true || $fail("start: {$started}");

// A second test, whose goal counts on its own page only
$other = new Test([
    'siteId' => $second->siteId,
    'name' => "Browser check, second {$run}",
    'handle' => "browserCheckSecond{$run}",
    'controlEntryId' => $second->id,
    'variantType' => Test::VARIANT_TYPE_DRAFT,
    'goalScope' => Test::GOAL_SCOPE_TESTED,
]);
$other->setVariants([new Variant(['key' => 'variant', 'sortOrder' => 0, 'trafficShare' => 50, 'createDraft' => true])]);
$plugin->tests->saveTest($other) || $fail('second test: ' . json_encode($other->getErrors()));
$plugin->goals->saveGoalsForTest($other, [['goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => []]]);
$draft2 = Entry::find()->draftId($plugin->tests->getTestById($other->id)->getVariants()[0]->draftId)->status(null)->one()
    ?? $fail('no second variant draft');
$draft2->title = $second->title . ' (B)';
Craft::$app->getElements()->saveElement($draft2) || $fail('second draft: ' . json_encode($draft2->getErrors()));
($started = $plugin->tests->startTest($plugin->tests->getTestById($other->id))) === true || $fail("start second: {$started}");

// A static page that prefetches the tested page with speculation rules, as a site might for likely next pages
$rules = json_encode(
    ['prefetch' => [['source' => 'list', 'urls' => [$path($tested)], 'eagerness' => 'immediate']]],
    JSON_UNESCAPED_SLASHES
);
$spec = 'abtestcraft-browser-spec.html';
file_put_contents($root . '/web/' . $spec, '<!DOCTYPE html><html><head><meta charset="utf-8">'
    . '<title>Speculation rules</title><script type="speculationrules">' . $rules . '</script></head><body>'
    . '<p><a id="tested" href="' . htmlspecialchars($path($tested)) . '">Tested page</a></p></body></html>');

$result([
    'testId' => $test->id,
    'secondId' => $other->id,
    'second' => $path($second),
    'tested' => $path($tested),
    'goal' => $path($goal),
    'plain' => $path($plain),
    'spec' => '/' . $spec,
    'titles' => ['control' => $tested->title, 'variant' => $draft->title],
]);
