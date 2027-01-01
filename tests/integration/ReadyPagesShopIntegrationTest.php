<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\models\Discount;
use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;
use livehand\abtestcraft\readypages\CacheTags;
use livehand\abtestcraft\readypages\OtherCaches;
use livehand\abtestcraft\readypages\OtherTables;
use livehand\abtestcraft\readypages\ReadStatement;
use livehand\abtestcraft\tests\Support\GeoPlugin;
use livehand\abtestcraft\tests\Support\ReadyVisits;
use livehand\abtestcraft\tests\Support\Stock;
use yii\db\Exception as DbException;

/**
 * Tested pages kept ready (ReadyPagesService) in a shop: prices and stock as they are now, and everyone their own cart
 *
 * @group commerce
 */
final class ReadyPagesShopIntegrationTest extends Unit
{
    use GeoPlugin;
    use ReadyVisits {
        _after as private leaveReadyPages;
    }

    /** As a product's page has it: from the product */
    private const MUG = <<<'TWIG'
        {% set mug = craft.products.title('Blue mug').one().defaultVariant %}
        <p id="extra">{{ mug.salePrice|number_format(2) }}, {{ mug.stock }} in stock</p>
        TWIG;

    private const CUSTOMER = 'visitor@example.com';

    /** @var Order[] */
    private array $orders = [];

    /** @var CatalogPricingRule[] */
    private array $rules = [];

    protected function _after(): void
    {
        foreach ($this->orders as $order) {
            Craft::$app->getElements()->deleteElement($order, true);
        }
        foreach ($this->rules as $rule) {
            Commerce::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById((int) $rule->id);
        }
        foreach (['blue-mug', 'red-mug'] as $sku) {
            $mug = $this->mug($sku);
            if ((float) $mug->basePrice !== 10.0) {
                $this->setPrice(10);
            }
            Stock::set($mug, 5);
        }
        $this->workOutPrices();
        $this->removeGeoPlugin();
        $this->leaveReadyPages();
    }

    private function mug(string $sku = 'blue-mug'): Variant
    {
        $mug = Variant::find()->sku($sku)->one();
        $this->assertNotNull($mug, 'Needs the products from tests/ci/seed-products.php');

        return $mug;
    }

    /** As Commerce's queue job does after a change to the prices */
    private function workOutPrices(): void
    {
        Commerce::getInstance()->getCatalogPricing()->generateCatalogPrices([$this->mug()->id, $this->mug('red-mug')->id]);
    }

    private function setPrice(float $price): void
    {
        $mug = $this->mug();
        $mug->basePrice = $price;
        $this->assertTrue(Craft::$app->getElements()->saveElement($mug), json_encode($mug->getErrors()));
        $this->workOutPrices();
    }

