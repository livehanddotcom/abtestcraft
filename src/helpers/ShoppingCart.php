<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use Craft;
use craft\db\Query;
use craft\web\Request;

/**
 * The visitor's Craft Commerce cart
 */
final class ShoppingCart
{
    /** What Commerce looks for a cart with, by its number, and Craft's cache tag of any order, or cart, that changes */
    public const QUERY = 'craft\\commerce\\elements\\db\\OrderQuery';
    public const TAG = 'element::craft\\commerce\\elements\\Order::*';

    private const COMMERCE = 'craft\\commerce\\Plugin';
    private const CARTS = 'craft\\commerce\\services\\Carts';

    /** The cookie with the cart's number. Every visitor gets one once a page shows the cart, also an empty one. */
    public static function cookieName(): ?string
    {
        return self::isInstalled() ? (self::COMMERCE::getInstance()->getCarts()->cartCookie['name'] ?? null) : null;
    }

    public static function isInstalled(): bool
    {
        return class_exists(self::COMMERCE, false) && self::COMMERCE::getInstance() !== null;
    }

    /** Whether it was asked for in this request, as a page that shows it does */
    public static function wasFetched(): bool
    {
        return self::isInstalled() && property_exists(self::CARTS, '_cart')
            && (new \ReflectionProperty(self::CARTS, '_cart'))->getValue(self::COMMERCE::getInstance()->getCarts())
                !== null;
    }

    /** Whether the visitor has a cart. It's saved once something is put in it. */
    public static function exists(): bool
    {
        $name = self::cookieName();
        $request = Craft::$app->getRequest();
        $number = $name !== null && $request instanceof Request ? $request->getCookies()->getValue($name) : null;

        return is_string($number) && (new Query())
            ->from('{{%commerce_orders}}')
            ->where(['number' => $number, 'isCompleted' => false])
            ->exists();
    }
}
