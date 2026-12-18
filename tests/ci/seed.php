<?php

/**
 * Adds the content the integration tests need to a fresh Craft install: a
 * "Pages" section with URLs and a few entries (tests use the first ones as the
 * original, variant and child pages), an empty "Guides" structure for tests
 * that create their own parent and child pages, and an empty "Articles" section
 * (revisions on, a Matrix field) for content tests that make their own pages.
 *
 *   php seed.php <site-dir>
 */

declare(strict_types=1);

use craft\elements\Entry;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\ElementHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;

$siteDir = $argv[1] ?? null;
if (!$siteDir || !is_file($siteDir . '/bootstrap.php')) {
    fwrite(STDERR, "Usage: php seed.php <site-dir>\n");
    exit(1);
}

require $siteDir . '/bootstrap.php';
/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$entriesService = Craft::$app->getEntries();
$site = Craft::$app->getSites()->getPrimarySite();

$fail = function(string $what, array $errors): never {
    fwrite(STDERR, "Couldn't save {$what}: " . json_encode($errors) . "\n");
    exit(1);
};

$entryType = new EntryType([
    'name' => 'Page',
    'handle' => 'page',
    'hasTitleField' => true,
]);
// The title is only saved when the field layout has a Title field
$layout = new FieldLayout(['type' => Entry::class]);
$tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
$tab->setElements([new EntryTitleField()]);
$layout->setTabs([$tab]);
$entryType->setFieldLayout($layout);
if (!$entriesService->saveEntryType($entryType)) {
    $fail('the entry type', $entryType->getErrors());
}

$section = new Section([
    'name' => 'Pages',
    'handle' => 'pages',
    'type' => Section::TYPE_CHANNEL,
    // No revisions, so the entries table holds just these entries
    'enableVersioning' => false,
    'siteSettings' => [
        new Section_SiteSettings([
            'siteId' => $site->id,
            'enabledByDefault' => true,
            'hasUrls' => true,
            'uriFormat' => 'pages/{slug}',
            'template' => '_page',
        ]),
    ],
]);
$section->setEntryTypes([$entryType]);
if (!$entriesService->saveSection($section)) {
    $fail('the section', $section->getErrors());
}

// Tests use the first ones by ID; the last two are for tests/ci/upgrade-check.php
$titles = ['Original page', 'Variant page', 'Child page', 'Contact', 'About', 'Upgrade original', 'Upgrade variant'];
foreach ($titles as $title) {
    $entry = new Entry([
        'sectionId' => $section->id,
        'typeId' => $entryType->id,
        'siteId' => $site->id,
        'title' => $title,
        'slug' => ElementHelper::generateSlug($title),
    ]);
    if (!Craft::$app->getElements()->saveElement($entry)) {
        $fail("entry \"{$title}\"", $entry->getErrors());
    }
    $saved = Entry::find()->id($entry->id)->status(null)->one();
    if ($saved?->title !== $title) {
        $fail("entry \"{$title}\" (title came back as \"{$saved?->title}\")", []);
    }
}

// Empty, so the entries table still holds just the entries above
$structure = new Section([
    'name' => 'Guides',
    'handle' => 'guides',
    'type' => Section::TYPE_STRUCTURE,
    'enableVersioning' => false,
    'siteSettings' => [
        new Section_SiteSettings([
            'siteId' => $site->id,
            'enabledByDefault' => true,
            'hasUrls' => true,
            'uriFormat' => 'guides/{slug}',
            'template' => '_page',
        ]),
    ],
]);
$structure->setEntryTypes([$entryType]);
if (!$entriesService->saveSection($structure)) {
    $fail('the Guides section', $structure->getErrors());
}