    /** Everything costs this much from now on */
    private function addPriceRule(float $price, ?\DateTime $until = null): void
    {
        $rule = new CatalogPricingRule([
            'storeId' => Commerce::getInstance()->getStores()->getPrimaryStore()->id,
            'name' => 'Offer',
            'apply' => 'toFlat',
            'applyAmount' => -$price,
            'dateTo' => $until,
        ]);
        $this->assertTrue(Commerce::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule));
        $this->rules[] = $rule;
        $this->workOutPrices();
    }

    /** What an import from a shop's warehouse can do: a statement of its own, which Commerce tells nobody of */
    private function addDelivery(int $quantity): void
    {
        $mug = $this->mug();
        Craft::$app->getDb()->createCommand()->batchInsert('{{%commerce_inventorytransactions}}', [
            'inventoryItemId', 'inventoryLocationId', 'movementHash', 'quantity', 'type', 'dateCreated',
        ], [[
            $mug->getInventoryItem()->id,
            $mug->getStore()->getInventoryLocations()->first()->id,
            md5((string) random_int(0, PHP_INT_MAX)),
            $quantity,
            'available',
            Db::prepareDateForDb(new \DateTime()),
        ]])->execute();
    }

    /** Someone puts one in their cart */
    private function cart(string $sku): Order
    {
        $commerce = Commerce::getInstance();
        $order = new Order(['storeId' => $commerce->getStores()->getPrimaryStore()->id]);
        $order->number = $commerce->getCarts()->generateCartNumber();
        $order->orderSiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $order->setEmail(self::CUSTOMER);
        $this->orders[] = $order;
        $this->assertTrue(Craft::$app->getElements()->saveElement($order), json_encode($order->getErrors()));
        $order->setLineItems([$commerce->getLineItems()->resolveLineItem($order, (int) $this->mug($sku)->id)]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($order), json_encode($order->getErrors()));

        return $order;
    }

    /** ... and buys it */
    private function order(string $sku): void
    {
        $this->assertTrue($this->cart($sku)->markAsComplete());
    }

    /** Commerce draws a number for each price rule, and its first versions for each cart: that takes six visitors */
    private function makeShopReady(): array
    {
        return $this->makeReady(visitors: 6);
    }

    /** @dataProvider changes */
    public function testAPageShowsThePriceAndStockOfNow(\Closure $change, string $after): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::MUG);
        $this->assertSame('10.00, 5 in stock', $this->extra($this->makeShopReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        $change->call($this);
        foreach ([2, 3] as $who) {
            $response = $this->visit($who);
            $this->assertFalse(self::isReady($response));
            $this->assertSame($after, $this->extra($response));
        }
        // (Six again, and the first one found a table that no page was read from before)
        $this->later(61);
        array_map($this->visit(...), [4, 5, 6, 7, 8]);
        $ready = $this->visit(9);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame($after, $this->extra($ready));
    }

    /** @return array<string, array{\Closure, string}> */
    public static function changes(): array
    {
        return [
            'another price' => [fn() => $this->setPrice(12.5), '12.50, 5 in stock'],
            'a new offer' => [fn() => $this->addPriceRule(8), '8.00, 5 in stock'],
            'one was sold' => [fn() => $this->order('blue-mug'), '10.00, 4 in stock'],
            "a delivery that the site's own import adds" => [fn() => $this->addDelivery(3), '10.00, 8 in stock'],
        ];
    }

    /**
     * The page isn't about a product that isn't on it: nothing there tells of that one
     *
     * @dataProvider backInStock
     */
    public function testAProductThatsBackInStockIsSeenAtOnce(\Closure $change): void
    {
        try {
            Product::find()->hasVariant(['hasStock' => true])->count();
        } catch (DbException) {
            $this->markTestSkipped('Commerce 5.0.0 asks for a column that isn\'t there');
        }
        Stock::set($this->mug(), 0);
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            <p id="extra">{% for product in craft.products.hasVariant({hasStock: true}).title('*mug').orderBy('title').all() %}{{ product.title }} {% endfor %}</p>
            TWIG);
        $this->assertSame('Red mug ', $this->extra($this->makeShopReady()));
        $this->assertTrue(self::isReady($this->visit(1)));
        $change->call($this);
        $this->assertSame('Blue mug Red mug ', $this->extra($this->visit(2)));
    }

    /** @return array<string, array{\Closure}> */
    public static function backInStock(): array
    {
        return [
            'in Commerce' => [fn() => Stock::set($this->mug(), 3)],
            "by the site's own import" => [fn() => Craft::$app->getDb()->createCommand()->update(
                '{{%commerce_purchasables_stores}}',
                ['stock' => 3],
                ['purchasableId' => $this->mug()->id],
            )->execute()],
        ];
    }

    /**
     * Only the variant is on the page, but it says something of its product, or is there because of it
     *
     * @dataProvider ofProducts
     */
    public function testWhatAVariantTakesFromItsProductIsSeenAtOnce(
        string $twig,
        string $before,
        string $after,
        \Closure $change,
        \Closure $undo,
    ): void {
        $save = function (\Closure $edit): void {
            $product = $this->mug()->getProduct();
            $edit($product);
            $this->assertTrue(Craft::$app->getElements()->saveElement($product), json_encode($product->getErrors()));
        };
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage("<p id=\"extra\">$twig</p>");
        $this->assertSame($before, $this->extra($this->makeShopReady()));
        $this->assertTrue(self::isReady($this->visit(1)));
        try {
            $save($change);
            $this->assertSame($after, $this->extra($this->visit(2)));
        } finally {
            $save($undo);
        }
    }

    /** @return array<string, array{string, string, string, \Closure, \Closure}> */
    public static function ofProducts(): array
    {
        return [
            "whether it's for sale" => [
                "{{ craft.variants.sku('blue-mug').productStatus('live').count() }}",
                '1',
                '0',
                static fn(Product $mug) => $mug->enabled = false,
                static fn(Product $mug) => $mug->enabled = true,
            ],
            'its address' => [
                "{{ craft.variants.sku('blue-mug').one().productSlug }}",
                'blue-mug',
                'large-mug',
                static fn(Product $mug) => $mug->slug = 'large-mug',
                static fn(Product $mug) => $mug->slug = 'blue-mug',
            ],
        ];
    }

    /**
     * In a busy shop no page would ever be ready otherwise: also not one with a list that goes by other elements than
     * those in it
     */
    public function testAnOrderOfAnotherProductLeavesThePageReady(): void
    {
        if (version_compare(Commerce::getInstance()->getVersion(), '5.4.0', '<')) {
            $this->markTestSkipped('Before 5.4 Commerce doesn\'t tell which product was sold');
        }
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::MUG . "{{ craft.entries.section('articles').blocks(':notempty:').count() }}");
        $this->makeShopReady();
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->order('red-mug');
        $ready = $this->visit(2);
        $this->assertTrue(self::isReady($ready));
        $this->assertSame('10.00, 5 in stock', $this->extra($ready));
    }

    /** It has nothing of the product that Craft or Commerce would tell of */
    public function testAnOrderIsSeenAtOnceWhereAPageReadsTheStockItself(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(sprintf(<<<'TWIG'
            {%% set inStores = craft.query().from('{{%%commerce_purchasables_stores}}') %%}
            <p id="extra">{{ inStores.where({purchasableId: %d}).sum('stock') }}</p>
            TWIG, $this->mug()->id));
        $this->assertSame('5', $this->extra($this->makeShopReady()));
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->order('blue-mug');
        $this->assertSame('4', $this->extra($this->visit(2)));
    }

    /** Commerce looks for a product's stock in the table of all elements too, and each cart is written there */
    public function testACartLeavesAPageWithStockReady(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::MUG);
        $this->makeShopReady();
        $this->cart('red-mug');
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->cart('blue-mug');
        $this->assertTrue(self::isReady($this->visit(2)));
    }

    /**
     * With a cache on each server, each only knows that something changed on another. A cart changes nobody else's page.
     */
    public function testACartOnAnotherServerLeavesThePageReady(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::MUG);
        // (Someone who was here before: a new customer is a new user, and other servers are told of that)
        Craft::$app->getUsers()->ensureUserByEmail(self::CUSTOMER);
        $this->makeShopReady();
        // (Not in a page view, which this would be taken for)
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $this->elsewhere(fn() => $this->cart('blue-mug'), self::cacheWithPages());
            $this->assertTrue(self::isReady($this->visit(1)));
            $this->elsewhere(fn() => end($this->orders)->markAsComplete(), self::cacheWithPages());
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
        }
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame('10.00, 4 in stock', $this->extra($response));
    }

    /**
     * That server knows what's on its own pages
     */
    public function testACartOnAnotherServerIsSeenWhereAPageShowsThose(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.orders.isCompleted(false).count() }} carts</p>');
        $carts = Order::find()->isCompleted(false)->count();
        $this->assertSame("$carts carts", $this->extra($this->makeShopReady()));
        $this->assertTrue(self::isReady($this->visit(1)));

        $cache = self::cacheWithPages();
        $cache->set(CacheTags::keys($cache, [OtherCaches::ORDERS_TAG])[0], microtime());
        $this->elsewhere(fn() => $this->cart('blue-mug'), $cache);
        $response = $this->visit(2);
        $this->assertFalse(self::isReady($response));
        $this->assertSame($carts + 1 . ' carts', $this->extra($response));
        $this->assertNotSame('', CacheTags::timeOf(OtherCaches::ORDERS_TAG), 'And so does this one');
    }

    public function testAnOfferEndsOnTime(): void
    {
        $this->keepReady();
        $this->addPriceRule(8, new \DateTime('@' . ($this->now() + 200)));
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(self::MUG);
        $this->assertSame('8.00, 5 in stock', $this->extra($this->makeShopReady()));
        $this->later(70);
        $this->assertTrue(self::isReady($this->visit(1)));
        $this->later(75);
        $this->assertFalse(self::isReady($this->visit(2)));
    }

    /** Only when something begins or ends limits how long a page is right, not when something was ordered */
    public function testWhatHasDates(): void
    {
        $schema = Craft::$app->getDb()->getSchema();
        $tables = array_map($schema->getRawTableName(...), ['{{%commerce_orders}}', '{{%commerce_discounts}}']);
        $this->assertSame(
            [$tables[1] => ['dateFrom', 'dateTo']],
            OtherTables::withDates(array_map(static fn(string $table) => new ReadStatement("SELECT * FROM $table"), $tables)),
        );
    }

    /** Commerce shows a discount until the end of the minute it ends in: a page that's made just then has it too */
    public function testADiscountIsGoneTheMinuteAfterItEnded(): void
    {
        $this->keepReady();
        $discounts = Commerce::getInstance()->getDiscounts();
        $discount = new Discount([
            'storeId' => Commerce::getInstance()->getStores()->getPrimaryStore()->id,
            'name' => 'Winter week',
            'enabled' => true,
            // (The minute after the next two visits, by the clock ready pages go by. It's later by Commerce's.)
            'dateTo' => new \DateTime('@' . 60 * intdiv($this->now() + 61, 60)),
        ]);
        $this->assertTrue($discounts->saveDiscount($discount), json_encode($discount->getErrors()));
        try {
            $this->createTest(['trafficSplit' => 100]);
            $this->addToPage('<p id="extra">{{ craft.commerce.discounts.allActiveDiscounts|column("name")|join }}</p>');
            $this->assertSame('Winter week', $this->extra($this->makeReady()));
            $this->assertTrue(self::isReady($this->visit(1)));
            $this->later(60);
            $this->assertFalse(self::isReady($this->visit(2)));
        } finally {
            $discounts->deleteDiscountById((int) $discount->id);
        }
    }

    /** The form on a page that's ready puts the mug in the visitor's own cart, and from then on their pages show it */
    public function testAVisitorWithACartGetsTheirOwnPage(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            <p id="extra">{{ craft.commerce.carts.cart.totalQty }} in your cart</p>
            <form method="post">{{ csrfInput() }}{{ actionInput('commerce/cart/update-cart') }}
            {{ hiddenInput('purchasableId', craft.variants.sku('blue-mug').one().id) }}</form>
            TWIG);
        $this->assertSame('0 in your cart', $this->extra($this->makeShopReady()));
        $page = $this->visit(1);
        $this->assertTrue(self::isReady($page));

        $sent = $this->sendForm($page, []);
        $this->assertSame(200, $sent['status'], $sent['body']);
        $number = $sent['json']['cart']['number'] ?? null;
        $this->orders = Order::find()->number($number)->all();
        $this->assertCount(1, $this->orders, $sent['body']);

        $own = $this->visit(1, $sent['cookies']);
        $this->assertFalse(self::isReady($own));
        $this->assertSame('1 in your cart', $this->extra($own));
        $others = $this->visit(2);
        $this->assertTrue(self::isReady($others));
        $this->assertSame('0 in your cart', $this->extra($others));
    }

    /** Commerce gives everyone a number for a cart, and sends it again with each page that shows the cart */
    public function testVisitorsWithNothingInTheirCartAreLikeNewOnes(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage('<p id="extra">{{ craft.commerce.carts.cart.totalQty }} in your cart</p>');
        $cookies = array_map(fn(int $who) => $this->visit($who)['cookies'], range(0, 5));
        $this->assertCount(1, preg_grep('/_commerce_cart$/', array_keys($cookies[0])));
        $this->later(61);
        foreach ($cookies as $who => $theirs) {
            $this->visit($who, $theirs);
        }
        $this->assertTrue(self::isReady($this->visit(6)));
        $this->assertTrue(self::isReady($this->visit(0, $cookies[0])));

        $this->checkEveryone();
        $this->assertFalse(self::isReady($this->visit(1, $cookies[1])));
        $this->checkEveryone(false);
        $this->assertTrue(self::isReady($this->visit(7)));
    }

    /** Commerce asks for the visitor's IP address too, to note it in the cart. That mustn't hide that a plugin does. */
    public function testNobodyGetsThePageOfAnotherCountryWhereItShowsTheCart(): void
    {
        $geo = $this->geoPlugin('\Craft::$app->getRequest()->getUserIP()');
        $this->keepReady([], $geo . 'Craft::$app->params["geo"] = new \abtestcraft\tests\Geo();');
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            <p>{{ craft.commerce.carts.cart.totalQty }} in your cart</p>
            <p id="extra">Shipping from {{ craft.app.params.geo.country }}</p>
            TWIG);
        $this->assertSame('Shipping from France', $this->extra($this->makeShopReady()));
        $this->assertSame('Shipping from Germany', $this->extra($this->visit(60)));
    }

    /** The page can't tell which orders a block looked for: here it isn't the visitor's cart, which every page leaves out */
    public function testOrdersInACachedBlock(): void
    {
        $this->keepReady();
        $this->createTest(['trafficSplit' => 100]);
        $this->addToPage(<<<'TWIG'
            <p>{{ craft.commerce.carts.cart.totalQty }} in your cart</p>
            <p id="extra">{% cache using key 'sold' %}{{ craft.orders.isCompleted(true).count() }} sold{% endcache %}</p>
            TWIG);
        // (The block is there before the page is)
        $this->visit(50);
        $before = $this->extra($this->makeShopReady());
        $this->assertTrue(self::isReady($this->visit(1)));

        $this->order('red-mug');
        $this->assertSame((int) $before + 1 . ' sold', $this->extra($this->visit(2)));
    }
}
