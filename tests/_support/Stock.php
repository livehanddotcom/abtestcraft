<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use craft\commerce\collections\UpdateInventoryLevelCollection;
use craft\commerce\elements\Variant;
use craft\commerce\enums\InventoryTransactionType;
use craft\commerce\enums\InventoryUpdateQuantityType;
use craft\commerce\models\inventory\UpdateInventoryLevel;
use craft\commerce\Plugin as Commerce;

/**
 * How many of a product are there, set as Commerce's page for it in the control panel does.
 * (Commerce has a method that does it in one call from 5.3.0.)
 */
final class Stock
{
    public static function set(Variant $variant, int $quantity): void
    {
        Commerce::getInstance()->getInventory()->executeUpdateInventoryLevels(UpdateInventoryLevelCollection::make([
            new UpdateInventoryLevel([
                'type' => InventoryTransactionType::AVAILABLE->value,
                'updateAction' => InventoryUpdateQuantityType::SET,
                'inventoryItem' => $variant->getInventoryItem(),
                'inventoryLocation' => $variant->getStore()->getInventoryLocations()->first(),
                'quantity' => $quantity,
            ]),
        ]));
    }
}
