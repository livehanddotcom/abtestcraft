<?php

/**
 * For the Commerce job: a second site with a store of its own in another
 * currency (EUR), as the commerce group's tests need (an order counts only in
 * tests on its own store's sites, in its store's currency). Run after Craft
 * Commerce is installed.
 *
 *   php seed-commerce.php <site-dir>
 */

declare(strict_types=1);

use craft\commerce\models\ShippingCategory;
use craft\commerce\models\SiteStore;
use craft\commerce\models\Store;
use craft\commerce\Plugin as Commerce;
use craft\models\Site;

$siteDir = $argv[1] ?? null;
if (!$siteDir || !is_file($siteDir . '/bootstrap.php')) {
    fwrite(STDERR, "Usage: php seed-commerce.php <site-dir>\n");
    exit(1);
}

require $siteDir . '/bootstrap.php';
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

$sites = Craft::$app->getSites();
$primary = $sites->getPrimarySite();
$site = new Site([
    'groupId' => $primary->groupId,
    'name' => 'Europe',
    'handle' => 'europe',
    'language' => 'fr-FR',
    'hasUrls' => true,
    'baseUrl' => rtrim((string) $primary->getBaseUrl(false), '/') . '/eu/',
]);
if (!$sites->saveSite($site)) {
    $fail('the second site', $site->getErrors());
}

$stores = $commerce->getStores();
$store = new Store([
    'name' => 'Europe',
    'handle' => 'europe',
]);
$store->setCurrency('EUR');
if (!$stores->saveStore($store)) {
    $fail('the second store', $store->getErrors());
}

// Carts need a shipping category (handles are unique across stores)
if ($commerce->getShippingCategories()->getAllShippingCategories((int) $store->id)->isEmpty()) {
    $category = new ShippingCategory([
        'storeId' => $store->id,
        'name' => 'General',
        'handle' => 'europeGeneral',
        'default' => true,
    ]);
    if (!$commerce->getShippingCategories()->saveShippingCategory($category)) {
        $fail('the second store\'s shipping category', $category->getErrors());
    }
}

// Saving the site mapped it to the primary store
$siteStore = new SiteStore(['siteId' => $site->id, 'storeId' => $store->id]);
if (!$stores->saveSiteStore($siteStore)) {
    $fail('the second site\'s store', $siteStore->getErrors());
}

$stores->refreshStores();
$mapped = $stores->getStoreBySiteId((int) $site->id);
if ((int) $mapped?->id !== (int) $store->id || (string) $store->getCurrency() !== 'EUR') {
    $fail('the second store: it isn\'t the second site\'s, or not in EUR');
}

printf(
    "Commerce %s: stores %s\n",
    $commerce->getVersion(),
    implode(', ', $stores->getAllStores()->map(fn(Store $s) => $s->handle . ' (' . $s->getCurrency() . ')')->all()),
);
