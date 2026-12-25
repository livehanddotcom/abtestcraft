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

use craft\base\FieldInterface;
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

$makeEntryType = function (string $name, FieldInterface ...$fields) use ($entriesService, $fail): EntryType {
    $entryType = new EntryType(['name' => $name, 'handle' => strtolower($name), 'hasTitleField' => true]);
    // The title is only saved when the field layout has a Title field
    $layout = new FieldLayout(['type' => Entry::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements([new EntryTitleField(), ...array_map(fn(FieldInterface $field) => new CustomField($field), $fields)]);
    $layout->setTabs([$tab]);
    $entryType->setFieldLayout($layout);
    if (!$entriesService->saveEntryType($entryType)) {
        $fail("the {$name} entry type", $entryType->getErrors());
    }

    return $entryType;
};
$makeMatrix = function (string $name, EntryType ...$entryTypes) use ($fail): Matrix {
    $matrix = new Matrix(['name' => $name, 'handle' => strtolower($name)]);
    $matrix->setEntryTypes($entryTypes);
    if (!Craft::$app->getFields()->saveField($matrix)) {
        $fail("the {$name} field", $matrix->getErrors());
    }

    return $matrix;
};

$entryType = $makeEntryType('Page');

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
$blockType = $makeEntryType('Block', $summary);
// Blocks inside a block: a Group block with its own Matrix field of blocks (R14-M1), and in those a third level (R44)
$lines = $makeMatrix('Lines', $makeEntryType('Line'));
$items = $makeMatrix('Items', $makeEntryType('Item', $summary, $lines));
// Content Block fields, which Craft has from 5.8
$contentBlock = function (string $name, string $handle, FieldInterface $inside) use ($fail): ?FieldInterface {
    if (!class_exists('craft\\fields\\ContentBlock')) {
        return null;
    }
    $layout = new FieldLayout(['type' => \craft\elements\ContentBlock::class]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
    $tab->setElements([new CustomField($inside)]);
    $layout->setTabs([$tab]);
    $field = new \craft\fields\ContentBlock(['name' => $name, 'handle' => $handle]);
    $field->setFieldLayout($layout);
    if (!Craft::$app->getFields()->saveField($field)) {
        $fail("the {$name} field", $field->getErrors());
    }

    return $field;
};
// A text in the group that's sent and saved with it (R44-O-2)
$note = $contentBlock('Note', 'note', $summary);
$groupType = $makeEntryType('Group', $items, ...($note ? [$note] : []));
$matrix = $makeMatrix('Blocks', $blockType, $groupType);
// A list of blocks inside a Content Block field (R23-R-F1)
$panel = $contentBlock('Panel', 'panel', $items);
$articleType = $makeEntryType('Article', $matrix, ...($panel ? [$panel] : []));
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