// Empty too: for content tests that need revisions and nested entries (pages with a Matrix field, made by
// the tests themselves)
// A text field on the blocks: a block whose title the variant edits and whose text the page edits (R14-M2)
$summary = new PlainText(['name' => 'Summary', 'handle' => 'summary']);
if (!Craft::$app->getFields()->saveField($summary)) {
    $fail('the Summary field', $summary->getErrors());
}
$blockType = new EntryType(['name' => 'Block', 'handle' => 'block', 'hasTitleField' => true]);
$blockLayout = new FieldLayout(['type' => Entry::class]);
$blockTab = new FieldLayoutTab(['layout' => $blockLayout, 'name' => 'Content']);
$blockTab->setElements([new EntryTitleField(), new CustomField($summary)]);
$blockLayout->setTabs([$blockTab]);
$blockType->setFieldLayout($blockLayout);
if (!$entriesService->saveEntryType($blockType)) {
    $fail('the block entry type', $blockType->getErrors());
}
// Blocks inside a block: a Group block with its own Matrix field of blocks (R14-M1)
$items = new Matrix(['name' => 'Items', 'handle' => 'items']);
$items->setEntryTypes([$blockType]);
if (!Craft::$app->getFields()->saveField($items)) {
    $fail('the Items field', $items->getErrors());
}
$groupType = new EntryType(['name' => 'Group', 'handle' => 'group', 'hasTitleField' => true]);
$groupLayout = new FieldLayout(['type' => Entry::class]);
$groupTab = new FieldLayoutTab(['layout' => $groupLayout, 'name' => 'Content']);
$groupTab->setElements([new EntryTitleField(), new CustomField($items)]);
$groupLayout->setTabs([$groupTab]);
$groupType->setFieldLayout($groupLayout);
if (!$entriesService->saveEntryType($groupType)) {
    $fail('the group entry type', $groupType->getErrors());
}
$matrix = new Matrix(['name' => 'Blocks', 'handle' => 'blocks']);
$matrix->setEntryTypes([$blockType, $groupType]);
if (!Craft::$app->getFields()->saveField($matrix)) {
    $fail('the Blocks field', $matrix->getErrors());
}
// A list of blocks inside a Content Block field, which Craft has from 5.8 (R23-R-F1)
$panel = null;
if (class_exists('craft\\fields\\ContentBlock')) {
    $panel = new \craft\fields\ContentBlock(['name' => 'Panel', 'handle' => 'panel']);
    $panelLayout = new FieldLayout(['type' => \craft\elements\ContentBlock::class]);
    $panelTab = new FieldLayoutTab(['layout' => $panelLayout, 'name' => 'Content']);
    $panelTab->setElements([new CustomField($items)]);
    $panelLayout->setTabs([$panelTab]);
    $panel->setFieldLayout($panelLayout);
    if (!Craft::$app->getFields()->saveField($panel)) {
        $fail('the Panel field', $panel->getErrors());
    }
}
$articleType = new EntryType(['name' => 'Article', 'handle' => 'article', 'hasTitleField' => true]);
$articleLayout = new FieldLayout(['type' => Entry::class]);
$articleTab = new FieldLayoutTab(['layout' => $articleLayout, 'name' => 'Content']);
$articleTab->setElements([
    new EntryTitleField(),
    new CustomField($matrix),
    ...($panel ? [new CustomField($panel)] : []),
]);
$articleLayout->setTabs([$articleTab]);
$articleType->setFieldLayout($articleLayout);
if (!$entriesService->saveEntryType($articleType)) {
    $fail('the article entry type', $articleType->getErrors());
}
$articles = new Section([
    'name' => 'Articles',
    'handle' => 'articles',
    'type' => Section::TYPE_CHANNEL,
    'enableVersioning' => true,
    'siteSettings' => [
        new Section_SiteSettings([
            'siteId' => $site->id,
            'enabledByDefault' => true,
            'hasUrls' => true,
            'uriFormat' => 'articles/{slug}',
            'template' => '_page',
        ]),
    ],
]);
$articles->setEntryTypes([$articleType]);
if (!$entriesService->saveSection($articles)) {
    $fail('the Articles section', $articles->getErrors());
}

echo "Seeded the Pages section with " . count($titles) . " entries, and empty Guides and Articles sections\n";
