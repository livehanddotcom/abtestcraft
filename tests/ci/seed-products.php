<?php

/**
 * For the Commerce job: two products to show on a page and to buy (a blue mug and a red one, 10.00, 5 of each in stock).
 * Run after Craft Commerce is installed.
 *
 *   php seed-products.php <site-dir>
 */

declare(strict_types=1);

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\Plugin as Commerce;
use livehand\abtestcraft\tests\Support\Stock;

$siteDir = $argv[1] ?? null;
if (!$siteDir || !is_file($siteDir . '/bootstrap.php')) {
    fwrite(STDERR, "Usage: php seed-products.php <site-dir>\n");
    exit(1);
}

require $siteDir . '/bootstrap.php';
require dirname(__DIR__) . '/_support/Stock.php';
/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$fail = function(string $what, array $errors = []): never {
    fwrite(STDERR, "Couldn't save {$what}: " . json_encode($errors) . "\n");
    exit(1);
};

$commerce = Commerce::getInstance();
if ($commerce === null) {
    $fail('anything: Craft Commerce isn\'t installed');
}

$type = new ProductType([
    'name' => 'Mugs',
    'handle' => 'mugs',
    'enableVersioning' => false,
    'maxVariants' => 1,
    'hasVariantTitleField' => false,
    'variantTitleFormat' => '{product.title}',
    'hasProductTitleField' => true,
]);
$sites = [];
foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
    $sites[$siteId] = new ProductTypeSite(['siteId' => $siteId, 'hasUrls' => false]);
}
$type->setSiteSettings($sites);
if (!$commerce->getProductTypes()->saveProductType($type)) {
    $fail('the product type', $type->getErrors());
}

foreach (['blue-mug' => 'Blue mug', 'red-mug' => 'Red mug'] as $sku => $title) {
    $product = new Product(['typeId' => $type->id, 'title' => $title]);
    $product->setVariants([[
        'sku' => $sku,
        'title' => $title,
        'basePrice' => 10,
        'isDefault' => true,
        'inventoryTracked' => true,
    ]]);
    if (!Craft::$app->getElements()->saveElement($product)) {
        $fail("the $title", $product->getErrors());
    }
    $variant = Variant::find()->sku($sku)->one();
    Stock::set($variant, 5);
    $commerce->getCatalogPricing()->generateCatalogPrices([$variant->id]);

    $variant = Variant::find()->sku($sku)->one();
    if ((float) $variant->price !== 10.0 || $variant->getStock() !== 5) {
        $fail(sprintf('the %s: it costs %s, and %s are in stock', $title, $variant->price, $variant->getStock()));
    }
}
Craft::$app->getProjectConfig()->saveModifiedConfigData();
echo "Commerce: a blue mug and a red one\n";
